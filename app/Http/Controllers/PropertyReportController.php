<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Property;
use App\Models\User;
use App\Services\EmployeeReportIncome;
use App\Services\SalesAttributionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PropertyReportController extends Controller
{
    public function __construct(
        private readonly SalesAttributionService $salesAttributionService,
        private readonly \App\Services\PropertyReportQuery $reportQuery
    )
    {
    }

    public function cancelledDeposits(Request $request, \App\Services\CancelledDepositReport $report)
    {
        $filters = $request->validate([
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'branch_group_id'=>'nullable|integer|min:1', 'offer_type'=>'nullable|in:sale,rent',
            'branch_id' => 'nullable|integer|min:1', 'rop_id' => 'nullable|integer|min:1',
            'per_page' => 'sometimes|integer|in:10,20,50',
            'page' => 'nullable|integer|min:1|max:100000',
            'export' => 'nullable|boolean',
        ]);
        return response()->json($report->build($request->user(), array_filter($filters, fn ($v) => $v !== null)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function statusInventory(Request $request, \App\Services\ListingStatusReport $report)
    {
        $filters = $request->validate([
            'branch_id' => 'nullable|integer|min:1',
            'branch_group_id' => 'nullable|integer|min:1',
            'rop_id' => 'nullable|integer|min:1',
            'include_hidden' => 'nullable|boolean',
        ]);

        return response()->json($report->build($request->user(), $filters))
            ->header('Cache-Control', 'private, no-store');
    }

    /** Scoped sales attribution and object drilldown for group leaders. */
    public function groupSales(Request $request, \App\Services\GroupSalesReport $report)
    {
        $filters = $request->validate([
            'details_key' => ['nullable', 'string', 'regex:/^[0-9]+:[0-9]+:[0-9]+$/'],
            'page' => 'nullable|integer|min:1|max:100000',
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'branch_id' => 'nullable|integer|min:1', 'source_group_id' => 'nullable|integer|min:1',
            'seller_group_id' => 'nullable|integer|min:1', 'relation' => 'nullable|in:all,own,other,unknown',
        ]);
        return response()->json($report->build($request->user(), array_filter($filters, fn ($v) => $v !== null)));
    }

    /** One complete, scoped dataset for the employee table and its export. */
    public function employees(Request $request, \App\Services\KpiModuleService $kpi)
    {
        // Keep activity facts and property distributions in the same DB snapshot.
        return DB::transaction(fn () => $this->employeeReportPayload($request, $kpi));
    }

    private function employeeReportPayload(Request $request, \App\Services\KpiModuleService $kpi)
    {
        $this->reportQuery->ensureReportsAllowed($request);
        $this->reportQuery->validateReportScope($request);
        $actor = $request->user();
        abort_unless(collect(['all', 'branch', 'group'])->contains(fn ($scope) => $actor->hasPermission('property_reports.scope.'.$scope)), 403);
        $filters = $request->validate([
            'date_from' => 'nullable|date_format:Y-m-d|required_with:date_to',
            'date_to' => 'nullable|date_format:Y-m-d|required_with:date_from|after_or_equal:date_from',
            'interval' => 'nullable|in:day,week,month',
            'kpi_month' => 'nullable|date_format:Y-m',
            'agent_id' => 'nullable|integer|exists:users,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'branch_group_id' => 'nullable|integer|exists:branch_groups,id',
            'include_inactive' => 'nullable|boolean',
            'sold_at_from' => 'nullable|date_format:Y-m-d',
            'sold_at_to' => 'nullable|date_format:Y-m-d|after_or_equal:sold_at_from',
        ]);
        abort_if($request->boolean('include_inactive') && ! $actor->hasPermission('kpi.inactive.view'), 403);
        if (! $actor->usesAssignedGroupScope()) {
            $employees = User::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
            $this->reportQuery->applyBranchAccessByUserColumn($request, $employees, 'users.id');
            $filters['user_ids'] = $employees->pluck('users.id')->all();
        }
        $properties = $this->reportQuery->records($request, includeIncome: true);
        $income = app(EmployeeReportIncome::class)->build($request, $properties, $this->reportQuery);
        $byEmployee = $properties->groupBy(fn ($property) => $this->reportQuery->ownerId($property));
        $deposits = app(\App\Services\DepositMetrics::class)->records(
            $request->input('deposit_received_at_from') ?: $request->input('from', $request->input('date_from')),
            $request->input('deposit_received_at_to') ?: $request->input('to', $request->input('date_to')), $request,
        )->groupBy('recipient');
        $filters['inventory_owner_ids'] = $byEmployee->keys()->merge($income->keys())->unique()->all();
        $filters['unified_employees'] = true;
        $allPeriod = empty($filters['date_from']);
        $canReadKpi = $actor->hasPermission('kpi.reports.view');
        $from = $allPeriod ? ($canReadKpi ? $kpi->earliestScopedUserDate($actor, $filters) : Carbon::now('Asia/Dushanbe')->startOfDay())
            : Carbon::parse($filters['date_from'], 'Asia/Dushanbe')->startOfDay();
        $to = $allPeriod ? Carbon::now('Asia/Dushanbe')->endOfDay()
            : Carbon::parse($filters['date_to'], 'Asia/Dushanbe')->endOfDay();
        // The list contains live bookings. Frozen daily KPI snapshots must not
        // replace these counts; they remain available in the separate metrics.
        $liveShows = null;
        $visibleShows = null;
        if ($canReadKpi && Schema::hasTable('bookings')) {
            $column = \App\Support\BookingAttribution::column();
            $shows = Booking::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
            $this->reportQuery->applyBranchAccessByUserColumn($request, $shows, $column);
            if ($request->filled('agent_id')) $shows->where($column, $request->integer('agent_id'));
            if (! $request->boolean('include_inactive')) {
                $shows->whereIn($column, User::query()->where('status', '!=', 'inactive')->select('id'));
            }
            if (! $allPeriod) $shows->whereBetween('bookings.start_time', [$from->copy()->utc(), $to->copy()->utc()]);
            $liveShows = $shows->selectRaw($column.' as employee_id, COUNT(*) as count')
                ->groupBy($column)->get()->mapWithKeys(fn ($row) => [(int) $row->employee_id => (int) $row->count]);
            $visibleShows = $liveShows;
            if ($actor->usesAssignedGroupScope()) {
                // Current employees keep their full activity totals after a group
                // transfer. Booking cards still obey their own historical group.
                $currentIds = $kpi->currentReportUserIds($actor, $filters);
                // A former member's old bookings must not recreate their row.
                $liveShows = $liveShows->only($currentIds);
                $visibleShows = $visibleShows->only($currentIds);
                if ($currentIds !== []) {
                    $employeeShows = Booking::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
                        ->whereIn($column, $currentIds);
                    if (! $allPeriod) $employeeShows->whereBetween('bookings.start_time', [$from->copy()->utc(), $to->copy()->utc()]);
                    $counts = $employeeShows->selectRaw($column.' as employee_id, COUNT(*) as count')
                        ->groupBy($column)->get()->mapWithKeys(fn ($row) => [(int) $row->employee_id => (int) $row->count]);
                    $liveShows = $liveShows->replace($counts);
                }
            }
            $filters['inventory_owner_ids'] = array_values(array_unique(array_merge($filters['inventory_owner_ids'], $liveShows->keys()->all())));
        }
        $period = $allPeriod ? 'range' : ($from->isSameDay($to) ? 'day' : (($filters['interval'] ?? '') === 'month' ? 'month' : 'week'));
        // Internal options: HTTP pagination cannot truncate totals or Excel exports.
        $payload = $canReadKpi ? $kpi->periodRowsV2($actor, $period, $from, $to, array_merge($filters, [
            'per_page' => PHP_INT_MAX, 'page' => 1, 'all_period' => $allPeriod,
            'include_breakdown' => false,
        ])) : ['data' => [], 'meta' => ['quality' => []]];
        $rows = collect($payload['data']);

        // The inventory may belong to an office account or a former group member
        // outside the KPI roster. Keep those objects visible in their own row.
        $otherOwners = $byEmployee->keys()->merge($liveShows?->keys() ?? [])->merge($income->keys())->unique();
        $ownerIds = $otherOwners->merge($deposits->keys())->unique();
        $missingIds = $ownerIds->diff($rows->pluck('employee_id'));
        $owners = User::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
            ->with(['branch:id,name', 'role'])->whereIn('id', $ownerIds)->get()->keyBy('id');
        foreach ($missingIds as $id) {
            $owner = $owners->get($id);
            // A receipt-only row has no additional activity and must not null out the existing totals.
            $activity = $otherOwners->contains($id) ? null : 0;
            $rows->push([
                'employee_id' => (int) $id, 'employee_name' => $owner?->name ?? 'Сотрудник не указан',
                'branch_name' => $owner?->branch?->name, 'metrics' => [], 'kpi_percent' => null, 'status' => 'no_plan',
                'objects' => $activity, 'shows' => $activity, 'clients' => $activity, 'calls' => $activity, 'ads' => $activity, 'sales' => 0,
            ]);
        }
        // The sticky banner uses calendar-month result goals, independently of
        // activity dates and inventory filters. Allow an explicit result month;
        // by default use the range's final month (current month when unbounded).
        $kpiMonth = $filters['kpi_month'] ?? $to->format('Y-m');
        $resultRows = $canReadKpi ? collect(app(\App\Services\Kpi\ResultReportService::class)->report($actor, [
            'month' => $kpiMonth,
            'current_employee_scope' => true,
            'user_id' => $filters['agent_id'] ?? null,
            'branch_id' => $filters['branch_id'] ?? null,
            'branch_group_id' => $filters['branch_group_id'] ?? null,
        ])['rows'])->keyBy('user_id') : collect();
        $statuses = ['draft', 'pending', 'approved', 'deposit', 'sold', 'rented', 'sold_by_owner', 'denied', 'rejected', 'deleted', 'unknown'];
        $contracts = ['alternative', 'exclusive', 'none', 'unspecified'];
        $rows = $rows->map(function (array $row) use ($byEmployee, $deposits, $statuses, $contracts, $owners, $liveShows, $visibleShows, $resultRows, $kpiMonth, $income) {
            $items = $byEmployee->get($row['employee_id'], collect());
            $receipts = $deposits->get($row['employee_id'], collect());
            $row['deposit_records'] = $receipts->values();
            $row['deposits'] = $receipts->count();
            $row['active_deposits'] = $receipts->where('status', 'deposit')->count();
            $byStatus = array_fill_keys($statuses, 0);
            $byContract = array_fill_keys($contracts, 0);
            foreach ($items as $property) {
                $status = $property->moderation_status ?: 'unknown';
                $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
                $contract = match ((int) $property->contract_type_id) {
                    1 => 'alternative', 2 => 'exclusive', 3 => 'none', 0 => 'unspecified',
                    default => 'contract_type_'.$property->contract_type_id,
                };
                $byContract[$contract] = ($byContract[$contract] ?? 0) + 1;
            }
            $row = array_merge($row, $income->get($row['employee_id'], EmployeeReportIncome::empty()));
            $row['total_properties'] = $items->count();
            $row['approved'] = $byStatus['approved'];
            $row['sales'] = $byStatus['sold'];
            $row['rented'] = $byStatus['rented'];
            $row['sold_by_owner'] = $byStatus['sold_by_owner'];
            $row['by_status'] = $byStatus;
            $row['listing_statuses'] = [
                'pending' => $byStatus['pending'],
                'published_sale' => $items->where('moderation_status', 'approved')->where('offer_type', 'sale')->count(),
                'published_rent' => $items->where('moderation_status', 'approved')->where('offer_type', 'rent')->count(),
                'sold' => $byStatus['sold'],
            ];
            $row['contracts'] = $byContract;
            $row['properties'] = $items->map(fn ($p) => [
                'id' => (int) $p->id, 'status' => $p->moderation_status ?: 'unknown',
                'contract_type_id' => $p->contract_type_id,
                'date' => (string) (in_array($p->moderation_status, ['sold', 'rented', 'sold_by_owner'], true)
                    ? $p->sold_at : ($p->moderation_status === 'deposit' ? $p->deposit_received_at : $p->created_at)),
            ])->values();
            foreach ($row['metrics'] as $key => $metric) {
                if (($metric['source_error'] ?? false) && !in_array($key, ['sales', 'deposits', 'active_deposits'], true)) $row[$key] = null;
            }
            if ($liveShows !== null) {
                $row['shows'] = (int) $liveShows->get($row['employee_id'], 0);
                $row['shows_visible'] = (int) $visibleShows->get($row['employee_id'], 0);
                $row['shows_raw'] = $row['shows'];
                $row['shows_display'] = (string) $row['shows'];
            }
            if (($owner = $owners->get($row['employee_id'])) && ! $owner->hasPermission('kpi.subject.period_reports')) {
                foreach ($row['metrics'] as &$metric) { $metric['target_value'] = 0; $metric['weight_used'] = 0; }
                unset($metric);
            }
            $result = $resultRows->get($row['employee_id']);
            // Activity breakdowns remain available, but their old weighted
            // score must not leak into the result-based report under aliases.
            unset($row['kpi_value'], $row['overall_progress_pct'], $row['average_kpi_percent'], $row['kpi_trace']);
            $row['result_kpi'] = $result ? [
                'month' => $kpiMonth, 'sale' => $result['sale'], 'rental' => $result['rental'],
                'closed' => $result['closed'],
            ] : null;
            // Retain the existing numeric field for sorting/older clients, but
            // it now means sales progress, exactly as returned to the banner.
            $row['kpi_percent'] = $result['sale']['progress_percent'] ?? null;
            $row['rental_kpi_percent'] = $result['rental']['progress_percent'] ?? null;
            $row['status'] = $result['sale']['status'] ?? 'unavailable';
            return $row;
        })->values();
        $totals = EmployeeReportIncome::empty();
        foreach (EmployeeReportIncome::KEYS as $key) {
            $totals[$key] = round($rows->sum($key), 2);
            $totals['income_missing'][$key] = $rows->sum(fn ($row) => $row['income_missing'][$key]);
        }
        foreach (['deposits', 'active_deposits', 'total_properties', 'objects', 'approved', 'shows', 'clients', 'calls', 'ads', 'sales', 'rented', 'sold_by_owner'] as $key) {
            $totals[$key] = $rows->contains(fn ($row) => $row[$key] === null) ? null : $rows->sum($key);
        }
        foreach (['by_status' => $statuses, 'contracts' => $contracts, 'listing_statuses' => ['pending', 'published_sale', 'published_rent', 'sold']] as $key => $categories) {
            $totals[$key] = array_fill_keys($categories, 0);
            foreach ($rows as $row) foreach ($row[$key] as $category => $count) {
                $totals[$key][$category] = ($totals[$key][$category] ?? 0) + $count;
            }
        }
        $scored = $rows->whereNotNull('kpi_percent');
        $rentalScored = $rows->whereNotNull('rental_kpi_percent');
        $totals['kpi_percent'] = $scored->isEmpty() ? null : round($scored->avg('kpi_percent'), 2);
        $totals['rental_kpi_percent'] = $rentalScored->isEmpty() ? null : round($rentalScored->avg('rental_kpi_percent'), 2);
        return response()->json(['data' => $rows, 'totals' => $totals,
            'summary' => $this->reportQuery->summary($properties), 'rooms' => $this->reportQuery->rooms($properties), 'meta' => [
            'date_from' => $allPeriod ? null : $from->toDateString(), 'date_to' => $allPeriod ? null : $to->toDateString(),
            'timezone' => 'Asia/Dushanbe', 'generated_at' => Carbon::now('Asia/Dushanbe')->toIso8601String(),
            'employees_count' => $rows->count(), 'scored_employees_count' => $scored->count(),
            'scored_rental_employees_count' => $rentalScored->count(),
            'kpi_month' => $kpiMonth, 'kpi_basis' => 'monthly_results', 'income_currency' => 'TJS',
            'quality' => $payload['meta']['quality'], 'sales_attribution' => 'primary_seller',
            'property_filters' => $request->only(['offer_type', 'moderation_status', 'type_id', 'location_id', 'sold_at_from', 'sold_at_to']),
        ]]);
    }

    // --- Helper: нормализация входа (array или "1,2,3")
    private function toArray($value): array
    {
        if ($value === null || $value === '') return [];
        if (is_array($value)) return array_values(array_filter($value, fn($v) => $v !== '' && $v !== null));
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn($v) => $v !== ''));
    }

    private function monthRange(Request $request): array
    {
        $tz = 'Asia/Dushanbe';
        $month = trim((string)$request->input('month', ''));

        if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month)) {
            $currentStart = Carbon::createFromFormat('Y-m', $month, $tz)->startOfMonth();
        } else {
            $currentStart = Carbon::now($tz)->startOfMonth();
        }

        $currentEnd = (clone $currentStart)->endOfMonth();
        $previousStart = (clone $currentStart)->subMonth()->startOfMonth();
        $previousEnd = (clone $previousStart)->endOfMonth();

        return [$previousStart, $previousEnd, $currentStart, $currentEnd];
    }

    private function buildMonthSnapshot(Request $request, Carbon $start, Carbon $end): array
    {
        $this->reportQuery->ensureReportsAllowed($request);

        $soldStatuses = ['sold', 'rented', 'sold_by_owner'];
        $salesUserExpr = $this->salesAttributionService->primarySellerExpression();
        $authorExpr = $this->reportQuery->propertyAuthorExpression();

        $addedQ = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
            ->whereBetween('created_at', [$start, $end]);
        $this->reportQuery->applyBranchAccessFilter($request, $addedQ, 'created_by', $authorExpr);
        if ($request->filled('agent_id')) {
            $addedQ->whereIn(DB::raw($authorExpr), array_map('intval', $this->toArray($request->input('agent_id'))));
        }

        $closedQ = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
            ->whereIn('moderation_status', $soldStatuses)
            ->whereBetween('sold_at', [$start, $end]);
        $this->reportQuery->applyBranchAccessFilter($request, $closedQ, 'created_by', $salesUserExpr, currentEmployeeScope: true);
        if ($request->filled('agent_id')) {
            $agentIds = $this->toArray($request->input('agent_id'));
            $closedQ->whereIn(DB::raw($salesUserExpr), array_map('intval', $agentIds));
        }

        $receipts = app(\App\Services\DepositMetrics::class)->records(
            $start->toDateString(), $end->toDateString(), $request,
        );

        $showsQ = Booking::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
            ->leftJoin('properties', 'properties.id', '=', 'bookings.property_id')
            ->whereBetween('bookings.start_time', [$start->copy()->utc(), $end->copy()->utc()]);

        $this->reportQuery->applyBranchAccessByUserColumn($request, $showsQ, \App\Support\BookingAttribution::column());

        if ($request->filled('agent_id')) {
            $showsQ->whereIn(\App\Support\BookingAttribution::column(), $this->toArray($request->input('agent_id')));
        }

        $topShowsQuery = (clone $showsQ)
            ->select([
                \App\Support\BookingAttribution::column().' as agent_id',
                DB::raw('COUNT(*) as shows_count'),
            ])
            ->whereNotNull(\App\Support\BookingAttribution::column())
            ->groupBy(\App\Support\BookingAttribution::column())
            ->orderByDesc('shows_count')
            ->limit(10);
        app(\App\Services\GroupAccess\BookingReportCounts::class)->select($topShowsQuery, $request->user());
        $topShowsRows = $topShowsQuery->get();

        $addedByAgentRows = (clone $addedQ)
            ->select([
                DB::raw($authorExpr.' as created_by'),
                DB::raw('COUNT(*) as added_count'),
            ])
            ->whereRaw($authorExpr.' IS NOT NULL')
            ->groupBy(DB::raw($authorExpr))
            ->orderByDesc('added_count')
            ->limit(10)
            ->get();

        $closedByAgentRows = (clone $closedQ)
            ->select([
                DB::raw($salesUserExpr.' as sales_user_id'),
                DB::raw('COUNT(*) as closed_count'),
            ])
            ->whereRaw($salesUserExpr.' IS NOT NULL')
            ->groupBy(DB::raw($salesUserExpr))
            ->orderByDesc('closed_count')
            ->limit(10)
            ->get();

        $soldByAgentRows = (clone $closedQ)
            ->where('moderation_status', 'sold')
            ->select([
                DB::raw($salesUserExpr.' as sales_user_id'),
                DB::raw('COUNT(*) as sold_by_agent_count'),
            ])
            ->whereRaw($salesUserExpr.' IS NOT NULL')
            ->groupBy(DB::raw($salesUserExpr))
            ->orderByDesc('sold_by_agent_count')
            ->limit(10)
            ->get();

        $rentedByAgentRows = (clone $closedQ)
            ->where('moderation_status', 'rented')
            ->select([
                DB::raw($salesUserExpr.' as sales_user_id'),
                DB::raw('COUNT(*) as rented_count'),
            ])
            ->whereRaw($salesUserExpr.' IS NOT NULL')
            ->groupBy(DB::raw($salesUserExpr))
            ->orderByDesc('rented_count')
            ->limit(10)
            ->get();

        $userIds = collect()
            ->merge($topShowsRows->pluck('agent_id'))
            ->merge($addedByAgentRows->pluck('created_by'))
            ->merge($closedByAgentRows->pluck('sales_user_id'))
            ->merge($soldByAgentRows->pluck('sales_user_id'))
            ->merge($rentedByAgentRows->pluck('sales_user_id'))
            ->filter()
            ->unique()
            ->values();

        $users = User::whereIn('id', $userIds)->get(['id', 'name', 'branch_id'])->keyBy('id');

        $topShows = $topShowsRows->map(function ($r) use ($users) {
            return [
                'agent_id' => (int)$r->agent_id,
                'agent_name' => $users[$r->agent_id]->name ?? '—',
                'branch_id' => $users[$r->agent_id]->branch_id ?? null,
                'shows_count' => (int)$r->shows_count,
                'unique_properties' => (int)$r->unique_properties,
                'unique_clients' => (int)$r->unique_clients,
            ];
        })->values();

        $topAdded = $addedByAgentRows->map(function ($r) use ($users) {
            return [
                'agent_id' => (int)$r->created_by,
                'agent_name' => $users[$r->created_by]->name ?? '—',
                'branch_id' => $users[$r->created_by]->branch_id ?? null,
                'added_count' => (int)$r->added_count,
            ];
        })->values();

        $topClosed = $closedByAgentRows->map(function ($r) use ($users) {
            return [
                'agent_id' => (int)$r->sales_user_id,
                'agent_name' => $users[$r->sales_user_id]->name ?? '—',
                'branch_id' => $users[$r->sales_user_id]->branch_id ?? null,
                'closed_count' => (int)$r->closed_count,
            ];
        })->values();

        $topSoldAgent = $soldByAgentRows->map(function ($r) use ($users) {
            return [
                'agent_id' => (int)$r->sales_user_id,
                'agent_name' => $users[$r->sales_user_id]->name ?? '—',
                'sold_by_agent_count' => (int)$r->sold_by_agent_count,
            ];
        })->values();

        $topRented = $rentedByAgentRows->map(function ($r) use ($users) {
            return [
                'agent_id' => (int)$r->sales_user_id,
                'agent_name' => $users[$r->sales_user_id]->name ?? '—',
                'rented_count' => (int)$r->rented_count,
            ];
        })->values();

        $addedTotal = (clone $addedQ)->count();
        $addedSaleTotal = (clone $addedQ)->where('offer_type', 'sale')->count();
        $addedRentTotal = (clone $addedQ)->where('offer_type', 'rent')->count();

        $soldByOwnerTotal = (clone $closedQ)->where('moderation_status', 'sold_by_owner')->count();
        $soldByAgentTotal = (clone $closedQ)->where('moderation_status', 'sold')->count();
        $closedRentTotal = (clone $closedQ)->where('moderation_status', 'rented')->count();
        $closedSaleTotal = $soldByOwnerTotal + $soldByAgentTotal;
        $closedTotal = $closedSaleTotal + $closedRentTotal;

        $depositTotal = $receipts->where('status', 'deposit')->count();
        $showsTotal = (clone $showsQ)->count();

        return [
            'period' => [
                'from' => $start->toDateString(),
                'to' => $end->toDateString(),
            ],
            'kpi' => [
                'added_total' => $addedTotal,
                'added_sale_total' => $addedSaleTotal,
                'added_rent_total' => $addedRentTotal,

                'closed_total' => $closedTotal,
                'closed_sale_total' => $closedSaleTotal,
                'closed_rent_total' => $closedRentTotal,
                'sold_by_owner_total' => $soldByOwnerTotal,
                'sold_by_agent_total' => $soldByAgentTotal,

                'deposit_total' => $depositTotal,
                'received_deposit_total' => $receipts->count(),
                'shows_total' => $showsTotal,

                // Backward-compatible aliases
                'sold_total' => $soldByAgentTotal,
                'rented_total' => $closedRentTotal,
            ],
            'leaders' => [
                'by_shows' => $topShows,
                'by_added' => $topAdded,
                'by_sold_agent' => $topSoldAgent,
                'by_rented' => $topRented,
                'by_closed' => $topClosed,
            ],
        ];
    }

    private function diffMetrics(array $previous, array $current, bool $nullOnZeroBase = false): array
    {
        $result = [];
        foreach ($current as $key => $curValue) {
            $prevValue = (int)($previous[$key] ?? 0);
            $curValue = (int)$curValue;
            $delta = $curValue - $prevValue;
            if ($prevValue === 0) {
                $pct = $nullOnZeroBase ? null : ($curValue > 0 ? 100 : 0);
            } else {
                $pct = round(($delta / $prevValue) * 100, 2);
            }

            $result[$key] = [
                'previous' => $prevValue,
                'current' => $curValue,
                'delta' => $delta,
                'delta_pct' => $pct,
            ];
        }

        return $result;
    }

    /**
     * Общие фильтры для отчётов.
     * - Поддерживает date_field: created_at | updated_at | sold_at
     * - Если выбран статус закрытия (sold/rented/sold_by_owner) и date_field не указан,
     *   автоматически используется sold_at для корректной отчётности.
     * - Поддерживает фильтрацию по agent_id.
     */

    private function priceExpr(Request $request): array
    {
        $metric = $request->input('price_metric', 'sum'); // sum|avg
        if (!in_array($metric, ['sum', 'avg'], true)) $metric = 'sum';

        $expr = $metric === 'sum'
            ? "SUM(COALESCE(price,0))"
            : "AVG(NULLIF(price,0))";

        $alias = $metric === 'sum' ? 'sum_price' : 'avg_price';
        return [$expr, $alias, $metric];
    }

    private function makeClientIdentity($clientId = null, $phone = null, $name = null, $legacyId = null): ?string
    {
        if ($clientId !== null && $clientId !== '') {
            return 'client:'.$clientId;
        }

        $phone = trim((string) $phone);
        if ($phone !== '') {
            return 'phone:'.$phone;
        }

        if ($legacyId !== null && $legacyId !== '') {
            return 'legacy:'.$legacyId;
        }

        $name = trim((string) $name);
        if ($name !== '') {
            return 'name:'.$name;
        }

        return null;
    }

    private function pushUniqueClient(array &$managerClients, $managerId, ?string $clientIdentity): void
    {
        if (empty($managerId) || empty($clientIdentity)) {
            return;
        }

        $managerId = (int) $managerId;

        if (!isset($managerClients[$managerId])) {
            $managerClients[$managerId] = [];
        }

        $managerClients[$managerId][$clientIdentity] = true;
    }

    private function buildManagerUniqueClientsMap(Request $request, string $groupBy, array $soldStatuses): array
    {
        // Registration belongs to its author; only legacy records without an
        // author fall back to the responsible employee, matching automatic KPI.
        $clientOwnerExpr = 'COALESCE(NULLIF(created_by, 0), NULLIF(responsible_agent_id, 0))';

        $clientsQ = DB::table('clients')->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
            ->selectRaw($clientOwnerExpr.' as agent_group_id')
            ->selectRaw('COUNT(DISTINCT id) as unique_clients_count')
            ->whereRaw($clientOwnerExpr.' IS NOT NULL');

        $this->reportQuery->applyBranchAccessByUserColumn($request, $clientsQ, DB::raw($clientOwnerExpr));

        if ($request->filled('agent_id')) {
            $clientsQ->whereIn(DB::raw($clientOwnerExpr), array_map('intval', $this->toArray($request->input('agent_id'))));
        }

        // Clients metric is counted from the clients table by clients.created_at.
        // Do not use CONVERT_TZ here: on some servers timezone tables are not loaded.
        $from = $request->input('date_from');
        $to = $request->input('date_to');
        if ($from) {
            $clientsQ->where('created_at', '>=', $from.' 00:00:00');
        }
        if ($to) {
            $toExclusive = Carbon::parse($to)->addDay()->toDateString().' 00:00:00';
            $clientsQ->where('created_at', '<', $toExclusive);
        }

        return $clientsQ
            ->groupBy(DB::raw($clientOwnerExpr))
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->agent_group_id => (int) $row->unique_clients_count])
            ->all();
    }

    private function applyPropertyAgentReportFilters(Request $request, $query)
    {
        $filterRequest = new Request($request->except([
            'from',
            'to',
            'sold_at_from',
            'sold_at_to',
            'date_from',
            'date_to',
            'date_field',
            'deposit_received_at_from',
            'deposit_received_at_to',
        ]));

        [$query] = $this->reportQuery->applyCommonFilters($filterRequest, $query);

        return $query;
    }

    private function applyAgentPropertiesPeriodFilter(Request $request, $query, array $soldStatuses)
    {
        $from = $request->input('from', $request->input('date_from'));
        $to = $request->input('to', $request->input('date_to'));
        $soldFrom = $request->input('sold_at_from', $from);
        $soldTo = $request->input('sold_at_to', $to);

        if (!$from && !$to && !$soldFrom && !$soldTo) {
            return $query;
        }

        $query->where(function ($periodQ) use ($from, $to, $soldFrom, $soldTo, $soldStatuses) {
            $periodQ->where(function ($openQ) use ($from, $to, $soldStatuses) {
                $openQ->whereNotIn('moderation_status', array_merge($soldStatuses, ['deposit']));

                if ($from) {
                    $openQ->whereDate('created_at', '>=', $from);
                }

                if ($to) {
                    $openQ->whereDate('created_at', '<=', $to);
                }
            })->orWhere(function ($closedQ) use ($soldFrom, $soldTo, $soldStatuses) {
                $closedQ->whereIn('moderation_status', $soldStatuses);

                if ($soldFrom) {
                    $closedQ->whereDate('sold_at', '>=', $soldFrom);
                }

                if ($soldTo) {
                    $closedQ->whereDate('sold_at', '<=', $soldTo);
                }
            })->orWhere(function ($depositQ) use ($from, $to) {
                $depositQ->where('moderation_status', 'deposit');

                if ($from) {
                    $depositQ->whereDate('deposit_received_at', '>=', $from);
                }

                if ($to) {
                    $depositQ->whereDate('deposit_received_at', '<=', $to);
                }
            });
        });

        return $query;
    }

    private function contractSummaryFromProperties($properties): array
    {
        $contractKeys = [
            1 => 'alternative',
            2 => 'exclusive',
            3 => 'none',
        ];

        $summary = [];

        foreach ($properties as $property) {
            $key = $contractKeys[(int) $property->contract_type_id] ?? null;

            if ($key === null) {
                if ($property->contract_type_id === null) {
                    continue;
                }

                $key = 'contract_type_'.$property->contract_type_id;
            }

            $summary[$key] = (int) ($summary[$key] ?? 0) + 1;
        }

        return $summary;
    }

    private function statusSummaryFromProperties($properties): array
    {
        return $properties
            ->filter(fn ($property) => $property->moderation_status !== 'deleted')
            ->groupBy('moderation_status')
            ->map(fn ($group) => $group->count())
            ->toArray();
    }

    // --- 1) Сводка
    public function summary(Request $request)
    {
        return response()->json($this->reportQuery->summary($this->reportQuery->records($request)));
    }

    // --- 2) Эффективность менеджеров/агентов
    public function managerEfficiency(Request $request)
    {
        $groupBy = $request->input('group_by', 'created_by'); // 'agent_id' | 'created_by'
        if (!in_array($groupBy, ['agent_id', 'created_by'], true)) {
            $groupBy = 'created_by';
        }

        [$expr, $alias] = $this->priceExpr($request);

        $soldStatuses = ['sold', 'rented', 'sold_by_owner'];
        $uniqueClientsMap = $this->buildManagerUniqueClientsMap($request, $groupBy, $soldStatuses);

        $scopedUsersQuery = User::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))->select('id');
        $this->reportQuery->applyBranchAccessByUserColumn($request, $scopedUsersQuery, 'id');
        if ($request->filled('agent_id')) {
            $scopedUsersQuery->whereIn('id', array_map('intval', $this->toArray($request->input('agent_id'))));
        }
        $historicalRop = auth()->user()?->usesAssignedGroupScope();
        $allowedUserIds = $historicalRop ? [] : $scopedUsersQuery
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $allowedUserMap = array_fill_keys($allowedUserIds, true);

        // --- 1) Основной запрос (aligned period: open by created_at, closed by sold_at)
        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
        $periodRequestData = $request->except([
            'date_from',
            'date_to',
            'sold_at_from',
            'sold_at_to',
            'date_field',
        ]);
        // Date window for manager efficiency is applied by applyAgentPropertiesPeriodFilter:
        // open statuses by created_at, closed statuses by sold_at.
        // Avoid pre-filtering by created_at in applyCommonFilters to keep totals aligned.
        $periodRequestData['from'] = $request->input('date_from');
        $periodRequestData['to'] = $request->input('date_to');
        [$q] = $this->reportQuery->applyCommonFilters(new Request($periodRequestData), $base);
        $q = $this->applyAgentPropertiesPeriodFilter(new Request($periodRequestData), $q, $soldStatuses);

        // Open objects belong to their creator. Closed objects are added below
        // to the actual seller, otherwise a deal created by A and closed by B
        // inflates A's total while the sale is shown for B.
        $baseData = (clone $q)
            ->whereNotIn('moderation_status', $soldStatuses)
            ->select([
                DB::raw($this->reportQuery->propertyAuthorExpression().' as created_by'),
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN moderation_status = 'approved' THEN 1 ELSE 0 END) as approved"),
                DB::raw("$expr as $alias"),
                DB::raw("SUM(COALESCE(total_area,0)) as sum_total_area"),
            ])
            ->groupBy(DB::raw($this->reportQuery->propertyAuthorExpression()))
            ->get()
            ->keyBy('created_by');
        // Normalize to base Collection so `only()` filters by collection keys (group ids),
        // not by Eloquent model primary-key semantics.
        $baseData = collect($baseData->all());

        // --- 2) Закрытые статусы (sold_at)
        $soldRequest = $request->except(['date_from', 'date_to']);
        $soldRequest['sold_at_from'] = $request->input('date_from');
        $soldRequest['sold_at_to']   = $request->input('date_to');

        $soldBase = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))->whereIn('moderation_status', $soldStatuses);
        [$soldQ] = $this->reportQuery->applyCommonFilters(new Request($soldRequest), $soldBase);

        $soldSelect = ['id', 'moderation_status', 'sold_at', ...$this->salesAttributionService->sellerColumns()];

        $soldProperties = (clone $soldQ)
            ->select($soldSelect)
            ->get();

        $creditsByProperty = $this->salesAttributionService->creditsByProperty($soldProperties, ['sold', 'rented']);

        if ($historicalRop) {
            $allowedUserIds = $baseData->keys()->merge(array_keys($uniqueClientsMap));
            foreach ($creditsByProperty as $credits) $allowedUserIds = $allowedUserIds->merge(array_keys($credits));
            $allowedUserIds = $allowedUserIds->map(fn ($id) => (int) $id)->filter()->unique()->values();
            if ($request->filled('agent_id')) $allowedUserIds = $allowedUserIds->intersect(array_map('intval', $this->toArray($request->input('agent_id'))));
            $allowedUserIds = $allowedUserIds->all();
            $allowedUserMap = array_fill_keys($allowedUserIds, true);
        }

        $soldCounters = [];
        foreach ($soldProperties as $property) {
            $propertyId = (int) ($property->id ?? 0);
            $creditsForProperty = $creditsByProperty[$propertyId] ?? [];

            foreach ($creditsForProperty as $participantId => $creditPart) {
                if (! isset($allowedUserMap[(int) $participantId])) {
                    continue;
                }

                if (!isset($soldCounters[$participantId])) {
                    $soldCounters[$participantId] = [
                        'sold' => 0.0,
                        'rented' => 0.0,
                        'sold_by_owner' => 0.0,
                        'undated_sales_count' => 0,
                    ];
                }

                if ($property->moderation_status === 'sold') {
                    $soldCounters[$participantId]['sold'] = round($soldCounters[$participantId]['sold'] + (float) $creditPart, 4);
                    if ($property->sold_at === null) {
                        $soldCounters[$participantId]['undated_sales_count']++;
                    }
                } elseif ($property->moderation_status === 'rented') {
                    $soldCounters[$participantId]['rented'] = round($soldCounters[$participantId]['rented'] + (float) $creditPart, 4);
                } elseif ($property->moderation_status === 'sold_by_owner') {
                    $soldCounters[$participantId]['sold_by_owner'] = round($soldCounters[$participantId]['sold_by_owner'] + (float) $creditPart, 4);
                }
            }
        }

        $soldData = collect($soldCounters)
            ->map(function (array $counters, int $agentId) {
                return (object) array_merge(['agent_id' => $agentId], $counters);
            })
            ->keyBy('agent_id');

        $baseData = $baseData->only($allowedUserIds);
        $soldData = $soldData->only($allowedUserIds);

        // --- 3) Объединяем в PHP
        $clientKeys = collect(array_keys($uniqueClientsMap))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => isset($allowedUserMap[$id]));

        $allKeys = $baseData->keys()->merge($soldData->keys())->merge($clientKeys)->unique();

        $userIds = $allKeys->filter()->values();
        $users = User::whereIn('id', $userIds)->get(['id','name','email'])->keyBy('id');

        $contactUserIds = $historicalRop ? app(\App\Support\RopGroupAccess::class)->employees(auth()->user())
            ->whereIn('users.id', $userIds)->pluck('users.id')->flip() : null;
        $result = $allKeys->map(function ($key) use ($baseData, $soldData, $users, $groupBy, $alias, $uniqueClientsMap, $contactUserIds) {
            $baseRow = $baseData[$key] ?? null;
            $soldRow = $soldData[$key] ?? null;

            $openTotal = (float)($baseRow->total ?? 0);
            $approved = (int)($baseRow->approved ?? 0);

            $sold = round((float)($soldRow->sold ?? 0), 4);
            $rented = round((float)($soldRow->rented ?? 0), 4);
            $soldByOwner = round((float)($soldRow->sold_by_owner ?? 0), 4);

            $closed = $sold + $rented + $soldByOwner;
            $total = $openTotal + $closed;

            return [
                'id' => $key,
                'name' => $users[$key]->name ?? '—',
                'agent_id' => $users[$key]->id ?? '—',
                'email' => $contactUserIds === null || $contactUserIds->has($key) ? ($users[$key]->email ?? null) : null,
                'total' => round($total, 4),
                'approved' => $approved,
                'sold' => $sold,
                'undated_sales_count' => (int) ($soldRow->undated_sales_count ?? 0),
                'rented' => $rented,
                'sold_by_owner' => $soldByOwner,
                'unique_clients_count' => (int) ($uniqueClientsMap[(int) $key] ?? 0),
                'closed' => $closed,
                'close_rate' => $total ? round($closed / $total * 100, 2) : 0,
                $alias => round((float)($baseRow->$alias ?? 0), 2),
                'sum_total_area' => round((float)($baseRow->sum_total_area ?? 0), 2),
            ];
        })
        ->sort(function ($a, $b) {
            // 1) сначала по сумме "продано + арендовано"
            $aSoldAndRented = $a['sold'] + $a['rented'];
            $bSoldAndRented = $b['sold'] + $b['rented'];
            if ($bSoldAndRented !== $aSoldAndRented) {
                return $bSoldAndRented <=> $aSoldAndRented;
            }

            // 2) затем по количеству approved
            if ($b['approved'] !== $a['approved']) {
                return $b['approved'] <=> $a['approved'];
            }

            // 3) затем по общему количеству
            return $b['total'] <=> $a['total'];
        })
        ->values();

        return response()->json($result);
    }

    // --- 3) Распределение по статусам
    public function byStatus(Request $request)
    {
        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
        [$q] = $this->reportQuery->applyCommonFilters($request, $base);

        $rows = (clone $q)->select('moderation_status', DB::raw('COUNT(*) as cnt'))
            ->groupBy('moderation_status')->orderByDesc('cnt')->get();

        return response()->json($rows);
    }

    // --- 4) По типам
    public function byType(Request $request)
    {
        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))->with('type:id,name');
        [$q] = $this->reportQuery->applyCommonFilters($request, $base);

        $rows = (clone $q)->select('type_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('type_id')->orderByDesc('cnt')->get();

        $rows->transform(function ($r) {
            $r->type_name = optional($r->type)->name ?? null;
            unset($r->type);
            return $r;
        });

        return response()->json($rows);
    }

    // --- 5) По локациям
    public function byLocation(Request $request)
    {
        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))->with('location:id,name');
        [$q] = $this->reportQuery->applyCommonFilters($request, $base);

        $rows = (clone $q)->select('location_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('location_id')->orderByDesc('cnt')->get();

        $rows->transform(function ($r) {
            $r->location_name = optional($r->location)->name ?? null;
            unset($r->location);
            return $r;
        });

        return response()->json($rows);
    }

    // --- 6) Тайм-серия (день/неделя/месяц)
    public function timeSeries(Request $request)
    {
        $interval = $request->input('interval', 'day'); // day|week|month
        if (!in_array($interval, ['day', 'week', 'month'], true)) $interval = 'day';

        [$expr, $alias] = $this->priceExpr($request);

        $soldStatuses = ['sold', 'rented', 'sold_by_owner'];
        $filterRequest = new Request($request->except([
            'date_from',
            'date_to',
            'sold_at_from',
            'sold_at_to',
            'date_field',
        ]));
        $filterRequest->setUserResolver(fn () => $request->user());

        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
        [$q] = $this->reportQuery->applyCommonFilters($filterRequest, $base);
        $q = $this->applyAgentPropertiesPeriodFilter($request, $q, $soldStatuses);

        $dateField = "CASE
            WHEN moderation_status IN ('sold','rented','sold_by_owner') THEN sold_at
            WHEN moderation_status = 'deposit' THEN deposit_received_at
            ELSE created_at
        END";

        $format = match ($interval) {
            'month' => '%Y-%m',
            'week' => '%x-W%v',
            default => '%Y-%m-%d',
        };

        // closed теперь включает sold_by_owner, sold, rented; поле даты определяется автоматически через applyCommonFilters
        $rows = (clone $q)
            ->select(
                DB::raw("DATE_FORMAT(($dateField), '$format') as bucket"),
                DB::raw("COUNT(*) as total"),
                DB::raw("SUM(CASE WHEN moderation_status IN ('sold','rented','sold_by_owner') THEN 1 ELSE 0 END) as closed"),
                DB::raw("$expr as $alias")
            )
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get();

        // округлим метрику
        $rows->transform(function ($r) use ($alias) {
            $r->$alias = round((float)$r->$alias, 2);
            return $r;
        });

        return response()->json($rows);
    }

    // --- 7) Вёдра цен
    public function priceBuckets(Request $request)
    {
        $buckets = max(1, (int)$request->input('buckets', 8));

        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))->whereNotNull('price')->where('price', '>', 0);
        [$q] = $this->reportQuery->applyCommonFilters($request, $base);

        $min = (clone $q)->min('price');
        $max = (clone $q)->max('price');
        if ($min === null || $max === null || $min == $max) {
            return response()->json([
                'range' => [$min, $max],
                'buckets' => [],
            ]);
        }

        $size = ($max - $min) / $buckets;
        $edges = [];
        for ($i = 0; $i <= $buckets; $i++) $edges[] = $min + $size * $i;

        $result = [];
        for ($i = 0; $i < $buckets; $i++) {
            $from = $edges[$i];
            $to = $edges[$i + 1] - ($i + 1 == $buckets ? 0 : 0.000001);
            $cnt = (clone $q)->whereBetween('price', [$from, $to])->count();
            $result[] = [
                'bucket' => $i + 1,
                'from' => round($from, 2),
                'to' => round($edges[$i + 1], 2),
                'count' => $cnt,
            ];
        }

        return response()->json([
            'range' => [round($min, 2), round($max, 2)],
            'buckets' => $result,
        ]);
    }

    // --- 8) Гистограмма по комнатам
    public function roomsHistogram(Request $request)
    {
        return response()->json($this->reportQuery->rooms($this->reportQuery->records($request)));
    }

