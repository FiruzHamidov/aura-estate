<?php

namespace App\Services\Crm;

use App\Models\Property;
use App\Models\User;
use App\Support\ClientPresentation;
use App\Support\RopGroupAccess;
use Illuminate\Database\Eloquent\Builder;

final class OwnerCallAccess
{
    public function enabled(User $user): bool
    {
        return CrmAccess::allows($user) && $user->status === User::STATUS_ACTIVE && ! $user->isDeletedAccount()
            && $user->hasPermission('properties.list.internal') && ! ClientPresentation::enabled()
            && in_array($user->role?->slug, ['agent', 'mop', 'rop', 'branch_director', 'admin', 'superadmin'], true);
    }

    public function scope(Builder $query, User $user): Builder
    {
        if (! $this->enabled($user)) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->usesAssignedGroupScope()) {
            return app(RopGroupAccess::class)->scope($query, $user, 'properties.branch_group_id', 'properties.branch_id');
        }
        if (in_array($user->role?->slug, ['admin', 'superadmin'], true)) {
            return $query;
        }
        if (in_array($user->role?->slug, ['rop', 'branch_director'], true)) {
            // An unconfigured ROP never falls back to all records in a branch.
            if ($user->role?->slug === 'rop') {
                return $query->whereRaw('1 = 0');
            }

            return $query->where('properties.branch_id', $user->branch_id ?: 0);
        }

        return $query->where(fn ($q) => $q->where('properties.agent_id', $user->id)
            ->orWhere(fn ($q) => $q->whereNull('properties.agent_id')->where('properties.created_by', $user->id)));
    }

    public function allows(User $user, Property $property): bool
    {
        return $this->scope(Property::query(), $user)->whereKey($property->id)->exists();
    }
}
