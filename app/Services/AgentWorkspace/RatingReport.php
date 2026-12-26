<?php

namespace App\Services\AgentWorkspace;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RatingReport
{
    public const VERSION = 'aura-company-summary-v7';

    public function __construct(private RatingAccess $access, private ListingPerformance $listings) {}

    public function build(User $actor, string $month, string $category, ?string $requestedScope): array
    {
        $scope = $this->access->resolve($actor, $requestedScope);
        abort_if($category === 'offices' && $scope === 'own', 403, 'Для рейтинга офисов нужен доступ к результатам группы или филиала.');

        return DB::transaction(function () use ($actor, $month, $category, $scope) {
            $start = CarbonImmutable::parse($month.'-01', 'Asia/Dushanbe');
            $now = CarbonImmutable::now('Asia/Dushanbe');
            $asOf = $now->utc()->toIso8601String();
            $companyIncomes = [];
            $agents = [];
            $offices = [];
            $details = [];
            $visibleTransactions = [];
            $incomplete = [];
            $undated = [];
            $periodIncomplete = [];
            $invalidFx = [];
            foreach ($this->listings->forMonth($month, $category) as $closing) {
                foreach ($closing['participants'] as $participant) {
                    if (! $participant['agent_id'] || ! $this->access->matches($actor, $participant, $scope)
                        || ! $this->listings->matchesCategory($closing, $participant, $category)) {
                        continue;
                    }
                    if (! $closing['closed_at'] || $participant['credit_minor'] === null) {
                        $incomplete[$closing['property_id']] = true;
                    }
                    if (! $closing['closed_at']) {
                        $undated[$closing['property_id']] = true;

                        continue;
                    }
                    $companyIncomes[$closing['property_id']] = $closing['company_income_minor'];
                    if ($participant['credit_minor'] === null) {
                        $periodIncomplete[$closing['property_id']] = true;
                    }
                    if ($participant['commission_issue'] === 'invalid_fx_rate') {
                        $invalidFx[$closing['property_id']] = true;
                    }
                    $id = $participant['agent_id'];
                    $countsAsClosing = $this->listings->recordContribution($agents, $closing, $participant);
                    // Rental participation counts towards deal_count even for an assistant.
                    $isCloser = $id === $closing['closing_agent_id'];
                    if ($isCloser) $agents[$id]['_closed'][$closing['property_id']] = true;
                    if (in_array('listing', $participant['teams'], true)) {
                        $agents[$id]['_listed'][$closing['property_id']] = true;
                    }
                    if ($category === 'offices') {
                        $officeId = (int) ($participant['branch_id'] ?? 0);
                        $offices[$officeId] ??= ['office_id' => $officeId, 'score_minor' => 0, '_deals' => [], '_agents' => [], 'missing_commission_count' => 0];
                        $offices[$officeId]['score_minor'] += $participant['credit_minor'] ?? 0;
                        if ($countsAsClosing) $offices[$officeId]['_deals'][$closing['property_id']] = true;
                        $offices[$officeId]['_agents'][$id] = true;
                        $offices[$officeId]['missing_commission_count'] += $participant['credit_minor'] === null ? 1 : 0;
                    }
                    if ($countsAsClosing) {
                        $visibleTransactions[$closing['property_id']] = true;
                    }
                    if ($participant['branch_id']) {
                        $agents[$id]['_branches'][$participant['branch_id']] = true;
                    }
                    $details[$id][] = ['transaction_id' => $closing['property_id'], 'property_id' => $closing['property_id'],
                        'deal_id' => null, 'kind' => $closing['kind'], 'closed_at' => $closing['closed_at'],
                        'commission' => $participant['commission'], 'currency' => $participant['currency'],
                        'fx_rate' => $closing['fx_rate'], 'role' => $participant['role'],
                        'credit_minor' => $participant['credit_minor'], 'commission_issue' => $participant['commission_issue'],
                        'teams' => $participant['teams'], 'is_closer' => $isCloser, 'counts_as_deal' => $countsAsClosing,
                        'source' => 'listing_participant'];
                }
            }
            $users = DB::table('users')->whereIn('id', array_keys($agents))->get()->keyBy('id');
            $branches = DB::table('branches')->pluck('name', 'id');
            $publicRoles = \App\Models\Role::query()->withPermission('public_team.subject.profile')->pluck('id')->all();
            $rows = [];
            foreach ($agents as $id => $row) {
                $user = $users->get($id);
                $rows[] = ['agent_id' => $id, 'name' => $user?->name ?? 'Бывший сотрудник', 'photo' => $user?->photo ?? null,
                    'offices' => array_values(array_map(fn ($b) => $branches[$b] ?? 'Архивный филиал', array_keys($row['_branches']))),
                    'score_minor' => $row['score_minor'], 'deal_count' => count($row['_deals']), 'missing_commission_count' => $row['missing_commission_count'],
                    'closed_count' => count($row['_closed'] ?? []), 'listing_count' => count($row['_listed'] ?? []),
                    'profile_url' => $user && $user->status === 'active' && in_array($user->role_id, $publicRoles) ? '/about/team/'.$id : null, 'can_view_details' => $actor->hasPermission('agent_rating.details'),
                    'previous_rank' => null, 'delta_rank' => null, 'is_new' => false];
            }
            $rows = CommissionMath::rank($rows);
            $officeRows = [];
            foreach ($offices as $id => $office) {
                $officeRows[] = ['office_id' => $id, 'name' => $id ? ($branches[$id] ?? 'Архивный филиал') : 'Без офиса',
                    'score_minor' => $office['score_minor'], 'deal_count' => count($office['_deals']),
                    'agent_count' => count($office['_agents']), 'missing_commission_count' => $office['missing_commission_count'],
                    'previous_rank' => null, 'delta_rank' => null, 'is_new' => false];
            }
            $officeRows = CommissionMath::rank($officeRows, 'office_id');
            $rankingKey = $category === 'offices' ? 'office_rows' : 'rows';
            $idKey = $category === 'offices' ? 'office_id' : 'agent_id';
            $ranking = $category === 'offices' ? $officeRows : $rows;
            $members = $this->access->amountMembers($actor);
            $fingerprint = $this->access->fingerprint($actor, $members);
            $comparisonKey = hash('sha256', json_encode([$scope, $category, self::VERSION, $fingerprint]));
            $elapsed = $month === $now->format('Y-m') ? (int) $start->diffInMinutes($now) : 100000;
            // Only observed snapshots are comparable; never rebuild a historical position with today's corrections.
            $previousMonth = $start->subMonth()->format('Y-m');
            $previous = DB::table('agent_rating_snapshots')->where('comparison_key', $comparisonKey)->where('month', $previousMonth)
                ->where('elapsed_minute', $elapsed)->where('created_at', '<', $start->utc())->oldest('created_at')->first();
            $oldRows = $previous ? collect($this->payloadOf($previous)[$rankingKey] ?? [])->keyBy($idKey) : collect();
            foreach ($ranking as &$row) {
                $before = $oldRows->get($row[$idKey]);
                $row['previous_rank'] = $before['rank'] ?? null;
                $row['delta_rank'] = $row['rank'] && $row['previous_rank'] ? $row['previous_rank'] - $row['rank'] : null;
                $row['is_new'] = (bool) ($previous && $row['rank'] && ! ($before['rank'] ?? null));
                if ($scope === 'own') {
                    $row['rank'] = null;
                    $row['shared_rank'] = false;
                    $row['previous_rank'] = null;
                    $row['delta_rank'] = null;
                    $row['is_new'] = false;
                }
            }
            unset($row);
            if ($category === 'offices') {
                $officeRows = $ranking;
            } else {
                $rows = $ranking;
            }
            // Rank first, then strip private amounts before storing or reusing a snapshot.
            if ($members !== null) {
                foreach ($rows as &$row) {
                    $id = $row['agent_id'];
                    if (isset($members[$id]) || $id === (int) $actor->id) continue;
                    $row['score_minor'] = null;
                    $row['can_view_details'] = false;
                    unset($details[$id]);
                }
                unset($row);
                foreach ($officeRows as &$office) {
                    $ids = $offices[$office['office_id']]['_agents'];
                    if (! in_array($actor->role?->slug, ['rop', 'branch_director'], true) || array_diff_key($ids, $members)) {
                        $office['score_minor'] = null;
                    }
                }
                unset($office);
            }
            $excluded = count($incomplete);
            $me = collect($rows)->firstWhere('agent_id', $actor->id) ?? ['agent_id' => $actor->id, 'name' => $actor->name, 'photo' => $actor->photo,
                'offices' => [], 'score_minor' => 0, 'deal_count' => 0, 'closed_count' => 0, 'listing_count' => 0, 'rank' => null, 'shared_rank' => false,
                'previous_rank' => null, 'delta_rank' => null, 'is_new' => false, 'profile_url' => null, 'can_view_details' => $actor->hasPermission('agent_rating.details')];
            $overview = $scope !== 'own' && $actor->hasPermission('agent_rating.scope.all') && ! $actor->usesAssignedGroupScope();
            $summary = null;
            if ($overview && $members === null) {
                $summary = ['score_minor' => array_sum(array_column($rows, 'score_minor')), 'deal_count' => count($visibleTransactions),
                    'agent_count' => count($rows), 'office_count' => count($officeRows), 'missing_commission_count' => array_sum(array_column($rows, 'missing_commission_count')), 'recorded_unranked_minor' => 0, 'recorded_unranked_count' => 0];
            }
            if ($summary !== null) {
                $summary['income_basis'] = 'company';
                $summary['company_income_minor'] = array_sum($companyIncomes);
                $summary['missing_company_income_count'] = count(array_filter($companyIncomes, fn ($value) => $value === null));
            }
            $payload = ['snapshot_id' => (string) Str::uuid(), 'rules_version' => self::VERSION, 'period' => $month,
                'timezone' => 'Asia/Dushanbe', 'currency' => 'TJS', 'scope' => $scope, 'scopes' => $this->access->scopes($actor),
                'category' => $category, 'as_of' => $asOf, 'status' => 'provisional', 'data_source' => 'listing_participants',
                'period_version' => 0, 'data_quality' => $excluded ? 'partial' : 'complete', 'excluded_count' => $excluded, 'pending_count' => 0,
                'invalid_fx_count' => count($invalidFx), 'undated_count' => count($undated), 'period_incomplete_count' => count($periodIncomplete),
                'unranked_count' => count(array_filter($ranking, fn ($r) => $r['rank'] === null)),
                'total_ranked' => $scope === 'own' ? null : count(array_filter($ranking, fn ($r) => $r['rank'] !== null)), 'cutoff_rank' => 15,
                'summary' => $summary, 'show_personal_result' => $category !== 'offices' && (! $overview || $me['deal_count'] > 0),
                'leaders' => $scope === 'own' || $category === 'offices' ? [] : array_values(array_filter($rows, fn ($r) => $r['rank'] === 1)), 'rows' => $category === 'offices' ? [] : $rows, 'office_rows' => $officeRows, 'me' => $me,
                'capabilities' => ['peers' => $scope !== 'own', 'prepare' => false,
                    'confirm' => false, 'close' => false, 'reopen' => false], '_details' => $details];
            $content = $payload;
            unset($content['snapshot_id'], $content['as_of']);
            $encoded = json_encode($content, JSON_THROW_ON_ERROR);
            $hash = hash('sha256', $encoded);
            DB::table('agent_rating_snapshot_contents')->insertOrIgnore(['hash' => $hash, 'payload' => $encoded]);
            $existing = DB::table('agent_rating_snapshots')->where('comparison_key', $comparisonKey)->where('month', $month)
                ->where('elapsed_minute', $elapsed)->where('content_hash', $hash)->where('created_at', '>=', now()->utc()->startOfMinute())->first();
            if ($existing) {
                return $this->payloadOf($existing);
            }
            DB::table('agent_rating_snapshots')->insert(['id' => $payload['snapshot_id'], 'actor_id' => $actor->id,
                'access_hash' => $fingerprint, 'comparison_key' => $comparisonKey, 'month' => $month,
                'elapsed_minute' => $elapsed, 'content_hash' => $hash, 'created_at' => now()->utc()]);

            return $payload;
        });
    }

