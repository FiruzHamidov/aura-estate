<?php

namespace App\Services;

use App\Models\Property;
use App\Models\PropertyModerationCase;
use App\Models\User;
use App\Support\ClientPresentation;
use App\Services\PropertyModeration\PropertyModerationAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;

/** Read-only presentation of the same eligibility used by the public catalogue. */
final class PropertyPublicationVisibility
{
    /** Only for internal list rows. Never infer an AI decision from a missing user alone. */
    public function rejections(Collection $properties, User $user): array
    {
        if (ClientPresentation::enabled()) return [];
        $canViewDuplicates = $user->hasPermission('properties.duplicates.view');
        $rows = $properties->filter(fn (Property $row) => $row->moderation_status === 'rejected'
            || ($canViewDuplicates && $row->moderation_status === 'deleted' && $row->duplicate_of_property_id));
        if ($rows->isEmpty() || ! Schema::hasTable('property_moderation_cases')) return [];

        $cases = PropertyModerationCase::query()->whereIn('property_id', $rows->modelKeys())
            ->where('status', PropertyModerationCase::STATUS_REJECTED)
            ->latest('decided_at')->latest('id')->get()->unique('property_id')->keyBy('property_id');
        $automatic = Schema::hasTable('property_duplicate_checks')
            ? DB::table('property_duplicate_checks')->whereIn('moderation_case_id', $cases->modelKeys())
                ->where('decision', 'duplicate')->pluck('moderation_case_id')->flip()
            : collect();
        $result = [];
        $access = app(PropertyModerationAccess::class);
        foreach ($rows as $row) {
            if (! $access->canEdit($user, $row) && ! $access->canModerate($user, $row)) continue;
            $case = $cases->get($row->id);
            $duplicate = $row->duplicate_of_property_id || $case?->type === PropertyModerationCase::TYPE_DUPLICATE;
            if ($duplicate && ! $canViewDuplicates) continue;
            $result[$row->id] = [
                'reason' => $row->duplicate_of_property_id ? 'Подтверждённый дубль' : match ($case?->type) {
                    'content_review' => 'Проверка содержания', 'initial_review' => 'Первичная проверка',
                    'price_increase' => 'Изменение цены', 'duplicate_review' => 'Проверка на дубли',
                    'appeal' => 'Апелляция', default => 'Причина не указана',
                },
                'comment' => $case?->decision_comment,
                'decided_at' => $case?->decided_at?->toJSON(),
                'author' => $case?->decided_by ? 'Сотрудник' : ($automatic->has($case?->id) ? 'ИИ' : null),
            ];
        }

        return $result;
    }

    public function forProperty(Property $property): array
    {
        return $this->forProperties(new Collection([$property]))[$property->id];
    }

    /** One public-eligibility query per page, never one query per card. */
    public function forProperties(Collection $properties): array
    {
        if ($properties->isEmpty()) {
            return [];
        }

        $publicIds = Property::query()->whereKey($properties->modelKeys())->publicSearchable()->pluck('id')->flip();
        $hasPublicationStatus = Schema::hasColumn('properties', 'publication_status');
        $hasCatalogStatuses = Schema::hasTable('property_statuses');
        if ($hasCatalogStatuses) {
            $properties->loadMissing('status');
        }

        $result = [];
        foreach ($properties as $property) {
            $isPublic = $publicIds->has($property->id);
            $reasons = [];
            if (! $isPublic) {
                if ($property->deal_status === 'deposit' || $property->moderation_status === 'deposit') {
                    $reasons[] = 'deal_deposit';
                }
                if (in_array($property->deal_status, ['sold', 'sold_by_owner', 'rented', 'client_denied'], true)) {
                    $reasons[] = 'deal_'.$property->deal_status;
                }
                if ($hasCatalogStatuses && in_array($property->status?->slug, Property::CLOSED_STATUS_SLUGS, true)) {
                    $reasons[] = 'legacy_'.$property->status->slug;
                }
                if ($property->sold_at !== null) {
                    $reasons[] = 'sale_recorded';
                }
                if ($hasPublicationStatus && $property->publication_status !== 'published') {
                    $reasons[] = 'publication_'.($property->publication_status ?: 'unpublished');
                }
                if (in_array($property->moderation_status, ['sold', 'sold_by_owner', 'rented', 'denied'], true)
                    || (! $hasPublicationStatus && $property->moderation_status !== Property::PUBLIC_MODERATION_STATUS)) {
                    $reasons[] = 'moderation_'.$property->moderation_status;
                }
                // Remaining exclusions in publicSearchable are blocking cases / confirmed duplicates.
                if ($reasons === []) {
                    $reasons[] = 'moderation_blocked';
                }
            }
            $result[$property->id] = ['is_public' => $isPublic, 'reason_codes' => $reasons];
        }

        return $result;
    }
}
