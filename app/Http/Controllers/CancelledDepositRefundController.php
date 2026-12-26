<?php

namespace App\Http\Controllers;

use App\Services\{CancelledDepositReport, CancelledDepositRefunds};
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CancelledDepositRefundController extends Controller
{
    private function row(Request $request, int $id, bool $lock=false): object
    {
        $query=app(CancelledDepositReport::class)->accessibleQuery($request->user())->where('id',$id);
        $row=($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row,404);
        return $row;
    }

    public function show(Request $request, int $id)
    {
        $row=$this->row($request,$id);
        $events=DB::table('cancelled_deposit_refunds')->where('cancelled_deposit_id',$id)->orderBy('id')->get();
        $history=$events->map(fn ($e) => collect((array)$e)->except(['request_hash','request_id'])->all());
        return response()->json(['refund'=>app(CancelledDepositRefunds::class)->summary($row,$events),'history'=>$history])
            ->header('Cache-Control','private, no-store');
    }

    public function store(Request $request, int $id)
    {
        abort_unless($request->user()?->hasPermission('property_reports.cancelled_deposits.refund'),403);
        $data=$request->validate([
            'request_id'=>'required|uuid', 'version'=>'required|integer|min:0',
            'action'=>['required',Rule::in(['refund','distribution','retain','currency'])],
            'amount'=>['required_if:action,refund,retain','nullable','regex:/^\d{1,15}(\.\d{1,2})?$/'],
            'recipient'=>'required_if:action,refund|nullable|string|max:250',
            'returned_at'=>'required_if:action,refund|nullable|date_format:Y-m-d|before_or_equal:'.now('Asia/Dushanbe')->toDateString(),
            'confirmed'=>'required_if:action,retain,currency|boolean',
            'currency'=>'required_if:action,currency|in:TJS,USD',
            'money_from'=>'required_if:action,refund,retain|nullable|string|max:80',
            'allocations'=>'required_if:action,distribution|array|max:50',
            'allocations.*.key'=>'required|string|max:80', 'allocations.*.holder'=>'required|string|max:30',
            'allocations.*.name'=>'required|string|max:250', 'allocations.*.amount'=>['required','regex:/^\d{1,15}(\.\d{1,2})?$/'],
            'comment'=>'required|string|max:3000',
        ]);
        if (in_array($data['action'], ['retain','currency'], true)) {
            abort_unless(in_array($request->user()->role?->slug, ['admin','superadmin','accountant'], true), 403);
            abort_unless($request->boolean('confirmed') && trim($data['comment']) !== '', 422);
        }
        $data['version']=(int)$data['version'];
        DB::transaction(function () use ($request,$id,$data) {
            $row=$this->row($request,$id,true);
            $hash=hash('sha256',json_encode($data));
            $previous=DB::table('cancelled_deposit_refunds')->where('request_id',$data['request_id'])->first();
            if ($previous) {
                abort_unless((int)$previous->cancelled_deposit_id===$id && (int)$previous->actor_id===(int)$request->user()->id && $previous->request_hash===$hash,409,'Этот запрос уже использован с другими данными.');
                return;
            }
            abort_unless((int)$row->refund_version===$data['version'],409,'Возврат уже изменён. Обновите данные перед сохранением.');
            $events=DB::table('cancelled_deposit_refunds')->where('cancelled_deposit_id',$id)->get();
            $summary=app(CancelledDepositRefunds::class)->summary($row,$events);
            $retain = $data['action'] === 'retain';
            $clarify = $data['action'] === 'currency';
            $withdraw = $retain || $data['action'] === 'refund';
            if ($clarify) {
                abort_unless(empty($summary['currency']) && is_numeric($summary['amount']) && (float)$summary['amount'] > 0, 422, 'Можно уточнить только отсутствующую валюту известной суммы.');
                $summary['currency'] = $data['currency'];
                $summary['remaining'] = $summary['amount'];
            }
            abort_unless($summary['remaining'] !== null, 422, 'Не указаны сумма или валюта залога.');
            if ($retain) {
                abort_unless($summary['currency'] === 'TJS', 422, 'Доход можно подтвердить только в сомони.');
            }
            $amount = BigDecimal::of($withdraw ? $data['amount'] : '0');
            if ($withdraw) {
                abort_unless($amount->isPositive() && $amount->isLessThanOrEqualTo($summary['remaining']), 422, 'Сумма должна быть больше нуля и не превышать остаток.');
            }
            $remaining=BigDecimal::of($summary['remaining'])->minus($amount);
            $allocations=$summary['allocations'];
            $source=null;
            if ($withdraw) {
                foreach ($allocations as &$holder) {
                    if ($holder['key']!==$data['money_from']) continue;
                    abort_if($retain && $holder['holder'] !== 'company', 422, 'Удержать можно только деньги у Ауры.');
                    $source=$holder['name'];
                    abort_unless($amount->isLessThanOrEqualTo(BigDecimal::of($holder['amount'])),422,'У выбранного держателя недостаточно денег.');
                    $holder['amount']=(string)BigDecimal::of($holder['amount'])->minus($amount)->toScale(2);
                }
                unset($holder);
                abort_unless($source,422,'Сначала укажите, где находятся деньги, затем выберите держателя.');
                $allocations=array_values(array_filter($allocations,fn ($r)=>(float)$r['amount']>0));
            } elseif (!$clarify) $allocations=$data['allocations'];
            $custody=app(\App\Services\DepositCustody::class);
            if (!$clarify || $allocations) $allocations=$custody->normalize($allocations,(string)$remaining);
            $location=$remaining->isZero() ? ($retain || (float)$summary['retained'] > 0 ? 'Без остатка' : 'Возвращено полностью') : $custody->label($allocations);
            DB::table('cancelled_deposit_refunds')->insert([
                'cancelled_deposit_id'=>$id,'request_id'=>$data['request_id'],'request_hash'=>$hash,
                'action'=>$data['action'],'amount'=>(string)$amount->toScale(2),'currency'=>$summary['currency'],
                'recipient'=>$data['action']==='refund' ? $data['recipient'] : null,
                'returned_at'=>$data['action']==='refund' ? $data['returned_at'] : null,
                'money_from'=>$source,
                'allocations'=>json_encode($allocations),
                'money_location'=>$location,'comment'=>$data['comment'] ?? null,
                'actor_id'=>$request->user()->id,'actor_name'=>$request->user()->name,'created_at'=>now(),
            ]);
            DB::table('cancelled_deposits')->where('id',$id)->update(['refund_version'=>$data['version']+1,'money_location'=>$location,'allocations'=>json_encode($allocations)]);
        });
        return $this->show($request,$id);
    }
}
