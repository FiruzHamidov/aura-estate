<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Branch;
use App\Models\BranchGroup;
use App\Models\ClientNeedType;
use App\Models\ClientNeedStatus;
use App\Models\ClientSource;
use App\Models\ClientType;
use App\Models\PropertyType;
use App\Models\RepairType;
use App\Models\User;
use App\Services\Crm\AuditLogger;
use App\Services\Crm\ClientAttachService;
use App\Services\Crm\ClientListFilters;
use App\Services\Crm\ClientDeduplicator;
use App\Services\Crm\Matching\ClientPropertyMatcher;
use App\Support\ClientAccess;
use App\Support\ClientPhone;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\QueryException;
use Illuminate\Validation\Rule;

class ClientController extends Controller
{
    public function __construct(
        private readonly ClientAccess $clientAccess,
        private readonly ClientDeduplicator $deduplicator,
        private readonly ClientAttachService $attachService,
        private readonly AuditLogger $auditLogger,
        private readonly ClientPropertyMatcher $matcher,
    ) {
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = Auth::user();

        abort_unless($user, 401, 'Unauthenticated.');

        $user->loadMissing('role');

        return $user;
    }

    private function isPrivilegedRole(User $user): bool
    {
        return $this->clientAccess->canReadAll($user);
    }

    private function catalog(string $modelClass, string $table, array $orderColumns = ['sort_order', 'id'], bool $activeOnly = false): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $query = $modelClass::query();
        $actor = $this->authUser();
        if ($modelClass === BranchGroup::class && $actor->usesAssignedGroupScope()) {
            $query->whereIn('id', app(\App\Support\RopGroupAccess::class)->groupsQuery($actor));
        }

        if ($activeOnly && Schema::hasColumn($table, 'is_active')) {
            $query->where('is_active', true);
        }

        foreach ($orderColumns as $column) {
            if (Schema::hasColumn($table, $column)) {
                $query->orderBy($column);
            }
        }