// --- 9) Лидерборд агентов (детализация по закрытиям)
    public function agentsLeaderboard(Request $request)
    {
        $limit = (int)$request->input('limit', 10);

        [$expr, $alias] = $this->priceExpr($request);

        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))->whereIn('moderation_status', ['sold', 'rented']);
        $soldRequest = $request->except(['date_from', 'date_to']);
        $soldRequest['sold_at_from'] = $request->input('date_from');
        $soldRequest['sold_at_to'] = $request->input('date_to');
        [$q] = $this->reportQuery->applyCommonFilters(new Request($soldRequest), $base, 'sale_user_id');

        $soldSelect = ['id', 'moderation_status', 'price', ...$this->salesAttributionService->sellerColumns()];

        $properties = (clone $q)
            ->select($soldSelect)
            ->get();

        $creditsByProperty = $this->salesAttributionService->creditsByProperty($properties, ['sold', 'rented']);

        $rows = [];
        foreach ($properties as $property) {
            $propertyId = (int) ($property->id ?? 0);
            $credits = $creditsByProperty[$propertyId] ?? [];
            foreach ($credits as $agentId => $credit) {
                if (! isset($rows[$agentId])) {
                    $rows[$agentId] = [
                        'sales_user_id' => (int) $agentId,
                        'sold_count' => 0.0,
                        'rented_count' => 0.0,
                        'sold_by_owner_count' => 0.0,
                        'closed' => 0.0,
                        'total' => 0.0,
                        $alias => 0.0,
                    ];
                }

                $rows[$agentId]['total'] = round($rows[$agentId]['total'] + (float) $credit, 4);
                $rows[$agentId]['closed'] = round($rows[$agentId]['closed'] + (float) $credit, 4);
                $rows[$agentId][$alias] = round($rows[$agentId][$alias] + ((float) ($property->price ?? 0) * (float) $credit), 4);

                if ($property->moderation_status === 'sold') {
                    $rows[$agentId]['sold_count'] = round($rows[$agentId]['sold_count'] + (float) $credit, 4);
                } elseif ($property->moderation_status === 'rented') {
                    $rows[$agentId]['rented_count'] = round($rows[$agentId]['rented_count'] + (float) $credit, 4);
                }
            }
        }

        $rows = collect($rows)
            ->sort(function (array $a, array $b) {
                if ($b['sold_count'] !== $a['sold_count']) return $b['sold_count'] <=> $a['sold_count'];
                if ($b['rented_count'] !== $a['rented_count']) return $b['rented_count'] <=> $a['rented_count'];
                return $b['total'] <=> $a['total'];
            })
            ->take($limit)
            ->values();

        $ids = $rows->pluck('sales_user_id')->filter()->unique();
        $users = User::whereIn('id', $ids)->get(['id', 'name'])->keyBy('id');

        $result = $rows->map(function (array $row) use ($users, $alias) {
            $agentId = (int) $row['sales_user_id'];
            return (object) [
                'sales_user_id' => $agentId,
                'agent_name' => $users[$agentId]->name ?? '—',
                'agent_id' => $users[$agentId]->id ?? '—',
                'sold_count' => round((float) $row['sold_count'], 4),
                'rented_count' => round((float) $row['rented_count'], 4),
                'sold_by_owner_count' => round((float) $row['sold_by_owner_count'], 4),
                'closed' => round((float) $row['closed'], 4),
                'total' => round((float) $row['total'], 4),
                $alias => round((float) $row[$alias], 2),
            ];
        });

        return response()->json($result->values());
    }

    // --- 10) Воронка конверсии
    public function conversionFunnel(Request $request)
    {
        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
        [$q] = $this->reportQuery->applyCommonFilters($request, $base);

        // группируем по агенту (или created_by — если так у вас хранится автор)
        $groupBy = $request->input('group_by', 'created_by');
        if (!in_array($groupBy, ['agent_id', 'created_by'], true)) {
            $groupBy = 'created_by';
        }

        $rows = (clone $q)
            ->select(
//                $groupBy,
                DB::raw("SUM(CASE WHEN moderation_status = 'draft' THEN 1 ELSE 0 END) as draft"),
                DB::raw("SUM(CASE WHEN moderation_status = 'pending' THEN 1 ELSE 0 END) as pending"),
                DB::raw("SUM(CASE WHEN moderation_status = 'approved' THEN 1 ELSE 0 END) as approved"),
                DB::raw("SUM(CASE WHEN moderation_status = 'rejected' THEN 1 ELSE 0 END) as rejected"),
                DB::raw("SUM(CASE WHEN moderation_status = 'deposit' THEN 1 ELSE 0 END) as deposit"),
                DB::raw("SUM(CASE WHEN moderation_status = 'sold' THEN 1 ELSE 0 END) as sold"),
                DB::raw("SUM(CASE WHEN moderation_status = 'rented' THEN 1 ELSE 0 END) as rented"),
                DB::raw("SUM(CASE WHEN moderation_status = 'sold_by_owner' THEN 1 ELSE 0 END) as sold_by_owner"),
//                DB::raw("SUM(CASE WHEN moderation_status IN ('sold','rented','sold_by_owner') THEN 1 ELSE 0 END) as closed"),
                DB::raw("COUNT(*) as total")
            )
//            ->groupBy($groupBy)
            ->orderByDesc('sold')
            ->orderByDesc('rented')
            ->orderByDesc('closed')
            ->get();

        // Подтягиваем имена агентов
        $ids = $rows->pluck($groupBy)->filter()->unique();
        $users = User::whereIn('id', $ids)->get(['id', 'name'])->keyBy('id');

        $rows->transform(function ($r) use ($users, $groupBy) {
            $r->agent_name = $users[$r->$groupBy]->name ?? '—';
            return $r;
        });

        return response()->json($rows);
    }

    private function phoneIsNullExpr(): string
    {
        // Считаем телефон "отсутствует", если все кандидаты пусты/NULL.

        // NULLIF(TRIM(col), '') превращает '' в NULL, COALESCE выберет первый НЕ-NULL.
        $candidates = [
            "NULLIF(TRIM(properties.owner_name), '')",
            "NULLIF(TRIM(properties.owner_phone), '')",
            // Если хотите учитывать телефон создателя, раскомментируйте строку ниже
            // "NULLIF(TRIM(users.phone), '')",
        ];

        $coalesce = 'COALESCE(' . implode(',', $candidates) . ')';
        // нет телефона => COALESCE(...) IS NULL
        return "$coalesce IS NULL";
    }

    private function scopeVisiblePropertyClient(Request $request, \Illuminate\Database\Eloquent\Builder $query, string $foreignKey): void
    {
        if (! $request->user()?->usesAssignedGroupScope()) {
            return;
        }
        $visibleClients = app(\App\Support\RopGroupAccess::class)->scope(
            \App\Models\Client::query(), $request->user(), 'clients.branch_group_id', 'clients.branch_id'
        )->select('clients.id');
        $query->where(fn ($query) => $query->whereNull($foreignKey)->orWhereIn($foreignKey, $visibleClients));
    }

    public function missingPhoneList(Request $request)
    {
        $select = [
            'properties.id',
            'properties.title',
            'properties.address',
            'properties.moderation_status',
            'properties.created_by',
            'properties.agent_id',
            'properties.created_at',
            'properties.updated_at',
            'properties.price',
            'properties.currency',
            'properties.owner_name',
            'properties.owner_phone',
        ];

        if (Schema::hasColumn('properties', 'branch_group_id')) {
            $select[] = 'properties.branch_group_id';
        }

        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
            ->select($select);

        [$q] = $this->reportQuery->applyCommonFilters($request, $base);
        $this->scopeVisiblePropertyClient($request, $q, 'properties.owner_client_id');

        $phoneMissing = $this->phoneIsNullExpr();

        $perPage = max(1, (int)$request->input('per_page', 50));

        $rows = (clone $q)
            ->whereRaw($phoneMissing)
            ->orderByDesc('properties.created_by')
            ->paginate($perPage);

        $userIds = collect($rows->items())->pluck('created_by')->filter()->unique()->values();
        $users = User::whereIn('id', $userIds)->get(['id','name'])->keyBy('id');

        $data = collect($rows->items())->map(function ($p) use ($users) {
            return [
                'id'                => (int)$p->id,
                'title'             => $p->title,
                'address'           => $p->address,
                'moderation_status' => $p->moderation_status,
                'created_by'        => (int)$p->created_by,
                'created_by_name'   => $users[$p->created_by]->name ?? '—',
                'agent_id'          => $p->agent_id ? (int)$p->agent_id : null,
                'created_at'        => $p->created_at,
                'updated_at'        => $p->updated_at,
                'price'             => $p->price,
                'currency'          => $p->currency,
                'owner_name'        => $p->owner_name,
                'owner_phone'       => $p->owner_phone,
                'branch_group_id'   => $p->branch_group_id,
            ];
        });

        return response()->json([
            'data'         => $data,
            'current_page' => $rows->currentPage(),
            'last_page'    => $rows->lastPage(),
            'per_page'     => $rows->perPage(),
            'total'        => $rows->total(),
        ]);
    }

    public function missingPhoneAgentsByStatus(Request $request)
    {
        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
        [$q] = $this->reportQuery->applyCommonFilters($request, $base);
        $this->scopeVisiblePropertyClient($request, $q, 'properties.owner_client_id');

        $phoneMissing = $this->phoneIsNullExpr();

        $rows = (clone $q)
            ->select([
                'properties.created_by',
                'properties.moderation_status',
                DB::raw('COUNT(*) as missing_phone_cnt'),
            ])
            ->whereRaw($phoneMissing)
            ->groupBy('properties.created_by', 'properties.moderation_status')
            ->orderByDesc('missing_phone_cnt')
            ->get();

        // Общие количества по "ведру" (агент+статус), чтобы посчитать долю
        $totals = (clone $q)
            ->select([
                'properties.created_by',
                'properties.moderation_status',
                DB::raw('COUNT(*) as total_cnt'),
            ])
            ->groupBy('properties.created_by', 'properties.moderation_status')
            ->get()
            ->keyBy(function ($r) {
                return $r->created_by . '|' . $r->moderation_status;
            });

        $userIds = $rows->pluck('created_by')->filter()->unique()->values();
        $users = User::whereIn('id', $userIds)->get(['id','name','email'])->keyBy('id');
        $contactUserIds = $request->user()?->usesAssignedGroupScope()
            ? app(\App\Support\RopGroupAccess::class)->employees($request->user())
                ->whereIn('users.id', $userIds)->pluck('users.id')->flip()
            : null;

        $result = $rows->map(function ($r) use ($users, $totals, $contactUserIds) {
            $key = $r->created_by . '|' . $r->moderation_status;
            $total = (int)($totals[$key]->total_cnt ?? 0);
            $missing = (int)$r->missing_phone_cnt;

            return [
                'agent_id'           => (int)$r->created_by,
                'agent_name'         => $users[$r->created_by]->name ?? '—',
                'agent_email'        => $contactUserIds === null || $contactUserIds->has($r->created_by)
                    ? ($users[$r->created_by]->email ?? null) : null,
                'moderation_status'  => $r->moderation_status,
                'missing_phone'      => $missing,
                'bucket_total'       => $total,
                'missing_share_pct'  => $total ? round($missing / $total * 100, 2) : 0,
            ];
        });

        return response()->json($result);
    }

    public function agentPropertiesReport(Request $request, $agentId = null)
    {
        try {
            $soldStatuses = ['sold', 'sold_by_owner', 'rented'];

            // Build base properties query (we'll refine below)
            $propertySelect = [
                'id','title','price','currency','moderation_status','created_at',
                ...$this->salesAttributionService->sellerColumns(),
                // fields required to generate title on the frontend
                'type_id',
                'apartment_type',
                'rooms',
                'total_area',
                'living_area',
                'land_size',
                'floor',
                'total_floors',
                'contract_type_id'
            ];

            if (Schema::hasColumn('properties', 'branch_group_id')) {
                $propertySelect[] = 'branch_group_id';
            }

            $propsQ = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
                ->select($propertySelect)
                ->with(['type' => function ($q) {
                    $q->select(['id','slug']);
                }]);

            $propsQ = $this->applyPropertyAgentReportFilters($request, $propsQ);
            $propsQ = $this->applyAgentPropertiesPeriodFilter($request, $propsQ, $soldStatuses);

            // If single-agent mode: restrict properties to that agent (sale_user_id OR agent_id OR created_by)
            if ($agentId !== null) {
                $propsQ->where(function ($q) use ($agentId, $soldStatuses) {
                    $q->where(function ($openQ) use ($agentId, $soldStatuses) {
                        $openQ->whereNotIn('moderation_status', $soldStatuses)
                            ->where(DB::raw($this->reportQuery->propertyAuthorExpression()), (int) $agentId);
                    })->orWhere(function ($closedQ) use ($agentId, $soldStatuses) {
                        $closedQ->whereIn('moderation_status', $soldStatuses);

                        $closedQ->where(DB::raw($this->salesAttributionService->primarySellerExpression()), (int) $agentId);
                    });
                });

                $properties = $propsQ->get();

                // Count this employee's own shows across all properties in the period.
                $bookings = $this->employeeShowsQuery($request)
                    ->where(\App\Support\BookingAttribution::column(), $agentId)
                    ->select(['property_id', DB::raw('COUNT(*) as shows_count'),
                        DB::raw('MIN(start_time) as first_show'), DB::raw('MAX(start_time) as last_show')])
                    ->groupBy('property_id')->get()->keyBy('property_id');

                $propsOut = $properties->map(function ($p) use ($bookings) {
                    $b = $bookings->get($p->id);
                    return [
                        'id' => (int)$p->id,
                        'title' => $p->title,
                        'price' => $p->price,
                        'currency' => $p->currency,
                        'moderation_status' => $p->moderation_status,
                        'branch_group_id' => $p->branch_group_id,
                        'created_at' => $p->created_at ? (string)$p->created_at : null,
                        'shows_count' => $b ? (int)$b->shows_count : 0,
                        'first_show' => $b && $b->first_show ? (string)$b->first_show : null,
                        'last_show' => $b && $b->last_show ? (string)$b->last_show : null,
                        'type' => [
                            'id' => $p->type->id ?? null,
                            'slug' => $p->type->slug ?? null,
                        ],
                        'apartment_type' => $p->apartment_type ?? null,
                        'rooms' => $p->rooms !== null ? (int)$p->rooms : null,
                        'contract_type_id' => $p->contract_type_id !== null ? (int)$p->contract_type_id : null,
                        'total_area' => $p->total_area !== null ? (float)$p->total_area : null,
                        'living_area' => $p->living_area !== null ? (float)$p->living_area : null,
                        'land_size' => $p->land_size !== null ? (float)$p->land_size : null,
                        'floor' => $p->floor !== null ? (int)$p->floor : null,
                        'total_floors' => $p->total_floors !== null ? (int)$p->total_floors : null,
                    ];
                })->values();

                $totalProps = $properties->count();
                $totalShows = (int)$bookings->sum('shows_count');
                $byStatus = $this->statusSummaryFromProperties($properties);
                $contracts = $this->contractSummaryFromProperties($properties);

                $agent = User::find($agentId);
                $agentName = $agent ? $agent->name : '—';

                return response()->json([
                    'agent_id' => (int)$agentId,
                    'agent_name' => $agentName,
                    'summary' => [
                        'total_properties' => $totalProps,
                        'total_shows' => $totalShows,
                        'by_status' => $byStatus,
                        'contracts' => $contracts,
                    ],
                    'properties' => $propsOut,
                ]);
            }

            // ---------------------------
            // aggregated mode: no specific agent -> produce report per agent
            // ---------------------------

            // fetch all properties (with possible filters applied above)
            $properties = $propsQ->get();

            $grouped = $properties->groupBy(fn ($property) => in_array($property->moderation_status, $soldStatuses, true)
                ? $this->salesAttributionService->primarySellerId($property)
                : ((int) $property->created_by > 0 ? (int) $property->created_by : (int) $property->agent_id));

            $bookingsByAgent = $this->employeeShowsQuery($request)
                ->select([\App\Support\BookingAttribution::column().' as employee_id', DB::raw('COUNT(*) as shows_count')])
                ->groupBy(\App\Support\BookingAttribution::column())->get()->keyBy('employee_id');
            // Employees with shows on old or other employees' listings must also appear.
            foreach ($bookingsByAgent->keys() as $employeeId) {
                if (! $grouped->has($employeeId)) {
                    $grouped->put($employeeId, collect());
                }
            }

            $result = collect();

            // prepare user names in bulk for the agent ids
            $agentIds = $grouped->keys()->filter()->values()->all();
            $users = User::whereIn('id', $agentIds)->get(['id','name'])->keyBy('id');

            foreach ($grouped as $agentKey => $propsForAgent) {
                // skip if agentKey is null (no agent/creator)
                if (!$agentKey) continue;

                $totalProps = $propsForAgent->count();
                $totalShows = (int) ($bookingsByAgent->get($agentKey)?->shows_count ?? 0);
                $byStatus = $this->statusSummaryFromProperties($propsForAgent);
                $contracts = $this->contractSummaryFromProperties($propsForAgent);

                $agentName = $users[$agentKey]->name ?? '—';

                $result->push([
                    'agent_id' => (int)$agentKey,
                    'agent_name' => $agentName,
                    'summary' => [
                        'total_properties' => $totalProps,
                        'total_shows' => $totalShows,
                        'by_status' => $byStatus,
                        'contracts' => $contracts,
                    ],

                ]);
            }

            return response()->json($result->values());
        } catch (\Throwable $e) {
            if ($e instanceof \Illuminate\Validation\ValidationException || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $e;
            }
            \Log::error('agentPropertiesReport error: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json(['error' => 'Internal server error'], 500);
        }
    }

    // === Кол-во объявлений по типу договора для агента ===
    public function agentContractsStats(Request $request)
    {
        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
        [$q] = $this->reportQuery->applyCommonFilters($request, $base);

        if ($request->filled('agent_id')) {
            $agentIds = $this->toArray($request->input('agent_id'));
            $q->whereIn('properties.created_by', $agentIds);
        }

        $rows = (clone $q)
            ->select([
                'contract_type_id',
                DB::raw('COUNT(*) as cnt')
            ])
            ->groupBy('contract_type_id')
            ->get();

        $labels = [
            1 => 'Альтернативный',
            2 => 'Эксклюзив',
            3 => 'Без договора',
        ];

        $data = $rows->map(function ($r) use ($labels) {
            return [
                'contract_type_id' => (int)$r->contract_type_id,
                'contract_type' => $labels[$r->contract_type_id] ?? '—',
                'count' => (int)$r->cnt,
            ];
        });

        return response()->json($data);
    }

    // === Уникальные клиенты + бизнесмены ===
    public function agentClientsStats(Request $request)
    {
        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q));
        [$q] = $this->reportQuery->applyCommonFilters($request, $base, 'properties.created_by');

        if ($request->filled('agent_id')) {
            $agentIds = $this->toArray($request->input('agent_id'));
            $q->whereIn('properties.created_by', $agentIds);
        }

        // === УНИКАЛЬНЫЕ КЛИЕНТЫ (КОРРЕКТНО) ===
        // 1) если есть телефон → уникальность ТОЛЬКО по телефону
        // 2) если телефона нет → уникальность по имени

        $clients = (clone $q)
            ->leftJoin('clients as buyer_clients', 'buyer_clients.id', '=', 'properties.buyer_client_id')
            ->leftJoin('client_types as buyer_client_types', 'buyer_client_types.id', '=', 'buyer_clients.client_type_id')
            ->where(function ($qq) {
                $qq->whereNotNull('properties.buyer_client_id')
                    ->orWhere(function ($q2) {
                        $q2->whereNotNull('properties.buyer_phone')
                            ->where('properties.buyer_phone', '!=', '');
                    })
                    ->orWhere(function ($q2) {
                        $q2->whereNotNull('properties.buyer_full_name')
                            ->where('properties.buyer_full_name', '!=', '');
                    });
            });

        $this->scopeVisiblePropertyClient($request, $clients, 'properties.buyer_client_id');

        $uniqueClients = (clone $clients)
            ->selectRaw("
                COUNT(DISTINCT
                    CASE
                        WHEN properties.buyer_client_id IS NOT NULL
                            THEN CONCAT('client:', properties.buyer_client_id)
                        WHEN properties.buyer_phone IS NOT NULL AND properties.buyer_phone != ''
                            THEN properties.buyer_phone
                        ELSE CONCAT('name:', properties.buyer_full_name)
                    END
                ) as cnt
            ")
            ->value('cnt');

        // === УНИКАЛЬНЫЕ БИЗНЕС-КЛИЕНТЫ ===
        $businessClients = (clone $clients)
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->whereNotNull('properties.buyer_client_id')
                        ->where('buyer_client_types.is_business', true);
                })->orWhere(function ($q) {
                    $q->whereNull('properties.buyer_client_id')
                        ->where('properties.is_business_owner', true);
                });
            })
            ->selectRaw("
                COUNT(DISTINCT
                    CASE
                        WHEN properties.buyer_client_id IS NOT NULL
                            THEN CONCAT('client:', properties.buyer_client_id)
                        WHEN properties.buyer_phone IS NOT NULL AND properties.buyer_phone != ''
                            THEN properties.buyer_phone
                        ELSE CONCAT('name:', properties.buyer_full_name)
                    END
                ) as cnt
            ")
            ->value('cnt');

        return response()->json([
            'unique_clients'   => (int)$uniqueClients,
            'business_clients' => (int)$businessClients,
        ]);
    }

    // The same attribution and period as the agent table and KPI.
    public function agentShowsStats(Request $request)
    {
        return response()->json(['shows_count' => $this->employeeShowsQuery($request)->count()]);
    }

    private function employeeShowsQuery(Request $request)
    {
        $this->reportQuery->ensureReportsAllowed($request);
        $column = \App\Support\BookingAttribution::column();
        $query = Booking::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))->leftJoin('properties', 'properties.id', '=', 'bookings.property_id');
        // Apply explicit property filters, but never the listing's creation period.
        $propertyFilters = clone $request;
        $propertyFilters->query->remove('date_from');
        $propertyFilters->query->remove('date_to');
        [$query] = $this->reportQuery->applyCommonFilters($propertyFilters, $query, $column);
        foreach (['from' => ['date_from', '>='], 'to' => ['date_to', '<=']] as $key => [$alias, $operator]) {
            $raw = $request->input($key, $request->input($alias));
            if ($raw) {
                $date = Carbon::parse($raw, 'Asia/Dushanbe');
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $raw)) {
                    $date = $key === 'from' ? $date->startOfDay() : $date->endOfDay();
                }
                $query->where('bookings.start_time', $operator, $date->utc()->toDateTimeString());
            }
        }
        return $query;
    }

    // === Отчет по заработку агента ===
    public function agentEarningsReport(Request $request)
    {
        $commissionPct = (float)$request->input('commission_pct', 3); // %
        $commissionPct = max(0, min($commissionPct, 100));

        // Owner-only transactions are reported separately and do not earn an agency commission.
        $soldStatuses = ['sold', 'rented'];

        $base = Property::query()->tap(fn ($q) => \App\Support\BranchVisibility::records($q))
            ->whereIn('moderation_status', $soldStatuses);

        $soldRequest = $request->except(['date_from', 'date_to']);
        $soldRequest['sold_at_from'] = $request->input('date_from');
        $soldRequest['sold_at_to'] = $request->input('date_to');

        // Filtering and totals use the same primary seller as KPI and property details.
        [$q] = $this->reportQuery->applyCommonFilters(new Request($soldRequest), $base, 'sale_user_id');

        $soldSelect = ['id', 'moderation_status', 'price', ...$this->salesAttributionService->sellerColumns()];

        $properties = (clone $q)->select($soldSelect)->get();
        $creditsByProperty = $this->salesAttributionService->creditsByProperty($properties, ['sold', 'rented']);

        $agentIdFilter = (int) ($request->input('agent_id') ?? 0);
        $sumPrice = 0.0;
        $soldCount = 0.0;
        $rentedCount = 0.0;
        $closedCount = 0.0;

        foreach ($properties as $property) {
            $propertyId = (int) ($property->id ?? 0);
            $credit = $agentIdFilter > 0
                ? (float) (($creditsByProperty[$propertyId][$agentIdFilter] ?? 0.0))
                : (float) array_sum($creditsByProperty[$propertyId] ?? []);
            if ($credit <= 0) {
                continue;
            }

            $sumPrice = round($sumPrice + ((float) ($property->price ?? 0) * $credit), 4);
            $closedCount = round($closedCount + $credit, 4);

            if ($property->moderation_status === 'sold') {
                $soldCount = round($soldCount + $credit, 4);
            } elseif ($property->moderation_status === 'rented') {
                $rentedCount = round($rentedCount + $credit, 4);
            }
        }

        $commission = round($sumPrice * $commissionPct / 100, 2);

        return response()->json([
            'sum_price' => round($sumPrice, 2),
            'total_amount' => round($sumPrice, 2),
            'commission_pct' => $commissionPct,
            'earnings' => $commission,
            'closed_count' => round($closedCount, 4),
            'deals_count' => round($closedCount, 4),
            'sold_count' => round($soldCount, 4),
            'rented_count' => round($rentedCount, 4),
            'sold_by_owner_count' => 0.0,
        ]);
    }

    public function monthlyComparison(Request $request)
    {
        [$previousStart, $previousEnd, $currentStart, $currentEnd] = $this->monthRange($request);

        $previous = $this->buildMonthSnapshot($request, $previousStart, $previousEnd);
        $current = $this->buildMonthSnapshot($request, $currentStart, $currentEnd);

        return response()->json([
            'comparison_for' => $currentStart->format('Y-m'),
            'previous_month' => $previous,
            'current_month' => $current,
            'diff' => $this->diffMetrics($previous['kpi'], $current['kpi']),
        ]);
    }

    public function monthlyComparisonRange(Request $request)
    {
        $validated = $request->validate([
            'from_month' => ['required', 'date_format:Y-m'],
            'to_month' => ['required', 'date_format:Y-m'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        $tz = 'Asia/Dushanbe';
        $fromMonthStart = Carbon::createFromFormat('Y-m', $validated['from_month'], $tz)->startOfMonth();
        $toMonthStart = Carbon::createFromFormat('Y-m', $validated['to_month'], $tz)->startOfMonth();

        if ($fromMonthStart->gt($toMonthStart)) {
            return response()->json([
                'message' => 'from_month должен быть меньше или равен to_month',
                'errors' => [
                    'from_month' => ['from_month должен быть меньше или равен to_month'],
                ],
            ], 422);
        }

        $fromStart = (clone $fromMonthStart)->startOfMonth();
        $fromEnd = (clone $fromMonthStart)->endOfMonth();
        $toStart = (clone $toMonthStart)->startOfMonth();
        $toEnd = (clone $toMonthStart)->endOfMonth();

        $from = $this->buildMonthSnapshot($request, $fromStart, $fromEnd);
        $to = $this->buildMonthSnapshot($request, $toStart, $toEnd);

        return response()->json([
            'from_month' => $validated['from_month'],
            'to_month' => $validated['to_month'],
            'from' => $from,
            'to' => $to,
            'diff' => $this->diffMetrics($from['kpi'], $to['kpi'], true),
        ]);
    }
}
