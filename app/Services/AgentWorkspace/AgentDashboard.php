<?php

namespace App\Services\AgentWorkspace;

use App\Models\Booking;
use App\Models\Branch;
use App\Models\BranchGroup;
use App\Models\User;
use App\Services\KpiModuleService;
use App\Support\ClientPresentation;
use App\Support\RopGroupAccess;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AgentDashboard
{
    public function __construct(private ListingPerformance $listings, private RatingAccess $access) {}

    public function get(User $actor, string $month, string $kind, ?int $branchId = null, ?int $groupId = null): array
    {
        abort_unless($actor->hasPermission('kpi.reports.view'), 403);
        $accountingOverview = $actor->hasRole('accountant')
            && $actor->hasPermission('property_reports.scope.all')
            && $actor->hasPermission('properties.reports.economics');
        $overview = ! $actor->usesAssignedGroupScope()
            && ($accountingOverview || (! $actor->hasRole('accountant') && $actor->hasPermission('agent_rating.scope.all')));
        $companyIncome = $overview && ($accountingOverview || in_array($actor->role?->slug, ['admin', 'superadmin'], true));
        $branches = $groups = collect();
        $scopeLabel = $overview ? 'Вся компания' : 'Ваши результаты';
        $staff = null;
        if ($overview) {
            $branches = Branch::query()->orderBy('name')->get(['id', 'name'])->keyBy('id');
            $groups = BranchGroup::query()->whereIn('branch_id', $branches->keys())
                ->orderBy('name')->get(['id', 'name', 'branch_id'])->keyBy('id');
        }
        if ($groupId !== null) {
            $group = $groups->get($groupId);
            abort_unless($group && ($branchId === null || $branchId === (int) $group->branch_id), 403, 'Группа недоступна в выбранном филиале.');
            $branchId = (int) $group->branch_id;
        }
        if ($branchId !== null) {
            abort_unless($branches->has($branchId), 403, 'Филиал недоступен.');
            $scopeLabel = $branches[$branchId]->name.($groupId ? ' · '.$groups[$groupId]->name : '');
            $staff = DB::table('users')->where('branch_id', $branchId)
                ->when($groupId, fn ($q) => $q->where('branch_group_id', $groupId))
                ->pluck('id')->flip();
        }
        $start = CarbonImmutable::parse($month.'-01', 'Asia/Dushanbe');
        $next = $start->addMonth();
        $now = CarbonImmutable::now('Asia/Dushanbe');
        $end = $now->lessThan($next) ? $now : $next;
        $lastDay = $end->equalTo($next) ? $next->subDay() : $end;
        $days = [];
        for ($day = $start; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
            $days[] = $day->format('Y-m-d');
        }
        $dealMethod = match ($kind) {
            'sale' => 'Продажи по дате закрытия. В личном отчёте продажа засчитывается закрывшему её агенту.',
            'rental' => 'Сданные объекты по дате закрытия аренды. Каждый объект учитывается один раз.',
            default => 'Продажи и аренда по дате закрытия. Каждый объект учитывается один раз.',
        };
        $definitions = [
            'revenue' => ['label' => 'Комиссии участников', 'unit' => 'TJS', 'method' => 'Комиссии агентов из списка участников в модерации проданных и сданных объявлений. Все комиссии участников указаны в сомони и суммируются без пересчёта по курсу. Период определяется датой закрытия. Незаполненные комиссии не учитываются; итог помечается как неполный.'],
            'deals' => ['label' => $kind === 'rental' ? 'Арендные сделки' : ($kind === 'sale' ? 'Продажи' : 'Закрытые сделки'), 'unit' => 'count', 'method' => $dealMethod],
            'deposits' => ['label' => 'Принято залогов', 'unit' => 'count', 'method' => 'По дате получения и получателю, включая закрытые продажи и аренду. Один объект учитывается один раз. Отменённые залоги исключены.'],
            'active_deposits' => ['label' => 'В залоге', 'unit' => 'count', 'method' => 'Из принятых за период залогов остаются в статусе «Залог».'],
            'shows' => ['label' => 'Проведённые показы', 'unit' => 'count', 'method' => 'Показы со статусом «Проведён», по дате начала; участие агентом или соагентом не дублирует один показ.'],
            'objects' => ['label' => 'Новые объекты', 'unit' => 'count', 'method' => 'Созданные за период неудалённые объекты, закреплённые за агентом. Это события создания, а не остаток объектов в продаже.'],
            'contracts' => ['label' => 'Подписанные эксклюзивы', 'unit' => 'count', 'method' => 'Эксклюзивные договоры объектов агента с датой подписания в периоде. Это подписанные договоры, а не активные на сегодня.'],
        ];
        if ($companyIncome) {
            $definitions['revenue']['label'] = 'Доход компании';
            $definitions['revenue']['method'] = 'Учитывается доля компании по дате закрытия сделки без выплат агентам. Для новых аренд это 40% полученной комиссии.';
        }
        if ($overview && $actor->hasPermission('property_reports.cancelled_deposits.view')
            && $actor->hasPermission('property_reports.scope.all') && Schema::hasTable('cancelled_deposits')) {
            $definitions['cancelled_deposits'] = ['label' => 'Отменено залогов', 'unit' => 'count',
                'method' => 'По дате отмены из отчёта об отменённых залогах. Повторные отмены учитываются отдельно. Исключены продажи тому же покупателю.'];
        }
        if ($staff !== null) {
            $definitions['deals']['method'] .= ' По филиалу и группе сотрудника на дату закрытия сделки.';
            $definitions['revenue']['method'] .= $companyIncome
                ? ' Доход относится к филиалу и группе сотрудника на дату закрытия сделки.'
                : ' Включены только выплаты участникам выбранного подразделения.';
        }
        $metrics = [];
        foreach ($definitions as $key => $definition) {
            $metrics[$key] = $definition + ['key' => $key, 'value' => 0, 'status' => 'complete', 'comparison' => null, 'series' => array_fill_keys($days, 0)];
        }
        foreach (['objects', 'contracts', 'deposits', 'active_deposits', 'shows'] as $key) {
            $metrics[$key]['events'] = [];
        }
        $add = function (string $metric, string $date, int $value = 1, ?int $propertyId = null, array $details = []) use (&$metrics) {
            if (array_key_exists($date, $metrics[$metric]['series'])) {
                $metrics[$metric]['series'][$date] += $value;
                $metrics[$metric]['value'] += $value;
                if (isset($metrics[$metric]['events'])) {
                    $metrics[$metric]['events'][] = ['property_id' => $propertyId, 'date' => $date] + $details;
                }
            }
        };
        $advertising = app(AdvertisingIncome::class)->entries(
            $start->toDateString(), $lastDay->toDateString(), $kind, $companyIncome, $overview ? null : $actor->id, $branchId, $groupId
        );
        foreach ($advertising as $entry) {
            $add('revenue', $entry->paid_on, $entry->amount_minor);
        }
        $metrics['revenue']['method'] .= ' Реклама учитывается по дате оплаты, без увеличения числа сделок.';
        $undated = ['sale' => 0, 'rental' => 0];
        $details = ['revenue' => [], 'deals' => []];
        foreach ($this->listings->forMonth($month, withClosingOrganization: $branchId !== null) as $closing) {
            if ($kind !== 'all' && $closing['kind'] !== $kind) {
                continue;
            }
            $participants = array_filter($closing['participants'], fn ($p) => $p['agent_id'] &&
                $this->access->matches($actor, $p, $overview ? 'all' : 'own'));
            // Attribute the whole deal and company share once, even across teams.
            $localClosing = $branchId === null || ((int) $closing['closing_branch_id'] === $branchId
                && ($groupId === null || (int) $closing['closing_branch_group_id'] === $groupId));
            if ($companyIncome && ! $localClosing) continue;
            if ($staff !== null && ! $companyIncome) {
                $participants = array_filter($participants, fn ($p) => $p['agent_id'] === $closing['closing_agent_id']
                    ? $localClosing : $staff->has($p['agent_id']));
            }
            if (! $participants) {
                continue;
            }
            if (! $closing['closed_at']) {
                // An undated closing cannot be attributed to any specific month.
                $undated[$closing['kind']]++;

                continue;
            }
            $date = CarbonImmutable::parse($closing['closed_at'], 'UTC')->setTimezone('Asia/Dushanbe')->format('Y-m-d');
            if (! array_key_exists($date, $metrics['deals']['series'])) {
                continue;
            }
            $knownAmounts = array_filter(array_column($participants, 'credit_minor'), fn ($amount) => $amount !== null);
            $amount = $companyIncome ? $closing['company_income_minor'] : ($knownAmounts ? array_sum($knownAmounts) : null);
            $missing = $companyIncome ? $amount === null : collect($participants)->contains(fn ($p) => $p['credit_minor'] === null);
            $row = ['property_id' => $closing['property_id'], 'kind' => $closing['kind'], 'closed_at' => $closing['closed_at'],
                'amount_minor' => $amount, 'amount_incomplete' => $missing];
            $details['revenue'][] = $row;
            if ($localClosing && ($closing['kind'] !== 'sale' || collect($participants)->contains('agent_id', $closing['closing_agent_id']))) {
                $details['deals'][] = $row;
                $add('deals', $date);
            }
            if ($companyIncome) {
                if ($closing['company_income_minor'] === null) $metrics['revenue']['status'] = 'partial';
                else $add('revenue', $date, $closing['company_income_minor']);
                continue;
            }
            foreach ($participants as $participant) {
                if ($participant['credit_minor'] === null) {
                    $metrics['revenue']['status'] = 'partial';
                } else {
                    $add('revenue', $date, $participant['credit_minor']);
                }
            }
        }
        $storageTz = config('app.timezone', 'Asia/Dushanbe');
        $fromStorage = $start->setTimezone($storageTz)->toDateTimeString();
        $toStorage = $end->setTimezone($storageTz)->toDateTimeString();
        $dateOf = fn ($value) => CarbonImmutable::parse($value, $storageTz)->setTimezone('Asia/Dushanbe')->format('Y-m-d');
        $properties = DB::table('properties');
        if ($staff !== null || ! $overview) {
            $owner = app(\App\Services\SalesAttributionService::class)->listingAgentExpression();
            $properties->whereIn(DB::raw($owner), $staff?->keys() ?? [$actor->id]);
        }
        if (Schema::hasColumn('properties', 'deleted_at')) {
            $properties->whereNull('deleted_at');
        }
        if ($kind !== 'all') {
            $properties->where('offer_type', $kind === 'rental' ? 'rent' : 'sale');
        }
        \App\Support\BranchVisibility::records($properties, 'properties');
        if (Schema::hasColumn('properties', 'created_at')) {
            foreach ((clone $properties)->where('created_at', '>=', $fromStorage)->where('created_at', '<', $toStorage)->get(['id', 'created_at']) as $row) {
                $add('objects', $dateOf($row->created_at), propertyId: $row->id);
            }
        } else {
            $metrics['objects']['status'] = 'unavailable';
        }
        if (Schema::hasColumn('properties', 'contract_signed_at')) {
            foreach ((clone $properties)->where('contract_type_id', 2)->where('contract_signed_at', '>=', $fromStorage)->where('contract_signed_at', '<', $toStorage)->get(['id', 'contract_signed_at']) as $row) {
                $add('contracts', $dateOf($row->contract_signed_at), propertyId: $row->id);
            }
            if ((clone $properties)->where('contract_type_id', 2)->whereNull('contract_signed_at')->exists()) {
                $metrics['contracts']['status'] = 'partial';
            }
        } else {
            $metrics['contracts']['status'] = 'unavailable';
        }
        if (Schema::hasColumn('properties', 'deposit_received_at')) {
            $records = app(\App\Services\DepositMetrics::class)->records(
                $start->toDateString(), $lastDay->toDateString(), recipient: $overview ? null : $actor->id,
                offer: match ($kind) {'rental' => 'rent', 'sale' => 'sale', default => null},
            );
            if ($staff !== null) {
                $records = $records->filter(fn ($record) => $staff->has($record['recipient']));
            }
            foreach ($records as $record) {
                $add('deposits', $record['date'], propertyId: $record['id']);
                if ($record['status'] === 'deposit') $add('active_deposits', $record['date'], propertyId: $record['id']);
            }
            $legacy = $records->where('legacy', true)->count();
            $missing = $records->where('recipient', 0)->count();
            if ($legacy || $missing) {
                $metrics['deposits']['method'] .= " Старых записей без отдельного подтверждения — $legacy. Без получателя — $missing.";
            }
        } else {
            $metrics['deposits']['status'] = $metrics['active_deposits']['status'] = 'unavailable';
        }
        $cancellations = null;
        if (isset($metrics['cancelled_deposits'])) {
            $report = app(\App\Services\CancelledDepositReport::class);
            $filters = array_filter([
                'date_from'=>$start->toDateString(), 'date_to'=>$lastDay->toDateString(),
                'branch_id'=>$branchId, 'branch_group_id'=>$groupId,
                'offer_type'=>$kind === 'all' ? null : ($kind === 'rental' ? 'rent' : 'sale'),
            ]);
            $facts = $report->facts($actor, $filters)->filter(fn ($row) => $report->matches($row, $filters));
            foreach ($facts as $event) {
                $add('cancelled_deposits', substr($event['cancelled_at'], 0, 10));
            }
            $cancellations = ['filters'=>$filters, 'balances'=>app(\App\Services\CancelledDepositRefunds::class)->balances($facts)];
            if ($companyIncome) {
                $confirmations = $report->confirmations($actor, $filters);
                foreach ($confirmations as $entry) {
                    $add('revenue', $entry['date'], $entry['amount_minor']);
                }
                $metrics['revenue']['method'] .= ' Удержания по отменённым залогам учитываются по дате подтверждения.';
                $cancellations['confirmations'] = $confirmations;
            }
        }
        if (Schema::hasTable('bookings')) {
            $bookings = DB::table('bookings')->where('status', 'completed')
                ->where('start_time', '>=', $start->utc()->toDateTimeString())
                ->where('start_time', '<', $end->utc()->toDateTimeString())
                ->when($staff !== null || ! $overview, function ($query) use ($staff, $actor) {
                    $ids = $staff?->keys() ?? [$actor->id];
                    $query->where(fn ($q) => $q->whereIn('agent_id', $ids)->orWhereIn('co_agent_id', $ids));
                });
            if ($kind !== 'all') {
                $bookings->whereIn('property_id', DB::table('properties')->where('offer_type', $kind === 'rental' ? 'rent' : 'sale')->select('id'));
            }
            \App\Support\BranchVisibility::records($bookings, 'bookings');
            // Booking timestamps are stored in UTC regardless of the application timezone.
            $events = $bookings->orderByDesc('start_time')->orderByDesc('id')->get(['id', 'property_id', 'start_time']);
            $visible = $this->visibleShows($actor, $events->pluck('id')->all());
            foreach ($events as $event) {
                $local = CarbonImmutable::parse($event->start_time, 'UTC')->setTimezone('Asia/Dushanbe');
                $show = $visible->get($event->id);
                $add('shows', $local->toDateString(), propertyId: $event->property_id, details: $show ? [
                    'time' => $local->format('H:i'),
                    'agent_name' => $show->agent?->name,
                    'co_agent_name' => $show->coAgent?->name,
                    'client_name' => trim((string) $show->client_name) ?: ($show->client?->full_name ?: $show->legacyClientUser?->name),
                ] : ['restricted' => true]);
            }
        } else {
            $metrics['shows']['status'] = 'unavailable';
        }
        $plans = ! $overview && $actor->hasPermission('kpi.plans.user.view') ? app(KpiModuleService::class)->effectivePlanForUser($actor->id, Carbon::parse($month.'-01', 'Asia/Dushanbe'))['items'] : collect();
        $goals = [];
        foreach ($overview ? [] : ['deposits', 'shows', 'contracts'] as $key) {
            $plan = collect($plans)->first(fn ($p) => $p['metric_key'] === $key && ($p['plan_period'] ?? 'month') === 'month');
            $target = $plan ? (float) $plan['monthly_plan'] : null;
            $goals[] = ['key' => $key, 'label' => $metrics[$key]['label'], 'fact' => $metrics[$key]['status'] === 'unavailable' ? null : $metrics[$key]['value'], 'target' => $target,
                'remaining' => $target !== null ? max(0, $target - $metrics[$key]['value']) : null];
        }
        foreach ($metrics as &$metric) {
            if ($metric['status'] === 'unavailable') {
                $metric['value'] = null;
            }
            if (isset($details[$metric['key']])) {
                $metric['listings'] = collect($details[$metric['key']])->sortByDesc('closed_at')->values()->all();
                $metric['amount_label'] = $definitions['revenue']['label'];
            }
            $metric['series'] = array_map(fn ($date, $value) => ['date' => $date, 'value' => $metric['status'] === 'unavailable' ? null : $value], array_keys($metric['series']), $metric['series']);
        }

        return ['advertising'=>$advertising, 'cancellations'=>$cancellations, 'month' => $month, 'kind' => $kind, 'undated_closings' => $undated, 'timezone' => 'Asia/Dushanbe', 'currency' => 'TJS', 'as_of' => $now->utc()->toIso8601String(),
            'branches' => $branches->values(), 'groups' => $groups->values(), 'branch_id' => $branchId, 'branch_group_id' => $groupId,
            'scope' => $groupId ? 'group' : ($branchId ? 'branch' : ($overview ? 'all' : 'own')), 'scope_label' => $scopeLabel, 'data_source' => 'listing_participants', 'agent_id' => $actor->id, 'metrics' => array_values($metrics), 'goals' => $goals, 'can_view_rating' => $actor->hasPermission('agent_rating.view')];
    }

    // Keep KPI counts intact when the actor has narrower access to the booking calendar.
    private function visibleShows(User $actor, array $ids): \Illuminate\Support\Collection
    {
        if (!$ids || ClientPresentation::enabled()) {
            return collect();
        }
        $query = Booking::query()->whereKey($ids);
        $assigned = $actor->usesAssignedGroupScope();
        if ($assigned) {
            app(RopGroupAccess::class)->scope($query, $actor, 'bookings.branch_group_id');
        }
        if (!$actor->hasPermission('bookings.scope.all')) {
            if ($actor->hasPermission('bookings.scope.agent')) {
                $employees = [$actor->id];
            } elseif ($actor->hasPermission('bookings.scope.branch') && $assigned) {
                $employees = null; // Assigned groups already constrain this scope.
            } elseif ($actor->hasPermission('bookings.scope.branch') && $actor->branch_id) {
                $employees = User::where('branch_id', $actor->branch_id)->select('id');
            } elseif ($actor->hasPermission('bookings.scope.group') && $actor->branch_group_id) {
                $employees = User::where('branch_group_id', $actor->branch_group_id)->select('id');
            } else {
                return collect();
            }
            if ($employees !== null) {
                $query->where(fn ($q) => $q->whereIn('agent_id', $employees)->orWhereIn('co_agent_id', $employees));
            }
        }

        return $query->with(['agent:id,name', 'coAgent:id,name', 'client:id,full_name', 'legacyClientUser:id,name'])
            ->get(['id', 'agent_id', 'co_agent_id', 'client_name', 'crm_client_id', 'client_id'])->keyBy('id');
    }
}
