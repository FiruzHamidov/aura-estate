<?php

namespace Tests\Unit;

use App\Services\Crm\ClientCatalogBalancePlan;
use PHPUnit\Framework\TestCase;

final class ClientCatalogBalancePlanTest extends TestCase
{
    public function test_balances_empty_groups_and_unassigned_pool_with_minimum_moves_and_is_idempotent(): void
    {
        $clients = array_map(fn ($i) => ['id' => $i, 'branch_group_id' => $i <= 8 ? 2 : null], range(1, 11));
        $planner = new ClientCatalogBalancePlan;
        $plan = $planner->make($clients, [2, 5, 6, 12]);
        $this->assertSame([2 => 3, 5 => 3, 6 => 3, 12 => 2], $plan['after']);
        $this->assertCount(8, $plan['moves']);
        $this->assertCount(8, array_unique(array_column($plan['moves'], 'client_id')));
        foreach ($plan['moves'] as $move) {
            $clients[$move['client_id'] - 1]['branch_group_id'] = $move['group_id'];
        }
        $this->assertSame([], $planner->make($clients, [2, 5, 6, 12])['moves']);
    }

    public function test_no_groups_fails_closed(): void
    {
        $this->expectException(\RuntimeException::class);
        (new ClientCatalogBalancePlan)->make([], []);
    }
}
