<?php

namespace App\Services;

use App\Models\{PropertyLog, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};

/** Immutable cancellation events, keyed by their audit entry (safe to replay). */
final class CancelledDepositRecorder
{
    public function record(PropertyLog $log, array $before): void
    {
        if (!Schema::hasTable('cancelled_deposits')) return;
        $changes = $log->changes;
        $wasDeposit = ($before['deal_status'] ?? null) === 'deposit' || ($before['moderation_status'] ?? null) === 'deposit';
        $after = $before;
        foreach ($changes as $key => $change) $after[$key] = $change['new'] ?? null;
        $closed = in_array($after['deal_status'] ?? null, ['sold', 'rented', 'sold_by_owner'], true)
            || in_array($after['moderation_status'] ?? null, ['sold', 'rented', 'sold_by_owner'], true);
        $leftDeposit = (isset($changes['deal_status']) && $changes['deal_status']['new'] !== 'deposit')
            || (isset($changes['moderation_status']) && $changes['moderation_status']['new'] !== 'deposit');
        if (!$wasDeposit || !$leftDeposit || $closed) return;
        $at = CarbonImmutable::parse($log->created_at);
        $received = !empty($before['deposit_received_at']) ? CarbonImmutable::parse($before['deposit_received_at']) : $at;
        $user = User::query()->find($before['deposit_user_id'] ?? null);
        $organization = app(DealOrganization::class);
        $scope = $user ? $organization->userAt($user, $received) : [
            'branch_id' => $before['branch_id'] ?? null, 'branch_group_id' => $before['branch_group_id'] ?? null,
        ];
        $ropIds = $organization->leadersAt($scope['branch_group_id'], $received);
        $rops = User::query()->whereIn('id', $ropIds)->get(['id', 'name'])->toArray();
        $custody = Schema::hasTable('property_deposit_custody') ? DB::table('property_deposit_custody')->where('property_id', $log->property_id)->first() : null;
        $creatorId = $before['created_by'] ?? null;
        $snapshot = [
            'listing_creator_id' => $creatorId,
            'listing_creator_name' => $creatorId ? DB::table('users')->where('id', $creatorId)->value('name') : null,
            'allocations' => $custody ? ($custody->currency === ($before['deposit_currency'] ?? null) ? json_decode($custody->allocations, true) : []) : null,
            'custody_comment' => $custody->comment ?? null,
            'money_holder' => $before['money_holder'] ?? null,
            'amount' => $before['deposit_amount'] ?? null, 'currency' => $before['deposit_currency'] ?? null,
            'received_at' => !empty($before['deposit_received_at']) ? $received->setTimezone('Asia/Dushanbe')->toIso8601String() : null,
            'employee_id' => $before['deposit_user_id'] ?? null, 'employee_name' => $user?->name,
            'branch_name' => DB::table('branches')->where('id', $scope['branch_id'])->value('name'),
            'group_name' => $scope['branch_group_id'] ? DB::table('branch_groups')->where('id', $scope['branch_group_id'])->value('name') : null,
            'rops' => $rops, 'rop_ids' => $ropIds,
            'cancelled_by' => $log->user_id,
            'cancelled_by_name' => User::query()->find($log->user_id)?->name,
            'reason' => $changes['status_comment']['new'] ?? $log->comment,
            'attribution_date' => $received->toIso8601String(),
            'property' => array_intersect_key($before, array_flip(['title', 'address', 'price', 'currency', 'rooms', 'total_area', 'floor', 'total_floors', 'offer_type', 'type_id'])),
        ];
        $snapshot['property']['photos'] = Schema::hasTable('property_photos')
            ? DB::table('property_photos')->where('property_id', $log->property_id)->where('type', 'photo')->get(['id', 'property_id', 'file_path', 'type'])->toArray() : [];
        DB::table('cancelled_deposits')->insertOrIgnore([
            'property_log_id' => $log->id, 'property_id' => $log->property_id,
            'branch_id' => $scope['branch_id'], 'branch_group_id' => $scope['branch_group_id'],
            'cancelled_at' => $log->created_at, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);
    }

    public function backfill(): void
    {
        if (!Schema::hasTable('property_logs')) return;
        // Replay only audit evidence. Never substitute today's deal values for missing history.
        DB::table('property_logs')->select('property_id')->distinct()->orderBy('property_id')->chunk(200, function ($properties) {
            foreach ($properties as $property) {
                $state = [];
                foreach (PropertyLog::where('property_id', $property->property_id)->orderBy('id')->cursor() as $log) {
                    foreach ($log->changes ?? [] as $key => $change) $state[$key] = $change['old'] ?? null;
                    $this->record($log, $state);
                    foreach ($log->changes ?? [] as $key => $change) $state[$key] = $change['new'] ?? null;
                }
            }
        });
    }
}
