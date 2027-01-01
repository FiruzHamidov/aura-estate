<?php

namespace App\Services\PropertyModeration;

use App\Models\Property;
use App\Models\PropertyDuplicateCandidate;
use App\Models\PropertyModerationCase;
use App\Models\PropertyModerationEvent;
use App\Models\PropertyPromotion;
use App\Models\User;
use App\Support\RopGroupAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

final class PropertyModerationAccess
{
    public function canCreate(User $user): bool
    {
        return $user->hasPermission('properties.create');
    }

    /** Read-only access to the closed stages exposed by the property control report. */
    public function canViewClosedProperty(User $user, Property $property): bool
    {
        if ($user->usesAssignedGroupScope() && ! app(RopGroupAccess::class)->allows($user, $property)) return false;

        if ($property->moderation_status === 'deposit' && ($user->hasPermission('properties.deposit.view') || $user->hasPermission('properties.deposit.custody'))) return true;

        return $user->hasPermission('properties.closed.view')
            && in_array($property->moderation_status, config('security-property-control.report_statuses', []), true);
    }

    public function canAdjustSaleSplit(User $user, Property $sale): bool
    {
        return in_array($sale->moderation_status, ['sold', 'rented'], true) && $sale->sale_commission_policy && $this->canAdjustCommission($user, $sale);
    }

    public function canCompleteRental(User $user, Property $property): bool
    {
        return $property->moderation_status === 'rented' && $property->received_commission_amount === null
            && $this->canAdjustCommission($user, $property);
    }

    public function rentalAgents(Property $property): Builder
    {
        return User::query()->where(function ($query) use ($property) {
            $query->where(fn ($staff) => $staff->activeForSelection()
                ->when($property->branch_id, fn ($q, $branch) => $q->where('branch_id', $branch))
                ->whereHas('role', fn ($role) => $role->withPermission('users.subject.public_agent')))
                ->orWhereIn('id', array_filter([$property->sale_user_id, $property->agent_id]));
        });
    }

    private function canAdjustCommission(User $user, Property $sale): bool
    {
        if (! in_array($user->role?->slug, ['accountant', 'admin', 'superadmin'], true)
            || ! $user->hasPermission('properties.sale.adjust_split')
            || (! $this->canViewClosedProperty($user, $sale) && ! $this->canEdit($user, $sale))) {
            return false;
        }
        if ($user->hasPermission('property_reports.scope.branch')) {
            return $user->branch_id && $user->branch_id == $sale->branch_id;
        }
        if ($user->hasPermission('property_reports.scope.group')) {
            return $user->branch_group_id && $user->branch_group_id == $sale->branch_group_id && $user->branch_id == $sale->branch_id;
        }
        return $user->hasPermission('property_reports.scope.all');
    }

    public function canEdit(User $user, Property $property): bool
    {
        if ($user->usesAssignedGroupScope() && ! app(RopGroupAccess::class)->allows($user, $property)) {
            return false;
        }
        if (! $user->hasPermission('properties.edit')) {
            return false;
        }

        if ($user->hasPermission('properties.manage_all')) {
            return true;
        }

        if (in_array((int) $user->id, array_filter([
            (int) $property->created_by,
            (int) $property->agent_id,
            (int) ($property->co_owner_user_id ?? 0),
        ]), true)) {
            return true;
        }

        if ($user->hasPermission('properties.edit.group')) {
            if ($user->branch_group_id !== null
                && $this->propertyBranchGroupId($property) === (int) $user->branch_group_id) return true;
        }

        if ($user->hasPermission('properties.edit.branch')) {
            return $user->branch_id !== null
                && $this->propertyBranchId($property) === (int) $user->branch_id;
        }

        return false;
    }

