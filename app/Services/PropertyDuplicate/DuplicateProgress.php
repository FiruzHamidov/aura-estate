<?php

namespace App\Services\PropertyDuplicate;

use Illuminate\Support\Facades\Cache;

/** Short-lived display hints only. Moderation decisions always come from the database. */
final class DuplicateProgress
{
    public static function stage(int $checkId, ?string $stage): void
    {
        $key = "duplicates:progress:$checkId";
        try {
            if ($stage === null) {
                Cache::forget($key);
            } else {
                Cache::put($key, $stage, 300);
            }
        } catch (\Throwable $error) {
            report($error);
        }
    }

    public static function current(int $checkId): ?string
    {
        try {
            return Cache::get("duplicates:progress:$checkId");
        } catch (\Throwable $error) {
            report($error);

            return null;
        }
    }
}
