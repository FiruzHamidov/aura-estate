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

    private function state(Property $property, PropertyModerationCase $case, ?object $check, bool $appeal): ?string
    {
        return match (true) {
            $appeal => 'appeal',
            (bool) $property->duplicate_of_property_id => 'blocked',
            $case->status === 'approved' && $check?->decision === 'clarify' =>
                DuplicateProgress::current($check->id) === 'additional' ? 'checking' : 'clarify',
            $case->status === 'approved' && $check?->decision === 'unique' => 'passed',
            $case->status !== 'open' => null,
            in_array($check?->status, ['queued', 'processing'], true) && DuplicatePublicationGuard::enforce() => 'checking',
            $check?->decision === 'failed' => 'failed',
            $check?->decision === 'clarify' => 'clarify',
            default => 'admin_review',
        };
    }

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
            ->whereIn('moderation_case_id', $cases->pluck('id'))->latest('id')->get(['id', 'moderation_case_id', 'status', 'decision'])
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
            $status = $this->state($property, $case, $check, $appeals->contains($case->id));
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
        $status = $this->state($property, $case, $check, $appeal);
        if (! $status) {
            return null;
        }
        $stage = null;
        if ($status === 'checking') {
            $stage = match ($check->status) {
                'queued' => 'queued',
                'completed' => 'additional',
                default => DuplicateProgress::current($check->id) ?? 'details',
            };
        }
        $pairs = collect(json_decode($check?->evidence ?? '[]', true));
        $pair = match ($status) {
            'blocked' => $pairs->firstWhere('id', $property->duplicate_of_property_id),
            'clarify' => $pairs->firstWhere('decision', 'clarify'),
            default => null,
        };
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
            $pairs = $status === 'blocked' ? $pairs->where('id', $property->duplicate_of_property_id) : $pairs->where('decision', 'clarify');
            $items = Property::whereIn('id', $pairs->pluck('id'))->get()->keyBy('id');
            $public = Property::publicSearchable()->whereIn('id', $items->keys())->pluck('id')->flip();
            foreach ($pairs as $evidence) {
                $item = $items->get($evidence['id']);
                if (! $item || (! isset($public[$item->id]) && ! $this->access->canEdit($user, $item) && ! $this->access->canModerate($user, $item))) {
                    continue;
                }
                $rooms = $status === 'blocked' && ($evidence['ai']['decision'] ?? null) === 'same_property'
                    && in_array($evidence['ai']['source'] ?? null, ['redacted_interiors', 'automatic_interiors'], true)
                    ? array_intersect(['kitchen', 'bathroom', 'bedroom', 'living_room', 'hall', 'balcony'], $evidence['ai']['matched_rooms'] ?? [])
                    : [];
                $extra = $status === 'clarify' ? UnitClarification::fields($property, $case, $user, $item->id) : [];
                if (!empty($evidence['probable_duplicate'])) {
                    $extra['probable_duplicate'] = true;
                    if (empty($extra['supervisor_clarification'])) {
                        $extra['can_clarify'] = false;
                    }
                }
                $extra['exact_photos'] = $evidence['photos']['exact'] ?? 0;
                $extra['common_matches'] = $evidence['photos']['common_matches'] ?? 0;
                $extra['private_matches'] = $evidence['photos']['private_matches'] ?? 0;
                $matches[] = $extra + ['id' => $item->id, 'rooms' => array_values($rooms), 'photos' => $evidence['photos']['similar'] ?? 0,
                    'same' => array_values(array_intersect(array_keys($evidence['signals'] ?? []), ['house','floor','rooms','total_area','total_floors','unit','geo'])),
                    'different' => array_values($evidence['conflicts'] ?? [])];
            }
        }

        return ['check_id' => $check?->id, 'stage' => $stage, 'matches' => $matches, 'advisory' => $status === 'clarify' && $case->status === 'approved', 'status' => $status, 'case_id' => $case->id, 'version' => $case->version,
            'published' => $property->publication_status === 'published',
            'automatic' => (bool) $check && ! $case->decided_by, 'signals' => array_values($signals),
            'original_id' => $visible ? $target->id : null,
            'can_appeal' => $status === 'blocked' && $this->access->canEdit($user, $property) && $user->hasPermission('properties.duplicates.appeal'),
            'updated_at' => $check?->updated_at ?? $case->updated_at?->toISOString()];
    }
}
