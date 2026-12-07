<?php

namespace App\Services\Crm;

/** Deterministic equal group quotas, keeping as many clients in their current group as possible. */
final class ClientCatalogBalancePlan
{
    public function make(array $clients, array $groupIds): array
    {
        sort($groupIds, SORT_NUMERIC);
        if ($groupIds === []) {
            throw new \RuntimeException('Нет действующих групп с доступом к каталогу.');
        }
        $counts = array_fill_keys($groupIds, 0);
        foreach ($clients as $client) {
            if (isset($counts[$client['branch_group_id']])) {
                $counts[$client['branch_group_id']]++;
            }
        }
        // Give the remainder to existing larger pools to minimize transfers.
        $ranked = $groupIds;
        usort($ranked, fn ($a, $b) => ($counts[$b] <=> $counts[$a]) ?: ($a <=> $b));
        $quotas = array_fill_keys($groupIds, intdiv(count($clients), count($groupIds)));
        foreach (array_slice($ranked, 0, count($clients) % count($groupIds)) as $id) {
            $quotas[$id]++;
        }
        $retained = array_fill_keys($groupIds, 0);
        $pool = [];
        foreach ($clients as $client) {
            $group = $client['branch_group_id'];
            if (isset($quotas[$group]) && $retained[$group] < $quotas[$group]) {
                $retained[$group]++;
            } else {
                $pool[] = $client['id'];
            }
        }
        $moves = [];
        $cursor = 0;
        foreach ($groupIds as $group) {
            for ($i = $retained[$group]; $i < $quotas[$group]; $i++) {
                $moves[] = ['client_id' => $pool[$cursor++], 'group_id' => $group];
            }
        }

        return ['before' => $counts, 'after' => $quotas, 'moves' => $moves, 'total' => count($clients)];
    }
}
