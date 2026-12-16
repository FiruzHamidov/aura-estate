<?php

namespace App\Services\PropertyDuplicate;

use App\Jobs\CheckPropertyDuplicates;
use App\Models\Property;
use App\Models\PropertyModerationCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DuplicatePublicationGuard
{
    public static function enabled(): bool
    {
        return config('property-duplicates.enabled') && config('property-duplicates.mode') !== 'disabled'
            && Schema::hasTable('property_duplicate_checks');
    }

    public static function enforce(): bool
    {
        return self::enabled() && config('property-duplicates.mode') === 'enforce';
    }

    public static function input(Property $property): string
    {
        $fields = ['deal_status', 'owner_name', 'land_size', 'living_area', 'developer_id', 'year_built', 'repair_type_id', 'type_id', 'location_id', 'district', 'address', 'landmark', 'owner_client_id', 'owner_phone', 'rooms', 'floor', 'total_floors', 'total_area', 'latitude', 'longitude', 'offer_type', 'description', 'residential_unit_id', 'residential_block_id', 'residential_section_id', 'residential_complex_id'];
        $values = [];
        foreach ($fields as $key) {
            $values[$key] = (string) ($property->getAttributes()[$key] ?? '');
        }
        $files = $property->photos()->reorder('id')->pluck('file_path', 'id')->all();

        return hash('sha256', json_encode([$values, $files, config('property-duplicates.version')], JSON_THROW_ON_ERROR));
    }

    public static function schedule(Property $property, ?PropertyModerationCase $case, bool $force = false, ?string $queue = null): void
    {
        if (! self::enabled()) {
            return;
        }
        $mode = $case ? 'enforce' : 'shadow';
        $hash = self::input($property);
        $previous = DB::table('property_duplicate_checks')->where('property_id', $property->id)->where('mode', $mode)->latest('id')->first();
        if (! $force && $previous && $previous->input_hash === $hash && $previous->moderation_case_id == $case?->id
            && in_array($previous->status, ['queued', 'processing', 'completed'], true)) {
            return;
        }
        $id = DB::table('property_duplicate_checks')->insertGetId([
            'property_id' => $property->id, 'mode' => $mode, 'moderation_case_id' => $case?->id, 'input_hash' => $hash,
            'algorithm_version' => config('property-duplicates.version'), 'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
        ]);
        CheckPropertyDuplicates::dispatch($id)->onQueue($queue ?? config('property-duplicates.queue'))->afterCommit();
    }

    public static function running(PropertyModerationCase $case): bool
    {
        return in_array('automatic_duplicate_check', $case->reason_codes ?? [], true) && self::enforce() &&
            in_array(DB::table('property_duplicate_checks')->where('moderation_case_id', $case->id)->latest('id')->value('status'), ['queued', 'processing'], true);
    }
}
