<?php

namespace App\Services;

use App\Models\Property;
use App\Models\Setting;
use App\Services\Kpi\ResultAmount;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Split the received fee by configured weights; never invent revenue from the asking/closing price. */
final class SaleCommissionPolicy
{
    private const RENTAL = ['kind' => 'rental', 'total_percent' => 100, 'company_percent' => 40, 'listing_share_percent' => 0];

    public const KEY = 'sale_commission_policy';
    public const DEFAULTS = ['total_percent' => 2, 'company_percent' => 1, 'listing_share_percent' => 50];

    public function current(): array
    {
        $saved = Schema::hasTable('settings') ? Setting::find(self::KEY)?->value : null;
        return array_replace(self::DEFAULTS, json_decode($saved ?? '{}', true) ?: []);
    }

    public function rates(object $property): array
    {
        $saved = $property->sale_commission_policy ?? null;
        return is_array($saved) ? $saved : (json_decode($saved ?? 'null', true) ?? self::DEFAULTS);
    }

    public function calculate(object $property): array
    {
        $rates = $this->rates($property);
        $total = ResultAmount::convert($property->received_commission_amount ?? null,
            $property->received_commission_currency ?? null, 'TJS', $property->deal_fx_rate ?? null);
        $percent = fn ($amount, $rate) => $amount === null ? null : BigDecimal::of((string) $amount)
            ->multipliedBy((string) $rate)->dividedBy(100, 2, RoundingMode::HALF_UP)->toFloat();
        $company = $total === null ? null : BigDecimal::of((string) $total)
            ->multipliedBy((string) $rates['company_percent'])
            ->dividedBy((string) $rates['total_percent'], 2, RoundingMode::HALF_UP)->toFloat();
        if (isset($rates['fixed_company_cents']) && ($rates['kind'] ?? null) === 'rental') {
            $company = $rates['fixed_company_cents'] / 100;
            if ($total === null || $total < $company) {
                throw ValidationException::withMessages(['received_commission_amount' => 'Комиссия меньше сохранённого дохода компании или не указан курс.']);
            }
        }
        $pool = $total === null ? null : round($total - $company, 2);
        if (isset($rates['dispute'])) {
            $company = $rates['dispute']['company_cents'] / 100;
            $pool = $rates['dispute']['pool_cents'] / 100;
        }
        $attribution = app(SalesAttributionService::class);
        $seller = $attribution->primarySellerId($property);
        $rental = ($rates['kind'] ?? null) === 'rental';
        $owner = $rental ? $seller : $attribution->listingAgentId($property);
        $manual = $this->manualParticipants($property);
        // One employee may contribute on both sides; payroll must receive their combined amount once.
        $participants = collect($manual)->groupBy('agent_id')->map(function ($rows, $id) {
            $complete = $rows->every(fn ($row) => isset($row['commission_amount']) && $row['commission_amount'] !== '');
            return ['user_id' => (int) $id, 'amount' => $complete ? round($rows->sum('commission_amount'), 2) : null, 'currency' => 'TJS'];
        })->values()->all();
        if ($manual === [] && $seller > 0) {
            $ownerAmount = $owner > 0 && $owner !== $seller ? $percent($pool, $rates['listing_share_percent']) : 0;
            $participants[] = ['user_id' => $seller, 'amount' => $pool === null ? null : round($pool - $ownerAmount, 2), 'currency' => 'TJS'];
            if ($owner > 0 && $owner !== $seller) {
                $participants[] = ['user_id' => $owner, 'amount' => $ownerAmount, 'currency' => 'TJS'];
            }
        }
        return ['company_commission_amount' => $company, 'company_commission_currency' => 'TJS',
            'participant_commissions' => $participants];
    }

    public function manualParticipants(object $property): array
    {
        $saved = $property->sale_commission_participants ?? null;
        $rows = is_array($saved) ? $saved : (json_decode($saved ?? 'null', true) ?? []);
        // An old roster without any entered amounts is not a manual allocation.
        // Explicit zero and partially entered allocations must remain manual.
        return array_filter($rows, fn ($row) => isset($row['commission_amount']) && $row['commission_amount'] !== '') ? $rows : [];
    }

