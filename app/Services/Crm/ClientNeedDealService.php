<?php

namespace App\Services\Crm;

use App\Models\Client;
use App\Models\ClientNeed;
use App\Models\Deal;
use App\Models\DealPipeline;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ClientNeedDealService
{
    public function __construct(
        private readonly DealBoardService $boardService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /** Caller holds the client and open need locks. A historical link prevents recreation. */
    public function syncClaimedNeed(ClientNeed $need, User $actor, bool $preview = false): array
    {
        $linked = Deal::withTrashed()->where(function ($query) use ($need) {
            $query->where('client_need_id', $need->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('client_need_id')
                    ->whereHas('lead', fn ($lead) => $lead->withTrashed()->where('client_need_id', $need->id)));
        })->with(['stage', 'pipeline'])->orderBy('id')->lockForUpdate()->get();
        if ($linked->isEmpty()) {
            if (! $preview) $this->ensureForNeed($need, $actor);

            return [['create', null, null]];
        }

        return $this->transferSales($linked, $need->client_id, $actor, $preview);
    }

    /** A sale can originate from a lead without a need. Keep it separate from need history. */
    public function syncStandaloneSales(Client $client, User $actor, bool $preview = false, array $ids = []): array
    {
        $deals = Deal::query()->where('client_id', $client->id)->whereNull('client_need_id')
            ->where(fn ($q) => $q->whereNull('lead_id')->orWhereHas('lead', fn ($lead) => $lead
                ->withTrashed()->whereNull('client_need_id')))
            ->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->with(['stage', 'pipeline'])->orderBy('id')->lockForUpdate()->get();

        return $this->transferSales($deals, $client->id, $actor, $preview);
    }

    private function transferSales(iterable $deals, int $clientId, User $actor, bool $preview): array
    {
        $changes = [];
        foreach ($deals as $deal) {
            if ($deal->trashed() || ! $deal->stage || $deal->is_closed || $deal->stage->is_lost
                || (int) $deal->client_id !== $clientId
                || $deal->pipeline?->type !== DealPipeline::TYPE_SALES
                || in_array($deal->pipeline->code, [DealPipeline::CODE_PROPERTY_CONTROL, DealPipeline::CODE_HR_RECRUITMENT], true)) {
                continue;
            }

            $assignment = ['responsible_agent_id' => $actor->id, 'branch_id' => $actor->branch_id,
                'branch_group_id' => $actor->branch_group_id];
            $before = $deal->only(array_keys($assignment));
            $deal->fill($assignment);
            if (! $deal->isDirty()) continue;

            $changes[] = ['transfer', $deal->id, $before['responsible_agent_id']];
            if ($preview) continue;

            $deal->fill(['updated_by' => $actor->id])->save();
            $this->auditLogger->log($deal, $actor, 'responsible_agent_changed', $before, $assignment,
                'Сделка передана вместе с клиентом из каталога.', ['source' => 'client_catalog']);
        }

        return $changes;
    }

    /** Called after need authorization, inside the client's write transaction. */
    public function ensureForNeed(ClientNeed $need, User $actor): Deal
    {
        return DB::transaction(function () use ($need, $actor) {
            $need = ClientNeed::query()->lockForUpdate()->findOrFail($need->id);

            // Retrying automation must neither duplicate nor restore a deleted deal.
            $existing = Deal::withTrashed()->where('client_need_id', $need->id)->orderBy('id')->first();
            if ($existing) {
                return $existing;
            }

            $pipeline = DealPipeline::query()
                ->whereNull('branch_id')
                ->where('is_default', true)
                ->where('is_active', true)
                ->where('type', DealPipeline::TYPE_SALES)
                ->where(fn ($query) => $query->whereNull('code')->orWhereNotIn('code', [
                    DealPipeline::CODE_PROPERTY_CONTROL,
                    DealPipeline::CODE_HR_RECRUITMENT,
                ]))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first();
            abort_unless($pipeline, 422, 'Для создания потребности настройте активную основную воронку сделок.');

            $stage = $pipeline->stages()
                ->where('is_active', true)
                ->where('is_closed', false)
                ->where('is_lost', false)
                ->reorder()
                ->orderByDesc('is_default')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();
            abort_unless($stage, 422, 'В основной воронке нет активной открытой стадии для новой сделки.');

            $need->loadMissing(['client', 'type']);
            $client = $need->client;
            $deal = Deal::create([
                'title' => mb_substr(($need->type?->name ?: 'Потребность').': '.$client->full_name, 0, 255),
                'client_id' => $client->id,
                'client_need_id' => $need->id,
                'branch_id' => $client->branch_id,
                'branch_group_id' => $client->branch_group_id,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
                'responsible_agent_id' => $need->responsible_agent_id,
                'pipeline_id' => $pipeline->id,
                'stage_id' => $stage->id,
                'amount' => $need->budget_total ?? $need->budget_to ?? $need->budget_from,
                'currency' => $need->currency ?: 'TJS',
                'note' => $need->comment,
                'board_position' => $this->boardService->nextPosition($stage),
                'meta' => ['origin' => ['type' => 'client_need', 'client_need_id' => $need->id]],
            ]);

            $this->auditLogger->log(
                $deal,
                $actor,
                'created_from_client_need',
                [],
                ['client_id' => $client->id, 'client_need_id' => $need->id, 'pipeline_id' => $pipeline->id, 'stage_id' => $stage->id],
                'Сделка создана из потребности клиента',
            );

            return $deal;
        });
    }
}
