<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;
use App\Models\PropertyModerationCase;
use App\Models\User;
use App\Services\PropertyModeration\PropertyModerationAccess;
use App\Support\ClientPresentation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DuplicateStatus
{
    public function __construct(private PropertyModerationAccess $access) {}

    /** Only a badge is needed on scoped internal lists. Never include other properties or their contacts. */
    public function badges(\Illuminate\Support\Collection $properties, ?User $user): array
    {
        if (! $user || ClientPresentation::enabled() || ! $user->hasPermission('properties.duplicates.view')
            || ! Schema::hasTable('property_moderation_cases')) {
            return [];
        }
        $cases = PropertyModerationCase::query()->whereIn('property_id', $properties->pluck('id'))
            ->where('type', 'duplicate_review')->latest('id')->get()->unique('property_id');
        if ($cases->isEmpty()) {
            return [];
        }
        $checks = Schema::hasTable('property_duplicate_checks') ? DB::table('property_duplicate_checks')
            ->whereIn('moderation_case_id', $cases->pluck('id'))->latest('id')->get(['moderation_case_id', 'status', 'decision'])
            ->unique('moderation_case_id')->keyBy('moderation_case_id') : collect();
        $appeals = PropertyModerationCase::query()->whereIn('parent_case_id', $cases->pluck('id'))->open()->pluck('parent_case_id');
        $items = $properties->keyBy('id');
        $badges = [];
        foreach ($cases as $case) {
            $property = $items[$case->property_id];
            if (! $this->access->canEdit($user, $property) && ! $this->access->canModerate($user, $property)) {
                continue;
            }
            $check = $checks->get($case->id);
            $status = match (true) {
                $appeals->contains($case->id) => 'appeal',
                (bool) $property->duplicate_of_property_id => 'blocked',
                $case->status === 'approved' && $check?->decision === 'clarify' => 'clarify',
                $case->status !== 'open' => null,
                in_array($check?->status, ['queued', 'processing'], true) => 'checking',
                $check?->decision === 'clarify' => 'clarify',
                default => 'admin_review',
            };
            if ($status) {
                $badges[$property->id] = $status;
            }
        }

        return $badges;
    }

    public function present(Property $property, ?User $user): ?array
    {
        if (! $user || ClientPresentation::enabled() || ! $user->hasPermission('properties.duplicates.view') ||
            (! $this->access->canEdit($user, $property) && ! $this->access->canModerate($user, $property))
            || ! Schema::hasTable('property_moderation_cases')) {
            return null;
        }
        $case = $property->moderationCases()->where('type', 'duplicate_review')->latest('id')->first();
        if (! $case || ! in_array($case->status, ['open', 'rejected', 'merged', 'approved'], true)) {
            return null;
        }
        $appeal = $property->moderationCases()->where('parent_case_id', $case->id)->open()->exists();
        $check = Schema::hasTable('property_duplicate_checks') ?
            DB::table('property_duplicate_checks')->where('moderation_case_id', $case->id)->latest('id')->first() : null;
        $status = match (true) {
            $appeal => 'appeal',
            $case->status === 'approved' && $check?->decision === 'clarify' => 'clarify',
            $case->status !== 'open' && (bool) $property->duplicate_of_property_id => 'blocked',
            $case->status !== 'open' => null,
            $check && DuplicatePublicationGuard::running($case) => 'checking',
            $check?->decision === 'clarify' => 'clarify',
            default => 'admin_review',
        };
        if (! $status) {
            return null;
        }
        $pair = collect(json_decode($check?->evidence ?? '[]', true))->firstWhere('decision', $status === 'blocked' ? 'duplicate' : 'clarify');
        $signals = array_intersect(array_keys($pair['signals'] ?? []), ['house', 'floor', 'rooms', 'total_area', 'total_floors', 'unit', 'geo']);
        if ($pair['photos']['similar'] ?? 0) {
            $signals[] = 'photos';
        }
        if (($pair['ai']['decision'] ?? null) === 'same_property' && in_array($pair['ai']['source'] ?? null, [null, 'redacted_interiors', 'automatic_interiors'], true)) {
            $signals[] = 'interior';
        }
        $target = $property->duplicate_of_property_id ? Property::find($property->duplicate_of_property_id) : null;
        $visible = $target && ($this->access->canEdit($user, $target) || $this->access->canModerate($user, $target));

        $matches = [];
        if (in_array($status, ['clarify', 'blocked'], true)) {
            $pairs = collect(json_decode($check?->evidence ?? '[]', true))->whereIn('decision', ['duplicate', 'clarify']);
            $items = Property::whereIn('id', $pairs->pluck('id'))->get()->keyBy('id');
            $public = Property::publicSearchable()->whereIn('id', $items->keys())->pluck('id')->flip();
            foreach ($pairs as $evidence) {
                $item = $items->get($evidence['id']);
                if (! $item || (! isset($public[$item->id]) && ! $this->access->canEdit($user, $item) && ! $this->access->canModerate($user, $item))) {
                    continue;
                }
                $matches[] = ['id' => $item->id, 'photos' => $evidence['photos']['similar'] ?? 0,
                    'same' => array_values(array_intersect(array_keys($evidence['signals']), ['house','floor','rooms','total_area','total_floors','unit','geo'])),
                    'different' => array_values($evidence['conflicts'] ?? [])];
            }
        }

        return ['matches' => $matches, 'advisory' => $case->status === 'approved', 'status' => $status, 'case_id' => $case->id, 'version' => $case->version,
            'automatic' => (bool) $check && ! $case->decided_by, 'signals' => array_values($signals),
            'original_id' => $visible ? $target->id : null,
            'can_appeal' => $status === 'blocked' && $this->access->canEdit($user, $property) && $user->hasPermission('properties.duplicates.appeal'),
            'updated_at' => $check?->updated_at ?? $case->updated_at?->toISOString()];
    }
}
