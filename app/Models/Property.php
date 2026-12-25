<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Schema;

class Property extends Model
{
    use \App\Models\Concerns\ProjectsRopRelations;

    use HasFactory;

    public const LISTING_CONTENT_FIELDS = [
        'title',
        'owner_phone',
        'owner_name',
        'owner_client_id',
        'description',
        'type_id',
        'status_id',
        'building_type_id',
        'building_type_resolved_at',
        'location_id',
        'repair_type_id',
        'contract_type_id',
        'document_type_id',
        'price',
        'discount_price',
        'currency',
        'offer_type',
        'rooms',
        'youtube_link',
        'instagram_link',
        'total_area',
        'land_size',
        'living_area',
        'floor',
        'total_floors',
        'year_built',
        'condition',
        'construction_status',
        'renovation_permission_status',
        'bathroom_type',
        'apartment_type',
        'has_garden',
        'has_parking',
        'is_mortgage_available',
        'mortgage_availability_status',
        'is_from_developer',
        'landmark',
        'latitude',
        'longitude',
        'district',
        'address',
        'developer_id',
        'is_full_apartment',
        'is_for_aura',
        'parking_type_id',
        'heating_type_id',
    ];

    public const PUBLIC_MODERATION_STATUS = 'approved';

    public const CLOSED_MODERATION_STATUSES = [
        'closed',
        'sold',
        'rented',
        'archived',
        'inactive',
        'completed',
        'deleted',
        'rejected',
        'denied',
        'draft',
        'sold_by_owner',
    ];

    public const CLOSED_STATUS_SLUGS = [
        'closed',
        'sold',
        'rented',
        'archived',
        'inactive',
        'completed',
        'sold_by_owner',
    ];

    protected $appends = [
        'branch_group_id',
        'listing_updated_at',
        'public_price_badge',
    ];

    protected $casts = [
        'owner_price' => 'decimal:2',
        'listing_updated_at' => 'datetime',
        'listed_at' => 'datetime',
        'liquidity_calculated_at' => 'datetime',
        'approved_price' => 'decimal:2',
        'approved_discount_price' => 'decimal:2',
        'approved_effective_price' => 'decimal:2',
        'price_approved_at' => 'datetime',
        'approved_content_snapshot' => 'array',
        'moderation_version' => 'integer',
        'liquidity_score' => 'integer',
        'liquidity_confidence' => 'integer',
        'price_delta_pct' => 'decimal:2',
        'promotion_priority_score' => 'integer',
        'liquidity_business_priority' => 'boolean',
        'liquidity_business_priority_at' => 'datetime',
    ];

    protected $hidden = [
        'deposit_confirmed', 'rental_security_amount',
        'offer_source',
        'internal_notes',
        'owner_price',
        'non_client_views_count',
        'effective_price',
        'liquidity_score',
        'liquidity_category',
        'liquidity_confidence',
        'price_position',
        'price_delta_pct',
        'promotion_priority_score',
        'promotion_eligibility',
        'liquidity_business_priority',
        'liquidity_business_priority_comment',
        'liquidity_business_priority_by',
        'liquidity_business_priority_at',
        'liquidity_calculated_at',
        'liquidity_model_version',
        'approved_price',
        'approved_discount_price',
        'approved_effective_price',
        'approved_currency',
        'price_approved_at',
        'price_approved_by',
        'approved_content_snapshot',
        'duplicate_of_property_id',
        'moderation_version',
        'activePromotion',
    ];

