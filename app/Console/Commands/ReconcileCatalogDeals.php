<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\User;
use App\Services\Crm\ClientNeedDealService;
use App\Services\GroupAccess\GroupRecordWriteLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReconcileCatalogDeals extends Command
{
    protected $signature = 'crm:reconcile-catalog-deals {--need=* : Restrict to reviewed need IDs} {--deal=* : Restrict to reviewed standalone deal IDs} {--apply : Apply only explicitly selected records}';

    protected $description = 'Preview missing or mismatched deals for clients still assigned to their catalog claimant';

    public function handle(ClientNeedDealService $service, GroupRecordWriteLock $locks): int
    {
        $ids = $this->option('need');
        $dealIds = $this->option('deal');
        $apply = $this->option('apply');
        if (($ids && $dealIds) || ($apply && ! $ids && ! $dealIds) || array_filter([...$ids, ...$dealIds], fn ($id) => ! preg_match('/^[1-9][0-9]*$/D', $id))) {
            $this->error('Select positive IDs with either --need or --deal.');
            return self::FAILURE;
        }

        $claims = DB::table('client_catalog_claims')
            ->when($ids, fn ($q) => $q->whereIn('client_id', DB::table('client_needs')->select('client_id')->whereIn('id', $ids)))
            ->when($dealIds, fn ($q) => $q->whereIn('client_id', DB::table('crm_deals')->select('client_id')->whereIn('id', $dealIds)))
            ->orderBy('client_id')->get();
        $rows = [];
        foreach ($claims as $claim) {
            $changes = DB::transaction(function () use ($service, $locks, $claim, $ids, $dealIds, $apply) {
                $actor = User::find($claim->user_id);
                $client = Client::find($claim->client_id);
                if (! $client || ! $actor) return [];
                [$actor, $client] = $locks->acquire($actor, $client, $actor->id, null);
                if ($actor->status !== 'active' || $client->status !== 'active'
                    || $client->responsible_agent_id != $actor->id || $client->branch_id != $actor->branch_id
                    || $client->branch_group_id != $actor->branch_group_id
                    || ! DB::table('client_catalog_claims')->where('client_id', $client->id)
                        ->where('user_id', $actor->id)->lockForUpdate()->first()) return [];

                $result = [];
                if (! $ids) {
                    foreach ($service->syncStandaloneSales($client, $actor, ! $apply, $dealIds) as $change) {
                        $result[] = [null, ...$change, $actor->id];
                    }
                }
                if ($dealIds) return $result;

                $needs = $client->needs()->where('responsible_agent_id', $actor->id)->whereNull('closed_at')
                    ->where(fn ($q) => $q->whereNull('status_id')->orWhereHas('status', fn ($s) => $s->where('is_closed', false)))
                    ->when($ids, fn ($q) => $q->whereIn('id', $ids))->orderBy('id')->lockForUpdate()->get();
                foreach ($needs as $need) {
                    foreach ($service->syncClaimedNeed($need, $actor, ! $apply) as $change) {
                        $result[] = [$need->id, ...$change, $actor->id];
                    }
                }
                return $result;
            }, 5);
            array_push($rows, ...$changes);
        }

        $this->table(['Need', 'Action', 'Deal', 'Previous agent', 'Claimant'], $rows);
        $this->info(($apply ? 'Applied: ' : 'Preview: ').count($rows));
        return self::SUCCESS;
    }
}
