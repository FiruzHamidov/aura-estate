<?php

namespace App\Services\AgentWorkspace;

use App\Services\DealOrganization;
use App\Services\SalesAttributionService;
use App\Support\BranchVisibility;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The moderation participant list is the authority for agent commissions. */
final class ListingPerformance
{
    public function forMonth(string $month, string $category = 'all', bool $withClosingOrganization = false): Collection
    {
        $start = CarbonImmutable::parse($month.'-01', 'Asia/Dushanbe');

        return $this->forPeriod($start, $start->addMonth(), $category, includeUndated: true, withClosingOrganization: $withClosingOrganization);
    }

    public function forPeriod(CarbonImmutable $start, CarbonImmutable $until, string $category = 'all', bool $includeUndated = false, bool $withClosingOrganization = false): Collection
    {
        $zone = config('app.timezone', 'Asia/Dushanbe');
        $end = $until->min(CarbonImmutable::now('Asia/Dushanbe'));
        $query = DB::table('properties')->whereIn('moderation_status', ['sold', 'rented'])
            ->where(function ($q) use ($start, $end, $zone, $includeUndated) {
                $q->where('sold_at', '>=', $start->setTimezone($zone)->toDateTimeString())
                    ->where('sold_at', '<', $end->setTimezone($zone)->toDateTimeString());
                if ($includeUndated) $q->orWhereNull('sold_at');
            });
        if (Schema::hasColumn('properties', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        BranchVisibility::records($query, 'properties');
        $columns = array_intersect(['id', 'agent_id', 'created_by', 'sale_agent_id', 'sale_user_id',
            'moderation_status', 'sold_at', 'sale_commission_participants', 'deal_fx_rate', 'company_commission_amount', 'company_commission_currency'], Schema::getColumnListing('properties'));
        $attribution = app(SalesAttributionService::class);
        $query->select(array_values($columns));
        if ($withClosingOrganization) {
            $history = app(DealOrganization::class);
            $seller = $attribution->primarySellerExpression();
            foreach (['branch_id', 'branch_group_id'] as $field) {
                $query->selectRaw($history->expression($field, $seller)." AS closing_{$field}");
            }
        }
        $properties = $query->get();
        $participants = Schema::hasTable('property_agent_sales')
            ? DB::table('property_agent_sales')->whereIn('property_id', $properties->pluck('id'))->orderBy('id')->get()->groupBy('property_id')
            : collect();
        $userIds = $participants->flatten(1)->pluck('agent_id')->merge($properties->map(fn ($p) => $attribution->primarySellerId($p)))
            ->merge($properties->map(fn ($p) => $attribution->listingAgentId($p)));
        $users = DB::table('users')->whereIn('id', $userIds)->get(['id', 'branch_id', 'branch_group_id'])->keyBy('id');

        return $properties->map(function ($property) use ($participants, $users, $attribution, $zone, $category) {
            $members = $participants->get($property->id, collect());
            $listingAgentId = $attribution->listingAgentId($property);
            $closingAgentId = $attribution->primarySellerId($property);
            if ($property->moderation_status === 'sold' && $closingAgentId > 0 && $members->isNotEmpty() && ! $members->contains('agent_id', $closingAgentId)) {
                // A seller can close the deal without receiving part of the manual payout.
                $members = $members->push((object) ['agent_id' => $closingAgentId, 'role' => 'main', 'agent_commission_amount' => 0]);
            }
            if (in_array($category, ['listing', 'closing'], true)) {
                $agentId = $category === 'listing' ? $listingAgentId : $closingAgentId;
                $members = $members->where('agent_id', $agentId);
                if ($members->isEmpty()) {
                    $members = collect([(object) ['agent_id' => $agentId, 'role' => $category]]);
                }
            }
            if ($members->isEmpty()) {
                // Legacy/rental closings still count; never invent an agent commission
                // from the company's income or from the property's asking price.
                $members = collect([(object) ['agent_id' => $attribution->primarySellerId($property), 'role' => 'main']]);
            }
            // The payroll pivot combines both sides into one amount per employee.
            $teams = [];
            if ($property->moderation_status === 'sold') {
                $roster = json_decode($property->sale_commission_participants ?? '[]', true);
                foreach (is_array($roster) ? $roster : [] as $entry) {
                    if (isset($entry['agent_id']) && in_array($entry['team'] ?? null, ['sale', 'listing'], true)) {
                        $teams[(int) $entry['agent_id']][$entry['team']] = true;
                    }
                }
            }
            $rows = $members->unique('agent_id')->map(function ($member) use ($users, $teams, $closingAgentId, $listingAgentId, $property) {
                $id = (int) $member->agent_id;
                $sides = $teams[$id] ?? [];
                if (! $sides && $property->moderation_status === 'sold') {
                    if ($id === $closingAgentId) $sides['sale'] = true;
                    if ($id === $listingAgentId) $sides['listing'] = true;
                }
                $amount = $member->agent_commission_amount ?? null;
                // Participant payouts were entered in somoni, including legacy rows mislabeled USD.
                $currency = 'TJS';
                $minor = $this->commissionMinor($amount);
                $user = $users->get($member->agent_id);

                return ['agent_id' => $id, 'teams' => array_keys($sides), 'role' => $member->role ?? 'assistant',
                    'branch_id' => $user?->branch_id, 'branch_group_id' => $user?->branch_group_id,
                    'commission' => $amount === null ? null : (string) $amount, 'currency' => $currency,
                    'credit_minor' => $minor, 'commission_issue' => null];
            })->all();

            return ['transaction_id' => (int) $property->id, 'property_id' => (int) $property->id,
                'listing_agent_id' => $listingAgentId, 'closing_agent_id' => $closingAgentId,
                'closing_branch_id' => $property->closing_branch_id ?? null,
                'closing_branch_group_id' => $property->closing_branch_group_id ?? null,
                'kind' => $property->moderation_status === 'sold' ? 'sale' : 'rental',
                'closed_at' => $property->sold_at ? CarbonImmutable::parse($property->sold_at, $zone)->utc()->toDateTimeString() : null,
                'company_income_minor' => $this->commissionMinor(\App\Services\Kpi\ResultAmount::convert($property->company_commission_amount ?? null, $property->company_commission_currency ?? null, 'TJS', $property->deal_fx_rate ?? null)),
                'fx_rate' => isset($property->deal_fx_rate) ? (string) $property->deal_fx_rate : null, 'participants' => $rows];
        });
    }

    public function recordContribution(array &$agents, array $closing, array $participant): bool
    {
        $id = $participant['agent_id'];
        $agents[$id] ??= ['agent_id' => $id, 'score_minor' => 0, '_deals' => [], '_branches' => [], 'missing_commission_count' => 0];
        $agents[$id]['score_minor'] += $participant['credit_minor'] ?? 0;
        $agents[$id]['missing_commission_count'] += $participant['credit_minor'] === null ? 1 : 0;
        $countsAsClosing = $closing['kind'] !== 'sale' || $id === $closing['closing_agent_id'];
        if ($countsAsClosing) $agents[$id]['_deals'][$closing['property_id']] = true;

        return $countsAsClosing;
    }

    private function commissionMinor(mixed $amount): ?int
    {
        if ($amount === null) {
            return null;
        }
        try {
            $value = BigDecimal::of((string) $amount);
            if ($value->isNegative()) {
                return null;
            }

            return $value->multipliedBy(100)->toScale(0, RoundingMode::HALF_UP)->toInt();
        } catch (MathException) {
            return null;
        }
    }

    public function matchesCategory(array $closing, array $participant, string $category): bool
    {
        return match ($category) {
            'listing' => $closing['kind'] === 'sale' && $participant['agent_id'] === $closing['listing_agent_id'],
            'closing' => $closing['kind'] === 'sale' && $participant['agent_id'] === $closing['closing_agent_id'],
            'rental' => $closing['kind'] === 'rental',
            'main', 'assistant', 'partner' => $participant['role'] === $category,
            default => true,
        };
    }
}