    protected $fillable = [
        'offer_source',
        'internal_notes',
        'owner_price',
        'title',
        'description',
        'type_id',
        'status_id',
        'building_type_id',
        'building_type_resolved_at',
        'location_id',
        'repair_type_id',
        'price',
        'discount_price',
        'currency',
        'offer_type',
        'rooms',
        'youtube_link',
        'instagram_link',
        'total_area',
        'land_size',
        'living_area',
        'floor',
        'total_floors',
        'year_built',
        'condition',
        'construction_status',
        'renovation_permission_status',
        'bathroom_type',
        'apartment_type',
        'has_garden',
        'has_parking',
        'is_mortgage_available',
        'mortgage_availability_status',
        'is_from_developer',
        'moderation_status',
        'publication_status',
        'deal_status',
        'approved_price',
        'approved_discount_price',
        'approved_effective_price',
        'approved_currency',
        'price_approved_at',
        'price_approved_by',
        'approved_content_snapshot',
        'duplicate_of_property_id',
        'moderation_version',
        'landmark',
        'latitude',
        'longitude',
        'created_by',
        'agent_id',
        'co_owner_user_id',
        'external_agent_id',
        'external_property_request_id',
        'source_type',
        'branch_id',
        'branch_group_id',
        'district',
        'district_id',
        'address',
        'owner_phone',
        'listing_type',
        'contract_type_id',
        'document_type_id',
        'views_count',
        'owner_name',
        'owner_client_id',
        'object_key',
        'is_business_owner',
        'developer_id',
        'is_full_apartment',
        'is_for_aura',
        'parking_type_id',
        'heating_type_id',
        'rejection_comment',
        'status_comment',
        'sold_at',
        'sale_user_id',
        'actual_sale_price',
        'rental_monthly_amount',
        'rental_contract_amount',
        'deal_fx_rate',
        'actual_sale_currency',
        'received_commission_amount',
        'received_commission_currency',
        'company_commission_amount',
        'company_commission_currency',
        'money_holder',
        'money_received_at',
        'contract_signed_at',
        'deposit_confirmed', 'rental_security_amount',
        'deposit_amount',
        'deposit_currency',
        'deposit_received_at',
        'deposit_taken_at',
        'deposit_user_id',
        'buyer_full_name',
        'buyer_phone',
        'buyer_client_id',
        'company_expected_income',
        'company_expected_income_currency',
        'planned_contract_signed_at',
        'listed_at',
        'liquidity_score',
        'liquidity_category',
        'liquidity_confidence',
        'price_position',
        'price_delta_pct',
        'promotion_priority_score',
        'promotion_eligibility',
        'liquidity_business_priority',
        'liquidity_business_priority_comment',
        'liquidity_business_priority_by',
        'liquidity_business_priority_at',
        'liquidity_calculated_at',
        'liquidity_model_version',
    ];

    protected static function booted(): void
    {
        static::creating(function (Property $property): void {
            if (
                Schema::hasColumn($property->getTable(), 'listing_updated_at')
                && empty($property->getAttributes()['listing_updated_at'])
            ) {
                $property->setAttribute('listing_updated_at', $property->created_at ?? now());
            }

            if (
                Schema::hasColumn($property->getTable(), 'listed_at')
                && empty($property->getAttributes()['listed_at'])
                && $property->moderation_status === self::PUBLIC_MODERATION_STATUS
            ) {
                $property->setAttribute('listed_at', $property->created_at ?? now());
            }
        });
    }

    public function getListingUpdatedAtAttribute($value)
    {
        $rawValue = $this->attributes['listing_updated_at'] ?? $value;

        return $rawValue !== null
            ? $this->asDateTime($rawValue)
            : $this->created_at;
    }

    public function markListingUpdated($at = null): bool
    {
        if (! Schema::hasColumn($this->getTable(), 'listing_updated_at')) {
            return false;
        }

        $this->setAttribute('listing_updated_at', $at ?? now());

        if (! $this->save()) {
            return false;
        }

        $this->refresh();

        return true;
    }

    public function type()
    {
        return $this->belongsTo(PropertyType::class);
    }

    public function buildingType()
    {
        return $this->belongsTo(BuildingType::class, Schema::hasColumn('properties', 'building_type_id') ? 'building_type_id' : 'status_id');
    }

    public function parking()
    {
        return $this->belongsTo(ParkingType::class, 'parking_type_id');
    }

    public function heating()
    {
        return $this->belongsTo(HeatingType::class, 'heating_type_id');
    }

