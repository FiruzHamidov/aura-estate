<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\User;
use App\Services\GroupAccess\PropertyWriteLock;
use App\Services\AdvertisingAccess;
use App\Support\RopGroupAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class AdvertisingPaymentController extends Controller
{
    public function __construct(private PropertyWriteLock $lock) {}

    private function authorizePayment(User $user, ?Property $property = null): void
    {
        abort_unless($property ? AdvertisingAccess::receives($user, $property) : AdvertisingAccess::manages($user), 403);
        abort_unless(Schema::hasTable('advertising_payments') && Schema::hasTable('advertising_payouts'), 503);
    }

    private function agents(User $user)
    {
        $query = $user->role?->slug === 'rop' ? app(RopGroupAccess::class)->employees($user) : User::query();
        $query->activeForSelection()->whereHas('role', fn ($r) => $r->withPermission('users.subject.public_agent'));
        return match ($user->role?->slug) {
            'agent' => $query->whereKey($user->id),
            'branch_director' => $query->where('users.branch_id', $user->branch_id),
            default => $query,
        };
    }

    public function report(Request $request, \App\Services\AdvertisingReport $report)
    {
        $this->authorizePayment($request->user());
        $filters = $request->validate([
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'branch_id' => 'sometimes|integer|min:1',
            'branch_group_id' => 'sometimes|integer|min:1',
            'agent_id' => 'sometimes|integer|min:1',
            'property_id' => 'sometimes|integer|min:1',
            'page' => 'sometimes|integer|min:1|max:1000000',
            'per_page' => 'sometimes|integer|in:10,20,50',
        ]);

        return response()->json(DB::transaction(fn () => $report->build($filters)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, Property $property)
    {
        $user = $request->user();
        $this->authorizePayment($user, $property);
        $manager = AdvertisingAccess::manages($user);
        $rows = DB::table('advertising_payments')->where('property_id', $property->id)
            ->when(!$manager, fn ($q) => $q->where('received_by', $user->id))
            ->orderByDesc('paid_on')->orderByDesc('id')->get();
        $payouts = DB::table('advertising_payouts as a')->leftJoin('users as u', 'u.id', '=', 'a.agent_id')
            ->whereIn('payment_id', $rows->pluck('id'))->get(['payment_id', 'agent_id', 'amount_minor', 'u.name'])->groupBy('payment_id');
        $names = DB::table('users')->whereIn('id', $rows->pluck('received_by')->merge($rows->pluck('voided_by')))->pluck('name', 'id');
        foreach ($rows as $row) {
            unset($row->request_id);
            $row->agents = $payouts->get($row->id, []);
            $row->receiver = $names->get($row->received_by);
            $row->voided_by_name = $names->get($row->voided_by);
        }

        return response()->json(['payments' => $rows, 'can_void' => $manager,
            'agents' => $this->agents($user)->orderBy('name')->get(['id', 'name'])->toBase()->map->only(['id', 'name'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $id)
    {
        $this->authorizePayment($request->user(), Property::findOrFail($id));
        $data = $request->validate([
            'request_id' => 'required|uuid', 'paid_on' => 'required|date_format:Y-m-d|after_or_equal:2020-01-01|before_or_equal:'.now('Asia/Dushanbe')->toDateString(),
            'gross_minor' => 'required|integer|between:1,99999999999', 'company_minor' => 'required|integer|between:0,99999999999',
            'target_minor' => 'sometimes|integer|between:0,99999999999',
            'agents' => 'present|array|list|max:50', 'agents.*.agent_id' => 'required|integer|min:1|distinct',
            'agents.*.amount_minor' => 'required|integer|between:1,99999999999', 'note' => 'nullable|string|max:500',
        ]);
        $data['target_minor'] = (int) ($data['target_minor'] ?? 0);
        if ((int) $data['gross_minor'] !== $data['target_minor'] + (int) $data['company_minor'] + array_sum(array_column($data['agents'], 'amount_minor'))) {
            throw ValidationException::withMessages(['company_minor' => 'Суммы на таргет, агентам и компании должны в сумме равняться оплате.']);
        }

        return DB::transaction(function () use ($request, $id, $data) {
            $ids = array_column($data['agents'], 'agent_id');
            [$user, $property] = $this->lock->acquire($request->user(), $id, $ids);
            $this->authorizePayment($user, $property);
            $existing = DB::table('advertising_payments')->where('request_id', $data['request_id'])->first();
            if ($existing) {
                $expected = collect($data['agents'])->pluck('amount_minor', 'agent_id')->map(fn ($amount) => (int) $amount)->sortKeys();
                $recorded = DB::table('advertising_payouts')->where('payment_id', $existing->id)
                    ->pluck('amount_minor', 'agent_id')->map(fn ($amount) => (int) $amount)->sortKeys();
                abort_unless($existing->received_by == $user->id && $existing->property_id == $id
                    && ! $existing->voided_at && $existing->paid_on === $data['paid_on']
                    && $existing->target_minor == $data['target_minor']
                    && $existing->gross_minor == $data['gross_minor'] && $existing->company_minor == $data['company_minor']
                    && $existing->note === ($data['note'] ?? null) && $expected->all() === $recorded->all(),
                    409, 'Платёж с этим номером уже зарегистрирован. Проверьте историю оплат.');

                return response()->json(['id' => $existing->id]);
            }
            abort_unless($this->agents($user)->whereKey($ids)->count() === count($ids), 422, 'Проверьте выбранных агентов.');
            $owner = User::find($property->agent_id ?: $property->created_by);
            $branch = $property->branch_id ?? $owner?->branch_id;
            $group = $property->branch_group_id ?? ($branch == $owner?->branch_id ? $owner?->branch_group_id : null);
            $payment = DB::table('advertising_payments')->insertGetId([
                'request_id' => $data['request_id'], 'paid_on' => $data['paid_on'], 'created_at' => now(),
                'property_id' => $id, 'received_by' => $user->id, 'kind' => $property->offer_type === 'rent' ? 'rental' : 'sale',
                'branch_id' => $branch, 'branch_group_id' => $group,
                'target_minor' => $data['target_minor'],
                'gross_minor' => $data['gross_minor'], 'company_minor' => $data['company_minor'], 'note' => $data['note'] ?? null,
            ]);
            foreach ($data['agents'] as $row) {
                DB::table('advertising_payouts')->insert(['payment_id' => $payment, 'agent_id' => $row['agent_id'], 'amount_minor' => $row['amount_minor']]);
            }

            return response()->json(['id' => $payment], 201);
        }, 3);
    }

    public function voidPayment(Request $request, int $id, int $payment)
    {
        $this->authorizePayment($request->user());
        $reason = $request->validate(['reason' => 'required|string|min:3|max:500'])['reason'];

        return DB::transaction(function () use ($request, $id, $payment, $reason) {
            [$user] = $this->lock->acquire($request->user(), $id);
            $this->authorizePayment($user);
            $changed = DB::table('advertising_payments')->where('id', $payment)->where('property_id', $id)
                ->whereNull('voided_at')->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason]);
            abort_unless($changed, 409, 'Платёж не найден или уже отменён.');

            return response()->noContent();
        }, 3);
    }
}
