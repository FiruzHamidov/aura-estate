<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};

final class CancelledDepositRefunds
{
    public function summary(object $row, Collection $events): array
    {
        $snapshot=json_decode($row->snapshot,true);
        $amount=$snapshot['amount'] ?? null;
        $currency = ($snapshot['currency'] ?? null) ?: $events->firstWhere('action', 'currency')?->currency;
        $known=is_numeric($amount) && (float)$amount>0 && !empty($currency);
        $total=BigDecimal::of('0.00');
        $retained = BigDecimal::of('0.00');
        foreach ($events as $event) {
            if ($event->action === 'refund') $total = $total->plus($event->amount);
            if ($event->action === 'retain') $retained = $retained->plus($event->amount);
        }
        $remaining=$known ? BigDecimal::of((string)$amount)->minus($total)->minus($retained) : null;
        $allocations = !empty($row->allocations) ? json_decode($row->allocations,true) : ($snapshot['allocations'] ?? app(DepositCustody::class)->initial($snapshot['money_holder'] ?? null,$known ? (string)$amount : null));
        $status = match (true) {
            !$known => 'unknown',
            $remaining->isZero() => $retained->isZero() ? 'returned' : ($total->isZero() ? 'retained' : 'settled'),
            $retained->isPositive() => 'allocated',
            $total->isPositive() => 'partial',
            default => 'pending',
        };
        return [
            'currency'=>$currency, 'amount'=>$amount, 'retained'=>(string)$retained->toScale(2),
            'allocations'=>$allocations, 'version'=>(int)($row->refund_version ?? 0), 'returned'=>(string)$total->toScale(2),
            'remaining'=>$remaining === null ? null : (string)$remaining->toScale(2),
            'status'=>$status,
            'money_location'=>$remaining?->isZero() ? ($retained->isZero() ? 'Возвращено полностью' : 'Без остатка') : (app(DepositCustody::class)->label($allocations) ?? $row->money_location ?? null),
            'recipients'=>$events->where('action','refund')->pluck('recipient')->filter()->unique()->values()->all()];
    }

    public function attach(Collection $facts): Collection
    {
        if (!Schema::hasTable('cancelled_deposit_refunds')) return $facts;
        $rows=DB::table('cancelled_deposits')->whereIn('id',$facts->pluck('id'))->get()->keyBy('id');
        $events=DB::table('cancelled_deposit_refunds')->whereIn('cancelled_deposit_id',$facts->pluck('id'))->get()->groupBy('cancelled_deposit_id');
        return $facts->map(function ($fact) use ($rows, $events) {
            $refund = $this->summary($rows[$fact['id']], $events->get($fact['id'], collect()));
            return [...$fact, 'currency'=>$refund['currency'], 'refund'=>$refund];
        });
    }

    /** Balances of cancellations selected by cancellation date, separately per currency. */
    public function balances(Collection $facts): array
    {
        $result = [];
        $missing = 0;
        foreach ($facts as $fact) {
            $r = $fact['refund'] ?? null;
            if (!$r || $r['remaining'] === null) {
                $missing++;
                continue;
            }
            $unit = $r['currency'];
            $values = ['amount'=>$r['amount'], 'returned'=>$r['returned'], 'retained'=>$r['retained'],
                'remaining'=>$r['remaining'], 'company'=>0, 'owner'=>0, 'other'=>0, 'unknown'=>$r['remaining']];
            foreach ($r['allocations'] as $part) {
                $key = in_array($part['holder'], ['company','owner'], true) ? $part['holder'] : 'other';
                $values[$key] = BigDecimal::of($values[$key])->plus($part['amount']);
                $values['unknown'] = BigDecimal::of($values['unknown'])->minus($part['amount']);
            }
            foreach ($values as $key => $value) {
                $result[$unit][$key] = (string) BigDecimal::of($result[$unit][$key] ?? 0)->plus($value)->toScale(2);
            }
        }
        return ['currencies'=>(object)$result, 'missing'=>$missing];
    }
}
