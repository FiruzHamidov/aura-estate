<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Crm\ClientCatalogRebalance;
use Illuminate\Console\Command;

class RebalanceClientCatalog extends Command
{
    protected $signature = 'clients:rebalance-catalog {--actor= : Administrator ID for authorization and audit} {--apply : Apply the reviewed plan} {--expected-plan= : Hash from the read-only preview}';

    protected $description = 'Preview or explicitly rebalance unclaimed clients without needs between active groups';

    public function handle(ClientCatalogRebalance $service): int
    {
        $actor = User::findOrFail((int) $this->option('actor'));
        $plan = $service->run($actor, (bool) $this->option('apply'), $this->option('expected-plan'));
        $this->table(['Group', 'Before', 'After'], collect($plan['after'])->map(fn ($count, $group) => [$group, $plan['before'][$group], $count])->values()->all());
        $this->line(json_encode(['total' => $plan['total'], 'transfers' => count($plan['moves']), 'hash' => $plan['hash'], 'applied' => (bool) $this->option('apply')], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
