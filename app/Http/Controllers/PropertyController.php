<?php

namespace App\Http\Controllers;

use App\Http\Requests\SavePropertyDealRequest;
use App\Models\Client;
use App\Models\Property;
use App\Models\PropertyLog;
use App\Models\PropertyModerationCase;
use App\Models\User;
use App\Services\Crm\ClientAttachService;
use App\Services\Crm\Matching\ClientPropertyMatcher;
use App\Services\PropertyBuildingType;
use App\Services\PropertyDuplicateService;
use App\Services\PropertyMapLocation;
use App\Services\PropertyModeration\PropertyModerationAccess;
use App\Services\PropertyModeration\PropertyModerationService;
use App\Services\PropertyPublicationVisibility;
use App\Services\PropertySearchArea;
use App\Services\PublicPropertyPresenter;
use App\Services\PropertyQualityService;
use App\Support\ClientAccess;
use App\Support\PropertyOfferSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\ImageManager;

class PropertyController extends Controller
{
    protected ImageManager $imageManager;

    protected ClientAccess $clientAccess;

    protected ClientAttachService $clientAttachService;

    protected ClientPropertyMatcher $clientPropertyMatcher;

    protected PropertyDuplicateService $propertyDuplicateService;

    protected PropertyQualityService $propertyQualityService;

    protected PropertyModerationService $moderation;

    protected PropertyModerationAccess $moderationAccess;

    protected PublicPropertyPresenter $publicProperties;

    public function __construct(
        PropertyDuplicateService $propertyDuplicateService,
        PropertyQualityService $propertyQualityService,
        PropertyModerationService $moderation,
        PropertyModerationAccess $moderationAccess,
        PublicPropertyPresenter $publicProperties,
    ) {
        $this->imageManager = new ImageManager(new Driver);
        $this->clientAccess = app(ClientAccess::class);
        $this->clientAttachService = app(ClientAttachService::class);
        $this->clientPropertyMatcher = app(ClientPropertyMatcher::class);
        $this->propertyDuplicateService = $propertyDuplicateService;
        $this->propertyQualityService = $propertyQualityService;
        $this->moderation = $moderation;
        $this->moderationAccess = $moderationAccess;
        $this->publicProperties = $publicProperties;
    }

    private function propertyDetailRelations(): array
    {
        $relations = [
            'type',
            'status',
            'location',
            'repairType',
            'photos',
            'creator',
            'contractType',
            'documentType',
            'developer',
            'heating',
            'parking',
            'buildingType',
            'ownerClient.type',
            'buyerClient.type',
            'depositUser',
            'saleUser',
        ];

        if ($this->supportsPropertyCoOwner()) {
            $relations[] = 'coOwner.role';
        }

        if ($this->supportsPropertyFeatures()) {
            $relations[] = 'features';
        }

        if ($this->supportsPropertyTags()) {
            $relations[] = 'tags';
        }

        if (Schema::hasTable('property_promotions')) {
            $relations[] = 'activePromotion';
        }

        return $relations;
    }

    private function supportsPropertyCoOwner(): bool
    {
        return Schema::hasColumn('properties', 'co_owner_user_id');
    }

    private function supportsPropertyFeatures(): bool
    {
        return Schema::hasTable('features') && Schema::hasTable('feature_property');
    }

    private function supportsPropertyTags(): bool
    {
        return Schema::hasTable('tags') && Schema::hasTable('property_tag');
    }

    private function propertyMutationRelations(): array
    {
        $relations = ['photos', 'contractType', 'documentType', 'ownerClient.type', 'buyerClient.type', 'coOwner.role'];

        if (Schema::hasTable('property_promotions')) {
            $relations[] = 'activePromotion';
        }

        if ($this->supportsPropertyFeatures()) {
            $relations[] = 'features';
        }

        if ($this->supportsPropertyTags()) {
            $relations[] = 'tags';
        }

        return $relations;
    }

    private function propertySearchRelations(): array
    {
        $relations = ['type', 'status', 'location', 'photos', 'creator', 'developer'];

        if (Schema::hasTable('property_promotions')) {
            $relations[] = 'activePromotion';
        }

        if ($this->supportsPropertyTags()) {
            $relations[] = 'tags';
        }

        return $relations;
    }

    private function propertyShowAuthUser(Request $request): ?User
    {
        if (\App\Support\ClientPresentation::enabled($request)) {
            return null;
        }
        $user = $request->user() ?? $request->user('sanctum');
        $user?->loadMissing('role');

        return $user && $user->status === User::STATUS_ACTIVE && ! $user->isDeletedAccount()
            ? $user
            : null;
    }

    private function canViewInternalPropertyList(?User $user): bool
    {
        if (! $user?->hasPermission('properties.list.internal')) {
            return false;
        }

        foreach (['all', 'public', 'own', 'group'] as $scope) {
            if ($user->hasPermission('properties.list.scope.'.$scope)) {
                return true;
            }
        }

        return false;
    }

    private function canAccessOwnerPrice(?User $user, Property $property): bool
    {
        return $user?->canAccessPropertyOwnerPrice($property) ?? false;
    }

    private function assertCanWriteOwnerPrice(User $user, array $attributes, Property $property): void
    {
        if (array_key_exists('owner_price', $attributes)) {
            abort_unless($this->canAccessOwnerPrice($user, $property), 403, 'Недостаточно прав для изменения цены собственника.');
        }
    }

