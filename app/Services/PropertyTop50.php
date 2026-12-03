<?php

namespace App\Services;

use App\Models\Property;
use App\Support\BranchVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Read-only rankings of the shared public catalog, with public-safe property cards. */
final class PropertyTop50
{
    public function build(Request $request): array
    {
        $today = CarbonImmutable::now('Asia/Dushanbe');
        $pastDateRules = $request->input('tab', 'shown') === 'shown' ? [] : ['before_or_equal:'.$today->toDateString()];
        $v = $request->validate([
            'tab' => ['sometimes', Rule::in(['shown', 'viewed', 'urgent'])],
            'period' => ['sometimes', Rule::in(['today', 'week', 'month', 'all', 'custom'])],
            'date_from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', ...$pastDateRules],
            'date_to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from', ...$pastDateRules],
            'offer_type' => ['sometimes', Rule::in(['all', 'sale', 'rent'])],
        ]);
        $tab = $v['tab'] ?? 'shown';
        $period = $v['period'] ?? 'month';
        $from = match ($period) {
            'today' => $today->startOfDay(),
            'week' => $today->startOfWeek(\Carbon\Carbon::MONDAY),
            'month' => $today->startOfMonth(),
            'custom' => CarbonImmutable::parse($v['date_from'], 'Asia/Dushanbe')->startOfDay(),
            default => null,
        };
        $to = $period === 'custom' ? CarbonImmutable::parse($v['date_to'], 'Asia/Dushanbe')->endOfDay()->min($today) : $today;
        if ($tab === 'shown') {
            // Count every booking in the full calendar period, including future meetings.
            $to = match ($period) {
                'today' => $today->endOfDay(),
                'week' => $today->endOfWeek(\Carbon\Carbon::SUNDAY),
                'month' => $today->endOfMonth(),
                'custom' => CarbonImmutable::parse($v['date_to'], 'Asia/Dushanbe')->endOfDay(),
                default => $today,
            };
        }
        if ($from && $from->diffInDays($to->startOfDay()) >= 366) {
            throw ValidationException::withMessages(['date_from' => 'Выберите период не длиннее 366 дней.']);
        }
        // Property/promotion timestamps use the app timezone; bookings use UTC.
        $dbFrom = $from?->timezone(config('app.timezone'))->toDateTimeString();
        $dbTo = $to->timezone(config('app.timezone'))->toDateTimeString();
        $now = $today->timezone(config('app.timezone'))->toDateTimeString();
        // CRM ownership/group scopes must not hide other authors' public listings.
        $query = Property::query()->publicSearchable()->select('properties.*');
        BranchVisibility::records($query);
        $query->where(fn ($q) => $q->whereNull('properties.moderation_status')->orWhereNotIn('properties.moderation_status', [...Property::CLOSED_MODERATION_STATUSES, 'pending', 'deposit']))
            ->where('properties.deal_status', 'available')
            ->whereNull('properties.duplicate_of_property_id');
        // Publication availability is status-based in the current schema. Some
        // installations also supply an explicit expiry; never assume that column exists.
        if (Schema::hasColumn('properties', 'publication_expires_at')) {
            $query->where(fn ($q) => $q->whereNull('properties.publication_expires_at')->orWhere('properties.publication_expires_at', '>', $now));
        }
        if (($v['offer_type'] ?? 'all') !== 'all') {
            $query->where('properties.offer_type', $v['offer_type']);
        }

        $coverage = DB::table('property_analytics_coverage')->where('id', 1)->value('started_at');
        $quality = 'complete';
        if ($tab === 'shown') {
            $bookingFrom = $from?->utc()->toDateTimeString();
            $bookingTo = $to->utc()->toDateTimeString();
            $counts = DB::table('bookings')->select('property_id')->selectRaw('COUNT(*) as metric_count')
                ->when($bookingFrom, fn ($q) => $q->whereBetween('start_time', [$bookingFrom, $bookingTo]))->groupBy('property_id');
            $query->joinSub($counts, 'rank_metric', 'rank_metric.property_id', '=', 'properties.id')
                ->addSelect('rank_metric.metric_count')->orderByDesc('rank_metric.metric_count');
        } elseif ($tab === 'viewed') {
            if ($from) {
                $counts = DB::table('property_analytics_daily')->select('property_id')->selectRaw('SUM(views_count) as metric_count')
                    ->whereBetween('day', [$from->toDateString(), $to->toDateString()])->groupBy('property_id');
                $query->joinSub($counts, 'rank_metric', 'rank_metric.property_id', '=', 'properties.id')
                    ->where('rank_metric.metric_count', '>', 0)->addSelect('rank_metric.metric_count')->orderByDesc('rank_metric.metric_count');
                $quality = ! $coverage ? 'unknown' : ($from->lt(CarbonImmutable::parse($coverage)) ? 'partial' : 'complete');
            } else {
                $query->where('properties.views_count', '>', 0)->selectRaw('properties.views_count as metric_count')->orderByDesc('properties.views_count');
            }
        } else {
            $promotions = DB::table('property_promotions')->select('property_id')
                ->selectRaw('MAX(starts_at) as urgent_since')->selectRaw('MAX(ends_at) as urgent_until')
                ->where('type', 'urgent')->where('status', 'active')->where('starts_at', '<=', $now)->where('ends_at', '>', $now)
                ->when($dbFrom, fn ($q) => $q->where('starts_at', '>=', $dbFrom))->where('starts_at', '<=', $dbTo)->groupBy('property_id');
            $query->joinSub($promotions, 'rank_metric', 'rank_metric.property_id', '=', 'properties.id')
                ->addSelect('rank_metric.urgent_since', 'rank_metric.urgent_until')->orderByDesc('rank_metric.urgent_since');
        }
        $presenter = app(PublicPropertyPresenter::class);
        $properties = $query->with($presenter->relations())->orderBy('properties.id')->limit(50)->get();
        $branches = DB::table('branches')->whereIn('id', $properties->pluck('branch_id')->filter()->unique())->pluck('name', 'id');
        $controls = app(\App\Services\Crm\OwnerCallService::class)->forProperties($properties, $request->user());
        $rows = $properties->values()->map(function (Property $p, int $i) use ($presenter, $branches, $tab, $controls): array {
            $card = $presenter->present($p);
            // A property card is a public-safe projection, never a CRM record or client contact.
            if (isset($controls[$p->id])) {
                $card['owner_call_control'] = $controls[$p->id];
            }
            $card['office_name'] = $branches[$p->branch_id] ?? null;

            return ['position' => $i + 1, 'metric_count' => $tab === 'urgent' ? null : (int) $p->metric_count,
                'urgent_since' => $p->urgent_since, 'urgent_until' => $p->urgent_until, 'property' => $card];
        })->all();

        return ['data' => $rows, 'limit' => 50, 'count' => count($rows), 'as_of' => $today->toIso8601String(),
            'filters' => ['tab' => $tab, 'period' => $period, 'date_from' => $from?->toDateString(), 'date_to' => $from ? $to->toDateString() : null,
                'offer_type' => $v['offer_type'] ?? 'all', 'timezone' => 'Asia/Dushanbe'],
            'data_quality' => $quality, 'views_tracking_started_at' => $coverage,
            'rules' => [
                'shown' => 'Все записи показов по дате встречи в выбранном периоде, включая будущие, отменённые и несостоявшиеся. За всё время — без ограничения по дате. Один показ считается один раз, независимо от статуса и соагентов. При равенстве — по ID объекта.',
                'viewed' => 'Просмотры объявлений, включая сотрудников. Повтор с одного IP и браузера учитывается один раз в сутки. За всё время — накопленный счётчик; за период — ежедневная статистика. При равенстве — по ID объекта.',
                'urgent' => 'Только действующие срочные продвижения. Период относится к дате их начала; сначала более новые. Срочность не означает высокую ликвидность.',
            ],
        ];
    }
}
