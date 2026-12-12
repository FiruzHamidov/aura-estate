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
        $known=is_numeric($amount) && (float)$amount>0 && !empty($snapshot['currency']);
        $total=BigDecimal::of('0.00');
        foreach ($events as $event) $total=$total->plus($event->amount);
        $remaining=$known ? BigDecimal::of((string)$amount)->minus($total) : null;
        $allocations = !empty($row->allocations) ? json_decode($row->allocations,true) : ($snapshot['allocations'] ?? app(DepositCustody::class)->initial($snapshot['money_holder'] ?? null,$known ? (string)$amount : null));
        return ['allocations'=>$allocations, 'version'=>(int)($row->refund_version ?? 0), 'returned'=>(string)$total->toScale(2),
            'remaining'=>$remaining === null ? null : (string)$remaining->toScale(2),
            'status'=>!$known ? 'unknown' : ($remaining->isZero() ? 'returned' : ($total->isZero() ? 'pending' : 'partial')),
            'money_location'=>$remaining?->isZero() ? 'Возвращено полностью' : (app(DepositCustody::class)->label($allocations) ?? $row->money_location ?? null),
            'recipients'=>$events->where('action','refund')->pluck('recipient')->filter()->unique()->values()->all()];
    }

    public function attach(Collection $facts): Collection
    {
        if (!Schema::hasTable('cancelled_deposit_refunds')) return $facts;
        $rows=DB::table('cancelled_deposits')->whereIn('id',$facts->pluck('id'))->get()->keyBy('id');
        $events=DB::table('cancelled_deposit_refunds')->whereIn('cancelled_deposit_id',$facts->pluck('id'))->get()->groupBy('cancelled_deposit_id');
        return $facts->map(fn ($fact) => [...$fact, 'refund'=>$this->summary($rows[$fact['id']],$events->get($fact['id'],collect()))]);
    }
}
