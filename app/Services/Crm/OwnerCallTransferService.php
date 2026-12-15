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
        if (CrmAccess::administratorsOnly()) {
            return false;
        }

        return DB::transaction(function () use ($propertyId) {
            $snapshot = Property::find($propertyId);
            if (! $snapshot) {
                return false;
            }
            $ownerId = $snapshot->agent_id ?: $snapshot->created_by;
            // Every eligible recipient participates in the lock order, so concurrent
            // transfers cannot select an agent using a stale overdue/workload snapshot.
            $users = User::where(fn ($q) => $q->where('id', $ownerId)->orWhere(fn ($q) => $q
                ->where('status', User::STATUS_ACTIVE)
                ->whereHas('role', fn ($role) => $role->whereIn('slug', ['agent', 'mop']))))
                ->orderBy('id')->lockForUpdate()->get();
            $group = $snapshot->getRawOriginal('branch_group_id');
            $groups = BranchGroup::withoutGlobalScope('active')
                ->whereIn('id', $users->pluck('branch_group_id')->push($group)->filter()->unique())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $property = Property::whereKey($propertyId)->lockForUpdate()->first();
            if (! $property || (int) ($property->agent_id ?: $property->created_by) !== (int) $ownerId
                || $property->getRawOriginal('branch_group_id') !== $group
                || $property->branch_id !== $snapshot->branch_id) {
                return false;
            }
            $this->calls->sync($property);
            $state = DB::table('property_call_controls')->where('property_id', $propertyId)->lockForUpdate()->first();
            if (! $state || ! $state->active || ! $this->calls->eligible($property)
                || now()->lt($this->calls->transferAt($state))) {
                return false;
            }
            // Recheck catalogue visibility under the property lock, including blocking
            // reviews and confirmed duplicates, even for a previously active control.
            if ($property->publication_status !== 'published'
                || ! Property::query()->whereKey($propertyId)->publicSearchable()
                    ->lockForUpdate()->first(['properties.id'])) {
                return false;
            }
            $this->calls->recordViolation($property);
            // Do not bounce an unanswered object back to a previous owner in this
            // transfer chain. A successful conversation starts a new chain.
            $lastConnected = DB::table('property_owner_calls')->where('property_id', $propertyId)
                ->where('outcome', 'connected')->max('created_at');
            $previousOwners = DB::table('property_call_transfers')->where('property_id', $propertyId)
                ->when($lastConnected, fn ($q) => $q->where('created_at', '>=', $lastConnected))
                ->pluck('from_agent_id');
            $candidates = $users->filter(fn (User $user) => (int) $user->id !== (int) $ownerId
                && ! $previousOwners->contains($user->id)
                && $user->branch_id
                && (! $user->branch_group_id || ($groups->has($user->branch_group_id)
                    && ! $groups[$user->branch_group_id]->is_archived
                    && (int) $groups[$user->branch_group_id]->branch_id === (int) $user->branch_id))
                && in_array($user->role?->slug, ['agent', 'mop'], true)
                && $user->status === User::STATUS_ACTIVE && ! $user->isDeletedAccount()
                && $user->hasPermission('properties.list.internal'));
            // A historical violation is not a permanent ban; current overdue work is.
            $candidates = $candidates->reject(fn (User $user) => DB::table('property_call_controls')
                ->where('responsible_agent_id', $user->id)->where('active', true)
                ->where('due_at', '<=', now())->exists());
            $target = $candidates->sortBy(fn (User $user) => [
                (int) $user->branch_id === (int) $property->branch_id
                    ? ($group && (int) $user->branch_group_id === (int) $group ? 0 : 1) : 2,
                DB::table('property_call_transfers')->where('to_agent_id', $user->id)->count(),
                DB::table('property_call_controls')->where('responsible_agent_id', $user->id)->where('active', true)->count(),
                $user->id,
            ])->first();
            if (! $target) {
                return false;
            }
            $sourceBranch = $property->branch_id;
            $property->agent_id = $target->id;
            $property->branch_id = $target->branch_id;
            $property->branch_group_id = $target->branch_group_id;
            if ((int) $property->co_owner_user_id === (int) $target->id) {
                $property->co_owner_user_id = null;
            }
            $property->moderation_version = (int) $property->moderation_version + 1;
            $property->save();
            DB::table('property_call_controls')->where('property_id', $propertyId)->update([
                'responsible_agent_id' => $target->id, 'started_at' => now(),
                'due_at' => now()->addDays(OwnerCallService::GRACE_DAYS),
                'last_connected_at' => null, 'new_assignment' => true, 'active' => true,
            ]);
            $transferId = DB::table('property_call_transfers')->insertGetId([
                'property_id' => $propertyId, 'from_agent_id' => $ownerId, 'to_agent_id' => $target->id,
                'branch_id' => $sourceBranch, 'branch_group_id' => $group,
                'to_branch_id' => $target->branch_id, 'to_branch_group_id' => $target->branch_group_id, 'created_at' => now(),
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
