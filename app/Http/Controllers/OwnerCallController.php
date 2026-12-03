<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\PropertyOwnerCall;
use App\Services\Crm\OwnerCallAccess;
use App\Services\Crm\OwnerCallService;
use App\Services\PublicPropertyPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class OwnerCallController extends Controller
{
    public function __construct(private readonly OwnerCallAccess $access, private readonly OwnerCallService $calls, private readonly PublicPropertyPresenter $properties) {}

    public function index(Request $request)
    {
        abort_unless($this->access->enabled($request->user()), 403);
        $data = $request->validate([
            'property_id' => 'nullable|integer|min:1',
            'status' => ['nullable', Rule::in(['overdue', 'new_assignment', 'warning', 'current'])],
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $query = $this->access->scope(Property::query()->with($this->properties->relations()), $request->user())
            ->join('property_call_controls as controls', 'controls.property_id', '=', 'properties.id')
            ->where('controls.active', true)->select('properties.*')
            ->when($data['property_id'] ?? null, fn ($q, $id) => $q->where('properties.id', $id));
        if (($data['status'] ?? null) === 'overdue') {
            $query->where(fn ($q) => $q->where('controls.due_at', '<=', now())->orWhere('controls.new_assignment', true));
        }
        if (($data['status'] ?? null) === 'new_assignment') {
            $query->where('controls.new_assignment', true);
        }
        if (($data['status'] ?? null) === 'current') {
            $query->where('controls.due_at', '>', now()->addDays(OwnerCallService::INTERVAL_DAYS - OwnerCallService::WARNING_DAYS))->where('controls.new_assignment', false);
        }
        if (($data['status'] ?? null) === 'warning') {
            $query->where('controls.new_assignment', false)->where('controls.due_at', '>', now())
                ->where('controls.due_at', '<=', now()->addDays(OwnerCallService::INTERVAL_DAYS - OwnerCallService::WARNING_DAYS));
        }
        $page = $query->orderBy('controls.due_at')->orderBy('properties.id')->paginate($data['per_page'] ?? 20);
        $controls = $this->calls->forProperties($page->getCollection(), $request->user());
        $page->through(function (Property $property) use ($controls): array {
            $control = $controls[$property->id] ?? null;

            return [
                'id' => $property->id, 'title' => $property->title,
                'owner_name' => $property->owner_name, 'owner_phone' => $property->owner_phone,
                'responsible_agent_id' => $property->agent_id ?: $property->created_by,
                'control' => $control,
                'property' => [...$this->properties->presentCard($property), 'owner_call_control' => $control],
            ];
        });

        return response()->json($page);
    }

    public function history(Request $request, Property $property)
    {
        abort_unless($this->access->allows($request->user(), $property), 403);

        return response()->json(PropertyOwnerCall::where('property_id', $property->id)->orderByDesc('id')->paginate(20));
    }

    public function store(Request $request, Property $property)
    {
        $data = $request->validate([
            'request_id' => 'required|uuid', 'responsible_agent_id' => 'required|integer|min:1',
            'outcome' => ['required', Rule::in(['connected', 'no_answer', 'invalid_number', 'callback'])],
            'note' => ['required', 'string', 'min:3', 'max:2000', function ($attribute, $value, $fail) {
                if (mb_strlen(trim($value)) < 3) {
                    $fail('Укажите результат разговора или попытки звонка.');
                }
            }],
        ]);

        return response()->json($this->calls->record($request->user(), $property, $data), 201);
    }

    public function statistics(Request $request)
    {
        $user = $request->user();
        abort_unless($this->access->enabled($user), 403);
        $receivedQuery = DB::table('property_call_transfers');
        $lostQuery = DB::table('property_call_transfers');
        foreach ([[$receivedQuery, 'to_branch_id', 'to_branch_group_id', 'to_agent_id'],
            [$lostQuery, 'branch_id', 'branch_group_id', 'from_agent_id']] as [$query, $branch, $group, $agent]) {
            if ($user->usesAssignedGroupScope()) {
                $query->whereIn($group, app(\App\Support\RopGroupAccess::class)->groupsQuery($user))
                    ->where($branch, $user->branch_id ?: 0);
            } elseif ($user->role?->slug === 'branch_director') {
                $query->where($branch, $user->branch_id ?: 0);
            } elseif (! in_array($user->role?->slug, ['admin', 'superadmin'], true)) {
                $query->where($agent, $user->id);
            }
        }
        $received = $receivedQuery->selectRaw('to_agent_id as agent_id, count(*) as total')->groupBy('to_agent_id')->pluck('total', 'agent_id');
        $lost = $lostQuery->selectRaw('from_agent_id as agent_id, count(*) as total')->groupBy('from_agent_id')->pluck('total', 'agent_id');
        $violationsQuery = DB::table('property_call_violations');
        if ($user->usesAssignedGroupScope()) {
            $violationsQuery->whereIn('branch_group_id', app(\App\Support\RopGroupAccess::class)->groupsQuery($user))
                ->where('branch_id', $user->branch_id ?: 0);
        } elseif ($user->role?->slug === 'branch_director') {
            $violationsQuery->where('branch_id', $user->branch_id ?: 0);
        } elseif (! in_array($user->role?->slug, ['admin', 'superadmin'], true)) {
            $violationsQuery->where('agent_id', $user->id);
        }
        $violations = $violationsQuery->selectRaw('agent_id, count(*) as total')->groupBy('agent_id')->pluck('total', 'agent_id');
        $ids = $received->keys()->merge($lost->keys())->merge($violations->keys())->unique();
        if (in_array($user->role?->slug, ['agent', 'mop'], true)) {
            $ids = collect([$user->id]);
        }
        $names = \App\Models\User::whereIn('id', $ids)->pluck('name', 'id');

        return response()->json(['interval_days' => OwnerCallService::INTERVAL_DAYS, 'grace_days' => OwnerCallService::GRACE_DAYS, 'data' => $ids->map(fn ($id) => [
            'agent_id' => (int) $id, 'name' => $names[$id] ?? 'Сотрудник',
            'violations' => (int) ($violations[$id] ?? 0),
            'received' => (int) ($received[$id] ?? 0), 'lost' => (int) ($lost[$id] ?? 0),
        ])->values()]);
    }
}
