<?php

namespace App\Services\PropertyModeration;

use App\Models\EmployeeTrustEvent;
use App\Models\Property;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard;
use App\Models\PropertyDuplicateCandidate;
use App\Models\PropertyModerationCase;
use App\Models\PropertyModerationEvent;
use App\Models\PropertyPromotion;
use App\Models\User;
use App\Services\GroupAccess\GroupRecordWriteLock;
use App\Services\PropertyDuplicateService;
use App\Support\RopGroupAccess;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PropertyModerationService
{
    public const PUBLICATION_DRAFT = 'draft';

    public const PUBLICATION_PENDING = 'pending';

    public const PUBLICATION_PUBLISHED = 'published';

    public const PUBLICATION_REJECTED = 'rejected';

    public const PUBLICATION_HIDDEN = 'hidden';

    public const PUBLICATION_ARCHIVED = 'archived';

    public const PROTECTED_FIELDS = [
        'force',
        'moderation_status',
        'publication_status',
        'deal_status',
        'listing_type',
        'approved_price',
        'approved_discount_price',
        'approved_effective_price',
        'approved_currency',
        'price_approved_at',
        'price_approved_by',
        'approved_content_snapshot',
        'duplicate_of_property_id',
        'moderation_version',
        'building_type_resolved_at',
        'created_by',
        'agent_id',
        'co_owner_user_id',
        'branch_id',
        'branch_group_id',
        'deposit_confirmed', 'rental_security_amount', 'has_deposit',
        'deposit_amount',
        'deposit_currency',
        'deposit_received_at',
        'deposit_taken_at',
        'deposit_user_id',
        'money_holder',
        'money_received_at',
        'contract_signed_at',
        'company_expected_income',
        'company_expected_income_currency',
        'received_commission_amount',
        'received_commission_currency',
        'sale_commission_policy',
        'sale_commission_participants',
        'company_commission_amount',
        'company_commission_currency',
        'actual_sale_price',
        'rental_monthly_amount',
        'rental_contract_amount',
        'deal_fx_rate',
        'actual_sale_currency',
        'planned_contract_signed_at',
        'sale_user_id',
        'agents',
        'sale_agents',
        'sold_at',
        'status_comment',
        'buyer_client_id',
        'buyer_full_name',
        'buyer_phone',
        'rejection_comment',
    ];

    private const PRICE_FIELDS = ['price', 'discount_price', 'currency'];

    private const DUPLICATE_FIELDS = [
        'owner_phone', 'owner_name', 'owner_client_id', 'type_id', 'location_id', 'district', 'address',
        'landmark', 'rooms', 'total_area', 'land_size', 'living_area', 'floor', 'total_floors', 'latitude', 'longitude',
        'repair_type_id', 'developer_id', 'year_built', 'description', 'price', 'discount_price',
        'currency', 'offer_type',
    ];

    private const MATERIAL_FIELDS = [
        'building_type_id',
        'owner_phone', 'owner_name', 'owner_client_id', 'type_id', 'location_id', 'district', 'address',
        'latitude', 'longitude', 'rooms', 'total_area', 'land_size', 'living_area', 'floor', 'total_floors', 'developer_id',
        'offer_type',
    ];

    private const RISK_FIELDS = [
        'title', 'description', 'landmark', 'condition', 'repair_type_id',
        'document_type_id', 'contract_type_id', 'youtube_link', 'instagram_link', 'year_built',
    ];

    public function __construct(
        private readonly PropertyDuplicateService $duplicates,
        private readonly PropertyModerationAccess $access,
    ) {}

    public function assertNoProtectedFields(Request $request, array $except = [], ?User $actor = null, ?Property $property = null): void
    {
        $present = array_values(array_diff(array_intersect(
            array_keys($request->all()),
            self::PROTECTED_FIELDS,
        ), $except));

        if ($present === []) {
            return;
        }

        if (Schema::hasTable('property_moderation_events')) {
            PropertyModerationEvent::create([
                'property_id' => $property?->id,
                'event_type' => 'protected_field_attempt',
                'actor_id' => $actor?->id,
                'actor_role' => $actor?->role?->slug,
                'payload' => ['fields' => $present, 'route' => $request->route()?->uri()],
                'request_id' => $request->headers->get('Idempotency-Key') ?: $request->headers->get('X-Request-Id'),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'created_at' => now(),
            ]);
        }

        $code = in_array('listing_type', $present, true) ? 'PROMOTION_PROTECTED_FIELD' : 'PROTECTED_FIELD';
        throw new HttpResponseException(response()->json([
            'message' => 'Защищённые поля нельзя изменять этим запросом.',
            'code' => $code,
            'protected_fields' => $present,
        ], 422));
    }

    public function assertMutationVersion(Request $request, Property $property): void
    {
        if (! $this->workflowAvailable()) {
            return;
        }
        $data = $request->validate(['version' => 'required|integer|min:0']);
        abort_if((int) $property->moderation_version !== (int) $data['version'], 409, 'MODERATION_VERSION_CONFLICT');
    }

    public function assertCanCreate(User $actor): void
    {
        abort_unless($this->access->canCreate($actor), 403, 'Недостаточно прав для создания объявления.');
    }

    /** @param Collection<int, array<string, mixed>> $duplicates */
    public function creationState(array $payload, Collection $duplicates, array $qualityWarnings = [], bool $requiresReview = false): array
    {
        $published = ! DuplicatePublicationGuard::enforce() && ! $requiresReview && $duplicates->isEmpty() && $qualityWarnings === [];

        if (! $this->workflowAvailable()) {
            return array_merge($payload, [
                'listing_type' => 'regular',
                'moderation_status' => $published ? Property::PUBLIC_MODERATION_STATUS : 'pending',
            ]);
        }

        return array_merge($payload, [
            'listing_type' => 'regular',
            'moderation_status' => $published ? Property::PUBLIC_MODERATION_STATUS : 'pending',
            'publication_status' => $published ? self::PUBLICATION_PUBLISHED : self::PUBLICATION_PENDING,
            'deal_status' => 'available',
            'moderation_version' => 1,
        ], $published ? $this->approvedPricePayload($payload) : []);
    }

    /** @param Collection<int, array<string, mixed>> $duplicates */
    public function recordCreation(Property $property, User $actor, Collection $duplicates, array $qualityWarnings = [], bool $requiresReview = false): void
    {
        if (! $this->workflowAvailable()) {
            return;
        }

        $this->checkDuplicates($property, $actor);
        if (! DuplicatePublicationGuard::enforce() && ! $requiresReview && $duplicates->isEmpty() && $qualityWarnings === []) {
            $snapshot = $this->contentSnapshot($property);
            $property->forceFill(['approved_content_snapshot' => $snapshot])->saveQuietly();
            $this->event($property, null, 'property_auto_published', $actor, ['snapshot' => $snapshot]);

            return;
        }

        if ($duplicates->isNotEmpty()) {
            $case = $this->upsertOpenCase(
                $property,
                PropertyModerationCase::TYPE_DUPLICATE,
                $actor,
                null,
                $this->contentSnapshot($property),
                ['duplicate_candidates']
            );
            $this->syncDuplicateCandidates($case, $duplicates);
            $this->event($property, $case, 'duplicate_review_opened', $actor, [
                'candidate_ids' => $duplicates->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            ]);
        }

        if ($requiresReview && $qualityWarnings === []) {
            $case = $this->upsertOpenCase($property, PropertyModerationCase::TYPE_INITIAL, $actor, null, $this->contentSnapshot($property), ['promotion_requested']);
            $this->event($property, $case, 'property_sent_to_moderation', $actor, ['reason' => 'promotion_requested']);
        }

        if ($qualityWarnings !== []) {
            $codes = collect($qualityWarnings)->pluck('code')->filter()->map(fn ($code) => 'quality:'.$code)->values()->all();
            $case = $this->upsertOpenCase($property, PropertyModerationCase::TYPE_INITIAL, $actor, null, $this->contentSnapshot($property), $codes);
            $this->event($property, $case, 'quality_review_opened', $actor, ['warnings' => $qualityWarnings]);
        }
    }

    /**
     * Evaluate a filled, unsaved property and apply the server-owned publication state.
     *
     * @return array{cases:array<int,array<string,mixed>>,duplicates:Collection<int,array<string,mixed>>,withdraw_case_types:array<int,string>,event:string|null}
     */
    public function evaluateUpdate(Property $property, User $actor, array $qualityWarnings = []): array
    {
        if (! $this->workflowAvailable()) {
            return ['cases' => [], 'duplicates' => collect(), 'withdraw_case_types' => [], 'event' => null];
        }

        $dirty = array_keys($property->getDirty());
        $original = new Property;
        $original->setRawAttributes($property->getRawOriginal());
        if ($original->requiresExplicitReopening()) {
            // Content edits must not erase closure or start a new publication workflow.
            if ($property->isDirty('status_id')) $this->assertCanPublish($original);
            if ($dirty !== []) $property->moderation_version = (int) $property->getOriginal('moderation_version') + 1;

            return ['cases' => [], 'duplicates' => collect(), 'withdraw_case_types' => [],
                'event' => $dirty !== [] ? 'property_updated_without_review' : null];
        }
        $wasPublished = $this->publicationStatus($property, original: true) === self::PUBLICATION_PUBLISHED;
        $hasApprovedSnapshot = (array) $property->approved_content_snapshot !== [];
        $cases = [];
        $duplicates = collect();
        $withdrawCaseTypes = [];

        // A price or copy edit does not change the identity of a published property.
        $editingCopy = $wasPublished && DuplicatePublicationGuard::enforce()
            && ! array_diff($dirty, [...self::PRICE_FIELDS, 'description', 'updated_at']);
        if (! $editingCopy && array_intersect($dirty, self::DUPLICATE_FIELDS) !== []) {
            $duplicates = $this->duplicates->find($property->getAttributes(), (int) $property->id);
            if ($duplicates->isNotEmpty()) {
                $cases[] = [
                    'type' => PropertyModerationCase::TYPE_DUPLICATE,
                    'reason_codes' => ['duplicate_candidates'],
                ];
            }
        }

        $priceReview = $this->requiresPriceReview($property, $dirty);
        if ($editingCopy && in_array('description', $dirty, true) && ! $this->substantialRiskReasons($property, ['description'])) {
            if ($property->moderationCases()->open()->where('type', PropertyModerationCase::TYPE_CONTENT)->where('blocking', false)->exists()) {
                $withdrawCaseTypes[] = PropertyModerationCase::TYPE_CONTENT;
            }
        }
        if ($priceReview) {
            $cases[] = [
                'type' => PropertyModerationCase::TYPE_PRICE_INCREASE,
                'reason_codes' => $priceReview['reasons'],
                'baseline_snapshot' => $priceReview['baseline'],
                'proposed_snapshot' => $priceReview['proposed'],
            ];
        } elseif (array_intersect($dirty, self::PRICE_FIELDS) !== [] && PropertyModerationCase::query()
            ->where('property_id', $property->id)
            ->where('type', PropertyModerationCase::TYPE_PRICE_INCREASE)
            ->open()
            ->exists()) {
            $withdrawCaseTypes[] = PropertyModerationCase::TYPE_PRICE_INCREASE;
        }

        $materialDirty = array_values(array_diff(
            array_intersect($dirty, self::MATERIAL_FIELDS),
            self::PRICE_FIELDS,
        ));
        $riskReasons = $this->substantialRiskReasons($property, $dirty);
        if ($qualityWarnings !== []) {
            $riskReasons = array_merge(
                $riskReasons,
                collect($qualityWarnings)->pluck('code')->filter()->map(fn ($code) => 'quality:'.$code)->all(),
            );
        }
        $contentReasons = array_values(array_unique(array_merge(
            array_map(fn (string $field) => 'changed:'.$field, $materialDirty),
            $riskReasons,
        )));
        if (($wasPublished || $hasApprovedSnapshot) && $contentReasons !== []) {
            $cases[] = [
                'type' => PropertyModerationCase::TYPE_CONTENT,
                'reason_codes' => $contentReasons,
            ];
        }

        if ($editingCopy && $cases && ! $qualityWarnings) {
            // Keep the public fields untouched until each independent review is approved.
            foreach ($cases as $index => $proposal) {
                $fields = $proposal['type'] === PropertyModerationCase::TYPE_PRICE_INCREASE
                    ? self::PRICE_FIELDS : ['description'];
                $cases[$index]['proposed_snapshot'] ??= $this->contentSnapshot($property);
                $cases[$index]['proposed_snapshot']['staged_fields'] = $property->only($fields);
                $property->forceFill(array_intersect_key($property->getRawOriginal(), array_flip($fields)));
            }
            if (! $priceReview && array_intersect($dirty, self::PRICE_FIELDS)) {
                $property->forceFill($this->approvedPricePayload($property->getAttributes()));
                $property->approved_content_snapshot = array_merge((array) $property->approved_content_snapshot,
                    $property->only(self::PRICE_FIELDS), ['effective_price' => $this->effectivePrice($property->getAttributes())]);
            }
        } elseif ($cases !== []) {
            $property->publication_status = self::PUBLICATION_PENDING;
            $property->moderation_status = 'pending';
            $this->suspendPromotions($property, $actor);
        } elseif ($wasPublished && array_intersect($dirty, self::PRICE_FIELDS) !== []) {
            $property->forceFill($this->approvedPricePayload($property->getAttributes()));
            $property->approved_content_snapshot = array_merge(
                (array) $property->approved_content_snapshot,
                $property->only(self::PRICE_FIELDS),
                ['effective_price' => $this->effectivePrice($property->getAttributes())],
            );
        }

        if ($dirty !== []) {
            $property->moderation_version = (int) $property->getOriginal('moderation_version') + 1;
        }

        return [
            'duplicate_check' => ! $editingCopy && (bool) array_intersect($dirty, array_diff(self::DUPLICATE_FIELDS, self::PRICE_FIELDS, ['currency'])),
            'cases' => $cases,
            'duplicates' => $duplicates,
            'withdraw_case_types' => $withdrawCaseTypes,
            'event' => $cases !== [] ? 'property_sent_to_moderation' : ($dirty !== [] ? 'property_updated_without_review' : null),
        ];
    }

    /** @param array{cases:array<int,array<string,mixed>>,duplicates:Collection<int,array<string,mixed>>,withdraw_case_types:array<int,string>,event:string|null} $outcome */
    public function recordUpdateOutcome(Property $property, User $actor, array $outcome): void
    {
        if (($outcome['withdraw_case_types'] ?? []) !== []) {
            PropertyModerationCase::query()
                ->where('property_id', $property->id)
                ->whereIn('type', $outcome['withdraw_case_types'])
                ->open()
                ->update([
                    'status' => PropertyModerationCase::STATUS_WITHDRAWN,
                    'blocking' => false,
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'decision_comment' => 'Предложение возвращено к одобренной цене или ниже.',
                    'updated_at' => now(),
                ]);
        }

        $priceCase = null;
        foreach ($outcome['cases'] as $caseData) {
            $case = $this->upsertOpenCase(
                $property,
                $caseData['type'],
                $actor,
                $caseData['baseline_snapshot'] ?? $property->approved_content_snapshot,
                $caseData['proposed_snapshot'] ?? $this->contentSnapshot($property),
                $caseData['reason_codes'] ?? []
            );

            if (in_array($case->type, [PropertyModerationCase::TYPE_PRICE_INCREASE, PropertyModerationCase::TYPE_CONTENT], true)) {
                $case->update(['blocking' => ! isset($case->proposed_snapshot['staged_fields'])]);
            }
            if ($case->type === PropertyModerationCase::TYPE_PRICE_INCREASE) {
                $priceCase = $case;
            }
            if ($case->type === PropertyModerationCase::TYPE_DUPLICATE) {
                $this->syncDuplicateCandidates($case, $outcome['duplicates']);
            }
            $this->event($property, $case, match ($case->type) {
                PropertyModerationCase::TYPE_PRICE_INCREASE => 'price_review_opened',
                PropertyModerationCase::TYPE_DUPLICATE => 'duplicate_review_opened',
                default => 'content_review_opened',
            }, $actor);
        }

        if (($outcome['withdraw_case_types'] ?? []) !== [] && $outcome['cases'] === [] && ! $this->hasOpenBlockingCases($property) && ! $this->hasConfirmedDuplicate($property)) {
            $this->assertCanPublish($property);
            $property->forceFill(array_merge([
                'publication_status' => self::PUBLICATION_PUBLISHED,
                'moderation_status' => Property::PUBLIC_MODERATION_STATUS,
                'approved_content_snapshot' => $this->contentSnapshot($property),
            ], $this->approvedPricePayload($property->getAttributes())))->saveQuietly();
        }

        $checkPrice = $priceCase && DuplicatePublicationGuard::enforce()
            && ! $property->requiresExplicitReopening() && ! $property->duplicate_of_property_id
            && ($property->deal_status ?? 'available') === 'available' && $property->moderation_status !== 'deposit'
            && ! $property->moderationCases()->open()->whereNotIn('type', [
                PropertyModerationCase::TYPE_PRICE_INCREASE, PropertyModerationCase::TYPE_DUPLICATE,
            ])->when($priceCase->blocking, fn($q)=>$q->where('type','!=',PropertyModerationCase::TYPE_CONTENT))->exists();
        if (($outcome['duplicate_check'] ?? false) || (DuplicatePublicationGuard::enforce() && $outcome['duplicates']->isNotEmpty())
            || ($checkPrice && $priceCase->blocking)) {
            $this->checkDuplicates($property, $actor, $checkPrice ? $priceCase : null);
        } elseif ($checkPrice && $property->publication_status === self::PUBLICATION_PUBLISHED) {
            DuplicatePublicationGuard::schedule($property->refresh(), $priceCase, price: $priceCase);
        }
        $updatedTypes = array_column($outcome['cases'], 'type');
        if ($outcome['event']) {
            foreach ($property->moderationCases()->open()->whereNotIn('type', $updatedTypes)->get() as $pendingCase) {
                $pendingCase->update(['version' => $pendingCase->version + 1]);
                $this->event($property, $pendingCase, 'case_proposal_edited', $actor, [], false);
            }
        }

        if ($outcome['event']) {
            $this->event($property, null, $outcome['event'], $actor, [
                'case_types' => array_values(array_unique(array_column($outcome['cases'], 'type'))),
            ], $outcome['cases'] === []);
        }
    }

    private function applyStaged(Property $property, PropertyModerationCase $case): void
    {
        if ($case->blocking || ! isset($case->proposed_snapshot['staged_fields'])) {
            return;
        }
        $fields = match ($case->type) {
            PropertyModerationCase::TYPE_PRICE_INCREASE => self::PRICE_FIELDS,
            PropertyModerationCase::TYPE_CONTENT => ['description'],
            default => [],
        };
        abort_if($property->publication_status !== 'published' || $this->hasOpenBlockingCases($property), 409, 'MODERATION_VERSION_CONFLICT');
        $property->forceFill(array_intersect_key($case->proposed_snapshot['staged_fields'], array_flip($fields)));
    }

    public function approveCase(PropertyModerationCase $case, User $actor, ?string $comment = null, ?int $expectedVersion = null): Property
    {
        return DB::transaction(function () use ($case, $actor, $comment, $expectedVersion): Property {
            [$actor, $property] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, (int) $case->property_id);
            $lockedCase = PropertyModerationCase::query()->lockForUpdate()->findOrFail($case->id);
            $lockedCase->setRelation('property', $property);

            abort_unless($lockedCase->status === PropertyModerationCase::STATUS_OPEN, 409, 'MODERATION_CASE_NOT_OPEN');
            abort_if($expectedVersion !== null && $lockedCase->version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            if ($lockedCase->type === PropertyModerationCase::TYPE_APPEAL) {
                abort_if((int) $lockedCase->parentCase()->value('decided_by') === (int) $actor->id
                    || PropertyDuplicateCandidate::query()->where('moderation_case_id', $lockedCase->parent_case_id)->where('decided_by', $actor->id)->exists(), 403, 'APPEAL_REVIEWER_CONFLICT');
            }
            abort_unless($this->access->canDecideCase($actor, $lockedCase), 403, 'SELF_APPROVAL_FORBIDDEN');
            $isDuplicateAppeal = $lockedCase->type === PropertyModerationCase::TYPE_APPEAL
                && $lockedCase->parentCase?->type === PropertyModerationCase::TYPE_DUPLICATE
                && $property->duplicate_of_property_id !== null;
            $this->assertCanPublish($property, $isDuplicateAppeal);
            if ($lockedCase->type === PropertyModerationCase::TYPE_APPEAL) {
                $this->reverseDuplicateConfirmationForAppeal($lockedCase, $property, $actor, $comment);
            } else {
                abort_if($this->hasConfirmedDuplicate($property), 409, 'DUPLICATE_BLOCK_ACTIVE');
            }
            if ($lockedCase->type === PropertyModerationCase::TYPE_DUPLICATE) {
                abort_if($lockedCase->duplicateCandidates()->where('decision', PropertyDuplicateCandidate::DECISION_PENDING)->exists(), 409, 'DUPLICATE_CANDIDATES_NOT_RESOLVED');
            }

            $this->applyStaged($property, $lockedCase);
            $lockedCase->update([
                'status' => PropertyModerationCase::STATUS_APPROVED,
                'blocking' => false,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_comment' => $comment,
                'version' => $lockedCase->version + 1,
            ]);

            $this->supersedePriceRejections($lockedCase);
            if (! $this->hasOpenBlockingCases($property)) {
                $property->forceFill(array_merge([
                    'publication_status' => self::PUBLICATION_PUBLISHED,
                    'moderation_status' => Property::PUBLIC_MODERATION_STATUS,
                    'moderation_version' => (int) $property->moderation_version + 1,
                    'approved_content_snapshot' => $this->contentSnapshot($property),
                ], $this->approvedPricePayload($property->getAttributes(), $actor->id)))->save();
            }

            $this->event($property, $lockedCase, 'moderation_case_approved', $actor, ['comment' => $comment]);

            return $property->fresh();
        });
    }

    public function approveAllCases(Property $property, User $actor, int $expectedVersion, ?string $comment = null, ?string $responsibility = null): Property
    {
        return DB::transaction(function () use ($property, $actor, $expectedVersion, $comment, $responsibility): Property {
            if ($responsibility !== null) {
                [$actor, $lockedProperty] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, $property);
                abort_unless($this->access->canPublishUnderResponsibility($actor, $lockedProperty), 403);
            } else {
                $lockedProperty = Property::query()->lockForUpdate()->findOrFail($property->id);
            }
            abort_if((int) $lockedProperty->moderation_version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            $this->assertCanPublish($lockedProperty);
            abort_if($this->hasConfirmedDuplicate($lockedProperty), 409, 'DUPLICATE_BLOCK_ACTIVE');

            $cases = $lockedProperty->moderationCases()->open()->lockForUpdate()->get();
            abort_if($cases->isEmpty(), 409, 'MODERATION_CASE_NOT_OPEN');

            if ($responsibility !== null) {
                abort_unless($responsibility === $this->access->responsibilitySnapshot($actor, $lockedProperty, $cases),
                    409, 'MODERATION_VERSION_CONFLICT');
                $comment = 'Объявление проверено. Принимаю ответственность за публикацию и достоверность данных. Дублей нет.';
            }

            foreach ($cases as $case) {
                if ($responsibility !== null && $case->type === PropertyModerationCase::TYPE_DUPLICATE) {
                    $case->duplicateCandidates()->where('decision', PropertyDuplicateCandidate::DECISION_PENDING)
                        ->update(['decision' => PropertyDuplicateCandidate::DECISION_NOT_DUPLICATE,
                            'decided_by' => $actor->id, 'decided_at' => now(), 'comment' => $comment]);
                    continue;
                }
                $case->setRelation('property', $lockedProperty);
                if ($responsibility !== null && \App\Jobs\ReviewListingChanges::incomplete($case)) {
                    continue;
                }
                abort_if($case->type === PropertyModerationCase::TYPE_APPEAL, 409, 'APPEAL_REQUIRES_SEPARATE_DECISION');
                abort_unless($this->access->canDecideCase($actor, $case), 403, strtoupper($this->access->decisionBlockReason($actor, $case) ?? 'MODERATION_PERMISSION_DENIED'));
                abort_if(
                    $case->type === PropertyModerationCase::TYPE_DUPLICATE
                    && $case->duplicateCandidates()->where('decision', PropertyDuplicateCandidate::DECISION_PENDING)->exists(),
                    409,
                    'DUPLICATE_CANDIDATES_NOT_RESOLVED'
                );
            }

            foreach ($cases as $case) {
                $this->applyStaged($lockedProperty, $case);
                $case->update([
                    'status' => PropertyModerationCase::STATUS_APPROVED,
                    'blocking' => false,
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'decision_comment' => $comment,
                    'version' => $case->version + 1,
                ]);
                $this->supersedePriceRejections($case);
                $this->event($lockedProperty, $case, 'moderation_case_approved', $actor, [
                    'comment' => $comment,
                    'bulk' => true,
                    'responsibility_accepted' => $responsibility !== null,
                ]);
            }

            $lockedProperty->forceFill(array_merge([
                'publication_status' => self::PUBLICATION_PUBLISHED,
                'moderation_status' => Property::PUBLIC_MODERATION_STATUS,
                'moderation_version' => (int) $lockedProperty->moderation_version + 1,
                'approved_content_snapshot' => $this->contentSnapshot($lockedProperty),
            ], $this->approvedPricePayload($lockedProperty->getAttributes(), $actor->id)))->save();

            if ($responsibility !== null) {
                abort_unless(Property::publicSearchable()->whereKey($lockedProperty->id)->exists(), 409, 'PUBLICATION_BLOCKED');
            }

            return $lockedProperty->fresh();
        });
    }

    public function rejectCase(
        PropertyModerationCase $case,
        User $actor,
        string $comment,
        ?int $expectedVersion = null,
        string $action = 'keep_hidden',
        bool $confirmedViolation = false,
    ): Property {
        abort_unless(in_array($action, ['keep_hidden', 'restore_and_publish'], true), 422);

        return DB::transaction(function () use ($case, $actor, $comment, $expectedVersion, $action, $confirmedViolation): Property {
            [$actor, $property] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, (int) $case->property_id);
            $lockedCase = PropertyModerationCase::query()->lockForUpdate()->findOrFail($case->id);
            $lockedCase->setRelation('property', $property);

            abort_unless($lockedCase->status === PropertyModerationCase::STATUS_OPEN, 409, 'MODERATION_CASE_NOT_OPEN');
            abort_if($expectedVersion !== null && $lockedCase->version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            if ($lockedCase->type === PropertyModerationCase::TYPE_APPEAL) {
                abort_if((int) $lockedCase->parentCase()->value('decided_by') === (int) $actor->id
                    || PropertyDuplicateCandidate::query()->where('moderation_case_id', $lockedCase->parent_case_id)->where('decided_by', $actor->id)->exists(), 403, 'APPEAL_REVIEWER_CONFLICT');
            }
            abort_unless($this->access->canDecideCase($actor, $lockedCase), 403, 'SELF_APPROVAL_FORBIDDEN');

            $staged = ! $lockedCase->blocking && isset($lockedCase->proposed_snapshot['staged_fields']);
            $lockedCase->update([
                'status' => PropertyModerationCase::STATUS_REJECTED,
                'blocking' => ! $staged && $action === 'keep_hidden',
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_comment' => $comment,
                'version' => $lockedCase->version + 1,
            ]);
            if ($staged) {
                $property->increment('moderation_version');
            } elseif ($action === 'restore_and_publish') {
                $this->assertCanPublish($property);
                abort_if($this->hasConfirmedDuplicate($property), 409, 'DUPLICATE_BLOCK_ACTIVE');
                $snapshot = (array) $property->approved_content_snapshot;
                abort_if($snapshot === [], 409, 'APPROVED_SNAPSHOT_MISSING');
                // Restoring the whole snapshot discards all price/content proposals.
                // Keep the rejected decision and comment as history; never dismiss duplicates.
                $property->moderationCases()
                    ->whereKeyNot($lockedCase->id)
                    ->whereIn('type', [PropertyModerationCase::TYPE_PRICE_INCREASE, PropertyModerationCase::TYPE_CONTENT])
                    ->whereIn('status', [PropertyModerationCase::STATUS_OPEN, PropertyModerationCase::STATUS_REJECTED])
                    ->get()->each(function (PropertyModerationCase $other) use ($actor): void {
                        $other->update([
                            'status' => $other->status === PropertyModerationCase::STATUS_REJECTED ? $other->status : PropertyModerationCase::STATUS_WITHDRAWN,
                            'blocking' => false,
                            'version' => $other->version + 1,
                        ]);
                        $this->event($other->property, $other, 'proposal_discarded_on_restore', $actor);
                    });
                abort_if($this->hasOpenBlockingCases($property), 409, 'OPEN_BLOCKING_CASES');
                $property->fill($this->approvedSnapshotFields($snapshot));
                $this->assertCanPublish($property);
                $this->restoreApprovedPhotos($property, $snapshot);
                $this->restoreApprovedRelations($property, $snapshot);
                $property->forceFill([
                    'publication_status' => self::PUBLICATION_PUBLISHED,
                    'moderation_status' => Property::PUBLIC_MODERATION_STATUS,
                    'moderation_version' => (int) $property->moderation_version + 1,
                ])->save();
                $this->checkDuplicates($property, $actor);
            } else {
                $property->forceFill([
                    'publication_status' => $property->requiresExplicitReopening() ? $property->publication_status : self::PUBLICATION_REJECTED,
                    'moderation_status' => $property->requiresExplicitReopening() ? $property->moderation_status : 'rejected',
                    'moderation_version' => (int) $property->moderation_version + 1,
                ])->save();
                $this->suspendPromotions($property, $actor);
            }
            $this->event($property, $lockedCase, 'moderation_case_rejected', $actor, [
                'comment' => $comment,
                'action' => $action,
                'confirmed_violation' => $confirmedViolation,
            ]);
            if ($confirmedViolation && $lockedCase->type === PropertyModerationCase::TYPE_PRICE_INCREASE) {
                $this->trustEvent($lockedCase, $actor, 'confirmed_price_manipulation', $comment);
            }

            return $property->fresh();
        });
    }

    public function breakGlassApprove(PropertyModerationCase $case, User $actor, string $reason, int $expectedVersion): Property
    {
        abort_unless($actor->hasPermission('properties.break_glass'), 403, 'BREAK_GLASS_FORBIDDEN');

        return DB::transaction(function () use ($case, $actor, $reason, $expectedVersion): Property {
            [$actor, $property] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, (int) $case->property_id);
            $lockedCase = PropertyModerationCase::query()->lockForUpdate()->findOrFail($case->id);
            abort_unless($lockedCase->status === PropertyModerationCase::STATUS_OPEN, 409, 'MODERATION_CASE_NOT_OPEN');
            abort_if($lockedCase->version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            abort_if($lockedCase->type === PropertyModerationCase::TYPE_DUPLICATE
                || $lockedCase->parentCase?->type === PropertyModerationCase::TYPE_DUPLICATE, 403, 'DUPLICATE_BREAK_GLASS_FORBIDDEN');
            $this->assertCanPublish($property);
            abort_if($this->hasConfirmedDuplicate($property), 409, 'DUPLICATE_BLOCK_ACTIVE');


            $lockedCase->update([
                'status' => PropertyModerationCase::STATUS_APPROVED,
                'blocking' => false,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_comment' => 'BREAK GLASS: '.$reason,
                'version' => $lockedCase->version + 1,
            ]);
            $this->supersedePriceRejections($lockedCase);
            if (! $this->hasOpenBlockingCases($property)) {
                $property->forceFill(array_merge([
                    'publication_status' => self::PUBLICATION_PUBLISHED,
                    'moderation_status' => Property::PUBLIC_MODERATION_STATUS,
                    'approved_content_snapshot' => $this->contentSnapshot($property),
                    'moderation_version' => (int) $property->moderation_version + 1,
                ], $this->approvedPricePayload($property->getAttributes(), $actor->id)))->save();
            }
            $this->event($property, $lockedCase, 'moderation_break_glass_approved', $actor, ['reason' => $reason]);

            return $property->fresh();
        });
    }

    public function withdrawChanges(Property $property, User $actor, int $expectedVersion): Property
    {
        abort_unless($this->access->canEdit($actor, $property), 403, 'Доступ запрещён');

        return DB::transaction(function () use ($property, $actor, $expectedVersion): Property {
            [$actor, $locked] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, $property);
            abort_if(
                Schema::hasColumn('properties', 'moderation_version')
                    && (int) $locked->moderation_version !== $expectedVersion,
                409,
                'MODERATION_VERSION_CONFLICT'
            );
            abort_if($this->hasConfirmedDuplicate($locked), 409, 'MODERATION_WITHDRAW_NOT_ALLOWED');
            $this->assertCanPublish($locked);

            $snapshot = (array) $locked->approved_content_snapshot;
            $this->withdrawOpenCases($locked, $actor, PropertyModerationCase::STATUS_WITHDRAWN, $snapshot !== []);
            if ($snapshot === []) {
                $locked->forceFill([
                    'publication_status' => self::PUBLICATION_DRAFT,
                    'moderation_status' => 'draft',
                    'moderation_version' => (int) $locked->moderation_version + 1,
                ])->save();
            } else {
                $locked->fill($this->approvedSnapshotFields($snapshot));
                $this->assertCanPublish($locked);
                $this->restoreApprovedPhotos($locked, $snapshot);
                $this->restoreApprovedRelations($locked, $snapshot);
                $locked->forceFill([
                    'publication_status' => $this->hasOpenBlockingCases($locked) ? self::PUBLICATION_PENDING : self::PUBLICATION_PUBLISHED,
                    'moderation_status' => $this->hasOpenBlockingCases($locked) ? 'pending' : Property::PUBLIC_MODERATION_STATUS,
                    'moderation_version' => (int) $locked->moderation_version + 1,
                ])->save();
            }

            if ($snapshot !== []) $this->checkDuplicates($locked, $actor);
            $this->event($locked, null, 'moderation_changes_withdrawn', $actor, ['restored' => $snapshot !== []]);

            return $locked->fresh();
        });
    }

    public function submit(Property $property, User $actor, array $qualityWarnings = [], ?int $expectedVersion = null): Property
    {
        abort_unless($this->access->canEdit($actor, $property), 403, 'MODERATION_PERMISSION_DENIED');

        return DB::transaction(function () use ($property, $actor, $qualityWarnings, $expectedVersion): Property {
            [$actor, $locked] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, $property);
            abort_if($expectedVersion !== null && (int) $locked->moderation_version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            $this->assertCanPublish($locked);
            abort_if($this->hasConfirmedDuplicate($locked), 409, 'DUPLICATE_BLOCK_ACTIVE');

            $locked->moderationCases()->where('status', PropertyModerationCase::STATUS_REJECTED)
                ->where('blocking', true)->update([
                    'status' => PropertyModerationCase::STATUS_OPEN,
                    'version' => DB::raw('version + 1'),
                ]);
            if ($this->hasOpenBlockingCases($locked)) {
                $locked->forceFill(['moderation_version' => (int) $locked->moderation_version + 1, 'publication_status' => self::PUBLICATION_PENDING, 'moderation_status' => 'pending'])->save();

                $this->suspendPromotions($locked, $actor);
                $this->checkDuplicates($locked, $actor);

                return $locked->fresh();
            }

            $duplicates = $this->duplicates->find($locked->getAttributes(), (int) $locked->id);
            $hasApprovedSnapshot = (array) $locked->approved_content_snapshot !== [];
            $requiresReview = DuplicatePublicationGuard::enforce() || $duplicates->isNotEmpty() || $qualityWarnings !== [] || $hasApprovedSnapshot;
            if ($requiresReview) {
                $this->suspendPromotions($locked, $actor);
                $locked->forceFill([
                    'publication_status' => self::PUBLICATION_PENDING,
                    'moderation_status' => 'pending',
                    'moderation_version' => (int) $locked->moderation_version + 1,
                ])->save();
                if ($duplicates->isNotEmpty()) {
                    $case = $this->upsertOpenCase($locked, PropertyModerationCase::TYPE_DUPLICATE, $actor, $locked->approved_content_snapshot, $this->contentSnapshot($locked), ['duplicate_candidates']);
                    $this->syncDuplicateCandidates($case, $duplicates);
                }
                if ($qualityWarnings !== [] || $hasApprovedSnapshot) {
                    $codes = $hasApprovedSnapshot
                        ? ['resubmitted_after_withdrawal']
                        : collect($qualityWarnings)->pluck('code')->filter()->map(fn ($code) => 'quality:'.$code)->values()->all();
                    $this->upsertOpenCase($locked, PropertyModerationCase::TYPE_INITIAL, $actor, $locked->approved_content_snapshot, $this->contentSnapshot($locked), $codes);
                }
            } else {
                $locked->forceFill(array_merge([
                    'publication_status' => self::PUBLICATION_PUBLISHED,
                    'moderation_status' => Property::PUBLIC_MODERATION_STATUS,
                    'approved_content_snapshot' => $this->contentSnapshot($locked),
                    'moderation_version' => (int) $locked->moderation_version + 1,
                ], $this->approvedPricePayload($locked->getAttributes())))->save();
            }
            $this->checkDuplicates($locked, $actor);
            $this->event($locked, null, $requiresReview ? 'property_submitted_to_moderation' : 'property_auto_published', $actor);

            return $locked->fresh();
        });
    }

    public function withdrawListing(Property $property, User $actor, string $target, ?int $expectedVersion = null): Property
    {
        abort_unless($this->access->canEdit($actor, $property), 403, 'Доступ запрещён');
        abort_unless(in_array($target, [self::PUBLICATION_DRAFT, self::PUBLICATION_ARCHIVED], true), 422);

        return DB::transaction(function () use ($property, $actor, $target, $expectedVersion): Property {
            [$actor, $locked] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, $property);
            if ($target === self::PUBLICATION_ARCHIVED) {
                abort_unless($this->access->canArchiveListing($actor, $locked), 403, 'Удаление объявления запрещено');
            }
            abort_if($expectedVersion !== null && (int) $locked->moderation_version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            if ($target === self::PUBLICATION_DRAFT) $this->assertCanPublish($locked);
            $locked->forceFill([
                'publication_status' => $target,
                'moderation_status' => $target === self::PUBLICATION_DRAFT ? 'draft' : 'deleted',
                'moderation_version' => (int) $locked->moderation_version + 1,
            ])->save();
            $this->suspendPromotions($locked, $actor);
            $this->withdrawOpenCases($locked, $actor, PropertyModerationCase::STATUS_WITHDRAWN_BY_AUTHOR);
            $this->event($locked, null, 'property_withdrawn', $actor, ['target' => $target]);

            return $locked->fresh();
        });
    }

    public function withdrawCase(
        PropertyModerationCase $case,
        User $actor,
        ?int $expectedVersion = null,
    ): Property {
        $case->loadMissing('property');
        abort_unless($this->access->canEdit($actor, $case->property), 403, 'MODERATION_PERMISSION_DENIED');

        return DB::transaction(function () use ($case, $actor, $expectedVersion): Property {
            [$actor, $property] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, (int) $case->property_id);
            $lockedCase = PropertyModerationCase::query()->lockForUpdate()->findOrFail($case->id);
            abort_unless($lockedCase->status === PropertyModerationCase::STATUS_OPEN, 409, 'MODERATION_CASE_NOT_OPEN');
            abort_if(in_array($lockedCase->type, [PropertyModerationCase::TYPE_DUPLICATE, PropertyModerationCase::TYPE_APPEAL], true), 409, 'MODERATION_WITHDRAW_NOT_ALLOWED');
            abort_if($this->hasConfirmedDuplicate($property), 409, 'MODERATION_WITHDRAW_NOT_ALLOWED');
            abort_if($expectedVersion !== null && $lockedCase->version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            abort_if($lockedCase->duplicateCandidates()
                ->where('decision', PropertyDuplicateCandidate::DECISION_CONFIRMED)
                ->whereNull('reversed_at')
                ->exists(), 409, 'MODERATION_WITHDRAW_NOT_ALLOWED');
            $this->assertCanPublish($property);

            $lockedCase->update([
                'status' => PropertyModerationCase::STATUS_WITHDRAWN,
                'blocking' => false,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_comment' => 'Кейс отозван автором изменения.',
                'version' => $lockedCase->version + 1,
            ]);

            $snapshot = (array) $property->approved_content_snapshot;
            if ($snapshot !== []) {
                $property->fill($this->approvedSnapshotFields($snapshot));
                $this->assertCanPublish($property);
                $this->restoreApprovedPhotos($property, $snapshot);
                $this->restoreApprovedRelations($property, $snapshot);
            }
            $blocked = $this->hasOpenBlockingCases($property);
            $property->forceFill([
                'publication_status' => $blocked ? self::PUBLICATION_PENDING : ($snapshot === [] ? self::PUBLICATION_DRAFT : self::PUBLICATION_PUBLISHED),
                'moderation_status' => $blocked ? 'pending' : ($snapshot === [] ? 'draft' : Property::PUBLIC_MODERATION_STATUS),
                'moderation_version' => (int) $property->moderation_version + 1,
            ])->save();
            foreach ($property->moderationCases()->open()->get() as $remaining) {
                $remaining->update([
                    'proposed_snapshot' => $this->contentSnapshot($property),
                    'version' => $remaining->version + 1,
                ]);
            }
            $this->event($property, $lockedCase, 'moderation_case_withdrawn', $actor);

            return $property->fresh();
        });
    }

    public function transfer(Property $property, User $actor, array $changes, string $reason, int $expectedVersion): Property
    {
        app(\App\Support\RopGroupAccess::class)->ensureVisible($actor, $property);
        $changesOnlyCoOwner = array_keys($changes) === ['co_owner_user_id'];
        abort_unless(
            $changesOnlyCoOwner
                ? $this->access->canManageCoOwner($actor, $property)
                : $this->access->canTransfer($actor, $property),
            403,
            'MODERATION_PERMISSION_DENIED'
        );

        return DB::transaction(function () use ($property, $actor, $changes, $reason, $expectedVersion, $changesOnlyCoOwner): Property {
            [$actor, $locked] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, $property, array_values(array_intersect_key($changes, array_flip(['agent_id', 'co_owner_user_id']))));
            abort_if(
                Schema::hasColumn('properties', 'moderation_version')
                    && (int) $locked->moderation_version !== $expectedVersion,
                409,
                'MODERATION_VERSION_CONFLICT'
            );
            abort_unless(
                $changesOnlyCoOwner
                    ? $this->access->canManageCoOwner($actor, $locked)
                    : $this->access->canTransfer($actor, $locked),
                403,
                'MODERATION_PERMISSION_DENIED'
            );

            $old = $locked->only(['agent_id', 'co_owner_user_id']);
            foreach (['agent_id', 'co_owner_user_id'] as $field) {
                if (! array_key_exists($field, $changes)) {
                    continue;
                }
                $targetId = $changes[$field] !== null ? (int) $changes[$field] : null;
                abort_if($field === 'agent_id' && $targetId === null, 422, 'Выберите действующего ответственного за объявление.');
                if ($targetId !== null) {
                    $target = User::query()->where('status', User::STATUS_ACTIVE)->lockForUpdate()->findOrFail($targetId);
                    if (! $actor->hasPermission('properties.ownership.assign_across_branches')) {
                        abort_unless((int) $target->branch_id === (int) $actor->branch_id, 403, 'MODERATION_PERMISSION_DENIED');
                    }
                    if ($field === 'co_owner_user_id') {
                        abort_if(in_array($targetId, array_filter([
                            (int) $locked->created_by,
                            (int) $locked->agent_id,
                        ]), true), 422, 'INVALID_PROPERTY_OWNERSHIP');
                    }
                }
                $locked->{$field} = $targetId;
            }
            abort_if($locked->agent_id && (int) $locked->agent_id === (int) $locked->co_owner_user_id, 422, 'INVALID_PROPERTY_OWNERSHIP');
            if (Schema::hasColumn('properties', 'moderation_version')) {
                $locked->moderation_version = (int) $locked->moderation_version + 1;
            }
            $locked->save();
            $this->event($locked, null, 'property_transferred', $actor, [
                'reason' => $reason,
                'old' => $old,
                'new' => $locked->only(['agent_id', 'co_owner_user_id']),
            ]);

            return $locked->fresh();
        });
    }

    /** Confirm a currently detected match even when no duplicate case was created on submission. */
    public function markDetectedDuplicate(Property $property, Property $original, User $actor, int $version): Property
    {
        abort_if($property->id === $original->id, 422, 'INVALID_DUPLICATE_TARGET');

        return DB::transaction(function () use ($property, $original, $actor, $version): Property {
            [$actor, $property] = app(\App\Services\GroupAccess\PropertyWriteLock::class)
                ->acquire($actor, $property, [], [$original->id]);
            abort_unless($this->access->duplicateAdmin($actor), 403, 'DUPLICATE_ADMIN_REQUIRED');
            abort_unless($this->access->canModerate($actor, $property)
                && $this->access->canModerate($actor, $original->fresh()), 403, 'FORBIDDEN_ACTION');
            abort_if((int) $property->moderation_version !== $version, 409, 'MODERATION_VERSION_CONFLICT');
            abort_unless($this->access->capabilities($actor, $property)['can_mark_duplicate'], 409, 'DUPLICATE_REVIEW_UNAVAILABLE');

            $match = $this->duplicates->find($property->getAttributes(), (int) $property->id)
                ->first(fn ($item) => (int) $item['id'] === (int) $original->id);
            abort_unless($match, 409, 'DUPLICATE_MATCH_CHANGED');
            // Respect a previous rejection of this match; it needs a separate review.
            abort_if(PropertyDuplicateCandidate::query()->where('candidate_property_id', $original->id)
                ->where('decision', PropertyDuplicateCandidate::DECISION_NOT_DUPLICATE)
                ->whereHas('moderationCase', fn ($q) => $q->where('property_id', $property->id))->exists(),
                409, 'DUPLICATE_ALREADY_REVIEWED');
            $case = $this->upsertOpenCase($property, PropertyModerationCase::TYPE_DUPLICATE, $actor,
                $property->approved_content_snapshot, $this->contentSnapshot($property), ['duplicate_candidates']);
            if ($case->wasRecentlyCreated) {
                // The moderator discovers the duplicate; the listing's author owns the submission.
                $case->update(['submitted_by' => $property->created_by]);
            }
            $this->syncDuplicateCandidates($case, collect([$match]));
            $candidate = $case->duplicateCandidates()->where('candidate_property_id', $original->id)->firstOrFail();

            return $this->decideDuplicate($candidate, $actor, PropertyDuplicateCandidate::DECISION_CONFIRMED, '', (int) $case->version);
        });
    }

    /** A decision changes the source listing. Merging also requires access to the target. */
    private function lockPendingDuplicate(PropertyDuplicateCandidate $candidate, User $actor, ?int $version): array
    {
        $source = $candidate->moderationCase()->firstOrFail()->property()->firstOrFail();
        $target = $candidate->candidateProperty()->firstOrFail();
        [$actor, [$source, $target]] = app(GroupRecordWriteLock::class)->acquireMany($actor, [$source, $target]);
        app(RopGroupAccess::class)->ensureVisible($actor, $source);

        $case = $source->moderationCases()->lockForUpdate()->findOrFail($candidate->moderation_case_id);
        $candidate = $case->duplicateCandidates()->where('candidate_property_id', $target->id)->lockForUpdate()->findOrFail($candidate->id);
        $case->setRelation('property', $source);
        $blocked = $this->access->decisionBlockReason($actor, $case);
        if ($blocked !== null) {
            abort(403, strtoupper($blocked));
        }
        abort_unless($case->type === PropertyModerationCase::TYPE_DUPLICATE && $case->status === PropertyModerationCase::STATUS_OPEN, 409, 'MODERATION_CASE_NOT_OPEN');
        abort_if($version !== null && $case->version !== $version, 409, 'MODERATION_VERSION_CONFLICT');
        abort_unless($candidate->decision === PropertyDuplicateCandidate::DECISION_PENDING, 409, 'DUPLICATE_REVIEW_UNAVAILABLE');

        return [$actor, $source, $case, $candidate, $target];
    }

    public function escalateDuplicate(PropertyDuplicateCandidate $candidate, User $actor, int $version): Property
    {
        return DB::transaction(function () use ($candidate, $actor, $version): Property {
            [$actor, $property, $case, , $target] = $this->lockPendingDuplicate($candidate, $actor, $version);
            abort_unless($actor->usesAssignedGroupScope() && ! app(RopGroupAccess::class)->allows($actor, $target), 403, 'MODERATION_PERMISSION_DENIED');
            $case->update(['escalated_at' => now(), 'version' => $case->version + 1]);
            $property->increment('moderation_version');
            $this->event($property, $case, 'duplicate_review_escalated', $actor, ['candidate_property_id' => $target->id]);

            return $property;
        });
    }

    public function decideDuplicate(
        PropertyDuplicateCandidate $candidate,
        User $actor,
        string $decision,
        string $comment,
        ?int $expectedVersion = null,
    ): Property {
        abort_unless(in_array($decision, [PropertyDuplicateCandidate::DECISION_NOT_DUPLICATE, PropertyDuplicateCandidate::DECISION_CONFIRMED], true), 422);

        return DB::transaction(function () use ($candidate, $actor, $decision, $comment, $expectedVersion): Property {
            [$actor, $property, $case, $candidate] = $this->lockPendingDuplicate($candidate, $actor, $expectedVersion);

            $candidate->update([
                'decision' => $decision,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'comment' => $comment,
            ]);
            $case->increment('version');
            $case->refresh();

            if ($decision === PropertyDuplicateCandidate::DECISION_CONFIRMED) {
                $property->forceFill([
                    'publication_status' => self::PUBLICATION_ARCHIVED,
                    'moderation_status' => 'deleted',
                    'duplicate_of_property_id' => $candidate->candidate_property_id,
                    'moderation_version' => (int) $property->moderation_version + 1,
                ])->save();
                $this->suspendPromotions($property, $actor);
                $case->update([
                    'status' => PropertyModerationCase::STATUS_REJECTED,
                    'blocking' => false,
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'decision_comment' => $comment,
                    'version' => $case->version + 1,
                ]);
                $this->trustEvent($case, $actor, 'confirmed_duplicate', $comment);
                $this->event($property, $case, 'duplicate_confirmed', $actor, ['candidate_property_id' => $candidate->candidate_property_id]);
            } elseif (! $case->duplicateCandidates()->where('decision', PropertyDuplicateCandidate::DECISION_PENDING)->exists()) {
                $resolved = $this->approveCase($case, $actor, $comment);
                // A human dismissal clears only the reviewed pairs. Re-run against current
                // inventory before resuming independent edits, including any proposed price.
                if ($resolved->publication_status === 'pending' && $resolved->moderationCases()->open()->get()
                    ->contains(fn($edit)=>\App\Jobs\ReviewListingChanges::eligible($edit))) {
                    $this->recheckPending($resolved);
                }
                return $resolved;
            }

            return $property->fresh();
        });
    }

    public function appeal(PropertyModerationCase $case, User $actor, string $comment, int $expectedVersion): PropertyModerationCase
    {
        return DB::transaction(function () use ($case, $actor, $comment, $expectedVersion): PropertyModerationCase {
            [$actor, $property] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, (int) $case->property_id);
            $case = PropertyModerationCase::query()->lockForUpdate()->findOrFail($case->id);
            $case->setRelation('property', $property);
            abort_unless($this->access->canEdit($actor, $case->property), 403, 'Доступ запрещён');
            abort_if($case->type === PropertyModerationCase::TYPE_DUPLICATE
                && ! $actor->hasPermission('properties.duplicates.appeal'), 403, 'DUPLICATE_APPEAL_FORBIDDEN');
            abort_if($case->type === PropertyModerationCase::TYPE_APPEAL, 409, 'CASE_NOT_APPEALABLE');
            abort_unless(in_array($case->status, [PropertyModerationCase::STATUS_REJECTED, PropertyModerationCase::STATUS_MERGED], true), 409, 'CASE_NOT_APPEALABLE');
            abort_if((int) $case->version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            abort_if(PropertyModerationCase::query()
                ->where('parent_case_id', $case->id)
                ->where('type', PropertyModerationCase::TYPE_APPEAL)
                ->open()
                ->exists(), 409, 'APPEAL_ALREADY_OPEN');

            $appeal = PropertyModerationCase::create([
                'property_id' => $case->property_id,
                'type' => PropertyModerationCase::TYPE_APPEAL,
                'status' => PropertyModerationCase::STATUS_OPEN,
                'blocking' => true,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'baseline_snapshot' => $case->baseline_snapshot,
                'proposed_snapshot' => $case->proposed_snapshot,
                'reason_codes' => ['appeal'],
                'parent_case_id' => $case->id,
                'decision_comment' => $comment,
                'version' => 1,
            ]);
            $property->forceFill(['moderation_version' => (int) $property->moderation_version + 1])->save();
            $this->suspendPromotions($property, $actor);
            $this->event($case->property, $appeal, 'moderation_appealed', $actor, ['comment' => $comment]);

            return $appeal;
        });
    }

    public function mergeDuplicate(PropertyDuplicateCandidate $candidate, User $actor, string $comment, ?int $expectedVersion = null): Property
    {
        return DB::transaction(function () use ($candidate, $actor, $comment, $expectedVersion): Property {
            [$actor, $property] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, (int) $candidate->moderationCase()->value('property_id'), [], [$candidate->candidate_property_id]);
            $case = PropertyModerationCase::query()->lockForUpdate()->findOrFail($candidate->moderation_case_id);
            abort_unless($this->access->duplicateAdmin($actor, 'merge'), 403, 'DUPLICATE_ADMIN_REQUIRED');
            $candidate = PropertyDuplicateCandidate::query()->lockForUpdate()->findOrFail($candidate->id);
            if ($actor->usesAssignedGroupScope()) {
                $target = Property::query()->lockForUpdate()->findOrFail($candidate->candidate_property_id);
                app(\App\Support\RopGroupAccess::class)->ensureVisible($actor, $target);
                app(\App\Support\RopGroupAccess::class)->ensureVisible($actor, $property);
            }
            $case->setRelation('property', $property);
            abort_unless(in_array($case->status, [
                PropertyModerationCase::STATUS_OPEN,
                PropertyModerationCase::STATUS_REJECTED,
            ], true), 409, 'MODERATION_CASE_NOT_MERGEABLE');
            abort_if($expectedVersion !== null && $case->version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            abort_unless($this->access->canDecideCase($actor, $case), 403, 'SELF_APPROVAL_FORBIDDEN');

            $newConfirmation = $candidate->decision !== PropertyDuplicateCandidate::DECISION_CONFIRMED;
            if (! $newConfirmation) {
                abort_if($candidate->reversed_at !== null, 409, 'DUPLICATE_CONFIRMATION_NOT_ACTIVE');
            }

            if ($newConfirmation) {
                $candidate->update(['decision' => PropertyDuplicateCandidate::DECISION_CONFIRMED, 'decided_by' => $actor->id, 'decided_at' => now(), 'comment' => $comment]);
            }
            $case->update([
                'status' => PropertyModerationCase::STATUS_MERGED,
                'blocking' => false,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_comment' => $comment,
                'version' => $case->version + 1,
            ]);
            $transferredRelations = $this->transferMergeRelations(
                (int) $property->id,
                (int) $candidate->candidate_property_id,
            );
            $property->forceFill([
                'publication_status' => self::PUBLICATION_ARCHIVED,
                'moderation_status' => 'deleted',
                'duplicate_of_property_id' => $candidate->candidate_property_id,
                'moderation_version' => (int) $property->moderation_version + 1,
            ])->save();
            $this->suspendPromotions($property, $actor);
            if ($newConfirmation) {
                $this->trustEvent($case, $actor, 'confirmed_duplicate', $comment);
            }
            $this->event($property, $case, 'duplicate_merged', $actor, [
                'canonical_property_id' => $candidate->candidate_property_id,
                'transferred_relations' => $transferredRelations,
            ]);

            return $property->fresh();
        });
    }

    public function rejectDuplicate(PropertyDuplicateCandidate $candidate, User $actor, string $comment, ?int $expectedVersion = null): Property
    {
        return DB::transaction(function () use ($candidate, $actor, $comment, $expectedVersion): Property {
            [$actor, $property] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, (int) $candidate->moderationCase()->value('property_id'), [], [$candidate->candidate_property_id]);
            $case = PropertyModerationCase::query()->lockForUpdate()->findOrFail($candidate->moderation_case_id);
            $candidate = PropertyDuplicateCandidate::query()->lockForUpdate()->findOrFail($candidate->id);
            if ($actor->usesAssignedGroupScope()) {
                $target = Property::query()->lockForUpdate()->findOrFail($candidate->candidate_property_id);
                app(\App\Support\RopGroupAccess::class)->ensureVisible($actor, $target);
                app(\App\Support\RopGroupAccess::class)->ensureVisible($actor, $property);
            }
            $case->setRelation('property', $property);
            $case->setRelation('property', $property);
            abort_unless($candidate->decision === PropertyDuplicateCandidate::DECISION_CONFIRMED && ! $candidate->reversed_at, 409, 'DUPLICATE_CONFIRMATION_NOT_ACTIVE');
            abort_if($expectedVersion !== null && $case->version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            abort_unless($this->access->canDecideCase($actor, $case), 403, 'SELF_APPROVAL_FORBIDDEN');

            $property->forceFill([
                'publication_status' => self::PUBLICATION_ARCHIVED,
                'moderation_status' => 'deleted',
                'duplicate_of_property_id' => $candidate->candidate_property_id,
                'moderation_version' => (int) $property->moderation_version + 1,
            ])->save();
            $this->suspendPromotions($property, $actor);
            $this->event($property, $case, 'duplicate_rejected', $actor, [
                'canonical_property_id' => $candidate->candidate_property_id,
                'comment' => $comment,
            ]);

            return $property->fresh();
        });
    }

    /** Return an existing listing without rewriting its previous deal history. */


    public function publicOrFail(Property $property, ?User $viewer): void
    {
        if ($this->isPublic($property)) {
            return;
        }

        if ($viewer && ($this->access->canEdit($viewer, $property)
            || $this->access->canViewClosedProperty($viewer, $property))) {
            return;
        }

        abort(404);
    }

    public function isPublic(Property $property): bool
    {
        return Property::query()->publicSearchable()->whereKey($property->id)->exists();
    }

    public function auditPromotionEvent(Property $property, ?User $actor, string $event, array $payload = []): void
    {
        $this->event($property, null, $event, $actor, $payload, false);
    }

    public function auditPropertyEvent(Property $property, ?User $actor, string $event, array $payload = []): void
    {
        $this->event($property, null, $event, $actor, $payload, false);
    }

    public function handleMediaMutation(Property $property, User $actor, array $details): void
    {
        if (! $this->workflowAvailable()) {
            return;
        }

        DB::transaction(function () use ($property, $actor, $details): void {
            [$actor, $locked] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, $property);
            $hasApprovedSnapshot = (array) $locked->approved_content_snapshot !== [];
            $baseline = (array) $locked->approved_content_snapshot;
            $proposed = $this->contentSnapshot($locked);
            if (! $locked->requiresExplicitReopening()
                && ($this->publicationStatus($locked) === self::PUBLICATION_PUBLISHED || $hasApprovedSnapshot)) {
                $locked->forceFill([
                    'publication_status' => self::PUBLICATION_PENDING,
                    'moderation_status' => 'pending',
                    'moderation_version' => (int) $locked->moderation_version + 1,
                ])->save();
                $this->suspendPromotions($locked, $actor);
                $mediaCase = $this->upsertOpenCase(
                    $locked,
                    PropertyModerationCase::TYPE_CONTENT,
                    $actor,
                    $baseline,
                    $proposed,
                    ['changed:'.($details['action'] ?? 'photos')]
                );
            }
            if (DuplicatePublicationGuard::enforce() || ($details['action'] ?? '') !== 'photos_reordered') $this->checkDuplicates($locked, $actor);
            $this->event($locked, $mediaCase ?? null, 'property_media_changed', $actor, array_merge($details, [
                'baseline_snapshot' => $baseline,
                'proposed_snapshot' => $proposed,
            ]));
        });
    }

    /** Called under the property lock. Never queue a recheck for closed listings or a human decision in progress. */
    public function recheckPending(Property $property): bool
    {
        return DB::transaction(function () use ($property) {
            $p = Property::lockForUpdate()->findOrFail($property->id);
            $cases = $p->moderationCases()->open()->lockForUpdate()->get();
            if ($p->publication_status === 'pending' && $p->deal_status === 'client_denied' && $p->moderation_status === 'denied'
                && $cases->count() === 1 && $cases->first()->type === 'initial_review' && !$cases->first()->escalated_at) {
                $obsolete=$cases->first();
                $obsolete->update(['status'=>'withdrawn','blocking'=>false,'version'=>$obsolete->version+1,'decided_at'=>now(),
                    'decision_comment'=>'Клиент отказался. Для повторной публикации верните объект в работу.']);
                $p->forceFill(['publication_status'=>'archived','moderation_version'=>$p->moderation_version+1])->save();
                $this->event($p,$obsolete,'moderation_case_withdrawn',null,['source'=>'client_denied'],false);
                return true;
            }
            if (!DuplicatePublicationGuard::enforce() || $p->publication_status !== 'pending' || $p->moderation_status !== 'pending'
                || $p->requiresExplicitReopening() || $p->duplicate_of_property_id || ($p->deal_status ?? 'available') !== 'available'
                || $cases->isEmpty() || $cases->contains('type','appeal')
                || $this->hasConfirmedDuplicate($p)) return false;
            $case = $cases->firstWhere('type','duplicate_review');
            if ($case && (!$case->blocking || $case->escalated_at || !in_array('automatic_duplicate_check',$case->reason_codes ?? [],true)
                || DuplicatePublicationGuard::running($case) || $case->duplicateCandidates()->whereNotNull('decided_by')->exists())) return false;
            if ($case) $case->increment('version');
            $case ??= PropertyModerationCase::create([
                'property_id'=>$p->id,'type'=>'duplicate_review','status'=>'open','blocking'=>true,'version'=>1,
                'submitted_at'=>now(),'submitted_by'=>null,'reason_codes'=>['automatic_duplicate_check'],
                'baseline_snapshot'=>$p->approved_content_snapshot,'proposed_snapshot'=>$this->contentSnapshot($p),
            ]);
            $price = $cases->firstWhere('type','price_increase');
            DuplicatePublicationGuard::schedule($p,$case,true,price: $price?->blocking ? $price : null);
            return true;
        },3);
    }

    /** The caller has validated the AI result, check identity and locked the listing and case. */
    public function approveListingChanges(Property $property, PropertyModerationCase $case, int $checkId): bool
    {
        if ($this->hasConfirmedDuplicate($property) || $property->moderationCases()->where('status','rejected')->where('blocking',true)->exists()) return false;
        $this->assertCanPublish($property);
        $case->update(['status'=>'approved','blocking'=>false,'decided_by'=>null,'decided_at'=>now(),
            'decision_comment'=>'Изменения проверены ИИ. Дубли не обнаружены.', 'version'=>$case->version+1]);
        $this->event($property,$case,'moderation_case_approved',null,['source'=>'listing_changes','check_id'=>$checkId]);
        $price = $property->moderationCases()->open()->where('type','price_increase')->where('blocking',true)->lockForUpdate()->first();
        if ($price) $this->approveCheckedPrice($property,$price,$checkId);
        if ($this->hasOpenBlockingCases($property)) return true;
        $property->forceFill(array_merge([
            'publication_status'=>'published','moderation_status'=>Property::PUBLIC_MODERATION_STATUS,
            'approved_content_snapshot'=>$this->contentSnapshot($property),'moderation_version'=>$property->moderation_version+1,
        ],$this->approvedPricePayload($property->getAttributes())))->save();
        return true;
    }

    private function checkDuplicates(Property $property, User $actor, ?PropertyModerationCase $price = null): void
    {
        if (! DuplicatePublicationGuard::enabled() || ! in_array($property->publication_status, ['pending', 'published'], true)
            || $property->duplicate_of_property_id || $property->requiresExplicitReopening()
            || ($property->deal_status ?? 'available') !== 'available' || $property->moderation_status === 'deposit') return;

        // Use DB-normalized decimals and the actual photo list for idempotency.
        $property->refresh();

        $case = null;
        if (DuplicatePublicationGuard::enforce()) {
            if ($property->publication_status === 'published') {
                $property->forceFill(['publication_status' => 'pending', 'moderation_status' => 'pending'])->save();
            }
            $case = $this->upsertOpenCase($property, PropertyModerationCase::TYPE_DUPLICATE, $actor,
                $property->approved_content_snapshot, $this->contentSnapshot($property), ['automatic_duplicate_check']);
        }
        DuplicatePublicationGuard::schedule($property, $case, price: $price);
    }

    /** Keep the rejection and its audit trail. Only an approved newer price retires its block. */
    private function supersedePriceRejections(PropertyModerationCase $approved): void
    {
        if ($approved->type !== PropertyModerationCase::TYPE_PRICE_INCREASE || $approved->status !== 'approved') return;
        PropertyModerationCase::where('property_id', $approved->property_id)->where('id', '<', $approved->id)
            ->where('type', $approved->type)->where('status', 'rejected')->where('blocking', true)
            ->update(['blocking' => false, 'version' => DB::raw('version + 1')]);
    }

    /** Only the locked, current worker with a definitive unique result may call this. */
    public function approveCheckedPrice(Property $property, PropertyModerationCase $price, int $checkId): void
    {
        $proposal = $price->proposed_snapshot;
        if ($price->property_id != $property->id || $price->type !== PropertyModerationCase::TYPE_PRICE_INCREASE
            || $price->status !== PropertyModerationCase::STATUS_OPEN
            || ($proposal['price_check_id'] ?? null) !== $checkId || ($proposal['price_check_version'] ?? null) !== $price->version
            || ($proposal['currency'] ?? null) !== ($price->baseline_snapshot['currency'] ?? null)
            || ($price->baseline_snapshot['effective_price'] ?? 0) <= 0
            || ($proposal['effective_price'] ?? 0) > 1.5 * $price->baseline_snapshot['effective_price']
            || ($proposal['effective_price'] ?? 0) < 0.5 * $price->baseline_snapshot['effective_price']
            || $price->escalated_at || $this->hasConfirmedDuplicate($property)
            || $property->moderationCases()->open()->whereKeyNot($price->id)->exists()
            || $property->moderationCases()->where('blocking', true)->where('status', 'rejected')
                ->where(fn ($q) => $q->where('type', '!=', $price->type)->orWhere('id', '>', $price->id))->exists()) {
            return;
        }

        // A clear duplicate check cannot overturn a human rejection of the same offer.
        $lastApproval = $property->moderationCases()->where('type', $price->type)->where('status', 'approved')->max('id');
        $rejected = $property->moderationCases()->where('type', $price->type)->where('status', 'rejected')
            ->where('id', '>', $lastApproval ?? 0)->get();
        foreach ($rejected as $previous) {
            $old = $previous->proposed_snapshot;
            if (($old['currency'] ?? null) === ($proposal['currency'] ?? null)
                && ($old['price'] ?? null) == ($proposal['price'] ?? null)
                && ($old['discount_price'] ?? null) == ($proposal['discount_price'] ?? null)) {
                return;
            }
        }
        if ($rejected->isNotEmpty() && Schema::hasTable('employee_trust_events')
            && EmployeeTrustEvent::whereIn('moderation_case_id', $rejected->modelKeys())
                ->where('type', 'confirmed_price_manipulation')->whereDoesntHave('reversal')->exists()) {
            return;
        }

        $values = $price->blocking ? $property->getAttributes() : ($proposal['staged_fields'] ?? []);
        if (! isset($values['price'], $values['currency']) || (float) $values['price'] <= 0
            || (float) $values['price'] !== (float) ($proposal['price'] ?? 0)
            || ($values['discount_price'] ?? null) != ($proposal['discount_price'] ?? null)
            || $values['currency'] !== ($proposal['currency'] ?? null)) {
            return;
        }
        $this->applyStaged($property, $price);
        $staged = ! $price->blocking;
        $price->update(['status' => 'approved', 'blocking' => false, 'decided_by' => null,
            'decided_at' => now(), 'version' => $price->version + 1,
            'decision_comment' => 'Цена одобрена автоматически. Проверка не выявила дублей.']);
        $this->supersedePriceRejections($price);
        if ($staged) {
            $property->forceFill(array_merge($this->approvedPricePayload($property->getAttributes()), [
                'approved_content_snapshot' => $this->contentSnapshot($property),
                'moderation_version' => $property->moderation_version + 1,
            ]))->save();
        }
        $this->event($property, $price, 'moderation_case_approved', null, ['source' => 'system', 'check_id' => $checkId]);
    }

    /** Called only inside the worker transaction with source, candidate and case locked. */
    public function finishAutomaticReview(Property $property, PropertyModerationCase $case, string $decision, array $pairs, int $checkId, bool $deferNotification = false): void
    {
        $comment = match ($decision) {
            'duplicate' => 'Система обнаружила повторное объявление.',
            'unique' => 'Автоматическая проверка завершена. Дубли не обнаружены.',
            'failed' => 'Не удалось завершить проверку. Требуется проверка администратора.',
            default => 'Есть спорные совпадения. Публикация ожидает решения администратора.',
        };
        if ($decision === 'clarify' && collect($pairs)->contains('probable_duplicate', true)) {
            $comment = 'Вероятный дубль. Совпадают файлы и интерьеры нескольких комнат. Требуется решение администратора.';
        }
        if ($decision !== 'unique') $this->suspendPromotions($property);
        if ($decision !== 'failed') {
            $case->duplicateCandidates()->where('decision', 'pending')->whereNotIn('candidate_property_id',array_column($pairs,'id'))
                ->update(['decision' => 'not_duplicate', 'decided_at' => now(), 'comment' => 'После уточнения данных совпадение не найдено']);
        }
        foreach ($pairs as $pair) {
            $candidate = $case->duplicateCandidates()->firstOrCreate(['candidate_property_id' => $pair['id']], [
                'score' => min(100, $pair['score']), 'signals' => $pair['signals'], 'candidate_snapshot' => $pair,
            ]);
            if (!$candidate->decided_by && $candidate->decision === 'not_duplicate' && $pair['decision'] !== 'different') {
                $candidate->update(['decision'=>'pending','decided_at'=>null,'comment'=>null,'candidate_snapshot'=>$pair,'signals'=>$pair['signals']]);
            }
            if ($candidate->decision === 'pending') {
                $candidate->update(['candidate_snapshot' => $pair, 'signals' => $pair['signals'], 'score' => min(100, $pair['score'])]);
            }
            if ($pair['decision'] === 'different' && $candidate->decision === 'pending') {
                $candidate->update(['decision' => 'not_duplicate', 'decided_at' => now(), 'comment' => 'Автоматическая проверка']);
            }
        }
        $event = 'duplicate_clarification_required';
        if ($decision === 'duplicate') {
            $target = collect($pairs)->firstWhere('decision', 'duplicate')['id'];
            $candidate = $case->duplicateCandidates()->where('candidate_property_id', $target)->firstOrFail();
            if ($candidate->decision !== 'pending') throw new \LogicException('Candidate already decided');
            $candidate->update(['decision' => 'confirmed_duplicate', 'decided_at' => now(), 'comment' => $comment]);
            // Do not delete, reassign, merge or penalize an employee on a machine decision.
            $property->forceFill(['publication_status' => 'archived', 'moderation_status' => 'rejected', 'duplicate_of_property_id' => $target]);
            $case->update(['status' => 'rejected', 'blocking' => false, 'decided_at' => now(), 'decision_comment' => $comment, 'version' => $case->version + 1]);
            $event = 'duplicate_confirmed';
        } elseif ($decision === 'unique') {
            $case->duplicateCandidates()->where('decision', 'pending')->update(['decision' => 'not_duplicate', 'decided_at' => now(), 'comment' => $comment]);
            $case->update(['status' => 'approved', 'blocking' => false, 'decided_at' => now(), 'decision_comment' => $comment, 'version' => $case->version + 1]);
            // A separate promotion request never grants paid placement through listing approval.
            foreach ($property->moderationCases()->open()->whereIn('type',['initial_review','content_review'])->lockForUpdate()->get() as $change) {
                if (!$change->blocking || $change->decided_by || isset($change->proposed_snapshot['staged_fields'])) continue;
                $promotion = $change->type === 'initial_review' && $change->reason_codes === ['promotion_requested']
                    && !$change->escalated_at && $property->listing_type === 'regular'
                    && $property->promotions()->where('status','requested')->exists();
                $phone = $change->reason_codes === ['quality:suspicious_owner_phone']
                    && \App\Jobs\ReviewListingChanges::eligible($change)
                    && \App\Support\InternationalPhone::e164($property->owner_phone) !== null;
                if (!$promotion && !$phone) continue;
                $change->update(['status'=>'approved','blocking'=>false,'decided_at'=>now(),'version'=>$change->version+1,
                    'decision_comment'=>$promotion ? 'Обычная публикация разрешена. Продвижение согласуется отдельно.' : 'Формат номера подтверждён. Дубли не обнаружены.']);
                $this->event($property,$change,'moderation_case_approved',null,['source'=>'system','check_id'=>$checkId]);
            }
            $price = $property->moderationCases()->open()->where('type', PropertyModerationCase::TYPE_PRICE_INCREASE)
                ->where('blocking', true)->lockForUpdate()->first();
            if ($price) $this->approveCheckedPrice($property, $price, $checkId);
            if (! $this->hasOpenBlockingCases($property) && ! $this->hasConfirmedDuplicate($property)) {
                $this->assertCanPublish($property);
                $property->forceFill(array_merge([
                    'publication_status' => 'published', 'moderation_status' => Property::PUBLIC_MODERATION_STATUS,
                    'approved_content_snapshot' => $this->contentSnapshot($property),
                ], $this->approvedPricePayload($property->getAttributes())));
            }
            $event = 'duplicate_check_passed';
        } else {
            $case->update(['decision_comment' => $comment, 'blocking' => true, 'version' => $case->version + 1]);
            if ($decision === 'failed') $event = 'duplicate_check_failed';
        }
        $property->moderation_version++;
        $property->save();
        $this->event($property, $case, $event, null, ['check_id' => $checkId, 'decision' => $decision, 'source' => 'system'], ! $deferNotification);
    }

    private function assertCanPublish(Property $property, bool $duplicateAppeal = false): void
    {
        // An independent duplicate appeal may undo its own archive, never a closed deal.
        $requiresReturn = $duplicateAppeal ? $property->hasClosedDealState() : $property->requiresExplicitReopening();
        if ($requiresReturn) {
            throw new HttpResponseException(response()->json([
                'code' => 'PROPERTY_REOPEN_REQUIRED',
                'message' => 'Объявление закрыто или архивировано. Используйте «Вернуть в работу» с указанием причины.',
            ], 409));
        }
    }

    private function approvedPricePayload(array $attributes, ?int $approvedBy = null): array
    {
        $price = (float) ($attributes['price'] ?? 0);
        $discount = isset($attributes['discount_price']) && (float) $attributes['discount_price'] > 0
            ? (float) $attributes['discount_price']
            : null;

        return [
            'approved_price' => $price,
            'approved_discount_price' => $discount,
            'approved_effective_price' => $discount ?? $price,
            'approved_currency' => $attributes['currency'] ?? null,
            'price_approved_at' => now(),
            'price_approved_by' => $approvedBy,
        ];
    }

    public function photoSnapshot(Property $property): array
    {
        return $property->photos()->orderBy('position')->orderBy('id')->get()->map(function ($photo): array {
            $path = \Storage::disk('public')->path($photo->file_path);

            return [
                'id' => (int) $photo->id,
                'file_path' => $photo->file_path,
                'hash' => is_file($path) ? hash_file('sha256', $path) : null,
                'position' => (int) $photo->position,
            ];
        })->all();
    }

    private function approvedSnapshotFields(array $snapshot): array
    {
        // A pre-migration snapshot did not approve a new building type. Reverting
        // to it must also discard the proposed type and its confirmation marker.
        if (Schema::hasColumn('properties', 'building_type_id')) {
            $snapshot += ['building_type_id' => null, 'building_type_resolved_at' => null];
        }
        return array_intersect_key($snapshot, array_flip(Property::LISTING_CONTENT_FIELDS));
    }

    private function contentSnapshot(Property $property): array
    {
        $fields = array_values(array_unique(array_merge(Property::LISTING_CONTENT_FIELDS, [
            'owner_phone', 'owner_name', 'owner_client_id',
        ])));
        $attributes = array_replace($property->fresh()?->getAttributes() ?? [], $property->getAttributes());
        $snapshot = array_intersect_key($attributes, array_flip($fields));
        $snapshot['effective_price'] = $this->effectivePrice($property->getAttributes());
        $snapshot['photos'] = $this->photoSnapshot($property);
        $snapshot['photo_ids'] = array_column($snapshot['photos'], 'id');
        if (Schema::hasTable('feature_property')) {
            $snapshot['feature_ids'] = $property->features()->pluck('features.id')->map(fn ($id) => (int) $id)->values()->all();
        }
        if (Schema::hasTable('property_tag')) {
            $snapshot['tag_ids'] = $property->tags()->pluck('tags.id')->map(fn ($id) => (int) $id)->values()->all();
        }

        return $snapshot;
    }

    private function requiresPriceReview(Property $property, array $dirty): ?array
    {
        if (array_intersect($dirty, self::PRICE_FIELDS) === []) {
            return null;
        }

        $approvedPrice = $property->approved_effective_price;
        $approvedCurrency = $property->approved_currency;
        if (($approvedPrice === null || $approvedCurrency === null) && DuplicatePublicationGuard::enforce() && $property->getRawOriginal('publication_status') === 'published') {
            $approvedPrice = $this->effectivePrice($property->getRawOriginal());
            $approvedCurrency = $property->getRawOriginal('currency');
        }
        if ($approvedPrice === null || $approvedCurrency === null) {
            return null;
        }

        $proposed = [
            'price' => (float) $property->price,
            'discount_price' => $property->discount_price !== null ? (float) $property->discount_price : null,
            'effective_price' => $this->effectivePrice($property->getAttributes()),
            'currency' => $property->currency,
        ];
        $baseline = [
            'price' => (float) $property->approved_price,
            'discount_price' => $property->approved_discount_price !== null ? (float) $property->approved_discount_price : null,
            'effective_price' => (float) $approvedPrice,
            'currency' => $approvedCurrency,
        ];
        $reasons = [];

        if ($proposed['currency'] !== $approvedCurrency) {
            $reasons[] = 'currency_changed';
        } else {
            $threshold = max(0.0, (float) config('property-moderation.price_increase_review_percent', 0));
            $absoluteTolerance = $approvedCurrency === 'TJS'
                ? max(0.0, (float) config('property-moderation.price_increase_tjs_tolerance', 1))
                : 0.0;
            $limit = (float) $approvedPrice * (1 + $threshold / 100) + $absoluteTolerance;
            if ($proposed['effective_price'] > $limit) {
                $reasons[] = 'effective_price_increased';
            }
            if (
                ($property->approved_discount_price !== null || $proposed['discount_price'] !== null)
                && $proposed['price'] > (float) $property->approved_price
            ) {
                $reasons[] = 'display_price_increased';
            }
        }

        if (!$reasons && DuplicatePublicationGuard::enforce() && $baseline != $proposed) {
            $reasons[] = 'price_changed';
        }

        $proposed['absolute_difference'] = $proposed['currency'] === $approvedCurrency
            ? $proposed['effective_price'] - (float) $approvedPrice
            : null;
        $proposed['percent_difference'] = $proposed['currency'] === $approvedCurrency && (float) $approvedPrice > 0
            ? round((($proposed['effective_price'] - (float) $approvedPrice) / (float) $approvedPrice) * 100, 2)
            : null;

        return $reasons === [] ? null : compact('baseline', 'proposed', 'reasons');
    }

    private function effectivePrice(array $attributes): float
    {
        $discount = isset($attributes['discount_price']) ? (float) $attributes['discount_price'] : 0.0;

        return $discount > 0 ? $discount : (float) ($attributes['price'] ?? 0);
    }

    /** @return list<string> */
    private function substantialRiskReasons(Property $property, array $dirty): array
    {
        $reasons = [];
        foreach (array_intersect($dirty, self::RISK_FIELDS) as $field) {
            $baseline = (array) $property->approved_content_snapshot;
            $old = trim(mb_strtolower((string) ($baseline[$field] ?? $property->getOriginal($field))));
            $new = trim(mb_strtolower((string) $property->{$field}));
            if (in_array($field, ['title', 'description', 'landmark', 'condition'], true)) {
                $maxLength = max(mb_strlen($old), mb_strlen($new), 1);
                $distanceRatio = levenshtein($old, $new) / max(strlen($old), strlen($new), 1);
                $lengthRatio = abs(mb_strlen($old) - mb_strlen($new)) / $maxLength;
                if ($old !== '' && $new !== '' && $distanceRatio < 0.35 && $lengthRatio < 0.35) {
                    continue;
                }
            }
            $reasons[] = 'risk_changed:'.$field;
        }

        return $reasons;
    }

    private function restoreApprovedPhotos(Property $property, array $snapshot): void
    {
        if (! array_key_exists('photos', $snapshot) || ! is_array($snapshot['photos'])) {
            return;
        }

        $approved = collect($snapshot['photos'])->filter(fn ($photo) => is_array($photo) && ! empty($photo['file_path']));
        $approvedPaths = $approved->pluck('file_path')->all();
        $property->photos()->whereNotIn('file_path', $approvedPaths ?: [''])->delete();
        foreach ($approved as $index => $photo) {
            $property->photos()->updateOrCreate(
                ['file_path' => $photo['file_path']],
                ['position' => (int) ($photo['position'] ?? $index)]
            );
        }
    }

    private function restoreApprovedRelations(Property $property, array $snapshot): void
    {
        if (array_key_exists('feature_ids', $snapshot) && Schema::hasTable('feature_property')) {
            $property->features()->sync(array_map('intval', (array) $snapshot['feature_ids']));
        }
        if (array_key_exists('tag_ids', $snapshot) && Schema::hasTable('property_tag')) {
            $property->tags()->sync(array_map('intval', (array) $snapshot['tag_ids']));
        }
    }

    private function suspendPromotions(Property $property, ?User $actor = null): void
    {
        if (! Schema::hasTable('property_promotions')) {
            return;
        }

        $promotions = $property->promotions()
            ->where('status', PropertyPromotion::STATUS_ACTIVE)
            ->lockForUpdate()
            ->get();
        foreach ($promotions as $promotion) {
            $promotion->update([
                'status' => PropertyPromotion::STATUS_SUSPENDED,
                'version' => (int) $promotion->version + 1,
            ]);
            app(PropertyModerationNotifier::class)->promotionEvent($promotion, 'suspended', $actor);
            $this->event($property, null, 'property_promotion_suspended', $actor, [
                'promotion_id' => $promotion->id,
                'promotion_type' => $promotion->type,
            ], false);
        }
    }

    private function upsertOpenCase(
        Property $property,
        string $type,
        User $actor,
        ?array $baseline,
        ?array $proposed,
        array $reasonCodes,
    ): PropertyModerationCase {
        $case = PropertyModerationCase::query()
            ->where('property_id', $property->id)
            ->where('type', $type)
            ->open()
            ->lockForUpdate()
            ->first();

        if ($case) {
            $case->update([
                'blocking' => ! isset($proposed['staged_fields']),
                'proposed_snapshot' => $proposed,
                'reason_codes' => array_values(array_unique(array_merge($case->reason_codes ?? [], $reasonCodes))),
                'version' => $case->version + 1,
            ]);

            return $case;
        }

        return PropertyModerationCase::create([
            'property_id' => $property->id,
            'type' => $type,
            'status' => PropertyModerationCase::STATUS_OPEN,
            'blocking' => true,
            'submitted_by' => $actor->id,
            'submitted_at' => now(),
            'baseline_snapshot' => $baseline,
            'proposed_snapshot' => $proposed,
            'reason_codes' => $reasonCodes,
            'version' => 1,
        ]);
    }

    /** @param Collection<int, array<string, mixed>> $duplicates */
    private function syncDuplicateCandidates(PropertyModerationCase $case, Collection $duplicates): void
    {
        foreach ($duplicates as $duplicate) {
            PropertyDuplicateCandidate::query()->firstOrCreate(
                [
                    'moderation_case_id' => $case->id,
                    'candidate_property_id' => (int) $duplicate['id'],
                ],
                [
                    'score' => (float) ($duplicate['score'] ?? 0),
                    'signals' => $duplicate['signals'] ?? [],
                    'candidate_snapshot' => $duplicate,
                ]
            );
        }
    }

    private function hasOpenBlockingCases(Property $property): bool
    {
        if (! Schema::hasTable('property_moderation_cases')) {
            return false;
        }

        return PropertyModerationCase::query()
            ->where('property_id', $property->id)
            ->whereIn('status', [PropertyModerationCase::STATUS_OPEN, PropertyModerationCase::STATUS_REJECTED])
            ->where('blocking', true)
            ->exists();
    }

    private function hasConfirmedDuplicate(Property $property): bool
    {
        if (! Schema::hasTable('property_duplicate_candidates')) {
            return false;
        }

        return PropertyDuplicateCandidate::query()
            ->whereHas('moderationCase', fn ($query) => $query->where('property_id', $property->id))
            ->where('decision', PropertyDuplicateCandidate::DECISION_CONFIRMED)
            ->whereNull('reversed_at')
            ->exists();
    }

    private function reverseDuplicateConfirmationForAppeal(
        PropertyModerationCase $appeal,
        Property $property,
        User $actor,
        ?string $comment,
    ): void {
        $parent = $appeal->parentCase()->lockForUpdate()->first();
        abort_unless($parent && in_array($parent->status, [
            PropertyModerationCase::STATUS_REJECTED,
            PropertyModerationCase::STATUS_MERGED,
        ], true), 409, 'APPEAL_PARENT_INVALID');

        $confirmed = $parent->duplicateCandidates()
            ->where('decision', PropertyDuplicateCandidate::DECISION_CONFIRMED)
            ->whereNull('reversed_at')
            ->lockForUpdate()
            ->get();
        abort_if($parent->type === PropertyModerationCase::TYPE_DUPLICATE && $confirmed->isEmpty(), 409, 'DUPLICATE_CONFIRMATION_NOT_ACTIVE');

        foreach ($confirmed as $candidate) {
            $candidate->update([
                'reversed_at' => now(),
                'reversed_by' => $actor->id,
                'reversal_comment' => $comment,
            ]);
        }

        if ($confirmed->isNotEmpty()) {
            $property->forceFill(['duplicate_of_property_id' => null])->saveQuietly();
        }
        $parent->update(['blocking' => false]);
        $originalTrustEvent = EmployeeTrustEvent::query()
            ->where('moderation_case_id', $parent->id)
            ->where('type', $parent->type === PropertyModerationCase::TYPE_PRICE_INCREASE ? 'confirmed_price_manipulation' : 'confirmed_duplicate')
            ->whereDoesntHave('reversal')
            ->latest('id')
            ->first();
        if ($originalTrustEvent) {
            EmployeeTrustEvent::create([
                'user_id' => $originalTrustEvent->user_id,
                'property_id' => $property->id,
                'moderation_case_id' => $appeal->id,
                'type' => $parent->type === PropertyModerationCase::TYPE_PRICE_INCREASE ? 'price_confirmation_reversed' : 'duplicate_confirmation_reversed',
                'points_delta' => -1 * (float) $originalTrustEvent->points_delta,
                'confirmed_by' => $actor->id,
                'confirmed_at' => now(),
                'comment' => $comment,
                'expires_at' => $originalTrustEvent->expires_at,
                'reverses_event_id' => $originalTrustEvent->id,
            ]);
        }
        $this->event($property, $appeal, 'duplicate_confirmation_reversed', $actor, [
            'parent_case_id' => $parent->id,
            'candidate_ids' => $confirmed->pluck('id')->all(),
            'comment' => $comment,
        ]);
    }

    private function withdrawOpenCases(Property $property, User $actor, string $status, bool $changesOnly = false): void
    {
        PropertyModerationCase::query()
            ->where('property_id', $property->id)
            ->whereIn('status', [PropertyModerationCase::STATUS_OPEN, PropertyModerationCase::STATUS_REJECTED])
            ->when($changesOnly, fn ($query) => $query->whereIn('type', [PropertyModerationCase::TYPE_PRICE_INCREASE, PropertyModerationCase::TYPE_CONTENT]))
            ->whereDoesntHave('duplicateCandidates', fn ($query) => $query->where('decision', PropertyDuplicateCandidate::DECISION_CONFIRMED))
            ->get()->each(function (PropertyModerationCase $case) use ($actor, $status): void {
                // A rejected decision remains in history after its proposal is discarded.
                $decision = $case->status === PropertyModerationCase::STATUS_REJECTED ? [] : [
                    'status' => $status,
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                    'decision_comment' => 'Отозвано автором объявления.',
                ];
                $case->update([...$decision, 'blocking' => false, 'version' => $case->version + 1]);
            });
    }

    /**
     * Move only user-facing references that can safely follow the canonical
     * listing. Transactional/history records intentionally keep the duplicate
     * property id so the audit trail remains truthful.
     *
     * @return array{favorites:int,selections:int}
     */
    private function transferMergeRelations(int $duplicateId, int $canonicalId): array
    {
        $counts = ['favorites' => 0, 'selections' => 0];

        if (Schema::hasTable('favorites')) {
            $hasTypedColumns = Schema::hasColumn('favorites', 'entity_type')
                && Schema::hasColumn('favorites', 'entity_id');
            $favorites = DB::table('favorites')
                ->where(function ($query) use ($duplicateId, $hasTypedColumns): void {
                    $query->where('property_id', $duplicateId);
                    if ($hasTypedColumns) {
                        $query->orWhere(function ($typed) use ($duplicateId): void {
                            $typed->where('entity_type', 'property')->where('entity_id', $duplicateId);
                        });
                    }
                })
                ->orderBy('id')
                ->get();

            foreach ($favorites as $favorite) {
                $alreadyCanonical = DB::table('favorites')
                    ->where('user_id', $favorite->user_id)
                    ->where('id', '!=', $favorite->id)
                    ->where(function ($query) use ($canonicalId, $hasTypedColumns): void {
                        $query->where('property_id', $canonicalId);
                        if ($hasTypedColumns) {
                            $query->orWhere(function ($typed) use ($canonicalId): void {
                                $typed->where('entity_type', 'property')->where('entity_id', $canonicalId);
                            });
                        }
                    })
                    ->exists();

                if ($alreadyCanonical) {
                    DB::table('favorites')->where('id', $favorite->id)->delete();
                } else {
                    DB::table('favorites')->where('id', $favorite->id)->update([
                        'property_id' => $canonicalId,
                        ...$hasTypedColumns ? ['entity_type' => 'property', 'entity_id' => $canonicalId] : [],
                        'updated_at' => now(),
                    ]);
                }
                $counts['favorites']++;
            }
        }

        if (Schema::hasTable('selections') && Schema::hasColumn('selections', 'property_ids')) {
            DB::table('selections')->orderBy('id')->chunkById(100, function ($selections) use ($duplicateId, $canonicalId, &$counts): void {
                foreach ($selections as $selection) {
                    $ids = json_decode((string) $selection->property_ids, true);
                    if (! is_array($ids) || ! in_array($duplicateId, array_map('intval', $ids), true)) {
                        continue;
                    }
                    $normalized = collect($ids)
                        ->map(fn ($id) => (int) $id === $duplicateId ? $canonicalId : (int) $id)
                        ->unique()
                        ->values()
                        ->all();
                    DB::table('selections')->where('id', $selection->id)->update([
                        'property_ids' => json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'updated_at' => now(),
                    ]);
                    $counts['selections']++;
                }
            });
        }

        return $counts;
    }

    private function publicationStatus(Property $property, bool $original = false): string
    {
        if (Schema::hasColumn('properties', 'publication_status')) {
            return (string) ($original ? $property->getOriginal('publication_status') : $property->publication_status);
        }

        $legacy = (string) ($original ? $property->getOriginal('moderation_status') : $property->moderation_status);

        return $legacy === Property::PUBLIC_MODERATION_STATUS ? self::PUBLICATION_PUBLISHED : self::PUBLICATION_PENDING;
    }

    private function workflowAvailable(): bool
    {
        return Schema::hasColumn('properties', 'publication_status')
            && Schema::hasTable('property_moderation_cases');
    }

    private function event(
        Property $property,
        ?PropertyModerationCase $case,
        string $type,
        ?User $actor,
        array $payload = [],
        bool $notify = true,
    ): void {
        if (! Schema::hasTable('property_moderation_events')) {
            return;
        }

        $request = app()->bound('request') ? request() : null;
        $previous = method_exists($property, 'getPrevious') ? $property->getPrevious() : [];
        $payload = array_merge([
            'old_publication_status' => $previous['publication_status'] ?? $property->publication_status ?? null,
            'new_publication_status' => $property->publication_status ?? null,
            'old_deal_status' => $previous['deal_status'] ?? $property->deal_status ?? null,
            'new_deal_status' => $property->deal_status ?? null,
            'old_price' => $previous['price'] ?? $property->price,
            'new_price' => $property->price,
            'old_discount_price' => $previous['discount_price'] ?? $property->discount_price,
            'new_discount_price' => $property->discount_price,
            'old_currency' => $previous['currency'] ?? $property->currency,
            'new_currency' => $property->currency,
            'publication_status' => $property->publication_status ?? null,
            'deal_status' => $property->deal_status ?? null,
            'approved_price' => $property->approved_price,
            'approved_discount_price' => $property->approved_discount_price,
            'approved_effective_price' => $property->approved_effective_price,
            'approved_currency' => $property->approved_currency,
            'proposed_price' => $property->price,
            'proposed_discount_price' => $property->discount_price,
            'proposed_currency' => $property->currency,
            'baseline_snapshot' => $case?->baseline_snapshot,
            'proposed_snapshot' => $case?->proposed_snapshot,
        ], $payload);
        PropertyModerationEvent::create([
            'property_id' => $property->id,
            'moderation_case_id' => $case?->id,
            'event_type' => $type,
            'actor_id' => $actor?->id,
            'actor_role' => $actor?->role?->slug,
            'payload' => $payload,
            'request_id' => $request?->headers->get('Idempotency-Key') ?: $request?->headers->get('X-Request-Id'),
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'created_at' => now(),
        ]);
        if ($notify) {
            app(PropertyModerationNotifier::class)->moderationEvent($property, $type, $actor, $case);
        }
    }

    private function trustEvent(PropertyModerationCase $case, User $actor, string $type, string $comment): void
    {
        if (! Schema::hasTable('employee_trust_events') || ! $case->submitted_by) {
            return;
        }

        $basePoints = (float) config('property-moderation.trust_points.'.$type, 0);
        $repeatCount = EmployeeTrustEvent::query()
            ->where('user_id', $case->submitted_by)
            ->where('type', $type)
            ->whereDoesntHave('reversal')
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->count();
        $repeatMultiplier = max(1.0, (float) config('property-moderation.trust_repeat_multiplier', 1.5));
        $multiplier = match (true) {
            $repeatCount === 0 => 1.0,
            $repeatCount === 1 => $repeatMultiplier,
            default => 2.0,
        };
        $points = $basePoints < 0 ? round($basePoints * $multiplier, 2) : $basePoints;

        EmployeeTrustEvent::create([
            'user_id' => $case->submitted_by,
            'property_id' => $case->property_id,
            'moderation_case_id' => $case->id,
            'type' => $type,
            'points_delta' => $points,
            'confirmed_by' => $actor->id,
            'confirmed_at' => now(),
            'comment' => $comment,
            'expires_at' => now()->addDays((int) config('property-moderation.trust_window_days', 90)),
        ]);
        $employee = User::query()->find($case->submitted_by);
        $property = Property::query()->find($case->property_id);
        if ($employee && $property && $points < 0) {
            app(PropertyModerationNotifier::class)->trustDecreased($property, $employee, $actor, $points);
        }
    }

    public function reopenListing(Property $property, User $actor, string $reason, int $expectedVersion): Property
    {
        abort_unless($this->access->canModerate($actor, $property), 403, 'Возврат доступен только РОП и выше в пределах их доступа.');
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) {
            throw \Illuminate\Validation\ValidationException::withMessages(['reason' => 'Укажите причину возврата (от 10 до 2000 символов).']);
        }

        return DB::transaction(function () use ($property, $actor, $reason, $expectedVersion): Property {
            [$actor, $locked] = app(\App\Services\GroupAccess\PropertyWriteLock::class)->acquire($actor, $property);
            abort_unless($this->access->canModerate($actor, $locked), 403);
            abort_if((int) $locked->moderation_version !== $expectedVersion, 409, 'MODERATION_VERSION_CONFLICT');
            abort_unless($locked->needsReopening(), 409, 'Объявление уже возвращено. Обновите карточку.');
            $responsible = User::query()->find($locked->agent_id ?? $locked->created_by);
            abort_unless($responsible && $responsible->status === User::STATUS_ACTIVE && ! $responsible->isDeletedAccount(),
                422, 'Перед возвратом объявления назначьте действующего ответственного.');
            abort_if($this->hasConfirmedDuplicate($locked), 409, 'Сначала отмените решение о подтверждённом дубле через модерацию.');
            abort_if($this->hasOpenBlockingCases($locked), 409,
                'Сначала завершите блокирующую модерацию объявления.');

            $dealFields = [
                'sold_at', 'sale_user_id', 'sale_agent_id', 'buyer_client_id', 'buyer_full_name', 'buyer_phone',
                'actual_sale_price', 'actual_sale_currency', 'company_commission_amount', 'company_commission_currency',
                'received_commission_amount', 'received_commission_currency', 'sale_commission_policy', 'sale_commission_participants',
                'rental_monthly_amount', 'rental_contract_amount', 'deal_fx_rate',
                'money_holder', 'money_received_at', 'contract_signed_at', 'deposit_amount', 'deposit_currency',
                'deposit_confirmed', 'rental_security_amount', 'deposit_received_at', 'deposit_taken_at', 'deposit_user_id', 'planned_contract_signed_at',
                'company_expected_income', 'company_expected_income_currency', 'status_comment',
            ];
            $before = $locked->getAttributes();
            $changes = [];
            $reset = [];
            foreach ($dealFields as $field) {
                if (array_key_exists($field, $before)) {
                    $reset[$field] = str_ends_with($field, '_currency') ? 'TJS' : null;
                    $changes[$field] = ['old' => $before[$field], 'new' => $reset[$field]];
                }
            }
            if (Schema::hasTable('property_agent_sales')) {
                $changes['sale_agents'] = ['old' => DB::table('property_agent_sales')->where('property_id', $locked->id)->get()->map(fn ($row) => (array) $row)->all(), 'new' => []];
                $locked->saleAgents()->detach();
            }
            // A legacy closed catalog status must not keep blocking public access.
            if (Schema::hasTable('property_statuses') && $locked->status()->whereIn('slug', Property::CLOSED_STATUS_SLUGS)->exists()) {
                $reset['status_id'] = null;
            }
            $locked->forceFill($reset);
            $duplicates = $this->duplicates->find($locked->getAttributes(), (int) $locked->id);
            $warnings = app(\App\Services\PropertyQualityService::class)->inspect($locked->getAttributes());
            $baseline = (array) $locked->approved_content_snapshot;
            $content = $this->contentSnapshot($locked);
            // A return cannot approve content/price edits made while archived.
            $contentChanged = $baseline === [];
            foreach (array_unique([...array_keys($baseline), ...array_keys($content)]) as $field) {
                if ($field !== 'status_id' && ($baseline[$field] ?? null) != ($content[$field] ?? null)) {
                    $contentChanged = true;
                }
            }
            $needsReview = DuplicatePublicationGuard::enforce() || $duplicates->isNotEmpty() || $warnings !== [] || $contentChanged || (float) $locked->price <= 0;
            $locked->forceFill([
                'agent_id' => $responsible->id,
                'deal_status' => 'available',
                'publication_status' => $needsReview ? self::PUBLICATION_PENDING : self::PUBLICATION_PUBLISHED,
                'moderation_status' => $needsReview ? 'pending' : Property::PUBLIC_MODERATION_STATUS,
                'listing_type' => 'regular',
                'moderation_version' => $expectedVersion + 1,
            ]);
            if (Schema::hasColumn('properties', 'listing_updated_at')) {
                $locked->listing_updated_at = now();
            }
            $locked->save();
            $this->suspendPromotions($locked, $actor);
            if ($duplicates->isNotEmpty()) {
                $case = $this->upsertOpenCase($locked, PropertyModerationCase::TYPE_DUPLICATE, $actor, $locked->approved_content_snapshot, $this->contentSnapshot($locked), ['reopened_duplicate_candidates']);
                $this->syncDuplicateCandidates($case, $duplicates);
            }
            if ($needsReview && ($warnings !== [] || $contentChanged || (float) $locked->price <= 0)) {
                $this->upsertOpenCase($locked, PropertyModerationCase::TYPE_INITIAL, $actor, $locked->approved_content_snapshot, $this->contentSnapshot($locked), ['reopened_listing_requires_review']);
            }
            foreach (['agent_id', 'deal_status', 'publication_status', 'moderation_status', 'listing_type', 'status_id', 'listing_updated_at'] as $field) {
                $changes[$field] = ['old' => $before[$field] ?? null, 'new' => $locked->getAttributes()[$field] ?? null];
            }
            \App\Models\PropertyLog::create([
                'property_id' => $locked->id, 'user_id' => $actor->id, 'action' => 'listing_reopened',
                'comment' => $reason, 'changes' => $changes,
            ]);
            $this->checkDuplicates($locked, $actor);
            $this->event($locked, null, 'listing_reopened', $actor, ['reason' => $reason, 'previous_deal' => $changes, 'requires_review' => $needsReview]);

            return $locked->fresh();
        }, 3);
    }
}