    public function snapshot(User $actor, string $id): array
    {
        $row = DB::table('agent_rating_snapshots')->where('id', $id)->where('actor_id', $actor->id)->first();
        abort_unless($row, 404, 'Снимок рейтинга не найден.');
        abort_unless(hash_equals($row->access_hash, $this->access->fingerprint($actor, $this->access->amountMembers($actor))), 403, 'Права изменились. Обновите рейтинг.');

        $payload = $this->payloadOf($row);
        abort_unless(($payload['rules_version'] ?? null) === self::VERSION, 410, 'Правила расчёта обновлены. Обновите рейтинг.');

        return $payload;
    }

    private function payloadOf(object $snapshot): array
    {
        $content = DB::table('agent_rating_snapshot_contents')->where('hash', $snapshot->content_hash)->value('payload');
        abort_unless($content, 410, 'Снимок истёк. Обновите рейтинг.');

        return json_decode($content, true) + ['snapshot_id' => $snapshot->id, 'as_of' => CarbonImmutable::parse($snapshot->created_at, 'UTC')->toIso8601String()];
    }

    public function publicPayload(array $payload, bool $all = false, int $offset = 0): array
    {
        unset($payload['_details']);
        $key = $payload['category'] === 'offices' ? 'office_rows' : 'rows';
        $rows = $all ? $payload[$key] : array_values(array_filter($payload[$key], fn ($r) => $r['rank'] !== null && $r['rank'] <= 15));
        // Keep actual closings visible when commissions are missing; never assign an invented place.
        if (! $all && $rows === []) {
            $rows = array_slice($payload[$key], 0, 15);
        }
        $payload[$key] = $all ? array_slice($rows, $offset, 50) : $rows;
        $payload['next_cursor'] = $all && count($rows) > $offset + 50 ? $offset + 50 : null;

        return $payload;
    }

