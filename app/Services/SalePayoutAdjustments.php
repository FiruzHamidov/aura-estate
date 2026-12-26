<?php

namespace App\Services;

use App\Models\Property;
use App\Models\PropertyModerationEvent;
use App\Models\User;
use Illuminate\Validation\ValidationException;

final class SalePayoutAdjustments
{
    public function __construct(private SaleCommissionPolicy $policy) {}

    // A dual-role agent has two rows. Only the payroll pivot combines the amounts.
    private function rows(Property $sale): array
    {
        $manual = $this->policy->manualParticipants($sale);
        if ($manual) return array_values($manual);
        $seller = app(SalesAttributionService::class)->primarySellerId($sale);
        return array_map(fn ($item) => [
            'agent_id' => $item['user_id'],
            'role' => $item['user_id'] === $seller ? 'main' : 'partner',
            'commission_currency' => 'TJS',
            'commission_amount' => $item['amount'],
        ], $this->policy->calculate($sale)['participant_commissions']);
    }

    public function present(Property $sale): array
    {
        $rows = $this->rows($sale);
        $result = $this->amounts($sale, $rows);
        $names = User::whereIn('id', array_column($rows, 'agent_id'))->pluck('name', 'id');
        $audit = isset($this->policy->rates($sale)['dispute']['limits']) ? PropertyModerationEvent::where('property_id', $sale->id)
            ->where('event_type', 'sale_split_adjusted')->latest('id')->first()?->payload : null;
        foreach ($result as $i => $item) {
            $id = $item['agent_id'];
            $result[$i]['name'] = $names[$id] ?? "Сотрудник #$id";
            $result[$i]['penalty'] = $audit['payouts'][$i]['penalty'] ?? false;
            $result[$i]['reason'] = $audit['payouts'][$i]['reason'] ?? '';
        }
        return $result;
    }

    private function amounts(Property $sale, array $rows): array
    {
        $limits = $this->policy->rates($sale)['dispute']['limits'] ?? null;
        $seller = app(SalesAttributionService::class)->primarySellerId($sale);
        $result = [];
        foreach ($rows as $i => $row) {
            if (! is_numeric($row['commission_amount'] ?? null)) return [];
            $amount = (int) round($row['commission_amount'] * 100);
            $id = (int) $row['agent_id'];
            $result[] = ['agent_id' => $id,
                'team' => $row['team'] ?? ($id === $seller || ($row['role'] ?? null) === 'assistant' ? 'sale' : 'listing'),
                'amount' => $amount, 'limit' => $limits[$i] ?? $amount];
        }
        return $result;
    }

    /** Split each forfeited amount across the opposite side in stable roster order. */
    private function transfers(array $current, array $input): array
    {
        $credits = array_fill(0, count($current), 0);
        foreach (['sale', 'listing'] as $team) {
            $forfeited = 0;
            $recipients = [];
            foreach ($current as $i => $row) {
                $penalty = $input[$i]['penalty'] ?? false;
                if ($row['team'] === $team && $penalty) $forfeited += $row['limit'];
                if ($row['team'] !== $team && ! $penalty) $recipients[] = $i;
            }
            if (! $forfeited) continue;
            if (! $recipients) {
                throw ValidationException::withMessages(['payouts' => 'Для переноса выплаты нужен участник другой стороны без штрафа.']);
            }
            $count = count($recipients);
            foreach ($recipients as $rank => $i) {
                $credits[$i] = intdiv($forfeited, $count) + (int) ($rank < $forfeited % $count);
            }
        }
        return $credits;
    }

    public function apply(Property $sale, array $input, int $pool): array
    {
        $rows = $this->rows($sale);
        $current = $this->amounts($sale, $rows);
        if (count($input) !== count($current)) {
            throw ValidationException::withMessages(['payouts' => 'Состав участников изменился. Откройте сделку заново.']);
        }
        // A rental has one team. Its entire fee can move between company and agents.
        $rental = $sale->moderation_status === 'rented';
        $credits = $rental ? array_fill(0, count($current), 0) : $this->transfers($current, $input);
        $sum = 0;
        $audit = [];
        foreach ($current as $i => $item) {
            $change = $input[$i];
            $amount = (int) round($change['amount'] * 100);
            $reason = trim($change['reason'] ?? '');
            if ((int) $change['agent_id'] !== $item['agent_id'] || $change['team'] !== $item['team'] || (! $rental && $amount > $item['limit'] + $credits[$i])) {
                throw ValidationException::withMessages(["payouts.$i.amount" => 'Проверьте участника и исходную сумму выплаты.']);
            }
            if ($credits[$i] && $amount !== $item['limit'] + $credits[$i]) {
                throw ValidationException::withMessages(["payouts.$i.amount" => 'Перенесите выплату оштрафованного участника другой стороне.']);
            }
            $penalty = (bool) ($change['penalty'] ?? false);
            if ($penalty && ($amount !== 0 || $item['limit'] <= 0)) {
                throw ValidationException::withMessages(["payouts.$i.amount" => 'При полном штрафе выплата должна быть нулевой, а исходная сумма положительной.']);
            }
            if ($amount < $item['limit'] && ! preg_match('/\S/u', $reason)) {
                throw ValidationException::withMessages(["payouts.$i.reason" => 'Укажите причину уменьшения выплаты.']);
            }
            $sum += $amount;
            $rows[$i]['commission_amount'] = $amount / 100;
            $audit[] = ['agent_id' => $item['agent_id'], 'team' => $item['team'], 'before' => $item['amount'],
                'after' => $amount, 'transferred_cents' => $credits[$i], 'penalty' => $penalty, 'reason' => $amount < $item['limit'] ? $reason : ''];
        }
        if ($sum !== $pool) {
            throw ValidationException::withMessages(['participants' => 'Итог не совпадает с выплатами участникам.']);
        }
        $sale->sale_commission_participants = json_encode($rows, JSON_THROW_ON_ERROR);
        return ['limits' => array_column($current, 'limit'), 'payouts' => $audit];
    }
}
