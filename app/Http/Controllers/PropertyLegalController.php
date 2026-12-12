<?php

namespace App\Http\Controllers;

use App\Models\{Property, User};
use App\Support\RopGroupAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PropertyLegalController extends Controller
{
    private function property(Request $request, int $id, bool $lock = false): Property
    {
        $actor = $request->user();
        abort_unless($actor?->hasPermission('property_legal.view') && $actor->hasPermission('properties.list.internal'), 403);
        $query = Property::query()->whereKey($id)->where('moderation_status', 'deposit');
        if ($actor->usesAssignedGroupScope()) {
            $access = app(RopGroupAccess::class);
            $query->where(fn ($q) => $q->where(fn ($own) => $access->scope($own, $actor, 'properties.branch_group_id', 'properties.branch_id'))
                ->orWhereIn('deposit_user_id', $access->scope(User::query(), $actor, 'users.branch_group_id', 'users.branch_id')->select('users.id')));
        }
        if ($actor->hasPermission('property_reports.scope.branch') && !$actor->hasPermission('property_reports.scope.all')) {
            $query->where(fn ($q) => $q->where('properties.branch_id', $actor->branch_id ?? 0)
                ->orWhereIn('deposit_user_id', User::query()->where('branch_id', $actor->branch_id ?? 0)->select('id')));
        }
        if (!$actor->hasPermission('properties.list.scope.all')) {
            if ($actor->hasPermission('properties.list.scope.group')) $query->where('branch_group_id', $actor->branch_group_id ?? 0);
            elseif ($actor->hasPermission('properties.list.scope.own')) $query->where(fn ($q) => $q->where('created_by', $actor->id)->orWhere('agent_id', $actor->id));
            else abort(403);
        }
        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    public function show(Request $request, int $id)
    {
        $this->property($request, $id);
        return $this->payload($id);
    }

    private function payload(int $id)
    {
        $case = DB::table('property_legal_cases')->where('property_id', $id)->first();
        if ($case) $case->lawyer_name = User::query()->whereKey($case->lawyer_id)->value('name');
        $events = DB::table('property_legal_events')->where('property_id', $id)->orderByDesc('id')->limit(50)->get();
        $names = User::query()->whereIn('id', $events->pluck('actor_id'))->pluck('name', 'id');
        foreach ($events as $event) {
            $event->snapshot = json_decode($event->snapshot, true);
            $event->actor_name = $names[$event->actor_id] ?? 'Сотрудник';
        }
        return response()->json(['case'=>$case,'events'=>$events])->header('Cache-Control','private, no-store');
    }

    public function update(Request $request, int $id)
    {
        abort_unless($request->user()?->hasPermission('property_legal.manage'), 403);
        $data = $request->validate([
            'version'=>'required|integer|min:0',
            'stage'=>['required', Rule::in(['documents','notary','completed','blocked'])],
            'documents_checked'=>'required|boolean', 'parties_checked'=>'required|boolean',
            'notary_at'=>'nullable|date_format:Y-m-d\TH:i',
            'notary_place'=>'nullable|string|max:500', 'notes'=>'nullable|string|max:5000',
        ]);
        $data['version'] = (int) $data['version'];
        if (in_array($data['stage'], ['notary','completed'])) {
            abort_unless($data['documents_checked'] && $data['parties_checked'] && !empty($data['notary_at']) && !empty(trim($data['notary_place'] ?? '')), 422, 'Проверьте документы и стороны сделки, укажите дату и место нотариуса.');
        }
        if ($data['stage'] === 'blocked') abort_if(empty(trim($data['notes'] ?? '')), 422, 'Опишите, что мешает оформлению.');
        DB::transaction(function () use ($request, $id, $data) {
            $this->property($request, $id, true);
            $old = DB::table('property_legal_cases')->where('property_id', $id)->first();
            abort_unless((int) ($old->version ?? 0) === $data['version'], 409, 'Сопровождение уже изменено. Обновите данные.');
            abort_if($old && (int) $old->lawyer_id !== (int) $request->user()->id, 403, 'Сопровождение ведёт другой юрист.');
            $values = array_merge($data, ['version'=>$data['version']+1,'lawyer_id'=>$request->user()->id,'updated_at'=>now()]);
            if (!empty($values['notary_at'])) $values['notary_at'] = str_replace('T', ' ', $values['notary_at']).':00';
            DB::table('property_legal_cases')->updateOrInsert(['property_id'=>$id], $old ? $values : [...$values, 'created_at'=>now()]);
            DB::table('property_legal_events')->insert(['property_id'=>$id,'actor_id'=>$request->user()->id,'snapshot'=>json_encode($values),'created_at'=>now()]);
        });
        return $this->payload($id);
    }
}
