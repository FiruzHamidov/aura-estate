<?php

namespace App\Services;

use App\Models\Property;
use App\Models\User;
use App\Support\BranchVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Both screens use receipt dates and recipients, independently of the closing date and seller. */
final class DepositMetrics
{
    public function records(?string $from, ?string $to, ?Request $report = null, ?int $recipient = null, ?string $offer = null): Collection
    {
        $columns = Schema::getColumnListing('properties');
        if (! in_array('deposit_received_at', $columns, true)) {
            return collect();
        }
        $date = in_array('deposit_taken_at', $columns, true)
            ? 'COALESCE(properties.deposit_received_at, properties.deposit_taken_at)' : 'properties.deposit_received_at';
        $owner = in_array('deposit_user_id', $columns, true) ? 'NULLIF(properties.deposit_user_id, 0)' : 'COALESCE(properties.created_by, properties.agent_id)';
        $query = Property::query()->whereIn('properties.moderation_status', ['deposit', 'sold', 'rented'])
            ->whereNotNull(DB::raw($date))->tap(fn ($q) => BranchVisibility::records($q));
        if (in_array('deleted_at', $columns, true)) {
            $query->whereNull('properties.deleted_at');
        }
        if (in_array('deposit_amount', $columns, true)) {
            $query->where('properties.deposit_amount', '>', 0);
        }
        if (in_array('deposit_confirmed', $columns, true)) {
            $query->where(fn ($q) => $q->whereNull('deposit_confirmed')->orWhere('deposit_confirmed', true));
        }
        if ($offer) {
            $query->where('properties.offer_type', $offer);
        }
        if ($recipient !== null) {
            $query->whereRaw("$owner = ?", [$recipient]);
        }
        if ($report) {
            $filters = new Request($report->except(['date_from', 'date_to', 'from', 'to', 'sold_at_from', 'sold_at_to',
                'deposit_received_at_from', 'deposit_received_at_to', 'date_field']));
            if ($report->filled('report_employee_id')) {
                $filters->merge(['agent_id' => $report->input('report_employee_id')]);
            }
            $filters->setUserResolver(fn () => $report->user());
            app(PropertyReportQuery::class)->applyCommonFilters($filters, $query, currentEmployeeScope: true, ownerOverride: $owner);
        } else {
            $query->where(fn ($q) => $q->whereNull(DB::raw($owner))->orWhereNotIn(DB::raw($owner),
                User::query()->where('status', 'inactive')->select('id')));
        }
        $zone = config('app.timezone', 'Asia/Dushanbe');
        if ($from) {
            $query->whereRaw("$date >= ?", [CarbonImmutable::parse($from, 'Asia/Dushanbe')->startOfDay()->setTimezone($zone)]);
        }
        $today = CarbonImmutable::now('Asia/Dushanbe')->toDateString();
        $to = min($to ?: $today, $today);
        $query->whereRaw("$date < ?", [CarbonImmutable::parse($to, 'Asia/Dushanbe')->startOfDay()->addDay()->setTimezone($zone)]);
        $confirmed = in_array('deposit_confirmed', $columns, true) ? 'properties.deposit_confirmed' : 'NULL';

        return $query->selectRaw("properties.id, properties.moderation_status as status, $owner as recipient, $date as received, $confirmed as confirmed")
            ->orderBy('properties.id')->toBase()->get()->map(fn ($row) => [
                'id' => (int) $row->id, 'recipient' => (int) $row->recipient, 'status' => $row->status,
                'date' => CarbonImmutable::parse($row->received, $zone)->setTimezone('Asia/Dushanbe')->toDateString(),
                'legacy' => $row->confirmed === null && $row->status !== 'deposit',
            ]);
    }
}
