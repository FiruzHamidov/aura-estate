<?php

namespace App\Services\PropertyDuplicate;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PriorDuplicateDecisions
{
    /** Only human dismissals and successful appeals are binding. Automated advice is provisional. */
    public static function cleared(int $id): array
    {
        if (! Schema::hasTable('property_duplicate_candidates')) {
            return [];
        }

        return DB::table('property_duplicate_candidates as d')
            ->join('property_moderation_cases as c', 'c.id', '=', 'd.moderation_case_id')
            ->where(fn ($q) => $q->where('c.property_id', $id)->orWhere('d.candidate_property_id', $id))
            ->where(fn ($q) => $q->whereNotNull('d.reversed_at')
                ->orWhere(fn ($v) => $v->where('d.decision', 'not_duplicate')->whereNotNull('d.decided_by')))
            ->get(['c.property_id', 'd.candidate_property_id'])
            ->map(fn ($row) => (int) ($row->property_id == $id ? $row->candidate_property_id : $row->property_id))
            ->unique()->values()->all();
    }
}
