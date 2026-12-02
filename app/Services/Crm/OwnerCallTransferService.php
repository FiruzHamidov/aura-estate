<?php

namespace App\Services\Crm;

use App\Models\BranchGroup;
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class OwnerCallTransferService
{
    public function __construct(private readonly OwnerCallService $calls) {}

    public function transfer(int $propertyId): bool
    {
        return DB::transaction(function () use ($propertyId) {
            $snapshot = Property::find($propertyId);
            if (! $snapshot) {
                return false;
            }
            $ownerId = $snapshot->agent_id ?: $snapshot->created_by;
            // Lock participants before group and property, matching other ownership writes.
            // Lock every group member, including currently ineligible members: no two
            // workers may evaluate the same recipient against a stale workload.
            $users = User::where(fn ($q) => $q->where('id', $ownerId)->orWhere(fn ($q) => $q
                ->where('branch_id', $snapshot->branch_id)
                ->where('branch_group_id', $snapshot->getRawOriginal('branch_group_id'))))
                ->orderBy('id')->lockForUpdate()->get();
            $group = $snapshot->getRawOriginal('branch_group_id');
            if ($group) {
                BranchGroup::withoutGlobalScope('active')->whereKey($group)->lockForUpdate()->first();
            }
            $property = Property::whereKey($propertyId)->lockForUpdate()->first();
            if (! $property || (int) ($property->agent_id ?: $property->created_by) !== (int) $ownerId
                || $property->getRawOriginal('branch_group_id') !== $group
                || $property->branch_id !== $snapshot->branch_id) {
                return false;
            }
            $this->calls->sync($property);
            $state = DB::table('property_call_controls')->where('property_id', $propertyId)->lockForUpdate()->first();
            if (! $state || ! $state->active || ! $this->calls->eligible($property)
                || now()->lt(\Illuminate\Support\Carbon::parse($state->due_at)->addDays(OwnerCallService::GRACE_DAYS))) {
                return false;
            }
            // No cross-group reassignment; ungrouped objects require manager attention.
            $candidates = $users->filter(fn (User $user) => $group && $property->branch_id
                && (int) $user->id !== (int) $ownerId
                && (int) $user->branch_id === (int) $property->branch_id
                && (int) $user->branch_group_id === (int) $group
                && in_array($user->role?->slug, ['agent', 'mop'], true)
                && $user->status === User::STATUS_ACTIVE && ! $user->isDeletedAccount()
                && $user->hasPermission('properties.list.internal'));
            $cleanCandidates = $candidates->reject(fn (User $user) => DB::table('property_call_transfers')->where('from_agent_id', $user->id)->exists()
                || DB::table('property_call_controls')->where('responsible_agent_id', $user->id)
                    ->where('active', true)->where('due_at', '<=', now())->exists());
            $useFallback = $cleanCandidates->isEmpty();
            if (! $useFallback) {
                $candidates = $cleanCandidates;
            }
            // A group with violations still receives help: prefer fewer missed deadlines.
            // Stable fairness then uses receipts, workload and ID.
            $target = $candidates->sortBy(fn (User $user) => [
                $useFallback ? DB::table('property_call_violations')->where('agent_id', $user->id)->count() : 0,
                DB::table('property_call_transfers')->where('to_agent_id', $user->id)->count(),
                DB::table('property_call_controls')->where('responsible_agent_id', $user->id)->where('active', true)->count(),
                $user->id,
            ])->first();
            if (! $target) {
                return false;
            }
            $property->agent_id = $target->id;
            if ((int) $property->co_owner_user_id === (int) $target->id) {
                $property->co_owner_user_id = null;
            }
            $property->moderation_version = (int) $property->moderation_version + 1;
            $property->save();
            DB::table('property_call_controls')->where('property_id', $propertyId)->update([
                'responsible_agent_id' => $target->id, 'started_at' => now(),
                'due_at' => now()->addDays(OwnerCallService::INTERVAL_DAYS),
                'last_connected_at' => null, 'new_assignment' => true, 'active' => true,
            ]);
            $transferId = DB::table('property_call_transfers')->insertGetId([
                'property_id' => $propertyId, 'from_agent_id' => $ownerId, 'to_agent_id' => $target->id,
                'branch_id' => $property->branch_id, 'branch_group_id' => $group, 'created_at' => now(),
            ]);
            // Persist delivery work in the same transaction; a later worker retries failures.
            foreach ([$ownerId => 'transferred_out', $target->id => 'transferred_in'] as $recipient => $event) {
                DB::table('property_call_notices')->insertOrIgnore([
                    'event_key' => 'transfer:'.$transferId.':'.$event,
                    'property_id' => $propertyId, 'recipient_id' => $recipient,
                    'event' => $event, 'created_at' => now(),
                ]);
            }

            return true;
        }, 3);
    }
}
