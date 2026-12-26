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
    public function store(Request $request, int $id, SaleCommissionPolicy $policy, PropertyModerationAccess $access)
    {
        $money = ['required_unless:reset,true', 'numeric', 'regex:/^\d{1,12}(\.\d{1,2})?$/'];
        $data = $request->validate(['version' => 'required|integer|min:0', 'reset' => 'required|boolean',
            'company' => $money, 'participants' => $money,
            'payouts' => 'sometimes|prohibited_if:reset,true|array|list|min:1',
            'payouts.*' => 'array:agent_id,team,amount,reason',
            'payouts.*.agent_id' => 'required|integer|min:1',
            'payouts.*.team' => 'required|in:sale,listing',
            'payouts.*.amount' => ['required', ...$money],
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
