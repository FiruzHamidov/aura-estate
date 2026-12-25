<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;
use Illuminate\Support\Facades\DB;

final class RepeatSubmission
{
    /** Detect a resubmitted form, never infer a dwelling from shared developer images alone. */
    public static function matches(Property $new, Property $old, array $pair): bool
    {
        if (UnitClarification::shell($new) || UnitClarification::shell($old)) return false;
        $ai = $pair['ai'] ?? [];
        if (($ai['source'] ?? '') !== 'anonymous_statistics' || ($ai['decision'] ?? '') !== 'same_property'
            || ($ai['confidence'] ?? 0) < .97 || ! empty($ai['contradictions']) || ! empty($pair['conflicts'])
            || empty($pair['physical']) || ! isset($pair['signals']['geo'], $pair['signals']['phone'], $pair['signals']['owner'])
            || ! $new->created_at || ! $old->created_at || $new->id <= $old->id
            || $new->created_at->lt($old->created_at) || $old->created_at->diffInSeconds($new->created_at) > 300
            || $new->approved_content_snapshot || $old->duplicate_of_property_id || $old->requiresExplicitReopening()
            || mb_strlen(trim((string) $new->description)) < 30) {
            return false;
        }

        foreach (['created_by', 'agent_id', 'branch_id', 'owner_client_id', 'owner_phone', 'type_id', 'offer_type', 'location_id',
            'rooms', 'floor', 'total_floors', 'total_area', 'price', 'currency', 'description', 'landmark'] as $key) {
            if (! $new->$key || $new->$key != $old->$key) {
                return false;
            }
        }
        foreach (['discount_price', 'living_area', 'land_size', 'residential_unit_id', 'residential_block_id', 'residential_section_id', 'residential_complex_id'] as $key) {
            if ($new->$key != $old->$key) {
                return false;
            }
        }
        if ($new->developer_id && $old->developer_id && $new->developer_id != $old->developer_id) {
            return false;
        }
        if (! $new->address || ! $old->address || ($new->address !== $old->address &&
            (! $new->developer_id || $new->developer_id != $old->developer_id || preg_match('/\d/u', $new->address.$old->address)))) {
            return false;
        }

        $hashes = static fn (Property $p) => DB::table('property_photo_fingerprints')->where('property_id', $p->id)
            ->whereIn('property_photo_id', $p->photos()->reorder()->select('id')->toBase())->pluck('sha256')->unique()->all();
        $a = $hashes($new);
        $b = $hashes($old);
        $count = $new->photos()->count();

        return $count >= 3 && $count === $old->photos()->count() && count(array_intersect($a, $b)) >= max(3, ceil(.75 * $count));
    }
}