    public function breakdown(User $actor, array $snapshot, int $agentId): array
    {
        abort_unless($actor->hasPermission('agent_rating.details'), 403);
        abort_if($snapshot['category'] === 'offices', 404);
        $members = $this->access->amountMembers($actor);
        abort_if($members !== null && $agentId !== (int) $actor->id && ! isset($members[$agentId]), 403);
        $rows = $snapshot['_details'][$agentId] ?? [];
        $visible = [];
        $hidden = 0;
        foreach ($rows as $row) {
            $canRead = $agentId === (int) $actor->id;
            if (! $canRead && $row['property_id']) {
                // Aggregate rating permission never implies access to property financial details.
                $canRead = ($actor->hasRole('accountant') || $actor->hasPermission('agent_rating.confirm')) && $actor->hasPermission('agent_rating.scope.all') && ! $actor->usesAssignedGroupScope();
            }
            if ($canRead) {
                $visible[] = $row;
            } else {
                $hidden += $row['credit_minor'] ?? 0;
            }
        }
        abort_unless($rows || $agentId === (int) $actor->id, 404);

        return ['snapshot_id' => $snapshot['snapshot_id'], 'agent_id' => $agentId, 'currency' => 'TJS', 'rows' => $visible, 'restricted_credit_minor' => $hidden,
            'total_minor' => array_sum(array_column($rows, 'credit_minor')), 'as_of' => $snapshot['as_of']];
    }
}
