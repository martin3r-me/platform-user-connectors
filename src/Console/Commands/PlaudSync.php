<?php

namespace Platform\UserConnectors\Console\Commands;

use Illuminate\Console\Command;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Models\User;
use Platform\UserConnectors\Models\UserConnectorConnection;
use Platform\UserConnectors\Services\Plaud\PlaudApiService;

/**
 * Plaud-Sync: zieht neue Aufnahmen jeder Plaud-Connection über whisper in den Eingang.
 *
 * Pro Connection: refresh_token → Access-Token (neu persistieren), Files der
 * letzten N Tage listen; schon in whisper vorhandene Files werden übersprungen,
 * BEVOR Plaud nach Details gefragt wird. Je neuem File: getFile (frischer
 * presigned_url — läuft nach ~5 Minuten ab, darum direkt weiter) + Summary und
 * über whisper.plaud.sync importieren. Audio ist die Grundlage: whisper lädt es
 * sofort und transkribiert selbst; Plauds Transkript ist nur die Notlösung, falls
 * das Audio nicht ladbar ist. Idempotent, kein Cursor nötig. Downstream greift
 * die CorrelateRecordingAutomation (Transkript→Termin).
 *
 * Seed: der refresh_token kommt aus der UI (einmal `plaud login`, Token einfügen);
 * hier wird er nur genutzt + refresht. Public client (kein Secret).
 */
class PlaudSync extends Command
{
    protected $signature = 'user-connectors:plaud-sync {--days=3 : Zeitfenster in Tagen} {--connection= : Nur diese Connection-ID}';

    protected $description = 'Importiert neue Plaud-Aufnahmen aller Plaud-Connections in die Inbox.';

    public function handle(PlaudApiService $plaud): int
    {
        // Stance 2: über whisper (quellen-agnostische Aufnahme-Schicht) statt direkt
        // in die Inbox — Plaud wird eine WhisperRecording, der Observer ingestet.
        $syncToolClass = '\\Platform\\Whisper\\Tools\\PlaudSyncTool';
        if (! class_exists($syncToolClass)) {
            $this->warn('whisper.plaud.sync-Tool nicht verfügbar — übersprungen.');
            return self::SUCCESS;
        }

        $connections = UserConnectorConnection::query()
            ->whereHas('connector', fn ($q) => $q->where('key', 'plaud'))
            ->when($this->option('connection'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        if ($connections->isEmpty()) {
            $this->info('Keine Plaud-Connections.');
            return self::SUCCESS;
        }

        // Plaud erwartet epoch MILLISEKUNDEN für start_date/end_date.
        $from = now()->subDays((int) $this->option('days'))->getTimestampMs();
        $to = now()->getTimestampMs();
        $imported = 0;
        $skipped = 0;

        foreach ($connections as $conn) {
            try {
                $imported += $this->syncConnection($plaud, $syncToolClass, $conn, $from, $to, $skipped);
            } catch (\Throwable $e) {
                $this->error("Connection #{$conn->id}: " . $e->getMessage());
            }
        }

        $this->info("Fertig: {$imported} importiert, {$skipped} übersprungen (Dedup).");

        return self::SUCCESS;
    }

    protected function syncConnection(
        PlaudApiService $plaud,
        string $syncToolClass,
        UserConnectorConnection $conn,
        int $from,
        int $to,
        int &$skipped,
    ): int {
        $creds = $conn->credentials ?? [];
        $refreshToken = $creds['refresh_token'] ?? null;
        if (! $refreshToken) {
            $this->warn("Connection #{$conn->id}: kein refresh_token.");
            return 0;
        }

        // Token refreshen + (rotierten) refresh_token zurückschreiben.
        $tokens = $plaud->refresh($refreshToken);
        $access = $tokens['access_token'];
        if ($tokens['refresh_token'] && $tokens['refresh_token'] !== $refreshToken) {
            $conn->credentials = array_merge($creds, ['refresh_token' => $tokens['refresh_token']]);
            $conn->save();
        }

        $user = User::find($conn->owner_user_id);
        if (! $user) {
            $this->warn("Connection #{$conn->id}: Owner-User fehlt.");
            return 0;
        }
        $context = new ToolContext($user, $user->currentTeam);
        $tool = app($syncToolClass);

        $files = $plaud->listFiles($access, $from, $to);
        $imported = 0;
        $teamId = (int) ($user->currentTeam?->id ?? 0);
        $recordingClass = '\\Platform\\Whisper\\Models\\WhisperRecording';

        foreach ($files as $file) {
            $fileId = (string) ($file['id'] ?? '');
            if ($fileId === '') {
                continue;
            }

            // Schon in whisper? Dann Plaud gar nicht erst nach Details fragen.
            if ($teamId > 0 && method_exists($recordingClass, 'findBySource')
                && $recordingClass::findBySource($teamId, 'plaud', $fileId)) {
                $skipped++;
                continue;
            }

            $full = $plaud->getFile($access, $fileId);
            $audioUrl = (string) ($full['presigned_url'] ?? '');
            // Plauds Transkript nur als Notlösung, falls whisper das Audio nicht laden kann.
            $segments = $plaud->transcript($access, $full);
            if ($audioUrl === '' && empty($segments)) {
                continue; // weder Audio noch Transkript — nichts zu importieren
            }

            // Plauds EIGENE Zusammenfassung (Markdown) mitnehmen — landet als
            // sekundäre Enrichment am Eingang-Item (kostenlos, schon geschrieben).
            // Unser eigenes Enrichment läuft zusätzlich (als primär, wenn Credits da).
            $note = $plaud->summary($access, $full);

            $result = $tool->execute([
                'file_id'      => $fileId,
                'title'        => (string) ($file['name'] ?? $full['name'] ?? 'Plaud-Aufnahme'),
                'audio_url'    => $audioUrl,
                'segments'     => $segments,
                'note_content' => $note,
                'metadata'     => [
                    'start_at'      => $file['start_at'] ?? $full['start_at'] ?? null,
                    'duration_ms'   => $file['duration'] ?? $full['duration'] ?? null,
                    'serial_number' => $file['serial_number'] ?? $full['serial_number'] ?? null,
                ],
                'language' => 'de',
            ], $context);

            $data = is_array($result->data ?? null) ? $result->data : [];
            if (! ($result->success ?? true)) {
                $this->warn("Connection #{$conn->id}, File {$fileId}: " . ($result->error ?? 'Import fehlgeschlagen'));
                continue;
            }
            if (! empty($data['duplicate'])) {
                $skipped++;
            } else {
                $imported++;
            }
        }

        $conn->forceFill(['last_tested_at' => now()])->save();

        return $imported;
    }
}