        return $query->get()->values()->all();
    }

    private function normalizeInput(array $data): array
    {
        if (array_key_exists('phone', $data)) {
            $data['phone_normalized'] = ClientPhone::normalize($data['phone']);
        }

        if (array_key_exists('additional_phone', $data)) {
            $data['additional_phone'] = \App\Support\InternationalPhone::e164($data['additional_phone']);
        }

        if (array_key_exists('email', $data) && $data['email']) {
            $data['email'] = mb_strtolower(trim((string) $data['email']));
            $data['email_normalized'] = $data['email'];
        } elseif (array_key_exists('email', $data)) {
            $data['email_normalized'] = null;
        }

        return $data;
    }

    private function showRelations(): array
    {
        $relations = [
            'branch',
            'branchGroup',
            'creator',
            'responsibleAgent',
            'type',
            'needStatus',
            'needs.type',
            'needs.status',
            'needs.creator',
            'needs.responsibleAgent',
            'needs.location',
            'needs.propertyType',
            'needs.propertyTypes',
            'needs.repairType',
        ];

        if (Schema::hasTable('client_sources')) {
            array_splice($relations, 5, 0, ['source']);
        }

        return $relations;
    }

    private function parseIncludes(Request $request): array
    {
        return collect(explode(',', (string) $request->query('include', '')))
            ->map(fn (string $include) => trim($include))
            ->filter()
            ->values()
            ->all();
    }

    private function parseRepairTypeIds(Request $request): ?array
    {
        if (!$request->has('repair_type_ids')) {
            return null;
        }

        $raw = $request->query('repair_type_ids');
        $parts = is_array($raw) ? $raw : [$raw];

        return collect($parts)
            ->flatMap(function ($value) {
                if (is_string($value)) {
                    return explode(',', $value);
                }

                return [$value];
            })
            ->map(fn ($value) => is_string($value) ? trim($value) : $value)
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->values()
            ->all();
    }

    private function parseSourceIds(Request $request): ?array
    {
        if (!$request->has('source_ids')) {
            return null;
        }

        $raw = $request->query('source_ids');
        $parts = is_array($raw) ? $raw : [$raw];

        return collect($parts)
            ->flatMap(function ($value) {
                if (is_string($value)) {
                    return explode(',', $value);
                }

                return [$value];
            })
            ->map(fn ($value) => is_string($value) ? trim($value) : $value)
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->values()
            ->all();
    }

    private function summarizeDuplicates(
        User $authUser,
        array $data,
        ?int $excludeClientId = null,
        array $context = []
    ): array
    {
        return $this->deduplicator->summarize($authUser, $data, $excludeClientId, $context);
    }

    private function duplicateConflictResponse(array $summary)
    {
        return response()->json([
            'message' => $summary['message'] ?? 'Клиент с таким контактом уже добавлен вами.',
            'duplicate_summary' => $summary,
        ], 409);
    }

    private function uniqueConstraintDuplicateResponse(): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'message' => 'Клиент с таким контактом уже добавлен вами.',
            'duplicate_summary' => [
                'has_duplicates' => true,
                'visible_matches_count' => 0,
                'hidden_matches_count' => 0,
                'visible_matches' => [],
                'attachable_hidden_matches_count' => 0,
                'attachable_matches' => [],
                'top_visible_match' => null,
                'top_attachable_match' => null,
                'message' => 'Клиент с таким контактом уже добавлен вами.',
            ],
        ], 409);
    }

    private function isClientContactUniqueViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        if (!in_array($sqlState, ['23000', '23505'], true)) {
            return false;
        }

        $message = mb_strtolower($exception->getMessage());

        return str_contains($message, 'clients_unique_phone_per_creator')
            || str_contains($message, 'clients_unique_email_per_creator')
            || str_contains($message, 'clients.created_by, clients.phone_normalized')
            || str_contains($message, 'clients.created_by, clients.email_normalized');
    }

    private function appendActivitySummary(Client $client): void
    {
        $latestActivities = $client->auditLogs()
            ->with('actor')
            ->latest('id')
            ->limit(10)
            ->get();

        $client->setAttribute('activities_count', $client->auditLogs()->count());
        $client->setAttribute(
            'latest_activity_at',
            $latestActivities->first()?->created_at?->toIso8601String()
        );
        $client->setAttribute('latest_activities', $latestActivities);
    }

    private function loadCollaboratorPayload(Client $client): array
    {
        $client->loadMissing(['responsibleAgent.role', 'collaborators.role']);

        $payload = [];

        if ($client->responsibleAgent) {
            $payload[] = [
                'user_id' => $client->responsibleAgent->id,
                'name' => $client->responsibleAgent->name,
                'phone' => $client->responsibleAgent->phone,
                'role_slug' => $client->responsibleAgent->role?->slug,
                'collaboration_role' => Client::COLLABORATOR_ROLE_OWNER,
                'granted_by' => null,
                'is_primary' => true,
            ];
        }

        foreach ($client->collaborators as $collaborator) {
            if ((int) $collaborator->id === (int) $client->responsible_agent_id) {
                continue;
            }

            $payload[] = [
                'user_id' => $collaborator->id,
                'name' => $collaborator->name,
                'phone' => $collaborator->phone,
                'role_slug' => $collaborator->role?->slug,
                'collaboration_role' => $collaborator->pivot->role,
                'granted_by' => $collaborator->pivot->granted_by,
                'is_primary' => false,
            ];
        }

        $actor = $this->authUser();
        if ($actor->usesAssignedGroupScope()) {
            $visibleIds = app(\App\Support\RopGroupAccess::class)->employees($actor)
                ->whereIn('users.id', array_column($payload, 'user_id'))->pluck('users.id')->all();
            $payload = array_map(fn ($row) => in_array($row['user_id'], $visibleIds, true)
                ? $row : array_intersect_key($row, array_flip(['user_id', 'name', 'collaboration_role', 'is_primary'])), $payload);
        }

        return $payload;
    }

    private function logClientCreated(Client $client, User $actor, ?string $buyerPurpose): void
    {
        $this->auditLogger->log(
            $client,
            $actor,
            'created',
            [],
            [
                'full_name' => $client->full_name,
                'phone' => $client->phone,
                'additional_phone' => $client->additional_phone,
                'email' => $client->email,
                'responsible_agent_id' => $client->responsible_agent_id,
                'contact_kind' => $client->contact_kind,
                'status' => $client->status,
            ],
            'Client created.',
            ['client_id' => $client->id] + ($buyerPurpose ? ['buyer_purpose' => $buyerPurpose] : [])
        );
    }

    private function logClientUpdated(Client $client, User $actor, array $before): void
    {
        $changedFields = collect(array_keys($client->getChanges()))
            ->reject(fn (string $field) => $field === 'updated_at')
            ->values();

        if ($changedFields->isEmpty()) {
            return;
        }

        $oldValues = $changedFields
            ->mapWithKeys(fn (string $field) => [$field => $before[$field] ?? null])
            ->all();

        $newValues = $changedFields
            ->mapWithKeys(fn (string $field) => [$field => $client->{$field}])
            ->all();

        $this->auditLogger->log(
            $client,
            $actor,
            'updated',
            $oldValues,
            $newValues,
            'Client updated.',
            ['client_id' => $client->id]
        );

        if (array_key_exists('contact_kind', $newValues)) {
            $this->auditLogger->log(
                $client,
                $actor,
                'contact_kind_changed',
                ['contact_kind' => $oldValues['contact_kind'] ?? null],
                ['contact_kind' => $newValues['contact_kind']],
                'Client contact kind changed.',
                ['client_id' => $client->id]
            );
        }

        if (array_key_exists('responsible_agent_id', $newValues)) {
            $this->auditLogger->log(
                $client,
                $actor,
                'responsible_agent_changed',
                ['responsible_agent_id' => $oldValues['responsible_agent_id'] ?? null],
                ['responsible_agent_id' => $newValues['responsible_agent_id']],
                'Client responsible agent changed.',
                ['client_id' => $client->id]
            );
        }
    }

    public function duplicateCheck(Request $request)
    {
        abort_unless($request->user()?->hasPermission('clients.duplicates.search'), 403);
        $authUser = $this->authUser();

        $validated = $request->validate([
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'exclude_client_id' => 'nullable|integer|exists:clients,id',
            'context_type' => ['nullable', Rule::in(ClientAttachService::contextTypes())],
            'context_id' => 'nullable|integer',
            'property_relation' => ['nullable', Rule::in(ClientAttachService::propertyRelations())],
        ]);

        $data = $this->normalizeInput($request->only(['phone', 'email', 'branch_id']));
        $data = $this->clientAccess->normalizeMutationData($data, $authUser);
        $context = $this->attachService->normalizedContext($validated);

        return response()->json(
            $this->summarizeDuplicates($authUser, $data, $validated['exclude_client_id'] ?? null, $context)
        );
    }

    public function index(Request $request)
    {
        $authUser = $this->authUser();
        $parsedRepairTypeIds = $this->parseRepairTypeIds($request);
        $parsedSourceIds = $this->parseSourceIds($request);

        if ($parsedRepairTypeIds !== null) {
            $request->merge(['repair_type_ids' => $parsedRepairTypeIds]);
        }
        if ($parsedSourceIds !== null) {
            $request->merge(['source_ids' => $parsedSourceIds]);
        }

        $validated = $request->validate(ClientListFilters::rules() + [
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        if (! $this->isPrivilegedRole($authUser)) {
            unset($validated['branch_id']);
        }
        $query = $this->clientAccess->visibleQuery($authUser)
            ->with($this->showRelations())
            ->withCount(['needs', 'openNeeds']);
        ClientListFilters::apply($query, $validated);

        return response()->json(
            $query->orderByDesc('id')
                ->paginate((int) ($validated['per_page'] ?? 15))
                ->withQueryString()
        );
    }

    public function mobileFilters()
    {
        $authUser = $this->authUser();

        $agents = [];
        if (Schema::hasTable('users')) {
            $agentColumns = ['id', 'name', 'phone', 'role_id'];
            if (Schema::hasColumn('users', 'branch_id')) {
                $agentColumns[] = 'branch_id';
            }
            if (Schema::hasColumn('users', 'branch_group_id')) {
                $agentColumns[] = 'branch_group_id';
            }

            $agentsQuery = User::query()
                ->with('role')
                ->when(Schema::hasColumn('users', 'status'), fn ($query) => $query->where('status', User::STATUS_ACTIVE))
                ->whereHas('role', fn ($query) => $query->withPermission('clients.subject.mobile_filter'))
                ->orderBy('name');

            if (! $this->isPrivilegedRole($authUser) && Schema::hasColumn('users', 'branch_id') && ! empty($authUser->branch_id)) {
                $agentsQuery->where('branch_id', $authUser->branch_id);
            }

            if ($authUser->usesAssignedGroupScope()) {
                $agentsQuery->whereIn('users.id', app(\App\Support\RopGroupAccess::class)->employees($authUser)->select('users.id'));
            }

            $agents = $agentsQuery->get($agentColumns)->values()->all();
        }

        return response()->json([
            'contact_kinds' => [
                ['value' => Client::CONTACT_KIND_BUYER, 'label' => 'Покупатель'],
                ['value' => Client::CONTACT_KIND_SELLER, 'label' => 'Продавец'],
                ['value' => Client::CONTACT_KIND_BOTH, 'label' => 'Покупатель и продавец'],
            ],
            'statuses' => [
                ['value' => 'active', 'label' => 'Активные'],
                ['value' => 'inactive', 'label' => 'Неактивные'],
            ],
            'client_types' => $this->catalog(ClientType::class, 'client_types', ['sort_order', 'id'], true),
            'client_sources' => $this->catalog(ClientSource::class, 'client_sources', ['sort_order', 'id'], true),
            'need_types' => $this->catalog(ClientNeedType::class, 'client_need_types', ['sort_order', 'id'], true),
            'need_statuses' => $this->catalog(ClientNeedStatus::class, 'client_need_statuses', ['sort_order', 'id'], true),
            'repair_types' => $this->catalog(RepairType::class, 'repair_types', ['id']),
            'property_types' => $this->catalog(PropertyType::class, 'property_types', ['id']),
            'branches' => $this->catalog(Branch::class, 'branches', ['id']),
            'branch_groups' => $this->catalog(BranchGroup::class, 'branch_groups', ['id']),
            'responsible_agents' => $agents,
        ]);
    }

    public function store(Request $request)
    {
        return DB::transaction(function () use ($request) {
            [$authUser] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire(
                $this->authUser(), null, $request->integer('responsible_agent_id') ?: null, $request->integer('branch_group_id') ?: null
            );
            $this->clientAccess->ensureCanMutateClients($authUser, 'clients.create');

            $request->validate([
                'full_name' => 'required|string|max:255',
                'phone' => ['nullable', 'string', 'max:50', new \App\Rules\InternationalPhoneNumber],
                'additional_phone' => ['nullable', 'string', 'max:50', new \App\Rules\InternationalPhoneNumber],
                'email' => 'nullable|email|max:255',
                'note' => 'nullable|string',
                'branch_id' => 'nullable|integer|exists:branches,id',
                'branch_group_id' => 'nullable|integer|exists:branch_groups,id',
                'responsible_agent_id' => 'nullable|integer|exists:users,id',
                'client_type_id' => 'nullable|integer|exists:client_types,id',
                'source_id' => [
                    'nullable',
                    'integer',
                    Rule::exists('client_sources', 'id')->where(fn ($query) => $query->where('is_active', true)),
                ],
                'source_comment' => 'nullable|string',
                'contact_kind' => ['nullable', Rule::in(Client::contactKinds())],
                'status' => ['nullable', Rule::in(['active', 'inactive'])],
                'status_id' => 'nullable|integer|exists:client_need_statuses,id',
                'meta' => 'nullable|array',
                'buyer_purpose' => ['sometimes', 'required', 'in:deposit,sold', 'prohibited_unless:contact_kind,buyer'],
                'context_type' => ['nullable', Rule::in(ClientAttachService::contextTypes())],
                'context_id' => 'nullable|integer',
                'property_relation' => ['nullable', Rule::in(ClientAttachService::propertyRelations())],
            ]);

            $data = $request->only([
                'full_name',
                'phone',
                'additional_phone',
                'email',
                'note',
                'branch_id',
                'branch_group_id',
                'responsible_agent_id',
                'client_type_id',
                'source_id',
                'source_comment',
                'contact_kind',
                'status',
                'status_id',
                'meta',
            ]);

            $data = $this->normalizeInput($data);
            if (!Schema::hasColumn('clients', 'email_normalized')) {
                unset($data['email_normalized']);
            }
            if (!Schema::hasColumn('clients', 'status_id')) {
                unset($data['status_id']);
            }
            if (array_key_exists('status_id', $data)) {
                $data['status'] = $this->mapLegacyClientStatusFromNeedStatusId($data['status_id']);
            }
            $data = $this->clientAccess->normalizeMutationData($data, $authUser);
            $this->clientAccess->ensureCanCreateClientByContactKind($authUser, (string) ($data['contact_kind'] ?? Client::CONTACT_KIND_BUYER));
            $this->clientAccess->validateMutationTargets($authUser, $data);
            $attachContext = $this->attachService->normalizedContext($request->all());

            $duplicateSummary = $this->summarizeDuplicates(
                $authUser,
                $data,
                null,
                $attachContext
            );
            if ($duplicateSummary['has_duplicates']) {
                if (
                    ($attachContext['type'] ?? null) === ClientAttachService::CONTEXT_PROPERTY
                    && !empty($attachContext['id'])
                    && in_array((string) ($attachContext['property_relation'] ?? ''), ClientAttachService::propertyRelations(), true)
                ) {
                    $existingClientId = (int) (
                        $duplicateSummary['top_visible_match']['id']
                        ?? $duplicateSummary['top_attachable_match']['id']
                        ?? 0
                    );

                    if ($existingClientId > 0) {
                        $existingClient = Client::query()->find($existingClientId);

                        if ($existingClient) {
                            $attachResult = $this->attachService->attach($authUser, $existingClient, $attachContext);

                            return response()->json(array_merge($attachResult, [
                                'message' => 'Клиент уже существует: привязали к объекту.',
                                'attached_existing' => true,
                                'duplicate_summary' => $duplicateSummary,
                            ]));
                        }
                    }
                }

                return $this->duplicateConflictResponse($duplicateSummary);
            }

            $deleted = $this->deduplicator->deletedMatches($data, $authUser);
            if ($deleted->count() > 1) {
                return response()->json(['message' => 'Телефон и почта относятся к разным удалённым клиентам. Проверьте контакты.'], 409);
            }
            if ($deleted->isNotEmpty()) {
                return $this->restoreOffer($authUser, $deleted->first());
            }

            try {
                $client = Client::create($data);
            } catch (QueryException $exception) {
                if ($this->isClientContactUniqueViolation($exception)) {
                    return $this->uniqueConstraintDuplicateResponse();
                }

                throw $exception;
            }
            $this->logClientCreated($client, $authUser, $request->input('buyer_purpose'));

            return response()->json($client->load($this->showRelations()), 201);
        });
    }

    private function restoreVersion(Client $client): array
    {
        // A second delete can have the same timestamp as the first one.
        $deletion = \App\Models\CrmAuditLog::query()
            ->where('auditable_type', $client->getMorphClass())
            ->where('auditable_id', $client->id)->where('event', 'deleted')->max('id');

        return [
            'id' => $client->id,
            'creator' => $client->created_by,
            'responsible' => $client->responsible_agent_id,
            'group' => $client->branch_group_id,
            'revision' => hash('sha256', json_encode([$client->getRawOriginal(), $deletion], JSON_THROW_ON_ERROR)),
        ];
    }

    private function restoreOffer(User $actor, Client $client)
    {
        if (! $actor->hasPermission('clients.update')
            || ! $this->clientAccess->visibleQuery($actor)->onlyTrashed()->whereKey($client->id)->exists()) {
            return response()->json(['message' => 'Контакт уже использован. Для восстановления обратитесь к администратору.'], 409);
        }
        $this->clientAccess->ensureCanCreateClientByContactKind($actor, (string) $client->contact_kind);
        $token = \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
            'client_restore' => $this->restoreVersion($client),
            'expires' => now()->addMinutes(15)->timestamp,
        ], JSON_THROW_ON_ERROR));

        return response()->json([
            'code' => 'CLIENT_DELETED',
            'message' => 'Клиент с таким контактом был удалён. Можно восстановить его карточку.',
            'restore' => [
                'token' => $token,
                'full_name' => $client->full_name,
                'assigned_elsewhere' => $client->responsible_agent_id && (int) $client->responsible_agent_id !== (int) $actor->id,
            ],
        ], 409);
    }

    public function restore(Request $request)
    {
        $request->validate(['token' => 'required|string|max:4096']);
        $stale = 'Карточка изменилась или срок подтверждения истёк. Повторите поиск клиента.';
        try {
            $payload = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($request->input('token')), true);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            abort(409, $stale);
        }
        $version = $payload['client_restore'] ?? null;
        abort_unless($version && ($payload['expires'] ?? 0) > now()->timestamp, 409, $stale);
        abort_unless((int) $version['creator'] === (int) $this->authUser()->id, 403);

        return DB::transaction(function () use ($version, $stale) {
            [$actor] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire(
                $this->authUser(), null, $version['responsible'], $version['group']
            );
            $this->clientAccess->ensureCanMutateClients($actor, 'clients.create');
            $this->clientAccess->ensureCanMutateClients($actor, 'clients.update');
            $client = Client::onlyTrashed()->where('created_by', $actor->id)->lockForUpdate()->find($version['id']);
            abort_unless($client && $this->restoreVersion($client) === $version, 409, $stale);
            $this->clientAccess->ensureCanCreateClientByContactKind($actor, (string) $client->contact_kind);
            abort_unless($this->clientAccess->visibleQuery($actor)->onlyTrashed()->whereKey($client->id)->exists(), 403);

            // Restore only the locked row. Never apply the create form or fire client-created events.
            $deletedAt = $client->getRawOriginal('deleted_at');
            abort_unless(Client::onlyTrashed()->whereKey($client->id)->restore() === 1, 409, $stale);
            $client = Client::findOrFail($client->id);
            $this->clientAccess->ensureVisible($actor, $client, 'clients.update');
            $this->auditLogger->log($client, $actor, 'restored', ['deleted_at' => $deletedAt], ['deleted_at' => null], 'Клиент восстановлен');

            return response()->json($client->load($this->showRelations()));
        }, 3);
    }

    public function show(Request $request, Client $client)
    {
        $authUser = $this->authUser();
        $this->clientAccess->ensureVisible($authUser, $client, 'clients.view');
        $includes = $this->parseIncludes($request);

        $client->load($this->showRelations())
            ->loadCount(['needs', 'openNeeds']);

        $this->appendActivitySummary($client);

        if (in_array('activities', $includes, true)) {
            $client->loadMissing('auditLogs.actor');
            $client->setRelation('activities', $client->auditLogs);
        }

        if (in_array('collaborators', $includes, true)) {
            $client->setAttribute('collaborators_payload', $this->loadCollaboratorPayload($client));
        }

        return response()->json($client);
    }

    public function matchingProperties(Request $request, Client $client)
    {
        $authUser = $this->authUser();
        abort_unless($authUser->hasPermission('clients.matching.view'), 403, 'Нет права подбирать объекты для клиента.');
        $this->clientAccess->ensureVisible($authUser, $client, 'clients.view');

        $validated = $request->validate([
            'limit' => 'nullable|integer|min:1|max:20',
        ]);

        return response()->json([
            'client' => [
                'id' => $client->id,
                'full_name' => $client->full_name,
                'phone' => $client->phone,
                'contact_kind' => $client->contact_kind,
            ],
            'needs' => $this->matcher->forClient($authUser, $client, (int) ($validated['limit'] ?? 10)),
        ]);
    }

    public function update(Request $request, Client $client)
    {
        return DB::transaction(function () use ($request, $client) {
            [$authUser, $client] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire(
                $this->authUser(), $client, $request->integer('responsible_agent_id') ?: null, $request->integer('branch_group_id') ?: null
            );
            $this->clientAccess->ensureCanMutateClients($authUser, 'clients.update');
            $this->clientAccess->ensureVisible($authUser, $client, 'clients.update');

            $request->validate([
                'full_name' => 'sometimes|string|max:255',
                'phone' => ['sometimes', 'nullable', 'string', 'max:50', new \App\Rules\InternationalPhoneNumber],
                'additional_phone' => ['sometimes', 'nullable', 'string', 'max:50', new \App\Rules\InternationalPhoneNumber],
                'email' => 'sometimes|nullable|email|max:255',
                'note' => 'nullable|string',
                'branch_id' => 'sometimes|nullable|integer|exists:branches,id',
                'branch_group_id' => 'sometimes|nullable|integer|exists:branch_groups,id',
                'responsible_agent_id' => 'sometimes|nullable|integer|exists:users,id',
                'client_type_id' => 'sometimes|nullable|integer|exists:client_types,id',
                'source_id' => [
                    'sometimes',
                    'nullable',
                    'integer',
                    Rule::exists('client_sources', 'id')->where(fn ($query) => $query->where('is_active', true)),
                ],
                'source_comment' => 'sometimes|nullable|string',
                'contact_kind' => ['sometimes', 'nullable', Rule::in(Client::contactKinds())],
                'status' => ['sometimes', Rule::in(['active', 'inactive'])],
                'status_id' => 'sometimes|nullable|integer|exists:client_need_statuses,id',
                'meta' => 'sometimes|nullable|array',
            ]);

            $data = $request->only([
                'full_name',
                'phone',
                'additional_phone',
                'email',
                'email_normalized',
                'note',
                'branch_id',
                'branch_group_id',
                'responsible_agent_id',
                'client_type_id',
                'source_id',
                'source_comment',
                'contact_kind',
                'status',
                'status_id',
                'meta',
            ]);

            $data = $this->normalizeInput($data);
            $data = array_merge([
                'branch_id' => $client->branch_id,
                'branch_group_id' => $client->branch_group_id,
                'created_by' => $client->created_by,
                'responsible_agent_id' => $client->responsible_agent_id,
                'client_type_id' => $client->client_type_id,
                'source_id' => $client->source_id,
                'source_comment' => $client->source_comment,
                'contact_kind' => $client->contact_kind,
                'status_id' => $client->status_id,
            ], $data);
            if (!Schema::hasColumn('clients', 'email_normalized')) {
                unset($data['email_normalized']);
            }
            if (!Schema::hasColumn('clients', 'status_id')) {
                unset($data['status_id']);
            }
            if (array_key_exists('status_id', $data)) {
                $data['status'] = $this->mapLegacyClientStatusFromNeedStatusId($data['status_id']);
            }
            $data = $this->clientAccess->normalizeMutationData($data, $authUser);
            $this->clientAccess->validateMutationTargets($authUser, $data);

            $duplicateSummary = $this->summarizeDuplicates(
                $authUser,
                $data,
                $client->id,
                $this->attachService->normalizedContext([])
            );
            if ($duplicateSummary['has_duplicates']) {
                return $this->duplicateConflictResponse($duplicateSummary);
            }

            $before = $client->getAttributes();
            try {
                $client->update($data);
            } catch (QueryException $exception) {
                if ($this->isClientContactUniqueViolation($exception)) {
                    return $this->uniqueConstraintDuplicateResponse();
                }

                throw $exception;
            }
            $this->logClientUpdated($client, $authUser, $before);

            return response()->json($client->fresh($this->showRelations()));
        });
    }

    private function mapLegacyClientStatusFromNeedStatusId(?int $statusId): string
    {
        if (empty($statusId)) {
            return 'active';
        }

        $status = ClientNeedStatus::query()->find($statusId);

        return (bool) ($status?->is_closed ?? false) ? 'inactive' : 'active';
    }

    public function activities(Request $request, Client $client)
    {
        $authUser = $this->authUser();
        $this->clientAccess->ensureVisible($authUser, $client, 'clients.activities.view');

        $validated = $request->validate([
            'type' => 'nullable|string|max:50',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = $client->auditLogs()->with('actor');

        if (!empty($validated['type'])) {
            $query->where('event', trim((string) $validated['type']));
        }

        if (!empty($validated['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse($validated['date_from']));
        }

        if (!empty($validated['date_to'])) {
            $query->where('created_at', '<=', Carbon::parse($validated['date_to']));
        }

        return response()->json(
            $query->paginate((int) ($validated['per_page'] ?? 20))
                ->withQueryString()
        );
    }

    public function collaborators(Request $request, Client $client)
    {
        $authUser = $this->authUser();
        $this->clientAccess->ensureVisible($authUser, $client, 'clients.collaborators.view');

        return response()->json($this->loadCollaboratorPayload($client));
    }

    public function attachExisting(Request $request)
    {
        $authUser = $this->authUser();

        $validated = $request->validate([
            'client_id' => 'required|integer|exists:clients,id',
            'context_type' => ['nullable', Rule::in(ClientAttachService::contextTypes())],
            'context_id' => 'nullable|integer',
            'property_relation' => ['nullable', Rule::in(ClientAttachService::propertyRelations())],
        ]);

        $client = Client::query()->findOrFail($validated['client_id']);
        $result = $this->attachService->attach(
            $authUser,
            $client,
            $this->attachService->normalizedContext($validated)
        );

        return response()->json($result);
    }

    public function storeCollaborator(Request $request, Client $client)
    {
        $authUser = $this->authUser();
        $this->clientAccess->ensureVisible($authUser, $client, 'clients.collaborators.create');
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'role' => ['nullable', Rule::in(Client::collaboratorRoles())],
        ]);
        return DB::transaction(function () use ($client, $authUser, $validated) {
            [$authUser, $client] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire($authUser, $client, $validated['user_id'], null);
            $this->clientAccess->ensureCanMutateClients($authUser, 'clients.collaborators.create');
            $this->clientAccess->ensureVisible($authUser, $client, 'clients.collaborators.create');
            $this->clientAccess->ensureCanManageCollaborators($authUser, $client);

            $collaborator = User::query()->lockForUpdate()->findOrFail($validated['user_id']);
            if ($authUser->usesAssignedGroupScope()) {
                app(\App\Support\RopGroupAccess::class)->ensureEmployee($authUser, $collaborator->id, $client->branch_group_id, true);
            }

            if ((int) $collaborator->id === (int) $client->responsible_agent_id) {
                abort(422, 'Primary responsible agent is already the owner of this client.');
            }

            if (!empty($client->branch_id) && (int) $collaborator->branch_id !== (int) $client->branch_id) {
                abort(422, 'Collaborator must belong to the client branch.');
            }

            $role = $validated['role'] ?? Client::COLLABORATOR_ROLE_COLLABORATOR;

            $existing = $client->collaborators()->whereKey($collaborator->id)->exists();

            if ($existing) {
                $client->collaborators()->updateExistingPivot($collaborator->id, [
                    'role' => $role,
                    'granted_by' => $authUser->id,
                    'updated_at' => now(),
                ]);
            } else {
                $client->collaborators()->attach($collaborator->id, [
                    'role' => $role,
                    'granted_by' => $authUser->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->auditLogger->log(
                $client,
                $authUser,
                'collaborator_added',
                [],
                [
                    'user_id' => $collaborator->id,
                    'role' => $role,
                ],
                'Client collaborator added.',
                [
                    'client_id' => $client->id,
                    'user_id' => $collaborator->id,
                    'role' => $role,
                ]
            );

            return response()->json($this->loadCollaboratorPayload($client->fresh()));
        });
    }

    public function destroyCollaborator(Request $request, Client $client, User $user)
    {
        $authUser = $this->authUser();
        return DB::transaction(function () use ($client, $user, $authUser) {
            [$authUser, $client] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire($authUser, $client, $user->id, null);
            $this->clientAccess->ensureCanMutateClients($authUser, 'clients.collaborators.delete');
            $this->clientAccess->ensureVisible($authUser, $client, 'clients.collaborators.delete');
            $this->clientAccess->ensureCanManageCollaborators($authUser, $client);

            if ((int) $user->id === (int) $client->responsible_agent_id) {
                abort(422, 'Primary responsible agent cannot be removed from client owner role.');
            }

            $existing = $client->collaborators()
                ->whereKey($user->id)
                ->first();

            abort_unless($existing, 404, 'Collaborator not found.');

            $client->collaborators()->detach($user->id);

            $this->auditLogger->log(
                $client,
                $authUser,
                'collaborator_removed',
                [
                    'user_id' => $user->id,
                    'role' => $existing->pivot->role,
                ],
                [],
                'Client collaborator removed.',
                [
                    'client_id' => $client->id,
                    'user_id' => $user->id,
                ]
            );

            return response()->json($this->loadCollaboratorPayload($client->fresh()));
        });
    }

    public function destroy(Client $client)
    {
        $authUser = $this->authUser();
        return DB::transaction(function () use ($client, $authUser) {
            [$authUser, $client] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire($authUser, $client, null, null);
            $this->clientAccess->ensureCanMutateClients($authUser, 'clients.delete');
            $this->clientAccess->ensureVisible($authUser, $client, 'clients.delete');

            app(\App\Services\Crm\ClientDeletionService::class)->deleteLocked($client, $authUser);

            return response()->json(['message' => 'Client deleted']);
        }, 3);
    }

    public function settings()
    {
        return response()->json($this->clientAccess->settings());
    }

    public function updateSettings(Request $request)
    {
        $authUser = $this->authUser();
        abort_unless($authUser->hasPermission('clients.settings.manage'), 403, 'Forbidden');

        $validated = $request->validate([
            'agent_visibility_mode' => ['sometimes', Rule::in([
                ClientAccess::VISIBILITY_ALL_BRANCH,
                ClientAccess::VISIBILITY_OWN_ONLY,
            ])],
            'agent_can_view_sellers' => ['sometimes', 'boolean'],
        ]);

        abort_if($validated === [], 422, 'At least one client setting must be provided.');

        if (array_key_exists('agent_can_view_sellers', $validated)) {
            $validated['agent_can_view_sellers'] = filter_var(
                $validated['agent_can_view_sellers'],
                FILTER_VALIDATE_BOOL
            );
        }

        return response()->json($this->clientAccess->updateSettings($validated));
    }
}
