<?php

namespace App\Services\Crm;

use App\Models\User;

final class CrmAccess
{
    public static function administratorsOnly(): bool
    {
        return (bool) config('crm.administrators_only', false);
    }

    public static function allowsNotifications(?User $user): bool
    {
        return $user !== null && (! config('crm.notifications_administrators_only', true)
            || in_array($user->role?->slug, ['admin', 'superadmin'], true));
    }

    public static function allows(?User $user): bool
    {
        return $user !== null && (! self::administratorsOnly()
            || in_array($user->role?->slug, ['admin', 'superadmin'], true));
    }
}
