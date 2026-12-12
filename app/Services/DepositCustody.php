<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\{DB, Schema};

final class DepositCustody
{
    public const HOLDERS = ['company','owner','agent','developer','client','other'];
    public function normalize(array $items, string $expected): array
    {
        $sum=BigDecimal::of(0);
        $keys=[];
        foreach ($items as &$item) {
            abort_unless(in_array($item['holder'] ?? '',self::HOLDERS,true) && !empty(trim($item['name'] ?? '')),422,'Укажите, у кого находятся деньги.');
            abort_if(in_array($item['key'],$keys,true),422,'Держатели не должны повторяться.');
            $keys[]=$item['key'];
            $amount=BigDecimal::of($item['amount']);
            abort_unless($amount->isPositive(),422,'Сумма у держателя должна быть больше нуля.');
            $sum=$sum->plus($amount);
            $item=['key'=>$item['key'],'holder'=>$item['holder'],'name'=>trim($item['name']),'amount'=>(string)$amount->toScale(2)];
        }
        abort_unless($sum->isEqualTo(BigDecimal::of($expected)),422,'Суммы по держателям должны совпадать с остатком залога.');
        return $items;
    }
    public function initial(?string $holder, ?string $amount): array
    {
        if (!$amount || !is_numeric($amount) || (float)$amount<=0 || !in_array($holder,self::HOLDERS,true)) return [];
        $names=['company'=>'Аура','owner'=>'Собственник','agent'=>'Агент','developer'=>'Застройщик','client'=>'Клиент','other'=>'Другое лицо'];
        return [['key'=>'original','holder'=>$holder,'name'=>$names[$holder],'amount'=>$amount]];
    }
    public function label(array $items): ?string
    {
        return $items ? implode('; ',array_map(fn ($r)=>$r['name'].': '.$r['amount'],$items)) : null;
    }
    public function active(object $property): array
    {
        $record=DB::table('property_deposit_custody')->where('property_id',$property->id)->first();
        return ['context'=>hash('sha256',json_encode([$property->deposit_amount,$property->deposit_currency,$property->deposit_received_at,$property->buyer_client_id,$property->moderation_version,(string)$property->updated_at])), 'version'=>(int)($record->version ?? 0),'amount'=>$property->deposit_amount,'currency'=>$property->deposit_currency,
            'allocations'=>$record ? ($record->currency === $property->deposit_currency ? json_decode($record->allocations,true) : []) : $this->initial($property->money_holder ?? null,(string)($property->deposit_amount ?? '')),
            'comment'=>$record->comment ?? null];
    }
    public function archive(object $property, array $before): void
    {
        if (!Schema::hasTable('property_deposit_custody')) return;
        $was=($before['moderation_status'] ?? null)==='deposit' || ($before['deal_status'] ?? null)==='deposit';
        if ($was && $property->moderation_status !== 'deposit' && $property->deal_status !== 'deposit') {
            DB::table('property_deposit_custody')->where('property_id',$property->id)->delete();
        }
    }
}
