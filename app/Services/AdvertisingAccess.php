<?php

namespace App\Services;

use App\Models\Property;
use App\Models\User;
use App\Support\ClientPresentation;
use App\Support\RopGroupAccess;

final class AdvertisingAccess
{
    public static function manages(User $user): bool
    {
        return !ClientPresentation::enabled()
            && in_array($user->role?->slug, ['accountant', 'admin', 'superadmin'], true)
            && $user->hasPermission('properties.advertising.manage')
            && $user->hasPermission('property_reports.scope.all');
    }

    public static function receives(User $user, Property $property): bool
    {
        if (self::manages($user)) return true;
        if (ClientPresentation::enabled() || $user->status !== User::STATUS_ACTIVE
            || !$user->hasPermission('properties.edit') || $property->publication_status !== 'published'
            || $property->moderation_status !== Property::PUBLIC_MODERATION_STATUS) return false;

        $withinScope = match ($user->role?->slug) {
            'agent' => (int) ($property->agent_id ?: $property->created_by) === (int) $user->id,
            'rop' => app(RopGroupAccess::class)->allows($user, $property),
            'branch_director' => $user->branch_id && $user->branch_id == $property->branch_id,
            default => false,
        };

        return $withinScope && Property::publicSearchable()->whereKey($property->id)->exists();
    }
}
