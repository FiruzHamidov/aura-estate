<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;

final class UnfinishedApartmentReview
{
    /** Called with both listings locked, before applying any staff/agent clarification. */
    public static function distinction(Property $source, Property $target, array $pair): ?string
    {
        if (($pair['decision'] ?? '') !== 'clarify' || ! UnitClarification::shell($source) || ! UnitClarification::shell($target)
            || (int) $source->type_id !== 2 || (int) $target->type_id !== 2
            || $source->offer_type !== 'sale' || $target->offer_type !== 'sale'
            || $target->publication_status !== 'published' || $target->deal_status !== 'available'
            || $target->moderation_status !== Property::PUBLIC_MODERATION_STATUS || $target->duplicate_of_property_id
            || $target->requiresExplicitReopening() || ! empty($pair['probable_duplicate'])
            || ($pair['identity'] ?? true) || ($pair['legacy'] ?? true)
            || isset($pair['signals']['unit']) || isset($pair['signals']['residential_unit_id'])
            || empty($pair['ai']) || ! empty($pair['photos']['interiors']) || ! empty($pair['photos']['private_matches'])) {
            return null;
        }
        foreach ([$pair['ai'], $pair['first_ai'] ?? null] as $ai) {
            if (! $ai) {
                continue;
            }
            if (! in_array($ai['source'] ?? '', ['anonymous_statistics', 'automatic_interiors'], true)
                || ! empty($ai['matched_rooms']) || ! in_array($ai['decision'] ?? '', ['uncertain', 'different_property'], true)) {
                return null;
            }
        }
        foreach ([$source, $target] as $p) {
            if ($p->floor < 1 || $p->total_floors < $p->floor || $p->rooms < 1 || $p->total_area <= 0) {
                return null;
            }
        }
        $photos = $pair['photos'] ?? [];
        $conflicts = $pair['conflicts'] ?? [];
        // A shared facade/plan alone is not evidence of the same flat.
        if (! ($pair['owner'] ?? true) && $source->owner_client_id && $target->owner_client_id
            && $source->owner_client_id != $target->owner_client_id
            && ($photos['similar'] ?? 0) > 0 && $photos['similar'] === ($photos['common_matches'] ?? 0)
            && ! array_diff(['floor', 'rooms', 'total_area', 'total_floors'], $conflicts)
            && abs($source->floor - $target->floor) >= 3 && abs($source->rooms - $target->rooms) >= 2
            && max($source->total_area, $target->total_area) >= 1.3 * min($source->total_area, $target->total_area)) {
            return 'common_photos_distinct_layouts';
        }

        // Require a series of at least three distinct layouts on the same two floors.
        if ($conflicts !== ['floor'] || ($pair['shared_photos'] ?? true) || ($photos['similar'] ?? -1) !== 0
            || ($photos['exact'] ?? -1) !== 0 || ! isset($pair['signals']['geo'], $pair['signals']['phone'])
            || ! $source->created_at || ! $target->created_at || ! $source->created_at->isSameDay($target->created_at)
            || $source->floor == $target->floor || $source->approved_content_snapshot
            || ! $source->developer_id || ($target->developer_id && $source->developer_id != $target->developer_id)) {
            return null;
        }
        $batch = ['agent_id', 'created_by', 'branch_id', 'owner_client_id', 'location_id', 'total_floors', 'landmark', 'currency'];
        foreach ([...$batch, 'rooms', 'total_area', 'price'] as $key) {
            if (! $source->$key || $source->$key != $target->$key) {
                return null;
            }
        }
        $rows = Property::query()->where($source->only($batch))
            ->where('repair_type_id', 7)->where('type_id', 2)->where('offer_type', 'sale')
            ->whereBetween('created_at', [$source->created_at->copy()->startOfDay(), $source->created_at->copy()->endOfDay()])
            ->whereIn('floor', [$source->floor, $target->floor])->where('deal_status', 'available')
            ->whereNull('duplicate_of_property_id')->whereIn('moderation_status', ['pending', Property::PUBLIC_MODERATION_STATUS])->whereIn('publication_status', ['pending', 'published'])
            ->limit(101)->get(['id', 'floor', 'rooms', 'total_area', 'price', 'publication_status', 'developer_id']);
        if ($rows->count() > 100 || $rows->pluck('developer_id')->filter()->unique()->count() !== 1) {
            return null;
        }
        $layouts = [];
        $included = false;
        foreach ($rows->groupBy(fn ($p) => $p->rooms.'|'.$p->total_area.'|'.$p->price) as $group) {
            if ($group->count() !== 2 || $group->pluck('floor')->unique()->count() !== 2
                || $group->firstWhere('floor', $target->floor)->publication_status !== 'published') {
                continue;
            }
            $layouts[(string) $group->first()->total_area] = true;
            if ($group->contains('id', $source->id) && $group->contains('id', $target->id)) {
                $included = true;
            }
        }

        return $included && count($layouts) >= 3 ? 'repeated_floor_layouts' : null;
    }
}