    public function validateParticipants(Property $property, bool $required = false): void
    {
        $raw = $property->sale_commission_participants;
        $rows = is_array($raw) ? $raw : (json_decode($raw ?? 'null', true) ?? []);
        if ($required && $rows === []) {
            throw ValidationException::withMessages(['agents' => 'Укажите участников сделки и распределите агентскую часть комиссии.']);
        }
        $manual = $required ? $rows : $this->manualParticipants($property);
        if ($manual === []) return;
        if ($required && ! in_array(app(SalesAttributionService::class)->primarySellerId($property), array_map(fn ($row) => (int) ($row['agent_id'] ?? 0), $manual), true)) {
            throw ValidationException::withMessages(['agents' => 'Добавьте сотрудника, закрывшего сделку, в распределение комиссии.']);
        }
        $financials = $this->calculate($property);
        $gross = ResultAmount::convert($property->received_commission_amount, $property->received_commission_currency, 'TJS', $property->deal_fx_rate);
        if ($gross === null) {
            throw ValidationException::withMessages(['deal_fx_rate' => 'Для проверки сумм участников укажите курс фактически полученной комиссии.']);
        }
        $split = $this->rates($property)['dispute'] ?? null;
        $expected = $split['pool_cents'] ?? (int) round(($gross - $financials['company_commission_amount']) * 100);
        if ($split && $split['company_cents'] + $expected > (int) round($gross * 100)) {
            throw ValidationException::withMessages(['agents' => 'Сумма выплат превышает полученную комиссию.']);
        }
        $sum = 0;
        foreach ($manual as $index => $row) {
            if (! isset($row['commission_amount']) || ! is_numeric($row['commission_amount']) || $row['commission_amount'] < 0) {
                throw ValidationException::withMessages(["agents.$index.commission_amount" => 'Укажите сумму участника в сомони.']);
            }
            $sum += (int) round($row['commission_amount'] * 100);
        }
        if ($sum !== $expected) {
            throw ValidationException::withMessages(['agents' => 'Сумма вознаграждений участников должна составлять '.number_format($expected / 100, 2, '.', '').' TJS.']);
        }
        // Disputed sales keep the original roster and its proportions, including rounding.
        if ($split) return;
        if (collect($manual)->contains(fn ($row) => isset($row['team']))) {
            $rates = $this->rates($property);
            $listingPool = (int) round($expected * (float) ($rates['listing_share_percent'] ?? 50) / 100, 0, PHP_ROUND_HALF_UP);
            $pools = ['sale' => $expected - $listingPool, 'listing' => $listingPool];
            $seller = app(SalesAttributionService::class)->primarySellerId($property);
            $owner = app(SalesAttributionService::class)->listingAgentId($property);
            $seen = [];
            foreach ($manual as $index => $row) {
                $team = $row['team'] ?? null;
                $key = $row['agent_id'].':'.$team;
                if (! isset($pools[$team]) || isset($seen[$key])) {
                    throw ValidationException::withMessages(["agents.$index.team" => 'Укажите сторону сделки без повторения сотрудника внутри одной стороны.']);
                }
                $seen[$key] = true;
            }
            foreach ($pools as $team => $pool) {
                $members = array_filter($manual, fn ($row) => $row['team'] === $team);
                $actual = array_sum(array_map(fn ($row) => (int) round((float) $row['commission_amount'] * 100), $members));
                if ($members === [] || $actual !== $pool) throw ValidationException::withMessages(['agents' => 'Сумма стороны «'.($team === 'sale' ? 'Продажа' : 'Объект').'» должна составлять '.number_format($pool / 100, 2, '.', ' ').' TJS.']);
            }
            if (! isset($seen[$seller.':sale']) || ($owner > 0 && ! isset($seen[$owner.':listing']))) {
                throw ValidationException::withMessages(['agents' => 'Укажите продавца в стороне продажи и агента объекта в стороне объекта.']);
            }
        }
    }

    public function prepare(Property $property): void
    {
        if (! Schema::hasColumn('properties', 'sale_commission_policy')) return;
        if ($property->moderation_status === 'rented') {
            if (! $property->sale_commission_policy && ! $property->isDirty('received_commission_amount')
                && ! $property->isDirty('moderation_status')) return;
            if ($property->received_commission_amount === null) return;
            $rates = self::RENTAL;
            $snapshot = $this->rates($property);
            if (($snapshot['kind'] ?? null) === 'rental') {
                $rates += array_intersect_key($snapshot, array_flip(['fixed_company_cents', 'dispute']));
            }
            $property->sale_commission_policy = json_encode($rates, JSON_THROW_ON_ERROR);
        } elseif ($property->moderation_status === 'sold') {
            if (($this->rates($property)['kind'] ?? null) === 'rental') $property->sale_commission_policy = null;
        } else {
            if ($property->isDirty('moderation_status')) $property->sale_commission_policy = null;
            return;
        }
        if (! $property->sale_commission_policy) {
            // Legacy clients submit the full received fee under the old company field.
            if ($property->received_commission_amount === null) {
                $property->received_commission_amount = $property->company_commission_amount;
                $property->received_commission_currency = $property->company_commission_currency;
            }
            $property->sale_commission_policy = json_encode($this->current(), JSON_THROW_ON_ERROR);
        }
        $financials = $this->calculate($property);
        $property->company_commission_amount = $financials['company_commission_amount'];
        $property->company_commission_currency = 'TJS';
    }

    public function syncParticipants(Property $property): void
    {
        if (! in_array($property->moderation_status, ['sold', 'rented'], true) || ! $property->sale_commission_policy
            || ! Schema::hasTable('property_agent_sales')) return;
        $existing = $property->saleAgents()->get()->keyBy('id');
        $seller = app(SalesAttributionService::class)->primarySellerId($property);
        $manual = collect($this->manualParticipants($property))->keyBy('agent_id');
        $payload = [];
        foreach ($this->calculate($property)['participant_commissions'] as $row) {
            $payload[$row['user_id']] = ['role' => $manual->get($row['user_id'])['role'] ?? ($row['user_id'] === $seller ? 'main' : 'assistant'),
                'agent_commission_amount' => $row['amount'], 'agent_commission_currency' => 'TJS',
                'agent_paid_at' => $manual->get($row['user_id'])['paid_at'] ?? $existing->get($row['user_id'])?->pivot?->agent_paid_at];
        }
        $property->saleAgents()->sync($payload);
        $property->unsetRelation('saleAgents');
    }
}
