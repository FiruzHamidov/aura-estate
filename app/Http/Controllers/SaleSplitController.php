<?php

namespace App\Http\Controllers;

use App\Services\GroupAccess\PropertyWriteLock;
use App\Services\Kpi\ResultAmount;
use App\Services\Kpi\ResultFactService;
use App\Services\PropertyModeration\PropertyModerationAccess;
use App\Services\PropertyModeration\PropertyModerationService;
use App\Services\SaleCommissionPolicy;
use App\Services\SalePayoutAdjustments;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SaleSplitController extends Controller
{
    public function completeRental(Request $request, int $id, SaleCommissionPolicy $policy, PropertyModerationAccess $access)
    {
        $money = ['required', 'numeric', 'regex:/^\d{1,12}(\.\d{1,2})?$/'];
        $data = $request->validate([
            'version' => 'required|integer|min:0',
            'received_commission_amount' => $money,
            'sale_user_id' => 'required|integer|min:1',
            'agents' => 'required|array|list|min:1|max:100',
            'agents.*.agent_id' => 'required|integer|min:1|distinct',
            'agents.*.commission_amount' => $money,
        ]);
        DB::transaction(function () use ($request, $id, $policy, $access, $data) {
            $ids = array_map('intval', array_column($data['agents'], 'agent_id'));
            [$user, $rental] = app(PropertyWriteLock::class)->acquire($request->user(), $id, $ids);
            abort_unless($access->canCompleteRental($user, $rental), 403);
            abort_unless($rental->moderation_version === (int) $data['version'], 409, 'Сделка изменилась. Откройте её заново.');
            abort_unless($access->rentalAgents($rental)->whereIn('id', $ids)->count() === count($ids), 403);
            $closer = (int) $data['sale_user_id'];
            abort_unless(in_array($closer, $ids, true) && (! $rental->sale_user_id || $closer === (int) $rental->sale_user_id),
                422, 'Укажите в составе участников сотрудника, закрывшего аренду.');
            $income = $rental->company_commission_amount;
            if ($income !== null) {
                abort_unless($rental->company_commission_currency === 'TJS', 422, 'Проверьте валюту дохода компании.');
                $rental->sale_commission_policy = json_encode(['fixed_company_cents' => (int) round($income * 100)], JSON_THROW_ON_ERROR);
            }
            $rental->received_commission_amount = $data['received_commission_amount'];
            $rental->received_commission_currency = 'TJS';
            $rental->sale_user_id = $closer;
            $rental->sale_commission_participants = json_encode(array_map(fn ($row) => [
                'agent_id' => (int) $row['agent_id'], 'role' => (int) $row['agent_id'] === $closer ? 'main' : 'assistant',
                'commission_amount' => $row['commission_amount'], 'commission_currency' => 'TJS',
            ], $data['agents']), JSON_THROW_ON_ERROR);
            $policy->prepare($rental);
            $policy->validateParticipants($rental, required: true);
            if (count($ids) === 1) $rental->sale_commission_participants = null;
            $rental->moderation_version++;
            $rental->save();
            $policy->syncParticipants($rental);
            app(ResultFactService::class)->record($rental, 'rental-commission-'.Str::uuid(), $user->id, financialChangeOnly: true);
            app(PropertyModerationService::class)->auditPropertyEvent($rental, $user, 'rental_commission_completed',
                ['previous_income' => $income, 'received' => $rental->received_commission_amount, 'participants' => $ids]);
        }, 3);

        return response()->noContent();
    }

    public function store(Request $request, int $id, SaleCommissionPolicy $policy, PropertyModerationAccess $access)
    {
        $money = ['required_unless:reset,true', 'numeric', 'regex:/^\d{1,12}(\.\d{1,2})?$/'];
        $data = $request->validate(['version' => 'required|integer|min:0', 'reset' => 'required|boolean',
            'company' => $money, 'participants' => $money,
            'payouts' => 'sometimes|prohibited_if:reset,true|array|list|min:1',
            'payouts.*' => 'array:agent_id,team,amount,reason,penalty',
            'payouts.*.agent_id' => 'required|integer|min:1',
            'payouts.*.team' => 'required|in:sale,listing',
            'payouts.*.amount' => ['required', ...$money],
            'payouts.*.penalty' => 'sometimes|boolean',
            'payouts.*.reason' => 'nullable|string|max:1000',
        ]);

        DB::transaction(function () use ($request, $id, $policy, $access, $data) {
            [$user, $sale] = app(PropertyWriteLock::class)->acquire($request->user(), $id);
            abort_unless($access->canAdjustSaleSplit($user, $sale), 403);
            abort_unless($sale->moderation_version === (int) $data['version'], 409, 'Сделка изменилась. Откройте её заново.');
            $gross = ResultAmount::convert($sale->received_commission_amount, $sale->received_commission_currency, 'TJS', $sale->deal_fx_rate);
            abort_if($gross === null, 422, 'Проверьте комиссию и курс сделки.');
            $rates = $policy->rates($sale);
            $before = $rates['dispute'] ?? null;
            $rows = $policy->manualParticipants($sale);
            $weights = $before['original_cents'] ?? array_map(fn ($row) => (int) round($row['commission_amount'] * 100), $rows);
            $adjustment = null;
            if ($data['reset']) {
                if (isset($before['limits']) && ! $weights) {
                    // An automatic sale had no manual roster before the individual reductions.
                    $sale->sale_commission_participants = null;
                    $rows = [];
                }
                abort_unless($before, 422, 'Корректировка отсутствует.');
                unset($rates['dispute']);
                $pool = array_sum($weights);
            } else {
                $company = (int) round($data['company'] * 100);
                $pool = (int) round($data['participants'] * 100);
                $remaining = (int) round($gross * 100) - $company - $pool;
                abort_if($remaining < 0, 422, 'Суммы превышают комиссию сделки.');
                if (isset($data['payouts'])) {
                    $adjustment = app(SalePayoutAdjustments::class)->apply($sale, $data['payouts'], $pool);
                } elseif (isset($before['limits'])) {
                    abort(422, 'Укажите выплаты по каждому участнику или восстановите исходные доли.');
                }
                $rates['dispute'] = ['company_cents' => $company, 'pool_cents' => $pool,
                    'remaining_cents' => $remaining, 'original_cents' => $weights];
                if ($adjustment) $rates['dispute']['limits'] = $adjustment['limits'];
            }

            // Round cumulative shares so the final sum is exact even after repeated edits or a zero payout.
            if ($rows && ! $adjustment) {
                $total = array_sum($weights);
                abort_if($total === 0 && $pool > 0, 422, 'Нет исходных долей для распределения.');
                $cumulative = $paid = 0;
                foreach ($rows as $i => $row) {
                    $cumulative += $weights[$i];
                    $target = $total ? BigDecimal::of($pool)->multipliedBy($cumulative)->dividedBy($total, 0, RoundingMode::HALF_UP)->toInt() : 0;
                    $rows[$i]['commission_amount'] = ($target - $paid) / 100;
                    $paid = $target;
                }
                $sale->sale_commission_participants = json_encode($rows, JSON_THROW_ON_ERROR);
            }
            $sale->sale_commission_policy = json_encode($rates, JSON_THROW_ON_ERROR);
            $policy->prepare($sale);
            $policy->validateParticipants($sale);
            abort_unless($policy->calculate($sale)['participant_commissions'], 422, 'В продаже нет участников.');
            $sale->moderation_version++;
            $sale->save();
            $policy->syncParticipants($sale);
            app(ResultFactService::class)->record($sale, 'sale-split-'.Str::uuid(), $user->id, financialChangeOnly: true);
            app(PropertyModerationService::class)->auditPropertyEvent($sale, $user, 'sale_split_adjusted',
                ['before' => $before, 'after' => $rates['dispute'] ?? null, 'payouts' => $adjustment['payouts'] ?? []]);
        }, 3);

        return response()->noContent();
    }
}