    public function status()
    {
        return $this->belongsTo(PropertyStatus::class);
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function districtRelation()
    {
        return $this->belongsTo(District::class, 'district_id');
    }

    public function liquiditySnapshots()
    {
        return $this->hasMany(PropertyLiquiditySnapshot::class);
    }

    public function latestLiquiditySnapshot()
    {
        return $this->hasOne(PropertyLiquiditySnapshot::class)->latestOfMany('calculated_at');
    }



    public function latestSocialPromotion()
    {
        return $this->hasOne(PropertySocialPromotion::class)->ofMany(['created_at' => 'max', 'id' => 'max']);
    }

    public function socialPromotions()
    {
        return $this->hasMany(PropertySocialPromotion::class);
    }

    public function statusHistory()
    {
        return $this->hasMany(PropertyStatusHistory::class)->orderBy('changed_at');
    }

    public function publicPriceBadge(): ?array
    {
        if (
            $this->price_position !== 'below_market'
            || (int) $this->liquidity_score < (int) config('property-liquidity.liquid_score_threshold', 65)
            || (int) $this->liquidity_confidence < (int) config('property-liquidity.public_badge_minimum_confidence', 45)
        ) {
            return null;
        }

        return [
            'code' => 'below_market',
            'label' => 'Выгодная цена',
            'tooltip' => 'Цена за м² ниже, чем у похожих объектов этого типа в данном районе.',
            'explanation' => 'Платформа сравнила цену за квадратный метр с похожими активными объектами того же типа в данном районе: учитывались площадь и применимые характеристики объекта. Это информационная оценка на основе доступных объявлений, а не гарантия продажи или официальная оценка стоимости.',
        ];
    }

    public function getPublicPriceBadgeAttribute(): ?array
    {
        return $this->publicPriceBadge();
    }

    public function repairType()
    {
        return $this->belongsTo(RepairType::class);
    }

    public function photos()
    {
        return $this->hasMany(PropertyPhoto::class)->orderBy('position');
    }

    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'feature_property')
            ->withTimestamps();
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'property_tag')
            ->withTimestamps();
    }

    public function reels()
    {
        return $this->hasMany(Reel::class)->orderBy('sort_order')->orderByDesc('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function coOwner()
    {
        return $this->belongsTo(User::class, 'co_owner_user_id');
    }

    public function externalAgent()
    {
        return $this->belongsTo(User::class, 'external_agent_id');
    }

    public function externalPropertyRequest()
    {
        return $this->belongsTo(ExternalPropertyRequest::class, 'external_property_request_id');
    }

    public function ownerClient()
    {
        return $this->belongsTo(Client::class, 'owner_client_id');
    }

    public function buyerClient()
    {
        return $this->belongsTo(Client::class, 'buyer_client_id');
    }

    public function depositUser()
    {
        return $this->belongsTo(User::class, 'deposit_user_id');
    }

    public function saleUser()
    {
        return $this->belongsTo(User::class, 'sale_user_id');
    }

    public function deals()
    {
        return $this->hasMany(Deal::class, 'primary_property_id')->latest('id');
    }

    public function getCurrencySymbolAttribute(): string
    {
        return match ($this->currency) {
            'USD' => '$',
            'TJS' => 'смн',
            default => $this->currency,
        };
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    public function contractType()
    {
        return $this->belongsTo(ContractType::class);
    }

    public function documentType()
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function logs()
    {
        return $this->hasMany(PropertyLog::class)->latest();
    }

    public function moderationCases()
    {
        return $this->hasMany(PropertyModerationCase::class);
    }

    public function promotions()
    {
        return $this->hasMany(PropertyPromotion::class);
    }

    public function activePromotion()
    {
        return $this->hasOne(PropertyPromotion::class)->currentlyActive()
            ->whereHas('property', fn (Builder $properties) => $properties->publicSearchable())
            ->latestOfMany('starts_at');
    }

    public function getListingTypeAttribute($value): string
    {
        if (! $this->exists || (! $this->relationLoaded('activePromotion') && ! Schema::hasTable('property_promotions'))) {
            return (string) ($value ?: 'regular');
        }

        $promotion = $this->relationLoaded('activePromotion')
            ? $this->getRelation('activePromotion')
            : $this->activePromotion()->first();

        if (! $promotion || ! $promotion->starts_at || ! $promotion->ends_at
            || $promotion->starts_at->isFuture() || $promotion->ends_at->isPast()) {
            return 'regular';
        }

        return $promotion->type;
    }

    public function duplicateOf()
    {
        return $this->belongsTo(self::class, 'duplicate_of_property_id');
    }

    public function developer()
    {
        return $this->belongsTo(Developer::class);
    }

    public function saleAgents()
    {
        return $this->belongsToMany(User::class, 'property_agent_sales', 'property_id', 'agent_id')
            ->withPivot([
                'role',
                'agent_commission_amount',
                'agent_commission_currency',
                'agent_paid_at',
            ])
            ->withTimestamps();
    }

    public function getActualSaleCurrencySymbolAttribute(): string
    {
        return match ($this->actual_sale_currency) {
            'USD' => '$',
            'TJS' => 'смн',
            default => $this->actual_sale_currency,
        };
    }

    public function getCompanyCommissionCurrencySymbolAttribute(): string
    {
        return match ($this->company_commission_currency) {
            'USD' => '$',
            'TJS' => 'смн',
            default => $this->company_commission_currency,
        };
    }

    public function scopeSold($query)
    {
        return $query->whereNotNull('sold_at')
            ->whereIn('moderation_status', ['sold', 'rented', 'sold_by_owner']);
    }



    public function scopePublicSearchable(Builder $query): Builder
    {
        if (Schema::hasColumn($this->getTable(), 'publication_status')) {
            $query
                ->where('properties.publication_status', 'published')
                ->whereDoesntHave('moderationCases', fn (Builder $cases) => $cases
                    ->whereIn('status', [PropertyModerationCase::STATUS_OPEN, PropertyModerationCase::STATUS_REJECTED])
                    ->where('blocking', true))
                ->whereDoesntHave('moderationCases.duplicateCandidates', fn (Builder $candidates) => $candidates
                    ->where('decision', PropertyDuplicateCandidate::DECISION_CONFIRMED)
                    ->whereNull('reversed_at'));
        } else {
            $query
                ->where('properties.moderation_status', self::PUBLIC_MODERATION_STATUS)
                ->whereNotIn('properties.moderation_status', self::CLOSED_MODERATION_STATUSES);
        }

        // A deposit temporarily removes a listing from public results. Keep publication
        // approval intact so cancelling the deposit restores only eligible listings.
        $query->where(fn (Builder $state) => $state->whereNull('properties.moderation_status')
            ->orWhereNotIn('properties.moderation_status', ['deposit', 'sold', 'sold_by_owner', 'rented', 'denied']));
        if (Schema::hasColumn('properties', 'deal_status')) {
            $query->where(fn (Builder $state) => $state->whereNull('properties.deal_status')
                ->orWhereNotIn('properties.deal_status', ['deposit', 'sold', 'sold_by_owner', 'rented', 'client_denied']));
        }

        if (Schema::hasColumn('properties', 'sold_at')) {
            $query->whereNull('properties.sold_at');
        }

        if (Schema::hasTable('property_statuses')) {
            $query->whereDoesntHave('status', function (Builder $statusQuery) {
                $statusQuery->whereIn('slug', self::CLOSED_STATUS_SLUGS);
            });
        }

        return $query;
    }

    public function isDealClosed(): bool
    {
        return ! is_null($this->sold_at);
    }

    public function getBranchGroupIdAttribute($value): ?int
    {
        $ownBranchGroupId = $this->normalizeBranchGroupId(
            $value ?? ($this->attributes['branch_group_id'] ?? null)
        );

        if ($ownBranchGroupId !== null) {
            return $ownBranchGroupId;
        }

        return $this->resolveUserBranchGroupId(
            $this->agent_id,
            $this->relationLoaded('agent') ? $this->agent : null
        )
            ?? $this->resolveUserBranchGroupId(
                $this->created_by,
                $this->relationLoaded('creator') ? $this->creator : null
            )
            ?? $this->resolveUserBranchGroupId(
                $this->relationLoaded('creator') ? $this->creator?->id : null,
                $this->relationLoaded('creator') ? $this->creator : null
            );
    }

    private function resolveUserBranchGroupId($userId, ?User $loadedUser = null): ?int
    {
        if ($loadedUser && (int) $loadedUser->id === (int) $userId) {
            $branchGroupId = $this->normalizeBranchGroupId(
                $loadedUser->getAttributes()['branch_group_id'] ?? null
            );

            if ($branchGroupId !== null) {
                return $branchGroupId;
            }
        }

        if (empty($userId) || ! Schema::hasColumn('users', 'branch_group_id')) {
            return null;
        }

        return $this->normalizeBranchGroupId(
            User::query()->whereKey($userId)->value('branch_group_id')
        );
    }

    private function normalizeBranchGroupId($branchGroupId): ?int
    {
        if ($branchGroupId === null || $branchGroupId === '') {
            return null;
        }

        return (int) $branchGroupId;
    }

    public function needsReopening(): bool
    {
        return $this->sold_at !== null
            || in_array($this->deal_status, ['sold', 'sold_by_owner', 'rented', 'client_denied'], true)
            || in_array($this->publication_status, ['archived', 'draft'], true)
            || in_array($this->moderation_status, self::CLOSED_MODERATION_STATUSES, true)
            || (Schema::hasTable('property_statuses') && $this->status()->whereIn('slug', self::CLOSED_STATUS_SLUGS)->exists());
    }

    /** A draft/rejection is resubmittable; a closed deal requires an explicit return. */
    public function hasClosedDealState(): bool
    {
        return $this->sold_at !== null
            || in_array($this->deal_status, ['sold', 'sold_by_owner', 'rented', 'client_denied'], true)
            || in_array($this->moderation_status, ['sold', 'sold_by_owner', 'rented', 'denied'], true)
            || (Schema::hasTable('property_statuses') && $this->status()->whereIn('slug', self::CLOSED_STATUS_SLUGS)->exists());
    }

    public function requiresExplicitReopening(): bool
    {
        return $this->hasClosedDealState()
            || $this->publication_status === 'archived'
            || $this->moderation_status === 'deleted';
    }
}
