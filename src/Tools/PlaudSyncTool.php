<?php

namespace Platform\UserConnectors\Tools;

use Illuminate\Support\Facades\Artisan;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\UserConnectors\Models\UserConnectorConnection;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Plaud-Sync von Hand anstoßen — dieselbe Logik wie der 15-Minuten-Lauf
 * (user-connectors:plaud-sync), aber nur für die eigene Plaud-Connection.
 */
class PlaudSyncTool extends ConnectorTool
{
    public function getName(): string
    {
        return 'user-connectors.plaud.sync';
    }

    public function getDescription(): string
    {
        return 'Stößt den Plaud-Sync für die eigene Plaud-Connection sofort an (importiert neue Aufnahmen der letzten N Tage in den Eingang, idempotent). '
            . 'Gibt die Ausgabe des Sync-Laufs zurück (importiert/übersprungen/Fehler).';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'connection_id' => ['type' => 'integer', 'description' => 'Plaud-Connection-ID. Ohne: eigene Plaud-Connection.'],
                'days' => ['type' => 'integer', 'description' => 'Zeitfenster in Tagen (1–30). Default 3.'],
            ],
            'required' => [],
        ];
    }

    protected function errorPrefix(): string
    {
        return 'Plaud-Sync fehlgeschlagen';
    }

    protected function handle(array $arguments, ToolContext $context): ToolResult
    {
        $query = UserConnectorConnection::query()
            ->where('owner_user_id', $context->user->id)
            ->whereHas('connector', fn ($q) => $q->where('key', 'plaud'));

        if (!empty($arguments['connection_id'])) {
            $query->whereKey((int) $arguments['connection_id']);
        }

        $connection = $query->orderBy('id')->first();
        if (!$connection) {
            return ToolResult::error('Keine eigene Plaud-Connection gefunden. Unter "Meine Connectoren" Plaud verbinden.', 'NO_CONNECTION');
        }

        $days = max(1, min(30, (int) ($arguments['days'] ?? 3)));

        $output = new BufferedOutput();
        $exit = Artisan::call('user-connectors:plaud-sync', [
            '--connection' => $connection->id,
            '--days' => $days,
        ], $output);

        return ToolResult::success([
            'connection_id' => $connection->id,
            'days' => $days,
            'exit_code' => $exit,
            'output' => trim($output->fetch()),
        ]);
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'action',
            'tags' => ['plaud', 'sync', 'aufnahmen', 'inbox', 'import'],
            'read_only' => false,
            'requires_auth' => true,
            'risk_level' => 'safe',
            'cost_class' => 'external_api_free',
        ];
    }
}