    private function canViewInternalPropertyDetails(?User $user, Property $property, Request $request): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->moderationAccess->canEdit($user, $property)
            || $this->moderationAccess->canViewClosedProperty($user, $property)) {
            return true;
        }

        return $this->canViewPropertyWithinInternalList($user, $property, $request);
    }

    private function canViewPropertyWithinInternalList(?User $user, Property $property, Request $request): bool
    {
        if (! $this->canViewInternalPropertyList($user)) {
            return false;
        }

        return $this->scopePropertyList(
            Property::query()->whereKey($property->id),
            $user,
            $request
        )->exists();
    }

    private function crmAuthUser(): User
    {
        /** @var User|null $user */
        $user = auth()->user();

        abort_unless($user, 401, 'Unauthenticated.');

        $user->loadMissing('role');

        return $user;
    }

    private function authorizePropertyMutation(Property $property): User
    {
        /** @var User|null $user */
        $user = auth()->user();

        abort_unless($user, 401, 'Unauthenticated.');
        $user->loadMissing('role');
        app(\App\Support\RopGroupAccess::class)->ensureVisible($user, $property);

        if (! $this->moderationAccess->canEdit($user, $property)) {
            abort(403, 'Доступ запрещён');
        }

        return $user;
    }

    private function listingDateRefreshState(Property $property): array
    {
        $nextAvailableAt = null;

        if (Schema::hasTable('property_logs')) {
            $lastRefresh = PropertyLog::query()
                ->where('property_id', $property->id)
                ->whereIn('action', ['listing_date_refreshed', 'listing_reopened'])
                ->latest('created_at')
                ->first();

            if ($lastRefresh?->created_at) {
                $cooldownSeconds = max(
                    0,
                    (int) config('property-listing.date_refresh_cooldown_seconds', 86_400)
                );
                $nextAvailableAt = $lastRefresh->created_at->copy()->addSeconds($cooldownSeconds);
            }
        }

        $available = $this->moderation->isPublic($property)
            && ($nextAvailableAt === null || now()->greaterThanOrEqualTo($nextAvailableAt));

        return [
            'available' => $available,
            'next_available_at' => $available ? null : $nextAvailableAt?->toJSON(),
        ];
    }

    private function propertyCapabilities(?User $user, Property $property, ?array $refreshState = null): array
    {
        $workflow = $this->moderationAccess->capabilities($user, $property);
        $refreshState ??= $this->listingDateRefreshState($property);

        return array_merge($workflow, [
            'can_receive_advertising' => $user && \App\Services\AdvertisingAccess::receives($user, $property),
            'can_complete_rental' => $user && ! \App\Support\ClientPresentation::enabled()
                && $this->moderationAccess->canCompleteRental($user, $property),
            'can_adjust_sale_split' => $user && $this->moderationAccess->canAdjustSaleSplit($user, $property),
            'can_manage_listing_date' => $user && $this->moderationAccess->canRefreshListingDate($user, $property),
            'can_refresh_listing_date' => $user && $this->moderationAccess->canRefreshListingDate($user, $property) && $refreshState['available'],
            'can_view_contacts' => $user
                && $this->canViewInternalPropertyList($user)
                && $user->hasPermission('properties.contacts.view')
                && $this->canViewPropertyWithinInternalList($user, $property, request()),
            'can_view_history' => $user && $this->moderationAccess->canViewHistory($user, $property),
            'can_view_owner_price' => $this->canAccessOwnerPrice($user, $property)
                && $this->canViewInternalPropertyDetails($user, $property, request()),
            'can_moderate' => $workflow['can_moderate'],
            'can_manage_co_owner' => $workflow['can_manage_co_owner'],
        ]);
    }

    /**
     * An agent may accept a deposit or close a colleague's property from any
     * branch. For a sale, an agent can only set themselves as seller.
     * This does not grant general edit access to colleagues' properties.
     */
    private function authorizePropertyDealMutation(
        Property $property,
        string $moderationStatus,
        ?int $saleUserId = null
    ): User {
        /** @var User|null $user */
        $user = auth()->user();

        abort_unless($user, 401, 'Unauthenticated.');
        $user->loadMissing('role');
        abort_unless($this->moderationAccess->canManageDeal($user, $property), 403, 'MODERATION_PERMISSION_DENIED');

        if ($this->moderationAccess->canEdit($user, $property)) {
            return $user;
        }

        $isColleagueDealAction = $moderationStatus === 'deposit'
            || in_array($moderationStatus, ['sold', 'sold_by_owner', 'rented'], true);

        $canManageColleagueDeal = $isColleagueDealAction
            && $user->hasPermission('properties.deal.colleague')
            && (
                $moderationStatus === 'deposit'
                || $saleUserId === null
                || $saleUserId === (int) $user->id
            );

        abort_unless($canManageColleagueDeal, 403, 'Доступ запрещён');

        return $user;
    }

    private function canAssignDealUser(User $actor): bool
    {
        return $actor->hasPermission('properties.deal.assign_users');
    }

    /** Fields that belong exclusively to the deal DTO, not publication. */
    private function dealProtectedFieldExceptions(): array
    {
        return [
            'deal_status', 'status_comment', 'buyer_client_id', 'buyer_full_name',
            'has_deposit', 'rental_security_amount', 'buyer_phone', 'deposit_amount', 'deposit_currency', 'deposit_received_at',
            'deposit_taken_at', 'deposit_user_id', 'money_holder', 'money_received_at',
            'contract_signed_at', 'company_expected_income', 'company_expected_income_currency',
            'company_commission_amount', 'company_commission_currency', 'received_commission_amount', 'received_commission_currency', 'actual_sale_price',
            'rental_monthly_amount', 'rental_contract_amount', 'deal_fx_rate',
            'actual_sale_currency', 'planned_contract_signed_at', 'sale_user_id', 'agents', 'sold_at',
        ];
    }

    private function ensureDealAssignee(User $actor, int $id, string $field, Property $property, bool $participant = false): void
    {
        $user = User::query()->activeForSelection()
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->find($id);
        $active = $user && ! $user->isDeletedAccount();
        if (! $active) {
            $alreadyParticipates = $participant && DB::table('property_agent_sales')
                ->where('property_id', $property->id)->where('agent_id', $id)
                ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->first(['agent_id']);
            if (! $alreadyParticipates) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $field => 'Сотрудник больше недоступен для назначения. Выберите действующего сотрудника.',
                ]);
            }
        }
        if ($actor->usesAssignedGroupScope()) {
            app(\App\Support\RopGroupAccess::class)->ensureEmployee($actor, $id, $property->branch_group_id, $active);
        }
    }

    private function ensureDealAssignmentUsersInScope(User $actor, array $data, Property $property): void
    {
        $fields = [
            'deposit_user_id' => 'Недостаточно прав, чтобы указать сотрудника как принявшего депозит.',
            'sale_user_id' => 'Недостаточно прав, чтобы указать продавца сделки.',
        ];

        foreach ($fields as $field => $message) {
            if (empty($data[$field])) {
                continue;
            }

            if ((int) $property->{$field} === (int) $data[$field]) {
                continue;
            }

            abort_unless(
                $this->canAssignDealUser($actor),
                403,
                $message
            );

            $this->ensureDealAssignee($actor, (int) $data[$field], $field, $property);
        }

        foreach (($data['agents'] ?? []) as $index => $agent) {
            if (empty($agent['agent_id'])) {
                continue;
            }

            abort_unless(
                $this->canAssignDealUser($actor),
                403,
                'Недостаточно прав, чтобы добавить соисполнителя #'.($index + 1).'.'
            );

            $this->ensureDealAssignee($actor, (int) $agent['agent_id'], "agents.$index.agent_id", $property, participant: true);
        }
    }

    private function serializeResponsibleAgent(Property $property): ?array
    {
        $property->loadMissing('agent.role');
        if (! $property->agent) return null;

        // Only the public contact fields, never a full employee profile.
        return array_merge($property->agent->only(['id', 'name', 'phone', 'photo']), [
            'role' => $property->agent->role?->only(['name', 'slug']),
        ]);
    }

    private function addPublicBranchIds(Property $property, array $payload): array
    {
        $payload['branch_id'] = $this->resolvePropertyBranchId($property);
        $payload['branch_group_id'] = $this->resolvePropertyBranchGroupId($property);

        if (isset($payload['creator']) && is_array($payload['creator'])) {
            $payload['creator']['branch_id'] = $this->resolveUserBranchId(
                $property->created_by ?: ($payload['creator']['id'] ?? null),
                $property->relationLoaded('creator') ? $property->creator : null
            );
            $payload['creator']['branch_group_id'] = $this->resolveUserBranchGroupId(
                $property->created_by ?: ($payload['creator']['id'] ?? null),
                $property->relationLoaded('creator') ? $property->creator : null
            );
        }

        return $payload;
    }

    private function serializePropertyShow(Property $property, ?User $authUser): array
    {
        $includeAuthContacts = $authUser
            && $this->canViewPropertyWithinInternalList($authUser, $property, request())
            && $authUser->hasPermission('properties.contacts.view');

        if ($authUser) {
            $property->loadMissing(['externalAgent', 'externalPropertyRequest']);
        }

        if ($includeAuthContacts) {
            $property->makeVisible([
                'owner_client_id',
                'owner_name',
                'owner_phone',
                'buyer_client_id',
                'buyer_full_name',
                'buyer_phone',
            ]);
        }

        $payload = app(PropertyBuildingType::class)->present($property, $property->toArray());
        if ($this->canAccessOwnerPrice($authUser, $property)) {
            $payload['owner_price'] = $property->owner_price;
        }
        $payload['owner_call_control'] = app(\App\Services\Crm\OwnerCallService::class)->present($property, $authUser);
        $payload['responsible_agent'] = $this->serializeResponsibleAgent($property);
        $payload['branch_id'] = $this->resolvePropertyBranchId($property);
        $payload['branch_group_id'] = $this->resolvePropertyBranchGroupId($property);

        if (isset($payload['creator']) && is_array($payload['creator'])) {
            $payload['creator']['branch_id'] = $this->resolveUserBranchId(
                $property->created_by ?: ($payload['creator']['id'] ?? null),
                $property->relationLoaded('creator') ? $property->creator : null
            );
            $payload['creator']['branch_group_id'] = $this->resolveUserBranchGroupId(
                $property->created_by ?: ($payload['creator']['id'] ?? null),
                $property->relationLoaded('creator') ? $property->creator : null
            );
        }

        if ($includeAuthContacts) {
            $payload['ownerClient'] = $payload['owner_client'] ?? null;
            $payload['buyerClient'] = $payload['buyer_client'] ?? null;
        } else {
            foreach (['owner_client_id', 'owner_name', 'owner_phone', 'buyer_client_id', 'buyer_full_name', 'buyer_phone', 'owner_client', 'buyer_client', 'ownerClient', 'buyerClient', 'external_property_request'] as $field) {
                unset($payload[$field]);
            }
        }

        if ($authUser) {
            $payload['publication_visibility'] = app(PropertyPublicationVisibility::class)->forProperty($property);
            $payload['external_source'] = $property->external_agent_id ? [
                'source_type' => $property->source_type,
                'external_agent_id' => $property->external_agent_id,
                'external_agent_name' => $property->externalAgent?->name,
                'external_property_request_id' => $property->external_property_request_id,
                'external_property_request_status' => $property->externalPropertyRequest?->status,
                'external_property_request_display_status' => $property->externalPropertyRequest?->display_status,
                'submitted_at' => $property->externalPropertyRequest?->submitted_at?->toJSON(),
            ] : null;
            $refreshState = $this->listingDateRefreshState($property);
            $payload['capabilities'] = $this->propertyCapabilities($authUser, $property, $refreshState);
            if ($payload['capabilities']['can_complete_rental']) {
                $payload['rental_agents'] = $this->moderationAccess->rentalAgents($property)->orderBy('name')->toBase()->get(['id', 'name']);
                $payload['moderation_version'] = $property->moderation_version;
                $payload['company_commission_amount'] = $property->company_commission_amount;
                $payload['company_commission_currency'] = $property->company_commission_currency;
                $payload['sale_user_id'] = $property->sale_user_id;
            }
            if ($payload['capabilities']['can_adjust_sale_split'] && ! \App\Support\ClientPresentation::enabled()) {
                $payload += $property->only(['sale_commission_policy', 'received_commission_amount', 'received_commission_currency', 'deal_fx_rate']);
                $payload['sale_split_rows'] = app(\App\Services\SalePayoutAdjustments::class)->present($property);
                $payload['moderation_version'] = $property->moderation_version;
            }
            if ($payload['capabilities']['can_manage_deal']) {
                if (!\App\Support\ClientPresentation::enabled()) {
                    $payload['deposit_confirmed'] = $property->deposit_confirmed === null ? null : (bool) $property->deposit_confirmed;
                    $payload['rental_security_amount'] = $property->rental_security_amount;
                }
                $payload['moderation_version'] = $property->moderation_version;
                if ($includeAuthContacts) {
                    // A live relation hidden by group permissions is not a deleted buyer.
                    $payload['buyer_client_unavailable'] = $property->buyer_client_id !== null && $property->buyerClient === null;
                }
            }
            $payload['listing_date_refresh'] = $refreshState;
        }

        if ($authUser && (
            $this->moderationAccess->canEdit($authUser, $property)
            || $this->moderationAccess->canModerate($authUser, $property)
        )) {
            $payload = $this->withModerationWorkflow($property, $authUser, $payload);
        }

        return $payload;
    }

    public function moderationMutationPayload(Property $property, User $user): array
    {
        return $this->withModerationWorkflow($property->fresh(['moderationCases', 'promotions']), $user);
    }

    private function withModerationWorkflow(Property $property, User $user, ?array $payload = null): array
    {
        $payload ??= $property->toArray();
        if (\App\Support\ClientPresentation::enabled()) {
            unset($payload['moderation_cases'], $payload['open_moderation_cases'], $payload['duplicate_candidates'],
                $payload['duplicate_of_property_id'], $payload['duplicate_check'], $payload['duplicate_status']);
            return $payload;
        }
        if ($user->hasPermission('properties.list.internal')
            && ! \App\Support\ClientPresentation::enabled()
            && ($this->moderationAccess->canEdit($user, $property) || $this->moderationAccess->canModerate($user, $property))) {
            $payload['offer_source'] = $property->offer_source;
            $payload['internal_notes'] = $property->internal_notes;
        }
        if ($this->canAccessOwnerPrice($user, $property)) {
            $payload['owner_price'] = $property->owner_price;
        }
        if (! array_key_exists('building_type_source', $payload)) $payload = app(PropertyBuildingType::class)->present($property, $payload);
        $payload['publication_visibility'] ??= app(PropertyPublicationVisibility::class)->forProperty($property);
        if (! Schema::hasTable('property_moderation_cases')) {
            $payload['moderation_reasons'] = [];
            $payload['open_moderation_cases'] = [];
            $payload['price_review'] = null;
            $payload['capabilities'] = $this->propertyCapabilities($user, $property);

            return $payload;
        }

        $cases = $property->moderationCases()
            ->open()
            ->with(['parentCase', 'submitter.role', 'duplicateCandidates.candidateProperty.photos'])
            ->orderBy('submitted_at')
            ->get();
        $cases->each(function (PropertyModerationCase $case) use ($user): void {
            $blockedReason = $this->moderationAccess->decisionBlockReason($user, $case);
            $case->setAttribute('can_decide', $blockedReason === null);
            $case->setAttribute('blocked_reason', $blockedReason);
            if (!$this->moderationAccess->duplicateAdmin($user)) {
                $case->setRelation('duplicateCandidates',collect());
            }
        });
        $priceCase = $cases->firstWhere('type', PropertyModerationCase::TYPE_PRICE_INCREASE);
        $baseline = (array) ($priceCase?->baseline_snapshot ?? []);
        $proposed = (array) ($priceCase?->proposed_snapshot ?? []);
        $oldEffective = isset($baseline['effective_price']) ? (float) $baseline['effective_price'] : null;
        $newEffective = isset($proposed['effective_price']) ? (float) $proposed['effective_price'] : null;
        $difference = $oldEffective !== null && $newEffective !== null ? $newEffective - $oldEffective : null;

        $payload['duplicate_check'] = app(\App\Services\PropertyDuplicate\DuplicateStatus::class)->present($property, $user);
        $payload['moderation_reasons'] = $cases->pluck('reason_codes')->flatten()->filter()->unique()->values()->all();
        $payload['open_moderation_cases'] = $cases->toArray();
        $payload['price_review'] = $priceCase ? [
            'approved' => $baseline,
            'proposed' => $proposed,
            'absolute_difference' => $difference,
            'percent_difference' => $difference !== null && $oldEffective > 0
                ? round(($difference / $oldEffective) * 100, 2)
                : null,
            'submitted_by' => $priceCase->submitted_by,
            'submitted_at' => $priceCase->submitted_at?->toJSON(),
            'reason_codes' => $priceCase->reason_codes ?? [],
        ] : null;
        $payload['rejection_comment'] = $property->moderationCases()->where('status', PropertyModerationCase::STATUS_REJECTED)->latest('decided_at')->value('decision_comment');
        $payload['moderation_version'] = (int) $property->moderation_version;
        $payload['capabilities'] = $this->propertyCapabilities($user, $property);

        return $payload;
    }

    private function resolvePropertyBranchId(Property $property): ?int
    {
        $ownBranchId = $this->normalizeBranchId($property->getAttributes()['branch_id'] ?? null);

        if ($ownBranchId !== null) {
            return $ownBranchId;
        }

        return $this->resolveUserBranchId(
            $property->agent_id,
            $property->relationLoaded('agent') ? $property->agent : null
        )
            ?? $this->resolveUserBranchId(
                $property->created_by,
                $property->relationLoaded('creator') ? $property->creator : null
            )
            ?? $this->resolveUserBranchId(
                $property->relationLoaded('creator') ? $property->creator?->id : null,
                $property->relationLoaded('creator') ? $property->creator : null
            );
    }

    private function resolvePropertyBranchGroupId(Property $property): ?int
    {
        $ownBranchGroupId = $this->normalizeBranchId($property->getAttributes()['branch_group_id'] ?? null);

        if ($ownBranchGroupId !== null) {
            return $ownBranchGroupId;
        }

        return $this->resolveUserBranchGroupId(
            $property->agent_id,
            $property->relationLoaded('agent') ? $property->agent : null
        )
            ?? $this->resolveUserBranchGroupId(
                $property->created_by,
                $property->relationLoaded('creator') ? $property->creator : null
            )
            ?? $this->resolveUserBranchGroupId(
                $property->relationLoaded('creator') ? $property->creator?->id : null,
                $property->relationLoaded('creator') ? $property->creator : null
            );
    }

    private function resolveUserBranchId($userId, ?User $loadedUser = null): ?int
    {
        if ($loadedUser && (int) $loadedUser->id === (int) $userId) {
            $branchId = $this->normalizeBranchId($loadedUser->getAttributes()['branch_id'] ?? null);

            if ($branchId !== null) {
                return $branchId;
            }
        }

        if (empty($userId) || ! Schema::hasColumn('users', 'branch_id')) {
            return null;
        }

        return $this->normalizeBranchId(
            User::query()->whereKey($userId)->value('branch_id')
        );
    }

    private function resolveUserBranchGroupId($userId, ?User $loadedUser = null): ?int
    {
        if ($loadedUser && (int) $loadedUser->id === (int) $userId) {
            $branchGroupId = $this->normalizeBranchId($loadedUser->getAttributes()['branch_group_id'] ?? null);

            if ($branchGroupId !== null) {
                return $branchGroupId;
            }
        }

        if (empty($userId) || ! Schema::hasColumn('users', 'branch_group_id')) {
            return null;
        }

        return $this->normalizeBranchId(
            User::query()->whereKey($userId)->value('branch_group_id')
        );
    }

    private function normalizeBranchId($branchId): ?int
    {
        if ($branchId === null || $branchId === '') {
            return null;
        }

        return (int) $branchId;
    }

    private function normalizePropertyWriteGroup(User $user, array $data): array
    {
        if (! $user->hasPermission('properties.write.own_group')) {
            return $data;
        }

        if (empty($user->branch_group_id)) {
            abort(403, 'Доступ запрещён');
        }

        if (
            array_key_exists('branch_group_id', $data)
            && $data['branch_group_id'] !== null
            && $data['branch_group_id'] !== ''
            && (int) $data['branch_group_id'] !== (int) $user->branch_group_id
        ) {
            abort(403, 'Доступ запрещён');
        }

        if (Schema::hasColumn('properties', 'branch_group_id')) {
            $data['branch_group_id'] = $user->branch_group_id;
        }

        return $data;
    }

    private function syncClientContactKind(?Client $client, string $contactKind): void
    {
        if (! $client) {
            return;
        }

        $mergedContactKind = $client->mergedContactKindFor($contactKind);

        if ($mergedContactKind !== $client->contact_kind) {
            $client->update(['contact_kind' => $mergedContactKind]);
            $client->contact_kind = $mergedContactKind;
        }
    }

    private function syncPropertyClientSnapshots(array $data): array
    {
        if (! empty($data['owner_client_id'])) {
            $ownerClient = Client::query()->with('type')->lockForUpdate()->find($data['owner_client_id']);
            if ($ownerClient) {
                $this->syncClientContactKind($ownerClient, Client::CONTACT_KIND_SELLER);
                $data['owner_name'] = $ownerClient->full_name;
                $data['owner_phone'] = is_string($ownerClient->phone) ? \App\Support\InternationalPhone::clean($ownerClient->phone) : $ownerClient->phone;
                $data['is_business_owner'] = (bool) ($ownerClient->type?->is_business ?? false);
            }
        }

        if (! empty($data['buyer_client_id'])) {
            $buyerClient = Client::query()->with('type')->lockForUpdate()->find($data['buyer_client_id']);
            if ($buyerClient) {
                $this->syncClientContactKind($buyerClient, Client::CONTACT_KIND_BUYER);
                $data['buyer_full_name'] = $buyerClient->full_name;
                $data['buyer_phone'] = $buyerClient->phone;
            }
        }

        return $data;
    }

    private function ensureVisibleClientsForProperty(array $data, ?Property $property = null): void
    {
        $authUser = auth()->user();
        $currentProperty = null;

        if (! $authUser) {
            return;
        }

        if ($property?->exists) {
            $currentProperty = Property::query()
                ->select(['id', 'owner_client_id', 'buyer_client_id'])
                ->find($property->getKey());
        }

        $attachments = [];
        foreach (['owner_client_id', 'buyer_client_id'] as $field) {
            if (empty($data[$field])) {
                continue;
            }

            if ($currentProperty && (int) $currentProperty->{$field} === (int) $data[$field]) {
                continue;
            }

            $client = Client::query()->findOrFail($data[$field]);
            $attachContext = $property?->exists
                ? $this->clientAttachService->normalizedContext([
                    'context_type' => ClientAttachService::CONTEXT_PROPERTY,
                    'context_id' => $property->getKey(),
                    'property_relation' => $field === 'owner_client_id' ? 'owner' : 'buyer',
                ])
                : $this->clientAttachService->normalizedContext([
                    'context_type' => ClientAttachService::CONTEXT_CLIENT,
                ]);

            if ($this->clientAccess->visibleQuery($authUser)->whereKey($client->id)->exists()) {
                continue;
            }

            // Initial attachment may grant shared access; replacing an assigned
            // contact still requires visibility of the replacement.
            if (
                ! empty($currentProperty?->{$field})
                || ! $this->clientAttachService->canAttachClient($authUser, $client, $attachContext)
            ) {
                $this->clientAccess->ensureVisible($authUser, $client);
            }

            $attachments[] = [$client, $attachContext];
        }

        // Validate both relations before granting access to either contact.
        DB::transaction(function () use ($authUser, $attachments): void {
            foreach ($attachments as [$client, $attachContext]) {
                $this->clientAttachService->attach($authUser, $client, $attachContext);
            }
        });
    }

    // ==== Список (как у тебя), но на общих методах ====
    /**
     * GET /api/properties
     *
     * @queryParam document_type_ids array Multiple property document type IDs. Example: [1,3]
     * @queryParam document_type_id integer Single property document type ID. Example: 1
     * @queryParam construction_status string Filter by construction stage.
     * Allowed: under_construction, built, commissioned.
     * Example: commissioned
     */
    public function index(Request $request)
    {
        $this->validateListFilters($request);

        $compact = $request->boolean('compact');
        $actor = $this->propertyShowAuthUser($request);
        $publicCatalog = $request->boolean('public_catalog');
        $internal = ! $publicCatalog && $this->canViewInternalPropertyList($actor);
        $query = $publicCatalog
            ? Property::query()->with($compact ? $this->propertyCompactRelations() : $this->publicProperties->relations())->publicSearchable()
            : $this->baseQuery($request, $compact ? $this->propertyCompactRelations() : null);
        $this->applyFilters($query, $request);
        $this->applySorts($query, $request->input('sort'), $request->input('dir'));
        $perPage = (int) $request->input('per_page', 20);

        $page = $query->latest()->paginate($perPage);
        if ($internal) {
            $page->getCollection()->load('agent');
        } elseif ($compact) {
            $page->getCollection()->load('agent:id,name,photo');
        }
        $callControls = ($internal || $publicCatalog) ? app(\App\Services\Crm\OwnerCallService::class)->forProperties($page->getCollection(), $actor) : [];
        $badges = $internal ? app(\App\Services\PropertyDuplicate\DuplicateStatus::class)->badges($page->getCollection(), $actor) : [];
        $page->through(function (Property $property) use ($actor, $compact, $internal, $callControls, $badges): array {
            if (! $internal) {
                if (! $compact) {
                    $payload = $this->publicProperties->presentCard($property);
                    if ($callControls[$property->id]['can_record'] ?? false) {
                        $payload['owner_call_control'] = $callControls[$property->id];
                    }

                    return $payload;
                }

                $payload = $this->compactFeedProperty($property);
                if ($property->developer?->moderation_status !== 'approved') {
                    $payload['developer'] = null;
                }
                $payload['agent_id'] = $property->agent_id;
                $payload['responsible_agent'] = $property->agent?->only(['id', 'name', 'photo']);

                $payload = \App\Support\ClientPresentation::property($payload);
                if ($callControls[$property->id]['can_record'] ?? false) {
                    $payload['owner_call_control'] = $callControls[$property->id];
                }

                return $payload;
            }

            if ($actor->hasPermission('properties.contacts.view')) {
                $property->makeVisible([
                    'owner_client_id', 'owner_name', 'owner_phone',
                    'buyer_client_id', 'buyer_full_name', 'buyer_phone',
                ]);
            } else {
                $property->makeHidden([
                    'owner_client_id', 'owner_name', 'owner_phone',
                    'buyer_client_id', 'buyer_full_name', 'buyer_phone',
                ]);
                $property->unsetRelation('ownerClient');
                $property->unsetRelation('buyerClient');
            }

            $responsible = $property->agent?->only(['id', 'name', 'photo']);
            $property->unsetRelation('agent');
            $payload = $compact ? $this->compactFeedProperty($property) : $property->toArray();
            if ($this->canAccessOwnerPrice($actor, $property)) {
                $payload['owner_price'] = $property->owner_price;
            }
            $payload['agent_id'] = $property->agent_id;
            $payload['responsible_agent'] = $responsible;
            if (isset($badges[$property->id])) $payload['duplicate_status'] = $badges[$property->id];
            $payload['owner_call_control'] = $callControls[$property->id] ?? null;

            return $payload;
        });

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    /** Aggregate public room counts with the same access scope and filters as the list. */
    public function stats(Request $request)
    {
        $this->validateListFilters($request);
        $query = $this->baseQuery($request, []);
        $this->applyFilters($query, $request);

        // Aggregate in SQL without loading listings, photos, or owner relations.
        $groups = $query->reorder()->select(['rooms', 'apartment_type'])
            ->selectRaw('COUNT(*) as aggregate_count')
            ->groupBy('rooms', 'apartment_type')->toBase()->get();
        $counts = ['studio' => 0, '1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0, '6+' => 0];
        $total = 0;
        foreach ($groups as $group) {
            $count = (int) $group->aggregate_count;
            $total += $count;
            $rooms = is_numeric($group->rooms) ? (int) $group->rooms : null;
            if ($rooms === null && preg_match('/^(\d+)/u', (string) $group->apartment_type, $matches)) {
                $rooms = (int) $matches[1];
            }
            if ($rooms !== null && $rooms >= 0) {
                $bucket = $rooms === 0 ? 'studio' : ($rooms > 5 ? '6+' : (string) $rooms);
                $counts[$bucket] += $count;
            }
        }

        return response()->json(['total' => $total, 'room_counts' => $counts]);
    }

    /**
     * Count properties using the same filters and access scope as the list.
     * This deliberately uses SQL COUNT(*) and never eager-loads relations.
     *
     * @queryParam document_type_ids array Multiple property document type IDs. Example: [1,3]
     * @queryParam document_type_id integer Single property document type ID. Example: 1
     */
    public function count(Request $request)
    {
        $this->validateListFilters($request);

        $query = $this->baseQuery($request, []);
        $this->applyFilters($query, $request);

        return response()->json([
            'count' => $query->count(),
        ]);
    }

    /**
     * GET /api/my-properties
     *
     * @queryParam document_type_ids array Multiple property document type IDs. Example: [1,3]
     * @queryParam document_type_id integer Single property document type ID. Example: 1
     */
    public function myProperties(Request $request)
    {
        abort_unless($request->user()?->hasPermission('properties.list.internal'), 403, 'Нет права получать внутренний список объектов.');
        $this->validateListFilters($request);

        $query = $this->baseQueryMyProperties($request);
        // Intersect the event report's IDs with the normal internal list scope.
        if ($request->has('report_property_ids')) {
            $ids = $request->validate(['report_property_ids' => ['required', 'string', 'max:2000',
                'regex:/^[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,99}\z/']]);
            $query->whereIn('properties.id', explode(',', $ids['report_property_ids']));
        }
        $includeDuplicates = $request->input('moderation_status') === 'rejected'
            && $request->boolean('include_archived_duplicates')
            && $request->user()->hasPermission('properties.duplicates.view')
            && ! \App\Support\ClientPresentation::enabled()
            && Schema::hasColumn('properties', 'duplicate_of_property_id');
        $this->applyFilters($query, $request, $includeDuplicates);
        $this->applySorts($query, $request->input('sort'), $request->input('dir'));
        $perPage = (int) $request->input('per_page', 20);

        $summary = null;
        if ($request->user()?->hasPermission('properties.list.closed_only')) {
            $reportProperties = $this->baseQueryMyProperties($request)->withoutEagerLoads();
            $reportUsers = User::query()->activeForSelection()->select(['id', 'name', 'status', 'branch_id', 'branch_group_id'])->where(function ($users) use ($reportProperties) {
                $users->whereIn('id', (clone $reportProperties)->select('created_by'))
                    ->orWhereIn('id', (clone $reportProperties)->select('agent_id'));
                if (Schema::hasColumn('properties', 'sale_user_id')) $users->orWhereIn('id', (clone $reportProperties)->select('sale_user_id'));
            })->orderBy('name')->get();
            $summary = [
                'agents' => $reportUsers,
                'by_status' => (clone $query)->withoutEagerLoads()->reorder()->selectRaw('moderation_status, COUNT(*) as total')->groupBy('moderation_status')->get()->map->only(['moderation_status', 'total']),
                'by_currency' => (clone $query)->withoutEagerLoads()->reorder()->selectRaw('currency, SUM(price) as sum_price, AVG(price) as avg_price')->groupBy('currency')->get()->map->only(['currency', 'sum_price', 'avg_price']),
            ];
        }

        // A deterministic tie-breaker keeps page-by-page report exports stable.
        $publicationQuery = $request->boolean('include_publication_summary') ? clone $query : null;
        $result = $query->latest()->orderByDesc('properties.id')->paginate($perPage);
        if ($request->user()?->hasPermission('properties.reports.economics')) {
            app(\App\Services\PropertyReportStaff::class)->attach($result->getCollection());
        }

        if ($request->user()?->hasPermission('property_legal.view') && Schema::hasTable('property_legal_cases')) {
            $legalCases = DB::table('property_legal_cases')->leftJoin('users', 'users.id', '=', 'property_legal_cases.lawyer_id')
                ->whereIn('property_id', $result->getCollection()->pluck('id'))
                ->select('property_id', 'stage', 'notary_at', 'users.name as lawyer_name')->get()->keyBy('property_id');
            foreach ($result->getCollection() as $property) $property->setAttribute('legal_case', $legalCases->get($property->id));
        }
        if ($request->user()?->hasPermission('properties.reports.economics') && Schema::hasTable('property_deposit_custody')) {
            $custody = DB::table('property_deposit_custody')->whereIn('property_id', $result->getCollection()->pluck('id'))->get()->keyBy('property_id');
            foreach ($result->getCollection() as $property) if (($record = $custody->get($property->id)) && $record->currency === $property->deposit_currency) {
                $property->setAttribute('deposit_custody', ['allocations'=>json_decode($record->allocations,true),'comment'=>$record->comment]);
            }
        }
        $result->getCollection()->load(['agent', 'depositUser:id,name']);
        $visibility = app(PropertyPublicationVisibility::class)->forProperties($result->getCollection());
        $callControls = app(\App\Services\Crm\OwnerCallService::class)->forProperties($result->getCollection(), $request->user());
        $badges = app(\App\Services\PropertyDuplicate\DuplicateStatus::class)->badges($result->getCollection(), $request->user());
        $rejections = app(PropertyPublicationVisibility::class)->rejections($result->getCollection(), $request->user());
        $result->through(function (Property $property) use ($visibility, $request, $callControls, $badges, $rejections): array {
            $responsible = $property->agent?->only(['id', 'name', 'photo']);
            $property->unsetRelation('agent');
            $depositReceiver = $property->depositUser?->only(['id', 'name']);
            $property->unsetRelation('depositUser');
            $payload = $property->toArray();
            if ($this->canAccessOwnerPrice($request->user(), $property)) {
                $payload['owner_price'] = $property->owner_price;
            }
            if (isset($rejections[$property->id])) $payload['rejection'] = $rejections[$property->id];
            if (isset($badges[$property->id])) $payload['duplicate_status'] = $badges[$property->id];
            return [...$payload, 'responsible_agent' => $responsible,
                'report_deposit_receiver' => $depositReceiver,
                'owner_call_control' => $callControls[$property->id] ?? null,
                'publication_visibility' => $visibility[$property->id]];
        });

        $payload = $result->toArray();
        if ($summary !== null) $payload['security_summary'] = $summary;
        if ($publicationQuery !== null) {
            $counts = $publicationQuery->withoutEagerLoads()->reorder()->publicSearchable()
                ->select('properties.offer_type')->selectRaw('COUNT(*) as quantity')
                ->groupBy('properties.offer_type')->toBase()->pluck('quantity', 'offer_type');
            $published = $counts->sum();
            $payload['public_offers'] = ['sale' => (int) $counts->get('sale', 0), 'rent' => (int) $counts->get('rent', 0)];
            $payload['publication_summary'] = ['total' => $result->total(), 'published' => $published,
                'not_published' => max(0, $result->total() - $published)];
        }

        return response()->json($payload);
    }

    private function propertyListRelations(): array
    {
        $relations = [
            'type',
            'status',
            'location',
            'repairType',
            'photos',
            'creator',
            'heating',
            'parking',
            'ownerClient.type',
            'buyerClient.type',
        ];

        if (auth()->user()?->usesAssignedGroupScope()) {
            $relations[] = 'creator.role';
        }

        if (Schema::hasTable('contract_types')) {
            $relations[] = 'contractType';
        }

        if (Schema::hasTable('document_types') && Schema::hasColumn('properties', 'document_type_id')) {
            $relations[] = 'documentType';
        }

        if ($this->supportsPropertyCoOwner()) {
            $relations[] = 'coOwner.role';
        }

        if ($this->supportsPropertyFeatures()) {
            $relations[] = 'features';
        }

        if ($this->supportsPropertyTags()) {
            $relations[] = 'tags';
        }

        if (Schema::hasTable('property_promotions')) {
            $relations[] = 'activePromotion';
        }

        return $relations;
    }

    private function propertyCompactRelations(): array
    {
        $relations = ['type', 'status', 'location', 'repairType', 'photos', 'creator', 'heating', 'parking', 'developer'];

        if (Schema::hasTable('document_types') && Schema::hasColumn('properties', 'document_type_id')) {
            $relations[] = 'documentType';
        }

        return $relations;
    }

    private function compactFeedProperty(Property $property): array
    {
        $item = $property->only([
            'id', 'title', 'description', 'type_id', 'status_id', 'location_id', 'repair_type_id',
            'heating_type_id', 'parking_type_id', 'document_type_id', 'developer_id', 'created_by',
            'price', 'discount_price', 'currency', 'offer_type', 'rooms', 'total_area', 'land_size',
            'living_area', 'floor', 'total_floors', 'year_built', 'condition', 'construction_status',
            'bathroom_type',
            'apartment_type', 'has_garden', 'has_parking', 'is_mortgage_available', 'mortgage_availability_status', 'is_from_developer',
            'landmark', 'latitude', 'longitude', 'district', 'address', 'listing_type', 'views_count',
            'moderation_status', 'publication_expires_at', 'listed_at', 'created_at', 'updated_at',
        ]);
        foreach ([
            'type' => ['id', 'name', 'slug'],
            'status' => ['id', 'name', 'slug'],
            'location' => ['id', 'name', 'slug'],
            'repair_type' => ['id', 'name', 'slug'],
            'heating' => ['id', 'name', 'slug'],
            'parking' => ['id', 'name', 'slug'],
            'document_type' => ['id', 'name', 'slug'],
            'developer' => ['id', 'name', 'slug', 'logo'],
            'creator' => ['id', 'name', 'photo'],
        ] as $key => $fields) {
            $relationName = match ($key) {
                'repair_type' => 'repairType',
                'document_type' => 'documentType',
                default => $key,
            };
            $relation = $property->relationLoaded($relationName) ? $property->getRelation($relationName) : null;
            $item[$key] = $relation?->only($fields);
        }
        $item['photos'] = $property->photos
            ->map(fn ($photo): array => $photo->only(['id', 'file_path', 'path', 'url', 'type', 'is_main', 'position']))
            ->values()
            ->all();

        return $item;
    }

    private function baseQueryMyProperties(Request $request): Builder
    {
        $user = auth()->user();
        $query = Property::query()->with(array_merge($this->propertyListRelations(), ['saleAgents']));
        if ($user?->hasPermission('properties.list.closed_only')) {
            $query->whereIn('properties.moderation_status', config('security-property-control.report_statuses', []));
        }

        return $this->scopePropertyList($query, $user, $request);
    }

    private function baseQuery(Request $request, ?array $relations = null): Builder
    {
        $actor = $this->propertyShowAuthUser($request);
        $defaultRelations = $this->canViewInternalPropertyList($actor)
            ? $this->propertyListRelations()
            : $this->publicProperties->relations();
        $query = Property::query()->with($relations ?? $defaultRelations);

        $query = $this->scopePropertyList($query, $actor, $request);
        if ($actor
            && ! $this->canViewInternalPropertyList($actor)
            && ! $this->isGeneralReportRequest($request)) {
            $query->publicSearchable();
        }

        return $query;
    }

    private function scopePropertyList(Builder $query, ?User $user, Request $request): Builder
    {
        if (! $user) return $query->publicSearchable();
        if ($user->hasPermission('properties.list.deposit_only')) $query->where('properties.moderation_status', 'deposit');
        if ($user->usesAssignedGroupScope()) {
            $access = app(\App\Support\RopGroupAccess::class);
            $reportDeposit = $request->isMethod('GET') && $this->isGeneralReportRequest($request)
                && in_array($request->route()?->getActionName(), [self::class.'@index', self::class.'@count', self::class.'@myProperties'], true)
                && Schema::hasColumn('properties', 'deposit_user_id');
            $query->where(function (Builder $scope) use ($access, $user, $reportDeposit) {
                $scope->where(fn (Builder $own) => $access->scope($own, $user, 'properties.branch_group_id', 'properties.branch_id'));
                if ($reportDeposit) {
                    // A received deposit belongs in the supervisor's report even
                    // when the listing belongs to another group or branch.
                    // This read-only exception never applies to detail/mutation routes.
                    $scope->orWhere(fn (Builder $deposit) => $deposit->where('properties.moderation_status', 'deposit')
                        ->whereIn('properties.deposit_user_id', $access->scope(User::query(), $user, 'users.branch_group_id', 'users.branch_id')->select('users.id')));
                }
            });
        }
        if ($user->hasPermission('properties.list.scope.all')) return $query;
        if ($user->hasPermission('properties.list.scope.public')) return $query->publicSearchable();

        if ($user->hasPermission('properties.list.scope.own')) {
            $query->where(function (Builder $ownerQuery) use ($user) {
                $ownerQuery->where('created_by', $user->id)
                    ->orWhere('agent_id', $user->id);
                if ($this->supportsPropertyCoOwner()) $ownerQuery->orWhere('co_owner_user_id', $user->id);
            });
        } elseif ($user->hasPermission('properties.list.scope.group')) {
            $this->applyBranchGroupFilter($query, $user->branch_group_id ? [$user->branch_group_id] : []);
        } else {
            return $query->whereRaw('1 = 0');
        }
        if (! $request->filled('moderation_status') && ! $this->isGeneralReportRequest($request)) {
            $query->where('moderation_status', '!=', 'deleted');
        }

        return $query;
    }

    public function top50(Request $request, \App\Services\PropertyTop50 $feed)
    {
        $actor = $request->user();
        abort_unless($this->canViewInternalPropertyList($actor)
            && ($actor->hasPermission('properties.site.all') || $actor->hasPermission('properties.site.own'))
            && ! $actor->hasPermission('properties.list.closed_only'), 403);

        return response()->json($feed->build($request))
            ->header('Cache-Control', 'private, no-store');
    }

    /** Compact internal search: reuse the same record scopes and field permissions as the existing lists. */
    public function workspaceSearch(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor, 401);
        $v = $request->validate(['q' => 'required|string|min:2|max:120']);
        $term = trim($v['q']);
        $properties = collect();
        if ($this->canViewInternalPropertyList($actor)) {
            $query = $this->baseQuery($request, []);
            $this->applyPropertySearchText($query, $term, $this->canSearchPropertyCrmFields($actor));
            $properties = $query->latest('properties.id')->limit(6)->get()->map(fn ($p) => [
                'id' => $p->id, 'label' => $p->title ?: ('Объект №'.$p->id), 'href' => '/apartment/'.$p->id,
            ]);
        }
        $clients = collect();
        if ($actor->hasPermission('clients.view')) {
            $query = app(\App\Support\ClientAccess::class)->visibleQuery($actor);
            $query->where(function ($q) use ($term) {
                $q->where('full_name', 'like', '%'.$term.'%')->orWhere('phone', 'like', '%'.$term.'%');
                if (ctype_digit($term)) $q->orWhere('clients.id', (int) $term);
            });
            $clients = $query->latest('clients.id')->limit(6)->get()->map(fn ($c) => [
                'id' => $c->id, 'label' => $c->full_name, 'href' => '/profile/clients/'.$c->id,
            ]);
        }
        return response()->json(['properties' => $properties, 'clients' => $clients])->header('Cache-Control', 'private, no-store');
    }

    public function search(Request $request)
    {
        $validated = $request->validate([
            'q' => ['sometimes', 'nullable', 'string'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'deal_type' => ['sometimes', 'nullable', Rule::in(['sale', 'rent'])],
            'property_type_id' => ['sometimes', 'nullable', 'integer'],
            'status_id' => ['sometimes', 'nullable', 'integer'],
            'location_id' => ['sometimes', 'nullable', 'integer'],
            'district' => ['sometimes', 'nullable', 'string'],
            'price_from' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'price_to' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'nullable', Rule::in(['TJS', 'USD'])],
            'rooms_from' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'rooms_to' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'area_from' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'area_to' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'document_type_id' => ['sometimes', 'nullable', 'integer', 'exists:document_types,id'],
            'document_type_ids' => ['sometimes', 'nullable', 'array'],
            'document_type_ids.*' => ['integer', 'distinct', 'exists:document_types,id'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer', 'distinct', 'exists:tags,id'],
            'sort' => ['sometimes', 'nullable', Rule::in(['relevance', 'newest', 'price_asc', 'price_desc'])],
        ]);

        $this->validateRangeOrder($validated, [
            ['price_from', 'price_to'],
            ['rooms_from', 'rooms_to'],
            ['area_from', 'area_to'],
        ]);

        $q = trim((string) ($validated['q'] ?? ''));

        if ($q !== '' && mb_strlen($q, 'UTF-8') < 2 && ! ctype_digit($q)) {
            return response()->json([
                'message' => 'Минимум 2 символа для поиска',
            ], 422);
        }

        $authUser = $this->propertyShowAuthUser($request);
        $canSearchCrmFields = $this->canSearchPropertyCrmFields($authUser);
        $sort = $validated['sort'] ?? 'relevance';
        $perPage = min((int) ($validated['per_page'] ?? 20), 50);

        $query = $this->baseQuery($request, $this->propertySearchRelations())
            ->publicSearchable();

        $this->applyPropertySearchFilters($query, $validated);

        if ($q !== '') {
            $this->applyPropertySearchText($query, $q, $canSearchCrmFields);
        }

        $query->select('properties.*');
        $this->applyPropertySearchSort($query, $sort, $q, $canSearchCrmFields);

        try {
            $paginator = $query->paginate($perPage);
        } catch (QueryException $e) {
            Log::warning('Property search relevance query failed, retrying with safe fallback.', [
                'query' => $q,
                'sort' => $sort,
                'error' => $e->getMessage(),
            ]);

            $query = $this->baseQuery($request, $this->propertySearchRelations())
                ->publicSearchable();

            $this->applyPropertySearchFilters($query, $validated);
            $this->applyPropertySearchSafeFallback($query, $q);
            $query->select('properties.*')
                ->orderByDesc('properties.created_at')
                ->orderByDesc('properties.id');

            $paginator = $query->paginate($perPage);
        }

        return response()->json([
            'data' => $paginator->getCollection()
                ->map(fn (Property $property) => $this->serializePropertySearchResult($property))
                ->values(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }

    private function canSearchPropertyCrmFields(?User $user): bool
    {
        return $this->canViewInternalPropertyList($user)
            && $user->hasPermission('properties.search.owner');
    }

    private function applyPropertySearchFilters(Builder $query, array $filters): void
    {
        $map = [
            'deal_type' => 'offer_type',
            'property_type_id' => 'type_id',
            'status_id' => 'status_id',
            'location_id' => 'location_id',
            'district' => 'district',
            'currency' => 'currency',
        ];

        foreach ($map as $param => $column) {
            if (array_key_exists($param, $filters) && $filters[$param] !== null && $filters[$param] !== '') {
                $query->where($column, $filters[$param]);
            }
        }

        if (! empty($filters['document_type_ids'])) {
            $query->whereIn(
                'document_type_id',
                array_values(array_unique(array_map('intval', $filters['document_type_ids'])))
            );
        } elseif (! empty($filters['document_type_id'])) {
            $query->where('document_type_id', (int) $filters['document_type_id']);
        }

        foreach ([
            'rooms_from' => ['rooms', '>='],
            'rooms_to' => ['rooms', '<='],
            'area_from' => ['total_area', '>='],
            'area_to' => ['total_area', '<='],
        ] as $param => [$column, $operator]) {
            if (array_key_exists($param, $filters) && $filters[$param] !== null && $filters[$param] !== '') {
                $query->where($column, $operator, $filters[$param]);
            }
        }

        $hasPriceRange = isset($filters['price_from']) || isset($filters['price_to']);
        if ($hasPriceRange) {
            if (empty($filters['currency'])) {
                $query->where('currency', 'TJS');
            }

            $this->applyEffectivePriceRange(
                $query,
                $filters['price_from'] ?? null,
                $filters['price_to'] ?? null
            );
        }

        if (
            $this->supportsPropertyTags()
            && ! empty($filters['tag_ids'])
        ) {
            $tagIds = array_values(array_unique(array_map('intval', $filters['tag_ids'])));

            $query->whereHas('tags', fn (Builder $tagQuery) => $tagQuery->whereIn('tags.id', $tagIds));
        }
    }

    private function applyPropertySearchText(Builder $query, string $term, bool $includeCrmFields): void
    {
        $like = '%'.$this->escapeLikeTerm(mb_strtolower($term, 'UTF-8')).'%';
        $isNumericId = ctype_digit($term);
        $roomCount = $this->extractRoomSearchHint($term);

        $query->where(function (Builder $searchQuery) use ($term, $like, $isNumericId, $includeCrmFields, $roomCount) {
            if ($isNumericId) {
                $searchQuery->orWhere('properties.id', (int) $term);
            }

            if ($roomCount !== null && Schema::hasColumn('properties', 'rooms')) {
                $searchQuery->orWhere('properties.rooms', $roomCount);
            }

            foreach ($this->propertySearchTextColumns() as $column) {
                $searchQuery->orWhereRaw("LOWER(properties.{$column}) LIKE ? ESCAPE '!'", [$like]);
            }

            if ($includeCrmFields) {
                foreach ($this->propertySearchCrmColumns() as $column) {
                    $searchQuery->orWhereRaw("LOWER(properties.{$column}) LIKE ? ESCAPE '!'", [$like]);
                }
            }

            $searchQuery
                ->orWhereHas('developer', fn (Builder $developerQuery) => $developerQuery
                    ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like]))
                ->orWhereHas('location', fn (Builder $locationQuery) => $locationQuery
                    ->whereRaw("LOWER(city) LIKE ? ESCAPE '!'", [$like]))
                ->orWhereHas('type', fn (Builder $typeQuery) => $typeQuery
                    ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(slug) LIKE ? ESCAPE '!'", [$like]))
                ->orWhereHas('status', fn (Builder $statusQuery) => $statusQuery
                    ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(slug) LIKE ? ESCAPE '!'", [$like]));

            if ($this->supportsPropertyTags()) {
                $searchQuery->orWhereHas('tags', fn (Builder $tagQuery) => $tagQuery
                    ->whereRaw("LOWER(tags.name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(tags.slug) LIKE ? ESCAPE '!'", [$like]));
            }
        });
    }

    private function applyPropertySearchSort(Builder $query, string $sort, string $term, bool $includeCrmFields): void
    {
        if ($sort === 'newest' || ($sort === 'relevance' && $term === '')) {
            $query->orderByDesc('properties.created_at')->orderByDesc('properties.id');

            return;
        }

        if ($sort === 'price_asc') {
            $query->orderByRaw($this->effectivePriceSql('properties').' ASC')
                ->orderByDesc('properties.created_at');

            return;
        }

        if ($sort === 'price_desc') {
            $query->orderByRaw($this->effectivePriceSql('properties').' DESC')
                ->orderByDesc('properties.created_at');

            return;
        }

        $lowerTerm = mb_strtolower($term, 'UTF-8');
        $like = '%'.$this->escapeLikeTerm($lowerTerm).'%';
        $cases = ['WHEN properties.id = ? THEN 1000'];
        $bindings = [ctype_digit($term) ? (int) $term : 0];

        if (Schema::hasColumn('properties', 'title')) {
            $cases[] = 'WHEN LOWER(properties.title) = ? THEN 800';
            $bindings[] = $lowerTerm;
            $cases[] = "WHEN LOWER(properties.title) LIKE ? ESCAPE '!' THEN 700";
            $bindings[] = $like;
        }

        foreach ([
            'address' => 600,
            'district' => 550,
            'description' => 350,
        ] as $column => $score) {
            if (Schema::hasColumn('properties', $column)) {
                $cases[] = "WHEN LOWER(properties.{$column}) LIKE ? ESCAPE '!' THEN {$score}";
                $bindings[] = $like;
            }
        }

        if ($includeCrmFields) {
            foreach ($this->propertySearchCrmColumns() as $column) {
                $cases[] = "WHEN LOWER(properties.{$column}) LIKE ? ESCAPE '!' THEN 240";
                $bindings[] = $like;
            }
        }

        if ($this->supportsPropertyTags()) {
            $cases[] = "WHEN EXISTS (
                SELECT 1
                FROM property_tag
                INNER JOIN tags ON tags.id = property_tag.tag_id
                WHERE property_tag.property_id = properties.id
                  AND (LOWER(tags.name) LIKE ? ESCAPE '!' OR LOWER(tags.slug) LIKE ? ESCAPE '!')
            ) THEN 500";
            $bindings[] = $like;
            $bindings[] = $like;
        }

        $caseSql = implode("\n", $cases);

        $query
            ->orderByRaw("
                CASE
                    {$caseSql}
                    ELSE 100
                END DESC
            ", $bindings)
            ->orderByDesc('properties.created_at')
            ->orderByDesc('properties.id');
    }

    private function applyPropertySearchSafeFallback(Builder $query, string $term): void
    {
        $term = trim($term);

        if ($term === '') {
            return;
        }

        $roomCount = $this->extractRoomSearchHint($term);
        $isNumericId = ctype_digit($term);

        if (! $isNumericId && $roomCount === null) {
            return;
        }

        $query->where(function (Builder $fallbackQuery) use ($term, $roomCount, $isNumericId) {
            if ($isNumericId) {
                $fallbackQuery->orWhere('properties.id', (int) $term);
            }

            if ($roomCount !== null && Schema::hasColumn('properties', 'rooms')) {
                $fallbackQuery->orWhere('properties.rooms', $roomCount);
            }
        });
    }

    private function propertySearchTextColumns(): array
    {
        return array_values(array_filter(
            ['title', 'description', 'address', 'district', 'landmark'],
            static fn (string $column): bool => Schema::hasColumn('properties', $column)
        ));
    }

    private function propertySearchCrmColumns(): array
    {
        return array_values(array_filter(
            ['owner_name', 'owner_phone'],
            static fn (string $column): bool => Schema::hasColumn('properties', $column)
        ));
    }

    private function extractRoomSearchHint(string $term): ?int
    {
        $normalized = mb_strtolower(trim($term), 'UTF-8');

        if (preg_match('/\b([1-9])\s*[- ]?\s*(комн|комнат|room|rooms|кк|к)\b/u', $normalized, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private function escapeLikeTerm(string $term): string
    {
        // An explicit non-backslash escape works in both MySQL SQL modes and SQLite.
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    private function serializePropertySearchResult(Property $property): array
    {
        return \App\Support\ClientPresentation::property([
            'id' => (int) $property->id,
            'title' => $property->title,
            'price' => $this->normalizeRawNumber($property->price),
            'discount_price' => $this->normalizeRawNumber($property->discount_price),
            'currency' => $property->currency,
            'address' => $property->address,
            'district' => $property->district,
            'instagram_link' => $property->instagram_link,
            'location' => $property->location ? [
                'id' => (int) $property->location->id,
                'name' => $property->location->name,
            ] : null,
            'type' => $property->type?->slug ?? $property->type?->name,
            'status' => $property->status?->slug ?? $property->status?->name,
            'tags' => $property->relationLoaded('tags')
                ? $property->tags->map(fn ($tag) => [
                    'id' => (int) $tag->id,
                    'name' => $tag->name,
                    'slug' => $tag->slug,
                    'color' => $tag->color,
                ])->values()
                : [],
            'photos' => $property->photos
                ->map(fn ($photo) => [
                    'id' => (int) $photo->id,
                    'url' => $photo->file_path ? asset('storage/'.ltrim($photo->file_path, '/')) : null,
                ])
                ->values(),
            'creator' => $property->creator ? [
                'id' => (int) $property->creator->id,
                'name' => $property->creator->name,
                'phone' => $property->creator->phone,
            ] : null,
            'created_at' => $property->created_at?->toJSON(),
            'listing_updated_at' => $property->listing_updated_at?->toJSON(),
            'public_price_badge' => $property->publicPriceBadge(),
        ]);
    }

    // ==== Карта: bbox + zoom + кластеризация/точки ====
    /**
     * GET /api/properties/map
     *
     * @queryParam document_type_ids array Multiple property document type IDs. Example: [1,3]
     * @queryParam document_type_id integer Single property document type ID. Example: 1
     * @queryParam construction_status string Filter by construction stage.
     * Allowed: under_construction, built, commissioned.
     * Example: built
     */
    public function map(Request $request)
    {
        $this->validateListFilters($request);

        // bbox: south,west,north,east
        $bboxRaw = $request->query('bbox', '');
        $parts = array_map('trim', explode(',', $bboxRaw));
        if (count($parts) !== 4) {
            return response()->json(['error' => 'Invalid bbox. Expected south,west,north,east'], 400);
        }
        [$south, $west, $north, $east] = array_map('floatval', $parts);

        // Нормализация (на случай перепутанных значений)
        if ($south > $north) {
            [$south, $north] = [$north, $south];
        }
        if ($west > $east) {
            [$west, $east] = [$east, $west];
        }

        $zoom = (int) $request->query('zoom', 12);
        $zoom = max(1, min(22, $zoom));

        // Always query current visibility, including moderation blockers and promotion expiry.
        return (function () use ($request, $south, $west, $north, $east, $zoom) {
            $query = $this->baseQuery($request);

            // Ограничение по bbox (полям latitude/longitude)
            $query->whereBetween('latitude', [$south, $north])
                ->whereBetween('longitude', [$west, $east]);

            // Применяем те же фильтры, что и в списке
            $this->applyFilters($query, $request);

            // Safety cap (не отдавать десятки тысяч)
            $limit = 5000;

            // Низкие зумы: грубая кластеризация "по сетке"
            if ($zoom <= 11) {
                $cell = 0.02; // шаг сетки ~2 км (подберите под город)
                $effectivePriceSql = $this->effectivePriceSql();
                $buckets = $query
                    ->selectRaw("
                        FLOOR(latitude  / {$cell}) as gx,
                        FLOOR(longitude / {$cell}) as gy,
                        COUNT(*) as cnt,
                        MIN(properties.id) as member_id,
                        MIN({$effectivePriceSql}) as min_price,
                        COUNT(DISTINCT currency) as currency_count,
                        MIN(currency) as currency_single,
                        AVG(latitude)  as lat_avg,
                        AVG(longitude) as lng_avg
                    ")
                    ->groupBy('gx', 'gy')
                    ->limit($limit);

                if (PropertySearchArea::isPolygon($request->input('area'))) {
                    // The mean of points in a concave area can lie outside the contour.
                    $rows = $query->getConnection()->query()->fromSub($buckets, 'buckets')
                        ->join('properties as anchor', 'anchor.id', '=', 'buckets.member_id')
                        ->select('buckets.*', 'anchor.latitude as anchor_lat', 'anchor.longitude as anchor_lng')
                        ->get();
                } else {
                    $rows = $buckets->get();
                }

                $features = $rows->map(function ($r) {
                    $minPrice = $this->normalizeRawNumber($r->min_price);
                    $currency = ((int) $r->currency_count === 1) ? ($r->currency_single ?: null) : null;
                    $priceFromLabel = $minPrice !== null ? 'от '.$this->formatCompactPrice($minPrice) : null;

                    return [
                        'type' => 'Feature',
                        'geometry' => [
                            'type' => 'Point',
                            // ВНИМАНИЕ: проверь порядок в вашей карте. Для Yandex чаще [lat, lng]
                            'coordinates' => [\App\Support\ClientPresentation::coordinate($r->anchor_lat ?? $r->lat_avg), \App\Support\ClientPresentation::coordinate($r->anchor_lng ?? $r->lng_avg)],
                        ],
                        'properties' => [
                            'cluster' => true,
                            'point_count' => (int) $r->cnt,
                            ...((int) $r->cnt === 1 ? ['member_ids' => [(int) $r->member_id]] : []),
                            'min_price' => $minPrice,
                            'currency' => $currency,
                            'price_from_label' => $priceFromLabel,
                        ],
                    ];
                })->values();

                return response()->json([
                    'type' => 'FeatureCollection',
                    'features' => $features,
                ]);
            }

            // Высокие зумы: отдаём точки
            $points = $query
                ->select(['id', 'title', 'price', 'discount_price', 'currency', 'latitude', 'longitude'])
                ->limit($limit)
                ->get();

            $features = $points->map(function ($p) {
                $price = $this->normalizeRawNumber($p->price);
                $discountPrice = $this->normalizeRawNumber($p->discount_price);

                return [
                    'type' => 'Feature',
                    'geometry' => [
                        'type' => 'Point',
                        'coordinates' => [\App\Support\ClientPresentation::coordinate($p->latitude), \App\Support\ClientPresentation::coordinate($p->longitude)],
                    ],
                    'properties' => [
                        'id' => (int) $p->id,
                        'title' => (string) $p->title,
                        'price' => $price,
                        'discount_price' => $discountPrice,
                        'currency' => $p->currency ?: null,
                        'price_label' => $price !== null ? $this->formatCompactPrice($price) : null,
                        'discount_price_label' => $discountPrice !== null ? $this->formatCompactPrice($discountPrice) : null,
                    ],
                ];
            })->values();

            return response()->json([
                'type' => 'FeatureCollection',
                'features' => $features,
            ]);
        })();
    }

    private function normalizeRawNumber($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (! is_numeric($value)) {
            return $value;
        }

        $numeric = (float) $value;
        if (fmod($numeric, 1.0) === 0.0) {
            return (int) $numeric;
        }

        return $numeric;
    }

    private function formatCompactPrice($price): ?string
    {
        if ($price === null || $price === '' || ! is_numeric($price)) {
            return null;
        }

        $value = (float) $price;
        $abs = abs($value);

        if ($abs >= 1000000000) {
            return $this->formatWithUnit($value / 1000000000, 'млрд');
        }

        if ($abs >= 1000000) {
            return $this->formatWithUnit($value / 1000000, 'млн');
        }

        if ($abs >= 1000) {
            return $this->formatWithUnit($value / 1000, 'к');
        }

        if (fmod($value, 1.0) === 0.0) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function formatWithUnit(float $value, string $unit): string
    {
        $rounded = round($value, 1);

        if (fmod($rounded, 1.0) === 0.0) {
            $formatted = (string) (int) $rounded;
        } else {
            $formatted = rtrim(rtrim(number_format($rounded, 1, '.', ''), '0'), '.');
        }

        if ($unit === 'к') {
            return "{$formatted}{$unit}";
        }

        return "{$formatted} {$unit}";
    }

    private function isGeneralReportRequest(Request $request): bool
    {
        return ($request->boolean('report_context') || $request->filled('report_employee_id'))
            && $request->user()?->hasPermission('property_reports.view')
            && collect(['all', 'branch', 'group'])->contains(fn ($scope) => $request->user()->hasPermission('property_reports.scope.'.$scope));
    }

    // ==== Единая фильтрация для списка и карты ====
    private function applyFilters(Builder $query, Request $request, bool $includeDuplicates = false): void
    {
        if ($request->has('owner_phone')) {
            abort_unless(
                $this->canSearchPropertyCrmFields($this->propertyShowAuthUser($request)),
                403,
                'Доступ к поиску по телефону владельца запрещён.'
            );
        }

        if ($this->isGeneralReportRequest($request)) {
            $query->whereIn('properties.id', app(\App\Services\PropertyReportQuery::class)->inventory($request)->select('properties.id'));
            return;
        }

        if ($request->filled('area')) {
            PropertySearchArea::apply($query, $request->input('area'));
        }

        $toArray = function ($value) {
            if ($value === null || $value === '') {
                return [];
            }
            if (is_array($value)) {
                return array_values(array_filter($value, fn ($v) => $v !== '' && $v !== null));
            }

            return array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
        };

        // Match current responsibility, just like employee record counts. Keep
        // created_by and agent_id filters available for explicit historical queries.
        $responsibleIds = $toArray($request->input('responsible_user_id'));
        if ($responsibleIds !== []) {
            $query->where(function (Builder $owner) use ($responsibleIds, $request) {
                $owner->whereIn('properties.agent_id', $responsibleIds)
                    ->orWhere(fn (Builder $unassigned) => $unassigned
                        ->whereNull('properties.agent_id')->whereIn('properties.created_by', $responsibleIds));
                if ($request->boolean('include_co_owned') && $this->supportsPropertyCoOwner()) {
                    $owner->orWhereIn('properties.co_owner_user_id', $responsibleIds);
                }
            });
        }

        // Report drilldowns follow the same attribution as the report totals:
        // deposit receiver for deposits, primary seller for closed inventory, otherwise creator.
        $reportEmployeeIds = array_values(array_filter(array_map('intval', $toArray($request->input('report_employee_id'))), fn ($id) => $id > 0));
        $reportContext = $request->boolean('report_context') || $reportEmployeeIds !== [];
        $reportOwnerExpression = null;
        if ($reportContext) {
            $reportOwnerExpression = app(\App\Services\PropertyReportQuery::class)->ownerExpression();
            if ($reportEmployeeIds !== []) {
                $query->whereIn(DB::raw($reportOwnerExpression), $reportEmployeeIds);
            }
        }

        if ($this->supportsPropertyTags()) {
            $rawTags = $request->input('tag_ids', $request->input('tags'));
            $tagIds = array_values(array_unique(array_filter(array_map('intval', $toArray($rawTags)))));

            if (! empty($tagIds)) {
                $query->whereHas('tags', fn (Builder $tagQuery) => $tagQuery->whereIn('tags.id', $tagIds));
            }
        }

        if ($request->filled('branch_id')) {
            $branchIds = array_values(array_filter(
                array_map('intval', $toArray($request->input('branch_id')))
            ));

            if (! empty($branchIds)) {
                if ($reportContext) {
                    // This refines the already authorized record query; mandatory
                    // own/group/public access in scopePropertyList is unchanged.
                    $query->whereIn(DB::raw($reportOwnerExpression), User::query()
                        ->tap(fn ($users) => \App\Support\BranchVisibility::records($users))
                        ->whereIn('branch_id', $branchIds)->select('id'));
                } else {
                    $this->applyBranchIdFilter($query, $branchIds);
                }
            }
        }

        if ($request->filled('branch_group_id')) {
            $branchGroupIds = array_values(array_filter(
                array_map('intval', $toArray($request->input('branch_group_id')))
            ));

            if (! empty($branchGroupIds)) {
                if ($reportContext) {
                    $group = app(\App\Services\DealOrganization::class)->expression('branch_group_id', $reportOwnerExpression);
                    $query->whereIn(DB::raw($group), $branchGroupIds);
                } else {
                    $this->applyBranchGroupFilter($query, $branchGroupIds);
                }
            }
        }

        if ($request->filled('source_type') && Schema::hasColumn('properties', 'source_type')) {
            $sourceTypes = array_values(array_intersect(
                $toArray($request->input('source_type')),
                ['external_agent']
            ));

            if (! empty($sourceTypes)) {
                $query->whereIn('source_type', $sourceTypes);
            }
        }

        if ($request->filled('external_agent_id') && Schema::hasColumn('properties', 'external_agent_id')) {
            $externalAgentIds = array_values(array_filter(
                array_map('intval', $toArray($request->input('external_agent_id')))
            ));

            if (! empty($externalAgentIds)) {
                $query->whereIn('external_agent_id', $externalAgentIds);
            }
        }

        // Статусы (мульти)
        if ($request->filled('moderation_status')) {
            $available = ['pending', 'approved', 'rejected', 'draft', 'deleted', 'sold', 'rented', 'sold_by_owner', 'denied', 'deposit'];
            $statuses = array_values(array_intersect($toArray($request->input('moderation_status')), $available));
            if (! empty($statuses)) {
                $query->where(function (Builder $scope) use ($statuses, $includeDuplicates) {
                    $scope->whereIn('moderation_status', $statuses);
                    if ($includeDuplicates) {
                        $scope->orWhere(fn (Builder $duplicates) => $duplicates->where('moderation_status', 'deleted')
                            ->where('publication_status', 'archived')->whereNotNull('duplicate_of_property_id'));
                    }
                });
            }
        }

        // ---- districts (мультиселект) с похожестью ≥ 0.7 ----
        if ($request->has('districts')) {
            $selected = $toArray($request->input('districts'));
            $selected = array_values(array_filter($selected, fn ($v) => $v !== ''));

            if (! empty($selected)) {
                // 1) Грубая выборка кандидатов по LIKE (по первым 3 символам каждого значения)
                $coarse = Property::query()->select(['id', 'district']);

                $coarse->where(function ($q) use ($selected) {
                    foreach ($selected as $d) {
                        $needle = mb_strtolower(trim($d), 'UTF-8');
                        if ($needle === '') {
                            continue;
                        }
                        $prefix = mb_substr($needle, 0, 3, 'UTF-8'); // берём первые 3 символа
                        if ($prefix !== '') {
                            $q->orWhereRaw('LOWER(district) LIKE ?', ['%'.$prefix.'%']);
                        }
                    }
                });

                // можно сузить по другим фильтрам, если уже заданы (город, тип и т.п.)
                // но просто применим базовые ограничения ролей:
                // (важно: НЕ копируем все applyFilters, чтобы не задвоить; достаточно чернового ограничения)
                // Либо оставьте как есть.

                $candidates = $coarse->limit(5000)->get(); // safety cap

                // 2) Тонкая фильтрация (Jaccard по 3-граммам), порог 0.7
                $THRESHOLD = 0.70;
                $ids = [];

                foreach ($candidates as $row) {
                    $cand = (string) ($row->district ?? '');
                    foreach ($selected as $needle) {
                        if ($this->jaccard($cand, (string) $needle, 3) >= $THRESHOLD) {
                            $ids[] = (int) $row->id;
                            break;
                        }
                    }
                }

                // если нет совпадений — заведомо пустой результат
                if (empty($ids)) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                // Применяем к основному запросу, чтобы пагинация и сортировки работали как обычно
                $query->whereIn('id', array_values(array_unique($ids)));
            }
        }

        // Текстовые поля (like, поддержка массива термов: OR)
        foreach (['title', 'description', 'district', 'address', 'landmark', 'condition', 'apartment_type', 'owner_phone'] as $field) {
            if ($request->has($field)) {
                $terms = $toArray($request->input($field));
                if (empty($terms)) {
                    $val = $request->input($field);
                    if ($val !== null && $val !== '') {
                        $query->where($field, 'like', '%'.$val.'%');
                    }
                } else {
                    $query->where(function ($q) use ($field, $terms) {
                        foreach ($terms as $t) {
                            $q->orWhere($field, 'like', '%'.$t.'%');
                        }
                    });
                }
            }
        }

        // Точные поля (включая мультиселект через whereIn)
        // Aliases are kept here so the public list, map, and count endpoints
        // always apply an identical filter set.
        $fieldAliases = [
            'type_id' => ['propertyTypes', 'propertyType'],
            'location_id' => ['city'],
            'repair_type_id' => ['repairs'],
            'document_type_id' => ['document_type_ids'],
        ];
        $exactFields = [
            'type_id', 'status_id', 'location_id', 'repair_type_id',
            'currency', 'offer_type',
            'has_garden', 'has_parking', 'is_mortgage_available', 'is_from_developer',
            'agent_id', 'listing_type', 'created_by', 'contract_type_id', 'document_type_id',
            'is_business_owner', 'is_full_apartment', 'is_for_aura', 'developer_id',
            'heating_type_id', 'parking_type_id', 'construction_status', 'renovation_permission_status',
            // при желании можно и lat/lng, но для карты они задаются bbox'ом
        ];
        foreach ($exactFields as $field) {
            $filterInput = $request->input($field);
            $hasFilter = $request->has($field);

            if ($field === 'document_type_id' && $request->has('document_type_ids')) {
                $hasFilter = true;
                $filterInput = $request->input('document_type_ids');
            } elseif (! $hasFilter) {
                foreach ($fieldAliases[$field] ?? [] as $alias) {
                    if ($request->has($alias)) {
                        $hasFilter = true;
                        $filterInput = $request->input($alias);
                        break;
                    }
                }
            }

            if ($hasFilter) {
                if ($field === 'listing_type' && Schema::hasTable('property_promotions')) {
                    $types = array_values(array_intersect($toArray($filterInput), ['regular', 'vip', 'urgent']));
                    if ($types === [] && is_string($filterInput) && in_array($filterInput, ['regular', 'vip', 'urgent'], true)) {
                        $types = [$filterInput];
                    }
                    $query->where(function (Builder $promotionQuery) use ($types): void {
                        if (in_array('regular', $types, true)) {
                            $promotionQuery->orWhereDoesntHave('promotions', fn (Builder $promotions) => $promotions->currentlyActive());
                        }
                        foreach (array_intersect($types, ['vip', 'urgent']) as $type) {
                            $promotionQuery->orWhereHas('promotions', fn (Builder $promotions) => $promotions->currentlyActive()->where('type', $type));
                        }
                    });

                    continue;
                }

                // normalize boolean-like params: support true/false (bool), 'true'/'false' (strings), and '1'/'0'
                $booleanFields = [
                    'has_garden', 'has_parking', 'is_mortgage_available', 'is_from_developer',
                    'is_business_owner', 'is_full_apartment', 'is_for_aura',
                ];

                if (in_array($field, $booleanFields, true)) {
                    $raw = $filterInput;
                    if ($raw === null || $raw === '') {
                        continue; // nothing to apply
                    }

                    $vals = [];
                    if (is_array($raw)) {
                        foreach ($raw as $v) {
                            if ($v === true || $v === 'true' || $v === '1' || $v === 1) {
                                $vals[] = '1';
                            } elseif ($v === false || $v === 'false' || $v === '0' || $v === 0) {
                                $vals[] = '0';
                            }
                        }
                    } else {
                        $v = $raw;
                        if ($v === true || $v === 'true' || $v === '1' || $v === 1) {
                            $vals = ['1'];
                        } elseif ($v === false || $v === 'false' || $v === '0' || $v === 0) {
                            $vals = ['0'];
                        } else {
                            $vals = [$v];
                        }
                    }

                    $vals = array_values(array_unique(array_filter($vals, fn ($x) => $x !== '')));
                    if (! empty($vals)) {
                        $query->whereIn($field, $vals);
                    }

                    continue;
                }

                $vals = $toArray($filterInput);
                if (empty($vals)) {
                    $val = $filterInput;
                    if ($val !== null && $val !== '') {
                        $query->where($field, $val);
                    }
                } else {
                    $query->whereIn($field, $vals);
                }
            }
        }

        if (
            ($request->filled('priceFrom') || $request->filled('priceTo'))
            && ! $request->filled('currency')
        ) {
            $query->where('currency', 'TJS');
        }

        // Алиасы
        $aliases = ['area' => 'total_area'];

        if ($request->filled('rooms')) {
            $selectedRooms = explode(',', $request->string('rooms')->toString());
            $query->where(function (Builder $rooms) use ($selectedRooms) {
                foreach (array_unique($selectedRooms) as $value) {
                    $value === '5+'
                        ? $rooms->orWhere('properties.rooms', '>=', 5)
                        : $rooms->orWhere('properties.rooms', (int) $value);
                }
            });
        }

        // Диапазоны
        foreach ([
            'rooms' => 'rooms',
            'total_area' => 'total_area',
            'living_area' => 'living_area',
            'floor' => 'floor',
            'total_floors' => 'total_floors',
            'year_built' => 'year_built',
            'area' => $aliases['area'],
        ] as $param => $column) {
            $from = $request->input($param.'From');
            $to = $request->input($param.'To');
            if ($from !== null && $from !== '') {
                $query->where($column, '>=', $from);
            }
            if ($to !== null && $to !== '') {
                $query->where($column, '<=', $to);
            }
        }

        $this->applyEffectivePriceRange(
            $query,
            $request->input('priceFrom'),
            $request->input('priceTo')
        );

        // Generic lists retain creation-date filtering. Report drilldowns use
        // the event date of each status, matching PropertyReportController.
        // Формат ожидается YYYY-MM-DD или любой распознаваемый Carbon формát.
        if ($request->has('date_from') || $request->has('date_to')) {
            $from = $request->input('date_from');
            $to = $request->input('date_to');
            $dateColumn = 'created_at';
            if ($reportContext) {
                $soldDate = Schema::hasColumn('properties', 'sold_at') ? 'properties.sold_at' : 'NULL';
                $depositDate = Schema::hasColumn('properties', 'deposit_received_at') ? 'properties.deposit_received_at' : 'NULL';
                $dateColumn = DB::raw("CASE WHEN properties.moderation_status IN ('sold', 'rented', 'sold_by_owner') THEN {$soldDate} WHEN properties.moderation_status = 'deposit' THEN {$depositDate} ELSE properties.created_at END");
            }

            try {
                if (! empty($from)) {
                    $query->whereDate($dateColumn, '>=', \Carbon\Carbon::parse($from)->toDateString());
                }
            } catch (\Exception $e) {
                // При желании логировать ошибку или игнорировать неверный формат
            }

            try {
                if (! empty($to)) {
                    $query->whereDate($dateColumn, '<=', \Carbon\Carbon::parse($to)->toDateString());
                }
            } catch (\Exception $e) {
                // При желании логировать ошибку или игнорировать неверный формат
            }
        }

        // Диапазон по датам продажи (sold_at_from, sold_at_to) — фильтрация по sold_at
        // Применяется только к закрытым статусам
        if ($request->has('sold_at_from') || $request->has('sold_at_to')) {
            $soldFrom = $request->input('sold_at_from');
            $soldTo = $request->input('sold_at_to');

            // sold_at имеет смысл только для закрытых объявлений
            //            $query->whereIn('moderation_status', ['sold', 'rented', 'sold_by_owner']);

            try {
                if (! empty($soldFrom)) {
                    $query->whereDate('sold_at', '>=', \Carbon\Carbon::parse($soldFrom)->toDateString());
                }
            } catch (\Exception $e) {
                // можно логировать при необходимости
            }

            try {
                if (! empty($soldTo)) {
                    $query->whereDate('sold_at', '<=', \Carbon\Carbon::parse($soldTo)->toDateString());
                }
            } catch (\Exception $e) {
                // можно логировать при необходимости
            }
        }
    }

    /**
     * Filter by the customer-facing price: discount_price when present,
     * otherwise the regular price.
     *
     * Production uses the indexed generated effective_price column. The
     * fallback keeps isolated tests and rolling deployments compatible until
     * the migration has been applied everywhere.
     */
    private function applyEffectivePriceRange(Builder $query, mixed $from, mixed $to): void
    {
        $hasFrom = $from !== null && $from !== '';
        $hasTo = $to !== null && $to !== '';

        if (! $hasFrom && ! $hasTo) {
            return;
        }

        if (Schema::hasColumn('properties', 'effective_price')) {
            if ($hasFrom) {
                $query->where('effective_price', '>=', $from);
            }
            if ($hasTo) {
                $query->where('effective_price', '<=', $to);
            }

            return;
        }

        if (! Schema::hasColumn('properties', 'discount_price')) {
            if ($hasFrom) {
                $query->where('price', '>=', $from);
            }
            if ($hasTo) {
                $query->where('price', '<=', $to);
            }

            return;
        }

        $query->where(function (Builder $effectivePriceQuery) use ($from, $to, $hasFrom, $hasTo) {
            $effectivePriceQuery
                ->where(function (Builder $discountedQuery) use ($from, $to, $hasFrom, $hasTo) {
                    $discountedQuery->where('discount_price', '>', 0);
                    if ($hasFrom) {
                        $discountedQuery->where('discount_price', '>=', $from);
                    }
                    if ($hasTo) {
                        $discountedQuery->where('discount_price', '<=', $to);
                    }
                })
                ->orWhere(function (Builder $regularQuery) use ($from, $to, $hasFrom, $hasTo) {
                    $regularQuery->where(function (Builder $noDiscountQuery) {
                        $noDiscountQuery
                            ->whereNull('discount_price')
                            ->orWhere('discount_price', '<=', 0);
                    });
                    if ($hasFrom) {
                        $regularQuery->where('price', '>=', $from);
                    }
                    if ($hasTo) {
                        $regularQuery->where('price', '<=', $to);
                    }
                });
        });
    }

    private function effectivePriceSql(?string $table = null): string
    {
        $prefix = $table ? $table.'.' : '';

        if (Schema::hasColumn('properties', 'effective_price')) {
            return $prefix.'effective_price';
        }

        if (Schema::hasColumn('properties', 'discount_price')) {
            return "COALESCE(NULLIF({$prefix}discount_price, 0), {$prefix}price)";
        }

        return $prefix.'price';
    }

    /**
     * Query validation for list/map property filters.
     * Returns 422 for unsupported filter values.
     *
     * @queryParam construction_status string Filter by construction stage.
     * @queryParam renovation_permission_status string Filter by renovation permission: allowed or not_allowed.
     * @queryParam document_type_ids array Multiple property document type IDs. Example: [1,3]
     * @queryParam document_type_id integer Single property document type ID. Example: 1
     * Allowed: under_construction, built, commissioned.
     * Example: built
     */
    private function validateListFilters(Request $request): void
    {
        $validated = $request->validate([
            'construction_status' => ['sometimes', 'nullable', Rule::in(['under_construction', 'built', 'commissioned'])],
            'renovation_permission_status' => ['sometimes', 'nullable', 'string', Rule::in(['allowed', 'not_allowed'])],
            'document_type_id' => ['sometimes', 'nullable', 'integer', 'exists:document_types,id'],
            'document_type_ids' => ['sometimes', 'nullable', 'array'],
            'document_type_ids.*' => ['integer', 'distinct', 'exists:document_types,id'],
            'priceFrom' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'priceTo' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'roomsFrom' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'roomsTo' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'rooms' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:/\A(?:[0-9]|[1-9][0-9]|5\+)(?:,(?:[0-9]|[1-9][0-9]|5\+))*\z/'],
            'total_areaFrom' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'total_areaTo' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'living_areaFrom' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'living_areaTo' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'areaFrom' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'areaTo' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'floorFrom' => ['sometimes', 'nullable', 'integer'],
            'floorTo' => ['sometimes', 'nullable', 'integer'],
            'total_floorsFrom' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'total_floorsTo' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'year_builtFrom' => ['sometimes', 'nullable', 'integer', 'min:1800'],
            'year_builtTo' => ['sometimes', 'nullable', 'integer', 'min:1800'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'sold_at_from' => ['sometimes', 'nullable', 'date'],
            'sold_at_to' => ['sometimes', 'nullable', 'date'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'sort' => ['sometimes', 'nullable', Rule::in(['none', 'listing_type', 'created_at', 'listing_updated_at', 'date', 'price', 'total_area', 'area', 'rooms', 'views_count', 'id'])],
            'dir' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
            'compact' => ['sometimes', 'boolean'],
        ], [
            'construction_status.in' => 'Поле construction_status должно быть одним из значений: under_construction, built, commissioned.',
            'renovation_permission_status.in' => 'Поле renovation_permission_status должно быть одним из значений: allowed, not_allowed.',
        ]);

        $this->validateRangeOrder($validated, [
            ['priceFrom', 'priceTo'],
            ['roomsFrom', 'roomsTo'],
            ['total_areaFrom', 'total_areaTo'],
            ['living_areaFrom', 'living_areaTo'],
            ['areaFrom', 'areaTo'],
            ['floorFrom', 'floorTo'],
            ['total_floorsFrom', 'total_floorsTo'],
            ['year_builtFrom', 'year_builtTo'],
            ['date_from', 'date_to'],
            ['sold_at_from', 'sold_at_to'],
        ]);

        foreach ([
            'moderation_status' => ['pending', 'approved', 'rejected', 'draft', 'deleted', 'sold', 'rented', 'sold_by_owner', 'denied', 'deposit'],
            'source_type' => ['external_agent'],
        ] as $field => $allowed) {
            if (! $request->filled($field)) {
                continue;
            }

            if ($field === 'moderation_status' && $this->isGeneralReportRequest($request)) {
                $allowed = [...$allowed, 'unknown', '__no_match__'];
            }

            $values = is_array($request->input($field))
                ? $request->input($field)
                : explode(',', (string) $request->input($field));
            $invalid = array_diff(array_map('trim', $values), $allowed);

            if ($invalid !== []) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $field => 'Передано недопустимое значение фильтра.',
                ]);
            }
        }
    }

    private function validateRangeOrder(array $values, array $ranges): void
    {
        foreach ($ranges as [$fromKey, $toKey]) {
            if (
                ! array_key_exists($fromKey, $values)
                || ! array_key_exists($toKey, $values)
                || $values[$fromKey] === null
                || $values[$toKey] === null
            ) {
                continue;
            }

            $fromValue = $values[$fromKey];
            $toValue = $values[$toKey];

            if (str_contains($fromKey, 'date') || str_contains($fromKey, 'sold_at')) {
                $fromValue = \Carbon\Carbon::parse($fromValue)->getTimestamp();
                $toValue = \Carbon\Carbon::parse($toValue)->getTimestamp();
            }

            if ($fromValue > $toValue) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $toKey => "Поле {$toKey} должно быть больше или равно {$fromKey}.",
                ]);
            }
        }
    }

    private function applyBranchGroupFilter(Builder $query, array $branchGroupIds): void
    {
        $branchGroupIds = array_values(array_filter(array_map('intval', $branchGroupIds)));

        if (empty($branchGroupIds) || ! Schema::hasColumn('users', 'branch_group_id')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $branchGroupQuery) use ($branchGroupIds) {
            $hasPropertyBranchGroupId = Schema::hasColumn('properties', 'branch_group_id');

            if ($hasPropertyBranchGroupId) {
                $branchGroupQuery->whereIn('branch_group_id', $branchGroupIds);
            }

            $branchGroupQuery->orWhere(function (Builder $agentQuery) use ($branchGroupIds, $hasPropertyBranchGroupId) {
                if ($hasPropertyBranchGroupId) {
                    $agentQuery->whereNull('branch_group_id');
                }

                $agentQuery
                    ->whereNotNull('agent_id')
                    ->whereIn('agent_id', User::query()
                        ->whereIn('branch_group_id', $branchGroupIds)
                        ->select('id'));
            });

            $branchGroupQuery->orWhere(function (Builder $creatorQuery) use ($branchGroupIds, $hasPropertyBranchGroupId) {
                if ($hasPropertyBranchGroupId) {
                    $creatorQuery->whereNull('branch_group_id');
                }

                $creatorQuery
                    ->whereNotNull('created_by')
                    ->where(function (Builder $agentFallbackQuery) {
                        $agentFallbackQuery
                            ->whereNull('agent_id')
                            ->orWhereNotIn('agent_id', User::query()
                                ->whereNotNull('branch_group_id')
                                ->select('id'));
                    })
                    ->whereIn('created_by', User::query()
                        ->whereIn('branch_group_id', $branchGroupIds)
                        ->select('id'));
            });
        });
    }

    private function applyBranchIdFilter(Builder $query, array $branchIds): void
    {
        $branchIds = array_values(array_filter(array_map('intval', $branchIds)));

        if (empty($branchIds)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $hasPropertyBranchId = Schema::hasColumn('properties', 'branch_id');
        $hasUsersBranchId = Schema::hasColumn('users', 'branch_id');

        if (! $hasPropertyBranchId && ! $hasUsersBranchId) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $branchQuery) use ($branchIds, $hasPropertyBranchId, $hasUsersBranchId) {
            if ($hasPropertyBranchId) {
                $branchQuery->whereIn('branch_id', $branchIds);
            }

            if (! $hasUsersBranchId) {
                return;
            }

            $branchQuery->orWhere(function (Builder $agentQuery) use ($branchIds, $hasPropertyBranchId) {
                if ($hasPropertyBranchId) {
                    $agentQuery->whereNull('branch_id');
                }

                $agentQuery
                    ->whereNotNull('agent_id')
                    ->whereIn('agent_id', User::query()
                        ->whereIn('branch_id', $branchIds)
                        ->select('id'));
            });

            $branchQuery->orWhere(function (Builder $creatorQuery) use ($branchIds, $hasPropertyBranchId) {
                if ($hasPropertyBranchId) {
                    $creatorQuery->whereNull('branch_id');
                }

                $creatorQuery
                    ->whereNotNull('created_by')
                    ->where(function (Builder $agentFallbackQuery) {
                        $agentFallbackQuery
                            ->whereNull('agent_id')
                            ->orWhereNotIn('agent_id', User::query()
                                ->whereNotNull('branch_id')
                                ->select('id'));
                    })
                    ->whereIn('created_by', User::query()
                        ->whereIn('branch_id', $branchIds)
                        ->select('id'));
            });
        });
    }

    private function lockPropertyWrite(User $actor, ?Property $property, array $data, array $responsibleIds = []): array
    {
        $records = $property ? ['property' => $property] : [];
        foreach (['owner_client_id', 'buyer_client_id'] as $field) {
            if (! empty($data[$field])) $records[$field] = Client::findOrFail($data[$field]);
        }
        [$actor, $records] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquireMany(
            $actor, $records, [...$responsibleIds, $data['agent_id'] ?? null], [$data['branch_group_id'] ?? null]
        );
        foreach ($records as $record) app(\App\Support\RopGroupAccess::class)->ensureVisible($actor, $record);
        if (! empty($data['agent_id'])) {
            $responsible = User::query()->lockForUpdate()->findOrFail($data['agent_id']);
            abort_unless($responsible->status === User::STATUS_ACTIVE && ! $responsible->isDeletedAccount(), 422, 'INVALID_TRANSFER_TARGET');
            $groupId = $data['branch_group_id'] ?? ($records['property'] ?? null)?->getRawOriginal('branch_group_id') ?? $responsible->branch_group_id;
            if ($groupId && $responsible->hasPermission('users.subject.assignment_group_required')) {
                abort_unless((int) $responsible->branch_group_id === (int) $groupId, 422, 'RESPONSIBLE_GROUP_MISMATCH');
            }
        }
        return [$actor, $records['property'] ?? null];
    }

    public function store(Request $request)
    {
        $user = $this->crmAuthUser();
        $this->moderation->assertCanCreate($user);
        $this->moderation->assertNoProtectedFields($request,
            $user->usesAssignedGroupScope() ? ['branch_id', 'branch_group_id', 'agent_id'] : ['branch_id', 'branch_group_id'], $user);

        $promotionInput = $request->validate(['requested_listing_type' => 'nullable|in:regular,vip,urgent']);
        $requestedType = $promotionInput['requested_listing_type'] ?? 'regular';
        $requiresReview = $requestedType !== 'regular';
        $validated = $this->validateProperty($request);
        // The creation wizard has no title field; the database column is non-nullable.
        $validated['title'] ??= '';
        if ($user->usesAssignedGroupScope()) {
            $validated = array_merge($validated, $request->validate(['agent_id' => 'required|integer|exists:users,id']));
        }
        $featureIds = $validated['features'] ?? [];
        $tagIds = $validated['tags'] ?? [];
        unset($validated['features']);
        unset($validated['tags']);
        [$property, $dups, $qualityWarnings, $user] = DB::transaction(function () use ($request, $validated, $featureIds, $tagIds, $user, $requiresReview, $requestedType) {
            [$user] = $this->lockPropertyWrite($user, null, $validated);
            \App\Support\PropertyDocumentTypes::validateWrite($validated);
            PropertyMapLocation::validate($validated);
            $validated = app(PropertyBuildingType::class)->normalizeWrite($validated);
            $this->moderation->assertCanCreate($user);
            if ($requestedType !== 'regular') {
                abort_unless($user->hasPermission('properties.promotions.request') && $user->hasPermission('properties.edit'), 403, 'PROMOTION_PERMISSION_DENIED');
            }
            $validated = $this->normalizePropertyWriteGroup($user, $validated);
            $this->assertCanWriteOwnerDetails($user, $validated);
            $this->assertCanWriteOwnerPrice($user, $validated, new Property([
                ...$validated, 'created_by' => $user->id, 'agent_id' => $validated['agent_id'] ?? $user->id,
            ]));
            $this->ensureVisibleClientsForProperty($validated);
            $validated = $this->syncPropertyClientSnapshots($validated);
            $dups = $this->propertyDuplicateService->find($validated);
            $qualityWarnings = $this->propertyQualityService->inspect($validated);
            $validated['created_by'] = $user->id;
            // Keep authorship and current responsibility explicit from creation.
            // The locked actor cannot acquire new work after a concurrent dismissal.
            abort_unless($user->status === User::STATUS_ACTIVE && ! $user->isDeletedAccount(), 422, 'INVALID_TRANSFER_TARGET');
            $validated['agent_id'] ??= $user->id;
            $requiresReview = $requestedType !== 'regular' && ! $this->moderationAccess->canModerate($user, new Property($validated));
            $validated = $this->moderation->creationState($validated, $dups, $qualityWarnings, $requiresReview);
            $property = Property::create($validated);
            if ($this->supportsPropertyFeatures()) {
                $property->features()->sync($featureIds);
            }
            if ($this->supportsPropertyTags()) {
                $property->tags()->sync($tagIds);
            }
            $this->storePhotosFromRequest($request, $property);
            $this->moderation->recordCreation($property, $user, $dups, $qualityWarnings, $requiresReview);
            if ($requestedType !== 'regular') {
                app(\App\Services\PropertyModeration\PropertyPromotionService::class)->request(
                    $property, $user, $requestedType, 'Тип выбран при добавлении объявления',
                    (int) config('property-moderation.promotion_default_days', 7), (int) $property->moderation_version,
                );
            }

            return [$property, $dups, $qualityWarnings, $user];
        });

        $fresh = $property->fresh($this->propertyMutationRelations());
        $fresh->setAttribute('duplicate_candidates', $dups->take(10)->values());
        $fresh->setAttribute('quality_warnings', $qualityWarnings);

        return response()->json($this->withModerationWorkflow($fresh, $user));
    }

    public function clarifyUnit(Request $request, Property $property)
    {
        abort_if(\App\Support\ClientPresentation::enabled(), 403);
        $user = $this->crmAuthUser();
        $data = $request->validate([
            'version' => 'required|integer|min:1',
            'check_id' => 'required|integer|min:1',
            'candidate_id' => 'required|integer|min:1',
            'kind' => 'required|in:same,unit,block,section,position,plan,layout,windows,premises,portfolio,common,mistake,address,floor,area',
            'current' => 'required_unless:kind,same|nullable|string|max:60',
            'other' => 'nullable|string|max:60',
        ]);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($user, $property, $data) {
            [$actor, $locked] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire($user, $property, null, null);
            app(\App\Support\RopGroupAccess::class)->ensureVisible($actor, $locked);
            abort_unless(($this->moderationAccess->canEdit($actor, $locked) && $actor->hasPermission('properties.duplicates.view'))
                || $this->moderationAccess->canClarifyAsSupervisor($actor, $locked), 403);
            app(\App\Services\PropertyDuplicate\UnitClarification::class)->submit($locked, $actor, $data);
            return response()->noContent();
        }, 3);
    }

    public function duplicateStatus(Property $property)
    {
        $user = $this->crmAuthUser();
        app(\App\Support\RopGroupAccess::class)->ensureVisible($user, $property);
        abort_unless($user->hasPermission('properties.duplicates.view') && ! \App\Support\ClientPresentation::enabled()
            && ($this->moderationAccess->canModerate($user, $property) || $this->moderationAccess->canEdit($user, $property)), 403);

        return response()->json(['duplicate_check' => app(\App\Services\PropertyDuplicate\DuplicateStatus::class)->present($property, $user)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function duplicateCandidates(Request $request, Property $property)
    {
        abort_if(\App\Support\ClientPresentation::enabled(), 403);
        $user = $this->crmAuthUser();
        app(\App\Support\RopGroupAccess::class)->ensureVisible($user, $property);
        abort_unless($this->moderationAccess->canModerate($user, $property) || $this->moderationAccess->canEdit($user, $property), 403, 'Доступ запрещён');

        $data = $property->getAttributes();
        $cases = Schema::hasTable('property_moderation_cases')
            ? $property->moderationCases()->with(['parentCase', 'submitter.role', 'duplicateCandidates.candidateProperty.photos'])->latest()->get()
            : collect();
        $price = $cases->first(fn ($case) => $case->type === PropertyModerationCase::TYPE_PRICE_INCREASE && $case->status === 'open');
        if ($price && ($checkId = $price->proposed_snapshot['price_check_id'] ?? null)
            && Schema::hasTable('property_duplicate_checks')) {
            $status = DB::table('property_duplicate_checks')->where('property_id', $property->id)->where('id', $checkId)->value('status');
            $price->setAttribute('price_check_status', in_array($status, ['queued', 'processing'], true)
                && $price->version === ($price->proposed_snapshot['price_check_version'] ?? null) ? 'checking' : 'manual');
        }
        $cases->each(function (PropertyModerationCase $case) use ($user): void {
            $blockedReason = $this->moderationAccess->decisionBlockReason($user, $case);
            $case->setAttribute('can_decide', $blockedReason === null);
            $case->setAttribute('blocked_reason', $blockedReason);
            if (!$this->moderationAccess->duplicateAdmin($user)) {
                $case->setRelation('duplicateCandidates',collect());
            }
            if ($blockedReason === null && $user->usesAssignedGroupScope()
                && $case->status === PropertyModerationCase::STATUS_OPEN && $case->type === PropertyModerationCase::TYPE_DUPLICATE) {
                $case->setAttribute('restricted_duplicate_candidates', app(\App\Services\GroupAccess\GroupDataProjection::class)
                    ->restrictedDuplicateCandidates($case->duplicateCandidates, $user));
            }
        });

        return response()->json([
            'property_id' => (int) $property->id,
            'duplicate_check' => app(\App\Services\PropertyDuplicate\DuplicateStatus::class)->present($property, $user),
            'duplicates' => app(\App\Services\GroupAccess\GroupDataProjection::class)->duplicateResults(
                $this->propertyDuplicateService->find($data, (int) $property->id), $request->user(),
            ),
            'cases' => $cases,
            'quality_warnings' => $this->propertyQualityService->inspect($data),
        ]);
    }

    public function update(Request $request, Property $property)
    {
        $user = $this->authorizePropertyMutation($property);
        $this->moderation->assertNoProtectedFields($request, [], $user, $property);

        $validated = $this->validateProperty($request, isUpdate: true, property: $property);
        $shouldSyncFeatures = array_key_exists('features', $validated);
        $featureIds = $validated['features'] ?? [];
        $shouldSyncTags = array_key_exists('tags', $validated);
        $tagIds = $validated['tags'] ?? [];
        unset($validated['features']);
        unset($validated['tags']);

        DB::transaction(function () use (
            $request,
            $property,
            $validated,
            $shouldSyncFeatures,
            $featureIds,
            $shouldSyncTags,
            $tagIds,
            $user
        ): void {
            [$user, $property] = $this->lockPropertyWrite($user, $property, $validated);
            \App\Support\PropertyDocumentTypes::validateWrite($validated, $property);
            PropertyMapLocation::validate($validated, $property);
            $this->assertCanWriteOwnerPrice($user, $validated, $property);
            $this->assertCanWriteOwnerDetails($user, $validated);
            $validated = app(PropertyBuildingType::class)->normalizeWrite($validated, $property);
            $validated = $this->normalizePropertyWriteGroup($user, $validated);
            $this->ensureVisibleClientsForProperty($validated, $property);
            $validated = $this->syncPropertyClientSnapshots($validated);
            $this->moderation->assertMutationVersion($request, $property);
            abort_unless($this->moderationAccess->canEdit($user, $property), 403);
            if (isset($validated['offer_type']) && $validated['offer_type'] !== $property->offer_type && $property->hasClosedDealState()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'offer_type' => 'Чтобы изменить тип сделки, сначала верните объявление в работу.',
                ]);
            }
            $property->fill($validated);
            $listingContentChanged = $property->isDirty(Property::LISTING_CONTENT_FIELDS);
            $relationsChanged = false;
            $beforePhotos = $this->moderation->photoSnapshot($property);
            $qualityWarnings = $this->propertyQualityService->inspect($property->getAttributes());
            $outcome = $this->moderation->evaluateUpdate($property, $user, $qualityWarnings);
            $property->save();

            if ($shouldSyncFeatures && $this->supportsPropertyFeatures()) {
                $syncChanges = $property->features()->sync($featureIds);
                $featuresChanged = $this->relationSyncChanged($syncChanges);
                $relationsChanged = $relationsChanged || $featuresChanged;
                $listingContentChanged = $listingContentChanged || $featuresChanged;
                if ($featuresChanged && Schema::hasTable('property_liquidity_snapshots')) {
                    \App\Jobs\RecalculatePropertyLiquidity::dispatch($property->id)->afterCommit();
                }
            }

            if ($shouldSyncTags && $this->supportsPropertyTags()) {
                $syncChanges = $property->tags()->sync($tagIds);
                $tagsChanged = $this->relationSyncChanged($syncChanges);
                $relationsChanged = $relationsChanged || $tagsChanged;
                $listingContentChanged = $listingContentChanged || $tagsChanged;
            }

            // Optional: allow adding more photos on update
            $mediaChanged = $this->storePhotosFromRequest($request, $property, append: true);
            $listingContentChanged = $mediaChanged || $listingContentChanged;

            // Optional: reorder via `photo_order` = [photoId1, photoId2, ...]
            if ($request->filled('photo_order') && is_array($request->photo_order)) {
                $reordered = $this->applyOrder($property, $request->photo_order);
                $mediaChanged = $reordered || $mediaChanged;
                $listingContentChanged = $reordered || $listingContentChanged;
            }

            $this->moderation->recordUpdateOutcome($property, $user, $outcome);
            if ($mediaChanged || $relationsChanged) {
                $this->moderation->handleMediaMutation($property, $user, [
                    'action' => 'listing_media_or_relations_changed',
                    'before_photos' => $beforePhotos,
                    'photos_changed' => $mediaChanged,
                    'relations_changed' => $relationsChanged,
                ]);
            }

            if ($listingContentChanged) {
                $property->markListingUpdated();
            }
        });

        return response()->json($this->withModerationWorkflow(
            $property->fresh($this->propertyMutationRelations()),
            $user,
        ));
    }

    public function updateCoOwner(Request $request, Property $property)
    {
        $validated = $request->validate([
            'co_owner_user_id' => 'nullable|integer|exists:users,id',
            'reason' => 'required|string|min:5|max:2000',
            'version' => 'required|integer|min:0',
        ]);
        $updated = $this->moderation->transfer(
            $property,
            $request->user(),
            ['co_owner_user_id' => $validated['co_owner_user_id'] ?? null],
            $validated['reason'],
            $validated['version'],
        );

        return response()->json($updated->load(['coOwner.role', 'creator.role', 'agent.role']));
    }

    private function relationSyncChanged(array $changes): bool
    {
        return ! empty($changes['attached'])
            || ! empty($changes['detached'])
            || ! empty($changes['updated']);
    }

    private function storePhotosFromRequest(Request $request, Property $property, bool $append = false): bool
    {
        $changed = false;
        $preserveDeletedFiles = (array) $property->approved_content_snapshot !== [];

        // Delete selected photos if requested
        if ($request->filled('delete_photo_ids')) {
            $selected = $property->photos()->whereIn('id', $request->delete_photo_ids)->lockForUpdate()->get();
            abort_unless($selected->count() === count($request->delete_photo_ids), 404);
            foreach ($selected as $old) {
                if (! $preserveDeletedFiles) {
                    $path = $old->file_path;
                    DB::afterCommit(fn () => \Storage::disk('public')->delete($path));
                }
                $old->delete();
                $changed = true;
            }
        }

        if (! $request->hasFile('photos')) {
            return $changed;
        }

        // Determine base position (append to the end)
        $basePos = $append ? (int) ($property->photos()->max('position') ?? -1) + 1 : 0;

        $files = $request->file('photos');
        $positions = $request->input('photo_positions', []); // optional parallel array

        foreach (array_values($files) as $i => $photo) {
            $image = $this->imageManager->read($photo)->scaleDown(1600, null);
            $watermark = $this->imageManager->read(public_path('watermark/logo.png'))
                ->scale((int) round($image->width() * 0.14));
            $image->place($watermark, 'bottom-right', 36, 28);

            $binary = $image->encode(new JpegEncoder(50));
            $filename = 'properties/'.uniqid('', true).'.jpg';
            \Storage::disk('public')->put($filename, $binary);

            $position = $positions[$i] ?? ($basePos + $i);

            $property->photos()->create([
                'file_path' => $filename,
                'position' => $position,
            ]);
            $changed = true;
        }

        // Normalize positions to be 0..N-1 with no gaps
        return $this->normalizePositions($property) || $changed;
    }

    private function applyOrder(Property $property, array $orderedIds): bool
    {
        $changed = false;
        $photos = $property->photos()->whereKey($orderedIds)->lockForUpdate()->get()->keyBy('id');
        abort_unless($photos->count() === count($orderedIds), 404);

        foreach ($orderedIds as $pos => $id) {
            $photo = $photos->get($id);

            if ($photo && (int) $photo->position !== $pos) {
                $photo->update(['position' => $pos]);
                $changed = true;
            }
        }

        return $this->normalizePositions($property) || $changed;
    }

    private function normalizePositions(Property $property): bool
    {
        $changed = false;
        $photos = $property->photos()->orderBy('position')->orderBy('id')->get();
        foreach ($photos as $idx => $p) {
            if ((int) $p->position !== $idx) {
                $p->update(['position' => $idx]);
                $changed = true;
            }
        }

        return $changed;
    }

    /** Only transaction fields: never expose owner contacts or moderation internals to a colleague. */
    private function dealReadPayload(Property $property): array
    {
        $payload = $property->only(array_diff($this->dealProtectedFieldExceptions(), ['agents']));
        $payload['moderation_version'] = (int) $property->moderation_version;
        $payload['sale_commission_policy'] = $property->sale_commission_policy;
        $payload['sale_commission_participants'] = $property->sale_commission_participants;
        $buyer = $property->buyerClient;
        $payload['buyer_client'] = $buyer?->only(['id', 'full_name', 'phone']);
        $payload['buyer_client_unavailable'] = $property->buyer_client_id !== null && $buyer === null;
        $payload['sale_agents'] = Schema::hasTable('property_agent_sales')
            ? $property->saleAgents()->get()->map(fn ($agent) => [
                'id' => (int) $agent->id, 'name' => $agent->name,
                'pivot' => $agent->pivot->only(['role', 'agent_commission_amount', 'agent_commission_currency', 'agent_paid_at']),
            ])->values()->all() : [];
        return $payload;
    }

    private function serializePublicPropertyView(Property $property): array
    {
        $payload = $this->addPublicBranchIds($property, $this->publicProperties->present($property));
        $payload['public_view_only'] = true;
        $payload['capabilities'] = $this->propertyCapabilities(null, $property);

        return $payload;
    }

    public function show(Request $request, Property $property)
    {
        $authUser = $this->propertyShowAuthUser($request);
        if ($authUser?->usesAssignedGroupScope() && ! app(\App\Support\RopGroupAccess::class)->allows($authUser, $property)) {
            // The storefront is public. Group permissions still guard every internal endpoint.
            $this->moderation->publicOrFail($property, null);

            return response()->json($this->serializePublicPropertyView($property));
        }

        $internal = $this->canViewInternalPropertyDetails($authUser, $property, $request);
        $participatingDeal = $authUser && $this->moderationAccess->canViewParticipatingDeal($authUser, $property);
        if (! $participatingDeal) {
            $this->moderation->publicOrFail($property, $internal ? $authUser : null);
        }

        if (! $internal) {
            if (Schema::hasTable('reels')) {
                $property->load([
                    'reels' => fn ($query) => $query->published()->ordered(),
                ]);
            }

            $payload = $this->addPublicBranchIds($property, $this->publicProperties->present($property));
            $payload['public_view_only'] = true;
            if ($authUser) {
                $refreshState = $this->listingDateRefreshState($property);
                $capabilities = $this->propertyCapabilities($authUser, $property, $refreshState);
                $canManageDeal = $capabilities['can_manage_deal'];
                $payload['public_view_only'] = ! $canManageDeal;
                $payload['capabilities'] = $capabilities;
                $payload['listing_date_refresh'] = $refreshState;
                if ($canManageDeal) {
                    $payload = array_merge($payload, $this->dealReadPayload($property));
                }
            }

            return response()->json($payload);
        }

        $property->load($this->propertyDetailRelations());
        if ($authUser && Schema::hasTable('property_moderation_cases') && (
            $this->moderationAccess->canEdit($authUser, $property)
            || $this->moderationAccess->canModerate($authUser, $property)
        )) {
            $property->load([$this->moderationAccess->duplicateAdmin($authUser)
                ? 'moderationCases.duplicateCandidates.candidateProperty.photos' : 'moderationCases', 'promotions']);
        }

        if (Schema::hasTable('reels')) {
            $property->load([
                'reels' => fn ($query) => $query->published()->ordered(),
            ]);
        }

        return response()->json(
            $this->serializePropertyShow($property, $authUser)
        );
    }

    public function refreshListingDate(Property $property)
    {
        $actor = $this->authorizePropertyMutation($property);

        return DB::transaction(function () use ($property, $actor) {
            [$actor, $lockedProperty] = $this->lockPropertyWrite($actor, $property, []);
            abort_unless($this->moderationAccess->canRefreshListingDate($actor, $lockedProperty), 403);

            if ($lockedProperty->moderation_status !== Property::PUBLIC_MODERATION_STATUS) {
                return response()->json([
                    'message' => 'Для этого статуса обновление даты недоступно',
                    'code' => 'LISTING_DATE_REFRESH_STATUS_NOT_ALLOWED',
                ], 422);
            }

            $refreshState = $this->listingDateRefreshState($lockedProperty);
            if (! $refreshState['available']) {
                return response()->json([
                    'message' => 'Дата объявления недавно обновлялась',
                    'code' => 'LISTING_DATE_REFRESH_COOLDOWN',
                    'next_available_at' => $refreshState['next_available_at'],
                    'listing_date_refresh' => $refreshState,
                ], 409);
            }

            $createdAtBefore = $lockedProperty->getRawOriginal('created_at');
            $oldListingUpdatedAt = $lockedProperty->listing_updated_at?->copy();
            $newListingUpdatedAt = now();

            if (! $lockedProperty->markListingUpdated($newListingUpdatedAt)) {
                throw new \RuntimeException('Не удалось обновить дату объявления.');
            }

            if ((string) $lockedProperty->getRawOriginal('created_at') !== (string) $createdAtBefore) {
                throw new \LogicException('Дата создания объявления была неожиданно изменена.');
            }

            PropertyLog::create([
                'property_id' => $lockedProperty->id,
                'user_id' => $actor->id,
                'action' => 'listing_date_refreshed',
                'changes' => [
                    'listing_updated_at' => [
                        'old' => $oldListingUpdatedAt?->toJSON(),
                        'new' => $lockedProperty->listing_updated_at?->toJSON(),
                    ],
                ],
            ]);

            $nextState = $this->listingDateRefreshState($lockedProperty);

            return response()->json([
                'message' => 'Дата объявления обновлена',
                'data' => [
                    'id' => (int) $lockedProperty->id,
                    'created_at' => $lockedProperty->created_at?->toJSON(),
                    'listing_updated_at' => $lockedProperty->listing_updated_at?->toJSON(),
                    'capabilities' => $this->propertyCapabilities($actor, $lockedProperty, $nextState),
                    'listing_date_refresh' => $nextState,
                ],
            ]);
        }, 3);
    }

    public function matchingClients(Request $request, Property $property)
    {
        $authUser = $this->crmAuthUser();
        abort_unless($authUser->hasPermission('properties.matching.view'), 403, 'Нет права подбирать клиентов к объекту.');
        abort_unless(
            $this->canViewInternalPropertyDetails($authUser, $property, $request),
            403,
            'Объект недоступен для внутреннего подбора.'
        );
        $validated = $request->validate([
            'limit' => 'nullable|integer|min:1|max:20',
        ]);

        return response()->json([
            'property' => [
                'id' => $property->id,
                'title' => $property->title,
                'price' => $property->price,
                'currency' => $property->currency,
                'offer_type' => $property->offer_type,
                'district' => $property->district,
                'rooms' => $property->rooms,
                'total_area' => $property->total_area,
                'moderation_status' => $property->moderation_status,
            ],
            'matches' => $this->clientPropertyMatcher->forProperty(
                $authUser,
                $property,
                (int) ($validated['limit'] ?? 10)
            ),
        ]);
    }

    public function destroy(Property $property)
    {
        $actor = $this->authorizePropertyMutation($property);

        if (Schema::hasColumn('properties', 'publication_status')) {
            $this->moderation->withdrawListing($property, $actor, PropertyModerationService::PUBLICATION_ARCHIVED);
        } else {
            abort_unless($this->moderationAccess->canArchiveListing($actor, $property), 403, 'Удаление объявления запрещено');
            $property->update(['moderation_status' => 'deleted']);
        }

        if (Schema::hasTable('reels')) {
            $property->reels()->update([
                'status' => \App\Models\Reel::STATUS_ARCHIVED,
                'published_at' => null,
            ]);
        }

        return response()->json(['message' => 'Объект помечен как удалён']);
    }

    //    public function updateModerationAndListingType(Request $request, Property $property)
    //    {
    //        $user = auth()->user();
    //
    //        if (!$user || (!$user->hasRole('admin') && !$user->hasRole('agent'))) {
    //            return response()->json(['message' => 'Доступ запрещён'], 403);
    //        }
    //
    //        $validated = $request->validate([
    //            'moderation_status' => 'sometimes|in:pending,approved,rejected,draft,deleted,sold,rented,sold_by_owner,denied',
    //            'listing_type' => 'sometimes|in:regular,vip,urgent',
    //            'status_comment' => 'nullable|string',
    //        ]);
    //
    //        if (
    //            isset($validated['moderation_status']) &&
    //            in_array($validated['moderation_status'], ['sold', 'rented', 'sold_by_owner'], true)
    //        ) {
    //            $validated['sold_at'] = now();
    //        }
    //
    //        $property->update($validated);
    //
    //        return response()->json([
    //            'message' => 'Обновлено успешно',
    //            'data' => $property->only(['id', 'moderation_status', 'listing_type']),
    //        ]);
    //    }

    public function updateModerationAndListingType(Request $request, Property $property)
    {
        $actor = $this->authorizePropertyMutation($property);
        $this->moderation->assertNoProtectedFields($request, [], $actor, $property);

        return response()->json([
            'code' => 'MODERATION_ENDPOINT_RETIRED',
            'message' => 'Используйте отдельные действия модерации и endpoint /properties/{id}/deal.',
        ], 410);
    }

    private function assertCanWriteOwnerDetails(User $user, array $data): void
    {
        if (array_key_exists('offer_source', $data) || array_key_exists('internal_notes', $data)) {
            abort_unless($user->hasPermission('properties.list.internal') && ! \App\Support\ClientPresentation::enabled(),
                403, 'Нет доступа к внутренним данным владельца.');
        }
    }

    /**
     * @return array
     */
    public function validateProperty(Request $request, bool $isUpdate = false, ?Property $property = null)
    {
        if (is_string($request->input('owner_phone'))) {
            $request->merge(['owner_phone' => \App\Support\InternationalPhone::clean($request->input('owner_phone'))]);
        }

        // Older multipart clients encode an empty selection as the JSON string "[]".
        // Keep missing fields absent (PATCH semantics), but accept explicit clearing.
        foreach (['features', 'tags'] as $field) {
            if (is_string($request->input($field)) && in_array(trim($request->input($field)), ['', '[]'], true)) {
                $request->merge([$field => []]);
            }
        }

        if (is_string($request->input('instagram_link'))) {
            $request->merge([
                'instagram_link' => trim($request->input('instagram_link')),
            ]);
        }

        $validated = $request->validate([
            'title' => 'nullable|string',
            'description' => 'nullable|string',
            'district' => 'nullable|string',
            'address' => 'nullable|string',
            'contract_type_id' => 'nullable|exists:contract_types,id',
            'document_type_id' => 'nullable|exists:document_types,id',
            'type_id' => ($isUpdate ? 'sometimes' : 'required').'|exists:property_types,id',
            'status_id' => 'nullable|exists:property_statuses,id',
            'building_type_id' => 'sometimes|nullable|integer|exists:building_types,id',
            'location_id' => 'nullable|exists:locations,id',
            'repair_type_id' => 'nullable|exists:repair_types,id',
            'price' => ($isUpdate ? 'sometimes' : 'required').'|numeric',
            'owner_price' => 'sometimes|nullable|numeric|min:0.01|max:9999999999999.99',
            'discount_price' => 'nullable|numeric|gt:0',
            'currency' => ($isUpdate ? 'sometimes' : 'required').'|in:TJS,USD',
            'offer_type' => ($isUpdate ? 'sometimes' : 'required').'|in:rent,sale',
            'rooms' => 'nullable|integer|min:1|max:10',
            'youtube_link' => 'nullable|url',
            'instagram_link' => [
                'nullable',
                'url',
                'max:2048',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $scheme = strtolower((string) parse_url((string) $value, PHP_URL_SCHEME));
                    $host = strtolower((string) parse_url((string) $value, PHP_URL_HOST));
                    $isInstagramHost = $host === 'instagram.com' || str_ends_with($host, '.instagram.com');

                    if ($scheme !== 'https' || ! $isInstagramHost) {
                        $fail('Поле Инстаграм должно содержать HTTPS-ссылку на instagram.com.');
                    }
                },
            ],
            'total_area' => 'nullable|numeric',
            'land_size' => 'sometimes|nullable|numeric|min:0|max:65535',
            'living_area' => 'nullable|numeric',
            'floor' => 'nullable|integer',
            'total_floors' => 'nullable|integer',
            'year_built' => 'nullable|integer|min:1900|max:'.date('Y'),
            'condition' => 'nullable|string',
            'construction_status' => 'nullable|in:under_construction,built,commissioned',
            'renovation_permission_status' => 'nullable|in:not_allowed,allowed',
            'bathroom_type' => 'nullable|string|in:combined,separate',
            'apartment_type' => 'nullable|string',
            'has_garden' => 'sometimes|boolean',
            'has_parking' => 'sometimes|boolean',
            'is_mortgage_available' => 'sometimes|boolean',
            'mortgage_availability_status' => 'sometimes|in:unknown,available,unavailable',
            'is_from_developer' => 'sometimes|boolean',
            'landmark' => 'nullable|string',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'branch_group_id' => 'nullable|integer|exists:branch_groups,id',
            'owner_phone' => ['nullable', 'string', 'max:30', new \App\Rules\InternationalPhoneNumber],
            'owner_name' => 'nullable|string|max:255',
            'offer_source' => $isUpdate ? 'sometimes|nullable|'.PropertyOfferSource::VALUES
                : PropertyOfferSource::creationRule($request, $this->crmAuthUser()),
            'internal_notes' => 'sometimes|nullable|string|max:5000',
            'owner_client_id' => 'nullable|exists:clients,id',
            'object_key' => 'nullable|string|max:255',
            'features' => 'sometimes|nullable|array',
            'features.*' => 'integer|distinct|exists:features,id',
            'tags' => 'sometimes|nullable|array',
            'tags.*' => 'integer|distinct|exists:tags,id',

            // Photos (optional on update)
            'photos' => [$isUpdate ? 'sometimes' : 'nullable', 'array', 'max:40'],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'photo_positions' => ['nullable', 'array'],
            'photo_positions.*' => ['integer', 'min:0'],

            // Reorder existing
            'photo_order' => ['sometimes', 'array'],
            'photo_order.*' => ['integer', 'min:1', 'distinct'],

            // Delete list
            'delete_photo_ids' => ['sometimes', 'array'],
            'delete_photo_ids.*' => ['integer', 'min:1', 'distinct'],

            'developer_id' => 'nullable|exists:developers,id',
            'heating_type_id' => 'nullable|exists:heating_types,id',
            'parking_type_id' => 'nullable|exists:parking_types,id',
            'is_business_owner' => 'sometimes|boolean',
            'is_full_apartment' => 'sometimes|boolean',
            'is_for_aura' => 'sometimes|boolean',
        ], PropertyOfferSource::MESSAGES);

        if (array_key_exists('mortgage_availability_status', $validated)) {
            $validated['is_mortgage_available'] = $validated['mortgage_availability_status'] === 'available';
        }

        $effectivePrice = array_key_exists('price', $validated)
            ? (float) $validated['price']
            : ($property ? (float) $property->price : null);

        if (
            array_key_exists('discount_price', $validated)
            && $validated['discount_price'] !== null
            && $effectivePrice !== null
            && (float) $validated['discount_price'] > $effectivePrice
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'discount_price' => 'Цена со скидкой не может быть выше основной цены.',
            ]);
        }

        return $validated;
    }

    public function applySorts(Builder $query, ?string $sort = 'listing_type', ?string $dir = 'desc'): void
    {
        // Если явно указано 'none' — не применяем сортировку
        if ($sort === 'none') {
            return;
        }

        // Нормализуем направление
        $dir = strtolower($dir ?? 'desc') === 'asc' ? 'asc' : 'desc';

        // Специальный порядок для listing_type (urgent -> vip -> regular -> others)
        if ($sort === 'listing_type') {
            $bindings = [];
            if (Schema::hasTable('property_promotions')) {
                $activeUrgent = "EXISTS (SELECT 1 FROM property_promotions pp
                    WHERE pp.property_id = properties.id AND pp.status = 'active'
                    AND pp.starts_at <= ? AND pp.ends_at > ? AND pp.type = ?)";
                $activeVip = "EXISTS (SELECT 1 FROM property_promotions pp
                    WHERE pp.property_id = properties.id AND pp.status = 'active'
                    AND pp.starts_at <= ? AND pp.ends_at > ? AND pp.type = ?)";
                $orderExpr = "CASE WHEN {$activeUrgent} THEN 1 WHEN {$activeVip} THEN 2 ELSE 3 END";
                $bindings = [now(), now(), 'urgent', now(), now(), 'vip'];
            } else {
                $orderExpr = "CASE listing_type
                WHEN 'urgent' THEN 1
                WHEN 'vip' THEN 2
                WHEN 'regular' THEN 3
                ELSE 4 END";
            }
            // Сначала по listing_type согласно CASE, затем по дате (чтобы детерминировать порядок)
            $query->orderByRaw($orderExpr, $bindings)->orderBy('created_at', $dir);

            return;
        }

        if ($sort === 'price') {
            $query->orderByRaw($this->effectivePriceSql()." {$dir}");

            return;
        }

        if ($sort === 'listing_updated_at') {
            $column = Schema::hasColumn('properties', 'listing_updated_at')
                ? 'COALESCE(listing_updated_at, created_at)'
                : 'created_at';
            $query->orderByRaw("{$column} {$dir}");

            return;
        }

        // Разрешённые поля сортировки — whitelist для защиты от произвольных колонок
        $allowed = [
            'created_at' => 'created_at', // можно также принимать alias 'date'
            'date' => 'created_at',
            'total_area' => 'total_area',
            'area' => 'total_area',
            'rooms' => 'rooms',
            'views_count' => 'views_count',
            'id' => 'id',
        ];

        // Если передали что-то вроде 'price' или 'total_area' — применим
        if (isset($allowed[$sort])) {
            $col = $allowed[$sort];
            $query->orderBy($col, $dir);

            return;
        }

        // По умолчанию — сортируем по созданию (дата)
        $query->orderBy('created_at', $dir);
    }

    public function trackView(Request $request, Property $property)
    {
        $viewer = $this->propertyShowAuthUser($request);
        $this->moderation->publicOrFail($property, $viewer);
        // Ключ "видел" = по объекту + IP + UA + текущая дата
        $fingerprint = sha1(
            ($request->ip() ?? '0.0.0.0').'|'.
            (string) $request->userAgent().'|'.
            now('Asia/Dushanbe')->format('Y-m-d')
        );
        $cacheKey = "prop:{$property->id}:viewed:{$fingerprint}";

        // Инкрементим только если ещё не считали сегодня
        if (Cache::add($cacheKey, 1, now('Asia/Dushanbe')->endOfDay())) {
            try {
                app(\App\Services\PropertyAnalyticsRecorder::class)->record($property->id, 'views_count', $viewer);
            } catch (\Throwable $error) {
                Cache::forget($cacheKey);
                throw $error;
            }
        }

        return response()->noContent();
    }

    /** Подготовка строки: нижний регистр, схлопнуть пробелы */
    private function norm(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = preg_replace('/\s+/u', ' ', trim($s));

        return $s ?? '';
    }

    /** 3-граммы для мультибайта */
    private function ngrams(string $s, int $n = 3): array
    {
        $len = mb_strlen($s, 'UTF-8');
        if ($len === 0) {
            return [];
        }
        if ($len < $n) {
            return [$s];
        } // короткие строки целиком

        $grams = [];
        for ($i = 0; $i <= $len - $n; $i++) {
            $grams[] = mb_substr($s, $i, $n, 'UTF-8');
        }

        return $grams;
    }

    /** Jaccard-похожесть по n-граммам (0..1) */
    private function jaccard(string $a, string $b, int $n = 3): float
    {
        $a = $this->norm($a);
        $b = $this->norm($b);
        if ($a === '' || $b === '') {
            return 0.0;
        }

        $A = array_unique($this->ngrams($a, $n));
        $B = array_unique($this->ngrams($b, $n));

        if (empty($A) && empty($B)) {
            return 1.0;
        }
        if (empty($A) || empty($B)) {
            return 0.0;
        }

        $Ai = array_fill_keys($A, true);
        $inter = 0;
        foreach ($B as $g) {
            if (isset($Ai[$g])) {
                $inter++;
            }
        }

        $union = count($A) + count($B) - $inter;

        return $union > 0 ? $inter / $union : 0.0;
    }

    public function similar(Property $property, Request $request)
    {
        $this->moderation->publicOrFail($property, $this->propertyShowAuthUser($request));
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'price_tolerance' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'radius_km' => ['sometimes', 'numeric', 'gt:0', 'max:100'],
            'use_radius' => ['sometimes', 'boolean'],
        ]);
        $limit = (int) ($validated['limit'] ?? 6);
        $priceTolerance = (float) ($validated['price_tolerance'] ?? 0.2); // 20%
        $radiusKm = (float) ($validated['radius_km'] ?? 5); // 5 km by default
        $useRadius = $request->boolean('use_radius', true);

        $query = Property::query()->publicSearchable();

        // всегда исключаем текущий объект
        $query->where('id', '!=', $property->id);

        // совпадающий тип — даёт приоритет
        if ($property->type_id) {
            $query->where('type_id', $property->type_id);
        }

        // совпадающая локация (город / район) — если есть
        if ($property->location_id) {
            $query->where('location_id', $property->location_id);
        } elseif (! empty($property->district)) {
            $query->where('district', $property->district);
        }

        if ($property->developer_id) {
            $query->where('developer_id', $property->developer_id);
        }

        // совпадающий тип предложения (продажа/аренда)
        if (! empty($property->offer_type)) {
            $query->where('offer_type', $property->offer_type);
        }

        if (! empty($property->currency)) {
            $query->where('currency', $property->currency);
        }

        // комнаты — если указаны
        if (! empty($property->rooms)) {
            // ищем либо ровно такое значение, либо +-1 комнату
            $query->whereBetween('rooms', [max(0, $property->rooms - 1), $property->rooms + 1]);
        }

        // ценовой диапазон
        $sourcePrice = (float) (($property->discount_price > 0 ? $property->discount_price : null) ?? $property->price);
        if ($sourcePrice > 0) {
            $minPrice = $sourcePrice * (1 - $priceTolerance);
            $maxPrice = $sourcePrice * (1 + $priceTolerance);
            $this->applyEffectivePriceRange($query, $minPrice, $maxPrice);
        }

        // поиск по радиусу — если есть координаты и включена опция
        if ($useRadius && $property->latitude && $property->longitude) {
            $lat = (float) $property->latitude;
            $lng = (float) $property->longitude;
            // Хаверсин: расстояние в км
            $haversine = '(6371 * acos(
            cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?))
            + sin(radians(?)) * sin(radians(latitude))
        ))';

            // присоединяем расстояние как поле и фильтруем по radius
            // используем selectRaw чтобы включить всё необходимое
            $query->select(['properties.*'])
                ->selectRaw("$haversine AS distance", [$lat, $lng, $lat])
                ->whereRaw("$haversine <= ?", [$lat, $lng, $lat, $radiusKm])
                ->orderBy('distance', 'asc');
        } else {
            // если расстояние не используется - сортируем по дате и релевантности
            $query->orderBy('created_at', 'desc');
        }

        // Добавим дополнительные нестрогие критерии (например, same repair type) как опция
        if ($property->repair_type_id) {
            $query->where('repair_type_id', $property->repair_type_id);
        }

        $result = $query->with($this->publicProperties->relations())
            ->limit($limit)
            ->get()
            ->map(fn (Property $item): array => $this->publicProperties->presentCard($item))
            ->values();

        return response()->json($result);
    }

    /**
     * Return audit logs for a property (paginated).
     * GET /api/properties/{property}/logs
     */
    public function logs(Request $request, Property $property)
    {
        $viewer = $this->propertyShowAuthUser($request);
        abort_unless($viewer && $this->moderationAccess->canViewHistory($viewer, $property), 403, 'Доступ к истории объекта запрещён.');
        $perPage = (int) $request->input('per_page', 50);

        $logs = $property->logs()->with('user')->paginate($perPage);
        $logs->getCollection()->each(fn (PropertyLog $log) => $log->setRelation('property', $property));

        return response()->json($logs);
    }

    private function dealBuyerError(string $message): HttpResponseException
    {
        return new HttpResponseException(response()->json([
            'code' => 'DEAL_BUYER_CONFIRMATION_REQUIRED',
            'message' => $message,
            'details' => ['errors' => ['buyer_client_id' => [$message]]],
            'trace_id' => request()->attributes->get('trace_id'),
        ], 422));
    }

    public function depositAgents(Property $property)
    {
        $actor = $this->authorizePropertyDealMutation($property, 'deposit');
        abort_unless($this->canAssignDealUser($actor), 403);

        // A deposit may be accepted in another branch. Keep assigned-group restrictions.
        $query = User::query()->activeForSelection();
        if ($actor->usesAssignedGroupScope()) {
            $query = app(\App\Support\RopGroupAccess::class)->employees($actor)
                ->where('users.status', User::STATUS_ACTIVE);
            if ($property->branch_group_id !== null) {
                $query->where('users.branch_group_id', $property->branch_group_id);
            }
        }
        foreach (['deleted_at', 'deletion_requested_at'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                $query->whereNull('users.'.$column);
            }
        }

        $agents = $query->whereHas('role', fn ($roles) => $roles->withPermission('users.subject.public_agent'))
            ->with('branch:id,name')->orderBy('users.name')->orderBy('users.id')
            ->get(['users.id', 'users.name', 'users.branch_id'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'branch' => $user->branch?->only('name'),
            ]);

        return response()->json($agents)->header('Cache-Control', 'private, no-store');
    }

    public function saveDeal(
        SavePropertyDealRequest $request,
        Property $property
    ) {
        $user = $this->authorizePropertyDealMutation(
            $property,
            $request->deal_status,
            $request->filled('sale_user_id') ? (int) $request->input('sale_user_id') : null
        );
        $this->moderation->assertNoProtectedFields($request, $this->dealProtectedFieldExceptions(), $user, $property);
        $this->ensureDealAssignmentUsersInScope($user, $request->validated(), $property);

        $updated = DB::transaction(function () use ($request, $property, $user): Property {
            $data = $request->validated();
            $participants = [$data['sale_user_id'] ?? null, $data['deposit_user_id'] ?? null, ...array_column($data['agents'] ?? [], 'agent_id')];
            try {
                [$user, $locked] = $this->lockPropertyWrite($user, $property, $data, $participants);
            } catch (ModelNotFoundException $exception) {
                if ($exception->getModel() !== Client::class) {
                    throw $exception;
                }
                throw $this->dealBuyerError('Карточка покупателя недоступна. Выберите действующую карточку или подтвердите имя и телефон покупателя вручную.');
            }
            $user = $this->authorizePropertyDealMutation(
                $locked,
                $request->deal_status,
                $request->filled('sale_user_id') ? (int) $request->input('sale_user_id') : null
            );
            abort_if(
                Schema::hasColumn('properties', 'moderation_version')
                    && (int) $locked->moderation_version !== (int) $request->integer('version'),
                409,
                'MODERATION_VERSION_CONFLICT'
            );
            abort_if($request->deal_status === 'available' && $locked->needsReopening(), 409,
                'Для закрытого объявления используйте «Вернуть в работу»: требуется РОП+ и причина возврата.');
            $this->ensureDealAssignmentUsersInScope($user, $request->validated(), $locked);
            $requiredOffer = match ($request->deal_status) {
                'sold', 'sold_by_owner' => 'sale',
                'rented' => 'rent',
                default => null,
            };
            if ($requiredOffer !== null && $locked->offer_type !== $requiredOffer) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'deal_status' => $requiredOffer === 'sale'
                        ? 'Статус продажи доступен только для объявлений о продаже.'
                        : 'Статус «Арендовано» доступен только для объявлений об аренде.',
                ]);
            }
            $isDepositStatus = $request->deal_status === 'deposit';
            $isSaleStatus = in_array($request->deal_status, ['sold', 'sold_by_owner', 'rented'], true);
            $wasSale = $locked->sold_at !== null || in_array($locked->deal_status, ['sold', 'sold_by_owner', 'rented'], true)
                || in_array($locked->moderation_status, ['sold', 'sold_by_owner', 'rented'], true);
            $cancelDeposit = $request->deal_status === 'available'
                && ($locked->deal_status === 'deposit' || $locked->moderation_status === 'deposit');
            $legacyStatus = match ($request->deal_status) {
                'client_denied' => 'denied',
                'available' => $cancelDeposit ? match ($locked->publication_status) {
                    'draft' => 'draft',
                    'rejected' => 'rejected',
                    'pending', 'hidden' => 'pending',
                    'archived' => 'deleted',
                    default => Property::PUBLIC_MODERATION_STATUS,
                } : $locked->moderation_status,
                default => $request->deal_status,
            };
            $payload = [
                // Legacy field is server-owned compatibility output. The client
                // controls only deal_status through this endpoint.
                'moderation_status' => $legacyStatus,
                ...Schema::hasColumn('properties', 'deal_status')
                    ? ['deal_status' => $request->deal_status]
                    : [],
                ...Schema::hasColumn('properties', 'publication_status') && ($isSaleStatus || $request->deal_status === 'client_denied')
                    ? ['publication_status' => PropertyModerationService::PUBLICATION_ARCHIVED]
                    : [],
                'sold_at' => $isSaleStatus && $request->filled('sold_at')
                    ? \Carbon\CarbonImmutable::parse($request->input('sold_at'), 'Asia/Dushanbe')->startOfDay()->setTimezone(config('app.timezone', 'Asia/Dushanbe'))
                    : ($isSaleStatus && ! $wasSale ? now() : $locked->sold_at),
                'sale_user_id' => $request->input('sale_user_id')
                    ?? ($isSaleStatus && ! $wasSale ? $user->id : $locked->sale_user_id),
                ...Schema::hasColumn('properties', 'moderation_version')
                    ? ['moderation_version' => (int) $locked->moderation_version + 1]
                    : [],
            ];
            foreach ([
                'status_comment', 'buyer_client_id', 'buyer_full_name', 'buyer_phone',
                'actual_sale_price', 'actual_sale_currency', 'company_commission_amount',
                'rental_monthly_amount', 'rental_contract_amount', 'deal_fx_rate',
                'company_commission_currency', 'money_holder', 'money_received_at',
                'contract_signed_at', 'deposit_amount', 'deposit_currency',
                'deposit_received_at', 'deposit_taken_at', 'planned_contract_signed_at',
                'company_expected_income', 'company_expected_income_currency',
            ] as $field) {
                if ($request->has($field)) {
                    $payload[$field] = $request->input($field);
                }
            }
            if ($request->deal_status === 'rented' && $locked->moderation_status === 'rented' && $locked->received_commission_amount === null) {
                abort_if($request->has('received_commission_amount') || $request->has('agents'), 403, 'Используйте дополнение комиссии аренды.');
                unset($payload['company_commission_amount'], $payload['company_commission_currency']);
            }
            // Historical rentals stored only the company's income. Do not split
            // that net value again when editing a legacy contract.
            $legacyRental = $request->deal_status === 'rented' && $locked->moderation_status === 'rented'
                && ! $locked->sale_commission_policy && ! $request->has('received_commission_amount');
            if (in_array($request->deal_status, ['sold', 'rented'], true) && ! $legacyRental
                && Schema::hasColumn('properties', 'received_commission_amount')) {
                $payload['received_commission_amount'] = $request->input('received_commission_amount', $request->input('company_commission_amount'));
                $payload['received_commission_currency'] = $request->input('received_commission_currency', $request->input('company_commission_currency'));
                // Older clients echo the displayed company share when editing other fields.
                // Preserve the original received fee instead of halving it on every save.
                if (! $request->has('received_commission_amount') && $locked->sale_commission_policy
                    && $request->input('company_commission_amount') == $locked->company_commission_amount
                    && $request->input('company_commission_currency') === $locked->company_commission_currency) {
                    $payload['received_commission_amount'] = $locked->received_commission_amount;
                    $payload['received_commission_currency'] = $locked->received_commission_currency;
                }
            }
            $hadDeposit = $locked->deposit_received_at || $locked->deposit_taken_at || $locked->deal_status === 'deposit' || $locked->moderation_status === 'deposit';
            if ($request->has('has_deposit') && !$request->boolean('has_deposit') && $hadDeposit) {
                throw \Illuminate\Validation\ValidationException::withMessages(['has_deposit' => 'У объекта уже есть залог. Сначала оформите отмену.']);
            }
            $newDeposit = !$hadDeposit && ($isDepositStatus || ($isSaleStatus && $request->filled('deposit_received_at')));
            if ($newDeposit && \Carbon\CarbonImmutable::parse($request->input('deposit_received_at'), 'Asia/Dushanbe')->isAfter(now('Asia/Dushanbe')->endOfDay())) {
                throw \Illuminate\Validation\ValidationException::withMessages(['deposit_received_at' => 'Дата получения залога не может быть в будущем.']);
            }
            if ($request->filled('deposit_user_id') || $newDeposit) {
                $payload['deposit_user_id'] = $request->input('deposit_user_id') ?? $user->id;
            }
            if (Schema::hasColumn('properties', 'deposit_confirmed')) {
                if ($cancelDeposit) $payload['deposit_confirmed'] = null;
                elseif ($isDepositStatus || $request->has('has_deposit')) {
                    $payload['deposit_confirmed'] = $isDepositStatus || $request->boolean('has_deposit');
                }
                if ($request->deal_status === 'rented' && $request->has('rental_security_amount')) {
                    $payload['rental_security_amount'] = $request->input('rental_security_amount');
                }
            }

            if ($locked->buyer_client_id && ! $request->filled('buyer_client_id')
                && in_array($request->deal_status, ['deposit', 'sold', 'rented'], true)) {
                // Existing API clients may omit the relation when submitting manual details.
                // A locking read also serializes starting a deposit with deleting its buyer.
                $currentBuyer = Client::query()->lockForUpdate()->find($locked->buyer_client_id);
                if (! $currentBuyer || $request->has('buyer_client_id')) {
                    if ($currentBuyer) {
                        $this->clientAccess->ensureVisible($user, $currentBuyer);
                    }
                    if (! $request->filled(['buyer_full_name', 'buyer_phone'])) {
                        throw $this->dealBuyerError('Для смены покупателя выберите действующую карточку или укажите имя и телефон вручную.');
                    }
                    $payload['buyer_client_id'] = null;
                }
            }

            if ($cancelDeposit) {
                // The observer keeps the previous deposit in the audit log.
                foreach (['deposit_amount', 'deposit_received_at', 'deposit_taken_at', 'deposit_user_id',
                    'company_expected_income', 'planned_contract_signed_at'] as $field) {
                    $payload[$field] = null;
                }
                $payload['deposit_currency'] = 'TJS';
                $payload['company_expected_income_currency'] = 'TJS';
            }

            $this->ensureVisibleClientsForProperty($payload, $locked);
            $payload = $this->syncPropertyClientSnapshots($payload);

            // 1️⃣ Обновляем сам объект
            $locked->fill($payload);
            $commissionPolicy = app(\App\Services\SaleCommissionPolicy::class);
            if (isset($commissionPolicy->rates($locked)['dispute'])) {
                // Decimal columns can round-trip as e.g. "30438.00" and 30438.
                foreach (['received_commission_amount', 'deal_fx_rate'] as $field) {
                    $old = $locked->getRawOriginal($field);
                    if (is_numeric($old) && is_numeric($locked->$field) && $old == $locked->$field) {
                        $locked->$field = $old;
                    }
                }
                abort_if($request->has('agents') || $locked->isDirty(['received_commission_amount', 'received_commission_currency',
                    'deal_fx_rate', 'sale_user_id', 'moderation_status']), 422,
                    'Перед изменением условий сделки восстановите исходное распределение комиссии.');
            }
            $rental = $locked->moderation_status === 'rented';
            if ($rental && $request->has('received_commission_amount')
                && $locked->getRawOriginal('received_commission_amount') != $locked->received_commission_amount
                && isset($commissionPolicy->rates($locked)['fixed_company_cents'])) {
                // An explicit correction of the gross fee starts a new 40/60 calculation.
                $locked->sale_commission_policy = null;
            }
            $commissionDeal = $rental || $locked->moderation_status === 'sold';
            if ($commissionDeal && Schema::hasColumn('properties', 'sale_commission_participants')) {
                if ($locked->isDirty('moderation_status')) {
                    $locked->sale_commission_participants = null;
                }
                if ($request->has('agents')) {
                    abort_unless($this->canAssignDealUser($user), 403, 'Недостаточно прав для изменения участников сделки.');
                    $rows = $request->input('agents') ?? [];
                    if ($rental) {
                        if ($legacyRental || $locked->received_commission_amount === null) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['agents' => 'Для распределения укажите полную полученную комиссию.']);
                        }
                        $closer = app(\App\Services\SalesAttributionService::class)->primarySellerId($locked);
                        $rows = array_map(fn ($row) => [
                            'agent_id' => (int) $row['agent_id'],
                            'role' => (int) $row['agent_id'] === $closer ? 'main' : 'assistant',
                            'commission_amount' => $row['commission_amount'] ?? null,
                            'commission_currency' => 'TJS',
                        ], $rows);
                    }
                    $locked->sale_commission_participants = json_encode(array_values($rows), JSON_THROW_ON_ERROR);
                }
            }
            $commissionPolicy->prepare($locked);
            if ($commissionDeal && $locked->sale_commission_policy) {
                // Older clients and employees without assignment rights retain automatic allocation.
                // Explicitly submitted empty/incomplete rosters must never silently fall back.
                $automatic = ! $request->has('agents') && $commissionPolicy->manualParticipants($locked) === [];
                $originalParticipants = $locked->sale_commission_participants;
                if ($automatic) {
                    $sellerId = app(\App\Services\SalesAttributionService::class)->primarySellerId($locked);
                    $locked->sale_commission_participants = json_encode(array_map(fn ($row) => [
                        'agent_id' => $row['user_id'], 'role' => $row['user_id'] === $sellerId ? 'main' : 'assistant',
                        'commission_amount' => $row['amount'], 'commission_currency' => 'TJS',
                    ], $commissionPolicy->calculate($locked)['participant_commissions']), JSON_THROW_ON_ERROR);
                }
                $commissionPolicy->validateParticipants($locked, required: true);
                if ($automatic) {
                    $locked->sale_commission_participants = $originalParticipants;
                } elseif ($rental && count($commissionPolicy->manualParticipants($locked)) === 1) {
                    // A sole closer always gets the pool, including after future fee corrections.
                    $locked->sale_commission_participants = null;
                }
            }
            $locked->save();

            // 2️⃣ Агенты — заменяем только если клиент прислал список
            if (in_array($locked->moderation_status, ['sold', 'rented'], true) && $locked->sale_commission_policy) {
                $commissionPolicy->syncParticipants($locked);
            } elseif ($request->has('agents')) {
                $locked->saleAgents()->sync($this->saleAgentsSyncPayload($request->input('agents', [])));
            }
            // The property observer runs before pivot sync. Capture the complete
            // financial state inside this same transaction, including pivot-only edits.
            app(\App\Services\Kpi\ResultFactService::class)->record($locked,
                'deal-financials-'.\Illuminate\Support\Str::uuid(), $user->id, financialChangeOnly: true);
            $this->moderation->auditPropertyEvent($locked, $user, 'property_deal_status_changed', [
                'status_comment' => $request->status_comment,
            ]);

            return $locked->fresh();
        }, 3);

        return response()->json([
            'message' => 'Сделка успешно сохранена',
            'property_id' => $updated->id,
            'data' => $updated,
        ]);
    }

    private function saleAgentsSyncPayload(array $agents): array
    {
        $payload = collect($agents)
            ->filter(fn ($agent) => ! empty($agent['agent_id']))
            ->groupBy(fn ($agent) => (int) $agent['agent_id'])
            ->map(function ($group, $agentId) {
                $agent = collect($group)->first();

                return [
                    'agent_id' => (int) $agentId,
                    'pivot' => [
                        'role' => $agent['role'] ?? 'assistant',
                        'agent_commission_amount' => $agent['commission_amount'] ?? null,
                        // Older web/mobile clients sent a hidden USD default for amounts entered in somoni.
                        'agent_commission_currency' => 'TJS',
                        'agent_paid_at' => $agent['paid_at'] ?? null,
                    ],
                ];
            })
            ->values();


        return $payload
            ->mapWithKeys(fn (array $item) => [$item['agent_id'] => $item['pivot']])
            ->toArray();
    }
}