    public function canClarifyAsSupervisor(User $user, Property $property): bool
    {
        if ($user->status !== User::STATUS_ACTIVE || !$user->hasPermission('properties.duplicates.view')) {
            return false;
        }
        $withinScope = match ($user->role?->slug) {
            'rop' => app(RopGroupAccess::class)->allows($user, $property),
            'branch_director' => $user->branch_id && $this->propertyBranchId($property) === (int) $user->branch_id,
            default => false,
        };

        return $withinScope && ($this->canEdit($user, $property) || $this->canModerate($user, $property));
    }

    public function canPublishUnderResponsibility(User $user, Property $property): bool
    {
        return $user->status === User::STATUS_ACTIVE
            && !\App\Support\ClientPresentation::enabled()
            && $this->canModerate($user, $property)
            && ($this->canClarifyAsSupervisor($user, $property) || $this->duplicateAdmin($user));
    }

    /** Bind consent to the exact checks shown, including changes without a listing edit. */
    public function responsibilitySnapshot(User $user, Property $property, \Illuminate\Support\Collection $cases): ?string
    {
        if ($property->publication_status !== 'pending' || $property->moderation_status !== 'pending'
            || $property->requiresExplicitReopening() || $property->duplicate_of_property_id
            || ($property->deal_status ?? 'available') !== 'available' || $cases->isEmpty()
            || !$this->canPublishUnderResponsibility($user, $property)) {
            return null;
        }
        if ($property->moderationCases()->where('status', 'rejected')->where('blocking', true)->exists()
            || $property->moderationCases()->whereHas('duplicateCandidates', fn ($q) => $q
                ->where('decision', PropertyDuplicateCandidate::DECISION_CONFIRMED)->whereNull('reversed_at'))->exists()) {
            return null;
        }

        $snapshot = [$property->id, $property->moderation_version, $user->id];
        foreach ($cases->sortBy('id') as $case) {
            $case->setRelation('property', $property);
            if (\App\Jobs\ReviewListingChanges::incomplete($case)) {
                $snapshot[] = [$case->id, $case->version, 'incomplete_ai'];
                continue;
            }
            if ((!$case->blocking && isset($case->proposed_snapshot['staged_fields']))
                || $case->type === PropertyModerationCase::TYPE_APPEAL || $case->escalated_at
                || ($case->type !== PropertyModerationCase::TYPE_DUPLICATE && !$this->canDecideCase($user, $case))) {
                return null;
            }
            $snapshot[] = [$case->id, $case->version];
            if ($case->type !== PropertyModerationCase::TYPE_DUPLICATE) continue;

            $check = Schema::hasTable('property_duplicate_checks')
                ? \Illuminate\Support\Facades\DB::table('property_duplicate_checks')
                    ->where('moderation_case_id', $case->id)->latest('id')->first() : null;
            if (($check && $check->status !== 'completed')
                || (!$check && in_array('automatic_duplicate_check', $case->reason_codes ?? [], true))) {
                return null;
            }
            $snapshot[] = [$check?->id, $case->duplicateCandidates->sortBy('id')->map(
                fn ($candidate) => [$candidate->id, $candidate->candidate_property_id, $candidate->decision]
            )->values()->all()];
        }

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    public function canArchiveListing(User $user, Property $property): bool
    {
        return ! $user->hasRole('agent') && $this->canEdit($user, $property);
    }

    public function canViewHistory(User $user, Property $property): bool
    {
        if ($user->usesAssignedGroupScope() && ! app(RopGroupAccess::class)->allows($user, $property)) return false;

        return $user->hasPermission('properties.history.view')
            && ($this->canEdit($user, $property)
                || $this->canViewClosedProperty($user, $property)
                || ($user->hasPermission('properties.history.published')
                    && Property::query()->publicSearchable()->whereKey($property->id)->exists()));
    }

    public function canRefreshListingDate(User $user, Property $property): bool
    {
        return $user->hasPermission('properties.listing_date.refresh') && $this->canEdit($user, $property);
    }

    public function canManageCoOwner(User $user, Property $property): bool
    {
        return $user->hasPermission('properties.co_owner.manage') && $this->canEdit($user, $property);
    }

    public function canTransfer(User $user, Property $property): bool
    {
        return $user->hasPermission('properties.transfer') && $this->canModerate($user, $property);
    }

    public function canRequestPromotion(User $user, Property $property): bool
    {
        return $user->hasPermission('properties.promotions.request') && $this->canEdit($user, $property);
    }

    public function canManagePromotion(User $user, Property $property): bool
    {
        return $user->hasPermission('properties.promotions.manage') && $this->canModerate($user, $property);
    }

    public function canManageDeal(User $user, Property $property): bool
    {
        if ($user->usesAssignedGroupScope() && ! app(RopGroupAccess::class)->allows($user, $property)) return false;

        return $user->hasPermission('properties.deal.manage')
            && ($this->canEdit($user, $property) || $user->hasPermission('properties.deal.colleague'));
    }

    /** Deal participants may read their closed deal, without gaining general listing edit rights. */
    public function canViewParticipatingDeal(User $user, Property $property): bool
    {
        if (! $this->canManageDeal($user, $property)
            || ! in_array($property->deal_status ?? $property->moderation_status, ['deposit', 'sold', 'sold_by_owner', 'rented'], true)) {
            return false;
        }
        return in_array((int) $user->id, [(int) $property->deposit_user_id, (int) $property->sale_user_id], true)
            || (Schema::hasTable('property_agent_sales') && $property->saleAgents()->where('users.id', $user->id)->exists());
    }

    public function canModerate(User $user, Property $property): bool
    {
        if ($user->usesAssignedGroupScope() && ! app(RopGroupAccess::class)->allows($user, $property)) {
            return false;
        }
        if (! $user->hasPermission('properties.moderate')) {
            return false;
        }

        if ($user->hasPermission('properties.manage_all')) {
            return true;
        }

        return $user->branch_id !== null
            && $this->propertyBranchId($property) === (int) $user->branch_id;
    }

    public function scopeModeratable(Builder $query, User $user): Builder
    {
        if (! $user->hasPermission('properties.moderate')) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->usesAssignedGroupScope()) {
            return app(RopGroupAccess::class)->scope($query, $user, 'properties.branch_group_id', 'properties.branch_id');
        }
        if ($user->hasPermission('properties.manage_all')) {
            return $query;
        }
        if (! $user->branch_id) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $properties) use ($user): void {
            $properties->where('branch_id', $user->branch_id)
                ->orWhere(function (Builder $fallback) use ($user): void {
                    $fallback->whereNull('branch_id')->where(function (Builder $assigned) use ($user): void {
                        $assigned->whereHas('agent', fn (Builder $agent) => $agent->where('branch_id', $user->branch_id))
                            ->orWhere(function (Builder $unassigned) use ($user): void {
                                $unassigned->whereDoesntHave('agent', fn (Builder $agent) => $agent->whereNotNull('branch_id'))
                                    ->whereHas('creator', fn (Builder $creator) => $creator->where('branch_id', $user->branch_id));
                            });
                    });
                });
        });
    }

    public function duplicateAdmin(User $user, string $ability = 'resolve'): bool
    {
        return in_array($user->role?->slug, ['admin', 'superadmin'], true)
            && ! $user->usesAssignedGroupScope()
            && $user->hasPermission('properties.moderate')
            && $user->hasPermission('properties.duplicates.'.$ability);
    }

    public function canDecideCase(User $user, PropertyModerationCase $case): bool
    {
        return $this->decisionBlockReason($user, $case) === null;
    }

    public function decisionBlockReason(User $user, PropertyModerationCase $case): ?string
    {
        $case->loadMissing(['property', 'parentCase']);
        if (! $this->canModerate($user, $case->property)) {
            return 'outside_moderation_scope';
        }

        if (($case->type === PropertyModerationCase::TYPE_DUPLICATE && ! $this->duplicateAdmin($user))
            || ($case->type === PropertyModerationCase::TYPE_APPEAL && $case->parentCase?->type === PropertyModerationCase::TYPE_DUPLICATE
                && ! $this->duplicateAdmin($user, 'override'))) {
            return 'duplicate_admin_required';
        }

        if ($case->type === PropertyModerationCase::TYPE_DUPLICATE && \App\Services\PropertyDuplicate\DuplicatePublicationGuard::running($case)) {
            return 'duplicate_check_running';
        }

        if ($case->type === PropertyModerationCase::TYPE_PRICE_INCREASE && $case->escalated_at
            && $case->property->moderationCases()->open()->where('type', PropertyModerationCase::TYPE_DUPLICATE)->exists()) {
            return 'duplicate_admin_required';
        }

        if ($case->escalated_at && ($user->usesAssignedGroupScope() || ! $user->hasPermission('properties.manage_all'))) {
            return 'duplicate_escalated';
        }

        // ROP+ may review their own proposals, within their existing branch scope.
        // Appeals still require someone other than the original decision maker.
        if ($case->type === PropertyModerationCase::TYPE_APPEAL && (
            (int) $case->parentCase?->decided_by === (int) $user->id
            || $case->parentCase?->duplicateCandidates()->where('decided_by', $user->id)->exists()
        )) {
            return 'appeal_reviewer_conflict';
        }

        return null;
    }

    public function capabilities(?User $user, Property $property): array
    {
        if (! $user) {
            return [
                'can_edit' => false,
                'can_submit' => false,
                'can_moderate' => false,
                'can_approve' => false,
                'can_approve_all' => false,
                'can_resolve_duplicate' => false,
                'can_mark_duplicate' => false,
                'can_appeal' => false,
                'can_resolve_appeal' => false,
                'can_manage_co_owner' => false,
                'can_transfer' => false,
                'can_manage_deal' => false,
                'can_assign_deal_users' => false,
                'can_reopen_listing' => false,
                'can_withdraw_promotion_request' => false,
                'can_revoke_promotion' => false,
                'can_reject_promotion' => false,
                'can_request_promotion' => false,
                'can_approve_promotion' => false,
                'can_manage_promotion_directly' => false,
                'can_withdraw_changes' => false,
                'can_withdraw_listing' => false,
                'can_archive_listing' => false,
                'submit_requires_review' => false,
            ];
        }

        $canEdit = $this->canEdit($user, $property);
        $canModerate = $this->canModerate($user, $property);
        $requiresReturn = $property->requiresExplicitReopening();
        $openCases = Schema::hasTable('property_moderation_cases')
            ? $property->moderationCases()->open()->with(['parentCase', 'duplicateCandidates'])->get()
            : collect();
        $decidableCases = $openCases->filter(fn (PropertyModerationCase $case) => $this->canDecideCase($user, $case));
        $canApproveDuplicateAppeal = $property->duplicate_of_property_id !== null
            && ! $property->hasClosedDealState()
            && $decidableCases->contains(fn (PropertyModerationCase $case) => $case->type === PropertyModerationCase::TYPE_APPEAL
                && $case->parentCase?->type === PropertyModerationCase::TYPE_DUPLICATE);
        $ownsProperty = in_array((int) $user->id, array_filter([
            (int) $property->created_by,
            (int) $property->agent_id,
            (int) ($property->co_owner_user_id ?? 0),
        ]), true);
        $hasBlockingCase = $openCases->contains(fn (PropertyModerationCase $case) => $case->blocking);
        $isPublished = Schema::hasColumn('properties', 'publication_status')
            ? $property->publication_status === 'published' && ! $hasBlockingCase
            : $property->moderation_status === Property::PUBLIC_MODERATION_STATUS;
        $requestedPromotions = Schema::hasTable('property_promotions')
            ? $property->promotions()->where('status', PropertyPromotion::STATUS_REQUESTED)->get()
            : collect();

        return [
            'can_edit' => $canEdit,
            'can_submit' => $canEdit && ! $requiresReturn,
            'can_moderate' => $canEdit || $canModerate,
            'can_approve' => (! $requiresReturn && $decidableCases->isNotEmpty()) || $canApproveDuplicateAppeal,
            'responsibility_snapshot' => $this->responsibilitySnapshot($user, $property, $openCases),
            'can_approve_all' => ! $requiresReturn && $openCases->isNotEmpty()
                && $decidableCases->count() === $openCases->count()
                && ! $openCases->contains('type', PropertyModerationCase::TYPE_APPEAL)
                && ! $openCases->contains(fn (PropertyModerationCase $case) => $case->type === PropertyModerationCase::TYPE_DUPLICATE
                    && $case->duplicateCandidates->contains('decision', PropertyDuplicateCandidate::DECISION_PENDING)
                ),
            'can_merge_duplicate' => $canModerate && $this->duplicateAdmin($user, 'merge') && $this->duplicateAdmin($user),
            'can_mark_duplicate' => $canModerate && $this->duplicateAdmin($user)
                && !$openCases->contains(fn ($case) => $case->type === PropertyModerationCase::TYPE_DUPLICATE && ! $decidableCases->contains($case))
                && in_array($property->publication_status, ['published', 'pending'], true)
                && ! $property->needsReopening()
                && ! $openCases->contains(fn ($case) => $case->escalated_at && ! $decidableCases->contains($case))
                && ! $openCases->contains('type', PropertyModerationCase::TYPE_APPEAL),
            'can_resolve_duplicate' => $decidableCases->contains('type', PropertyModerationCase::TYPE_DUPLICATE),
            'can_appeal' => $canEdit && (! $property->duplicate_of_property_id || $user->hasPermission('properties.duplicates.appeal')) && Schema::hasTable('property_moderation_cases') && $property->moderationCases()
                ->whereIn('status', [PropertyModerationCase::STATUS_REJECTED, PropertyModerationCase::STATUS_MERGED])
                ->exists(),
            'can_resolve_appeal' => $decidableCases->contains('type', PropertyModerationCase::TYPE_APPEAL),
            'can_manage_co_owner' => $this->canManageCoOwner($user, $property),
            'can_transfer' => $this->canTransfer($user, $property),
            'can_manage_deal' => $this->canManageDeal($user, $property),
            'can_assign_deal_users' => $this->canManageDeal($user, $property) && $user->hasPermission('properties.deal.assign_users'),
            'can_reopen_listing' => $canModerate && ! $property->duplicate_of_property_id && $property->needsReopening(),
            'can_withdraw_promotion_request' => $this->canRequestPromotion($user, $property),
            'can_revoke_promotion' => $this->canManagePromotion($user, $property),
            'can_reject_promotion' => $this->canManagePromotion($user, $property) && $requestedPromotions->isNotEmpty(),
            'can_request_promotion' => $this->canRequestPromotion($user, $property) && in_array($property->publication_status, ['published', 'pending'], true) && $requestedPromotions->isEmpty(),
            'can_approve_promotion' => $this->canManagePromotion($user, $property) && $isPublished && $requestedPromotions->isNotEmpty(),
            'can_manage_promotion_directly' => $this->canManagePromotion($user, $property) && $this->canRequestPromotion($user, $property) && $isPublished,
            'can_withdraw_changes' => $canEdit && ! $requiresReturn,
            'can_withdraw_listing' => $canEdit,
            'can_archive_listing' => $this->canArchiveListing($user, $property),
            'submit_requires_review' => $canEdit && (array) $property->approved_content_snapshot !== [],
        ];
    }

    private function propertyBranchId(Property $property): int
    {
        if ($property->branch_id) {
            return (int) $property->branch_id;
        }

        $property->loadMissing(['agent', 'creator']);

        return (int) ($property->agent?->branch_id ?: $property->creator?->branch_id ?: 0);
    }

    private function propertyBranchGroupId(Property $property): int
    {
        if ($property->branch_group_id) {
            return (int) $property->branch_group_id;
        }

        $property->loadMissing(['agent', 'creator']);

        return (int) ($property->agent?->branch_group_id ?: $property->creator?->branch_group_id ?: 0);
    }
}
