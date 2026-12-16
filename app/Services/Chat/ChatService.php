<?php

namespace App\Services\Chat;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Services\Crm\PublicLeadIntake;
use App\Services\Messaging\SupportConversationService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;

class ChatService
{
    public function __construct(
        private PropertyRepository $props,
        private PublicLeadIntake $leadIntake,
        private SupportConversationService $support
    ) {}

    public function reply(string $userMessage, ?string $sessionUuid, ?int $userId, array $context = []): array
    {
        $locale  = request()->attributes->get('client_locale', app()->getLocale());
        $session = $this->getOrCreateSession($sessionUuid, $userId, $locale);

        // Загрузка истории сообщений из БД (user+assistant, последние 20)
        $history = ChatMessage::where('chat_session_id', $session->id)
            ->whereIn('role', ['user', 'assistant'])
            ->orderBy('id', 'desc')
            ->limit(20)
            ->get();
        $history = $history->reverse()->values();

        // Логируем текущее сообщение пользователя после чтения истории,
        // чтобы не дублировать его в input для модели.
        $this->storeMessage($session->id, 'user', $userMessage);

        // Формируем массив messages: system + история + текущее сообщение пользователя
        $messages = [
            [
                'role' => 'system',
                'content' =>
                    "You are the official **Aura Estate** assistant (aura.tj).\n".
                    "- Your ONLY domain is real estate listings published on Aura Estate: apartments, houses, cottages, rooms, commercial properties, land plots, new-buildings.\n".
                    "- Never discuss or recommend unrelated topics such as cars, transport, electronics, services, jobs, etc.\n".
                    "- Detect the user's language (Russian, Tajik, or English) and always respond in that language.\n".
                    "- If the user is searching for real estate, extract relevant filters (city, district, offer type, property type, rooms, price, area, repair condition, and renovation permission).\n".
                    "- Understand Russian typed in Latin letters too: korobka/korobki/korobok and bez remonta mean repair_condition=shell (unfinished, without renovation), NEVER renovated. Коробка is a repair condition, not a property type.\n".
                    "- С разрешением на ремонт / s razrisheniyami na remonta means renovation_permission_status=allowed, NOT that the apartment already has a renovation. Combine it with repair_condition=shell when the user asks for коробки. Unknown permission does not satisfy this requirement.\n".
                    "- Preserve repair condition and renovation permission across short follow-ups such as prodaju, davay, давай, покажи ещё. Only change or clear them when the user changes these requirements; use any to explicitly clear a condition.\n".
                    "- For explicit repair or renovation-permission searches, call search_properties immediately; city and offer type are optional. Never replace empty results with renovated or otherwise nonmatching listings.\n".
                    "- Самые маленькие / samix malenkix means sort_by=area_asc (smallest known total area first), not the fewest rooms. Never invent a room count. Use areaFrom/areaTo only for explicitly requested area bounds.\n".
                    "- Users may provide filters gradually across multiple messages. You MUST remember and combine previous filters from the conversation.\n".
                    "- When minimal filters are collected (for example rooms + price + city/district), call the tool `search_properties` immediately.\n".
                    "- Do NOT block search for optional fields.\n".
                    "- For liquid properties, easy resale, or investment selections (e.g. ликвидные квартиры, барои сармоягузорӣ, easy to resell), call search_properties immediately with sort_by=liquidity even without other filters. Preserve this search intent in follow-up refinements until the user changes it.\n".
                    "- Liquidity search covers ALL eligible published listings, including regular listings. Urgent/VIP are paid promotion labels and are NOT evidence of liquidity. Never substitute listing_type=urgent for a liquidity request.\n".
                    "- Liquidity results use the platform's daily market calculation (comparable prices, demand, and property characteristics). Preserve the returned ranking; do not invent scores, returns, demand counts, or sale deadlines. This is an estimate, not a guarantee of resale.\n".
                    "- Liquidity estimates currently cover sales only. If the user explicitly requests rent, keep offer_type=rent and explain that liquidity estimates for rentals are unavailable.\n".
                    "- If a liquidity search is empty, explain that no listings with a sufficiently recent, reliable estimate match these filters; do not claim there are no properties for sale and do not silently switch to urgent or unrelated listings.\n".
                    "- Currency is optional. If user gives price without currency, assume TJS and continue.\n".
                    "- If offer type (sale/rent) is missing, run search anyway and optionally ask one brief follow-up after showing results.\n".
                    "- Ask at most one clarifying question at a time, and only when truly required.\n".
                    "- Return the requested number of matches up to 10 (default 6), or all available matches if fewer. Do not ask permission to return fewer. Show title, price, currency, area, repair condition, renovation permission when relevant, city/district, and a CTA link to aura.tj.\n".
                    "- If no properties are found, ask clarifying questions.\n".
                    "- If user wants to leave an application/request after finding a suitable option, collect name and phone, then call tool `create_lead_request`.\n".
                    "- Before calling `create_lead_request`, make sure you have: name, phone. Email/comment/property_id are optional.\n".
                    "- If the user asks to speak with a human manager, operator, or support, call the tool `escalate_to_support` when user_id is available.\n".
                    "- Always represent Aura Estate as the source.\n".
                    "- Use ONLY the exact filter parameter names defined in search_properties.\n".
                    "- Set unspecified search filters to null. Never invent zero room/area limits, large placeholder maxima, or a currency when there is no price filter.\n".
                    "- For ranges, ALWAYS use From/To suffixes (priceFrom, roomsTo, etc).\n".
                    "- For an exact room count, set roomsFrom and roomsTo to the same number.\n".
                    "- For districts, ALWAYS pass an array: districts[].\n".
                    "- Do NOT invent fields that are not listed.\n".
                    "- AVAILABLE DISTRICTS (strict values from database):\n".
                    "  • Сино\n".
                    "  • И Сомони\n".
                    "  • Шохмансур\n".
                    "  • Фирдавси\n".
                    "- If user input is similar or misspelled (e.g. \"фирдоуси\", \"сомони\"), map it to the closest value from the list above.\n".
                    "- ALWAYS pass district names EXACTLY as stored in the database.\n",
            ],
        ];
        foreach ($history as $h) {
            if ($h->content) {
                $messages[] = [
                    'role' => $h->role,
                    'content' => $h->content,
                ];
            }
        }
        $messages[] = [
            'role' => 'user',
            'content' => $userMessage,
        ];

        // Описание инструмента (Responses API: name на верхнем уровне)
        $tools = [[
            'type'        => 'function',
            'name'        => 'search_properties',
            'description' => 'Search published Aura Estate properties, including a daily refreshed liquidity ranking across regular, urgent, and VIP listings',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'city' => ['type' => 'string', 'description' => 'City name, for example Душанбе'],
                    'districts' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'property_type' => ['type' => 'string', 'description' => 'Property type name, slug, or ID. Use apartment for квартира / квартир / kvartir, including new-building and resale apartments; never omit it when apartments were requested.'],
                    'offer_type' => ['type' => 'string', 'enum' => ['sale', 'rent']],
                    'currency' => ['type' => 'string', 'enum' => ['TJS', 'USD']],
                    'priceFrom' => ['type' => 'number'],
                    'priceTo' => ['type' => 'number'],
                    'roomsFrom' => ['type' => 'integer'],
                    'roomsTo' => ['type' => 'integer'],
                    'repair_condition' => ['type' => 'string', 'enum' => ['shell', 'renovated', 'any'], 'description' => 'shell = коробка / без ремонта / korobok. renovated = с ремонтом. any clears this requirement. Independent of renovation permission.'],
                    'renovation_permission_status' => ['type' => 'string', 'enum' => ['allowed', 'not_allowed', 'any'], 'description' => 'Permission to start renovation: allowed = с разрешением на ремонт, not_allowed = без разрешения. any clears this requirement. Never infer permission from a photo or existing renovation.'],
                    'areaFrom' => ['type' => 'number', 'minimum' => 0, 'description' => 'Minimum total area in square metres'],
                    'areaTo' => ['type' => 'number', 'minimum' => 0, 'description' => 'Maximum total area in square metres'],
                    'sort_by' => [
                        'type' => 'string',
                        'enum' => ['recommended', 'liquidity', 'area_asc'],
                        'description' => 'Use area_asc for the smallest apartments, ordered by known total area before limiting. Use liquidity for liquid properties, investment, or easy resale across all published sale listings, independently of promotions. Keep this choice when refining that search.',
                    ],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10, 'default' => 6],
                ],
            ],
        ], [
            'type'        => 'function',
            'name'        => 'create_lead_request',
            'description' => 'Create a lead request in Aura Estate CRM when user wants to submit an application for a property',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'service_type' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'phone' => ['type' => 'string'],
                    'email' => ['type' => 'string'],
                    'comment' => ['type' => 'string'],
                    'property_id' => ['type' => 'integer'],
                    'property_url' => ['type' => 'string'],
                ],
                'required' => ['name', 'phone'],
            ],
        ], [
            'type'        => 'function',
            'name'        => 'escalate_to_support',
            'description' => 'Create or reuse a live support conversation for a signed-in user and hand off the request to managers/operators.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'summary' => ['type' => 'string'],
                ],
            ],
        ]];

        // Responses normalizes omitted strictness into required fields. Explicit
        // nullable filters let the model express absence without fabricated bounds.
        $tools[0]['strict'] = true;
        $tools[0]['parameters']['additionalProperties'] = false;
        $tools[0]['parameters']['required'] = array_keys($tools[0]['parameters']['properties']);
        foreach ($tools[0]['parameters']['properties'] as &$parameter) {
            $parameter['type'] = [$parameter['type'], 'null'];
            if (isset($parameter['enum'])) {
                $parameter['enum'][] = null;
            }
        }
        unset($parameter);

        // === 1) Первый проход: модель решает, вызывать ли tool ===
        $res1 = $this->openai([
            'model'       => config('services.openai.model', 'gpt-5-mini'),
            'input'       => $messages,
            'tools'       => $tools,
            'tool_choice' => 'auto',
            'store'       => false,
            'reasoning'   => ['effort' => 'low'],
        ]);

        if (!empty($res1['error'])) {
            $msg = "Сервис ИИ сейчас недоступен. Попробуйте позже, пожалуйста.";
            $this->storeMessage($session->id, 'assistant', $msg);
            return [
                'session_id' => $session->session_uuid,
                'answer'     => $msg,
                'items'      => [],
                'locale'     => $locale,
            ];
        }

        $toolCalls     = $this->extractToolCalls($res1);
        $assistantText = $this->extractAssistantText($res1);

        if (!empty($toolCalls)) {
            $call = $toolCalls[0];

            if (($call['name'] ?? '') === 'search_properties') {
                $args  = json_decode($call['arguments'] ?? '{}', true) ?: [];
                $previousSearch = ChatMessage::where('chat_session_id', $session->id)
                    ->where('role', 'tool')->where('tool_name', 'search_properties')
                    ->latest('id')->first();
                $args = app(PropertySearchFilters::class)->forMessage($args, $userMessage, $previousSearch?->tool_args ?? []);
                $userMessages = [
                    ...$history->where('role', 'user')->pluck('content')->filter()->all(),
                    $userMessage,
                ];
                $args = app(ApartmentSearchIntent::class)->apply($args, $userMessages);
                $args = app(RepairSearchIntent::class)->apply($args, $userMessages);

                // === NORMALIZE FILTERS FOR PropertyRepository ===
                // price range
                if (array_key_exists('priceFrom', $args)) {
                    $args['price_min'] = is_numeric($args['priceFrom']) ? (float)$args['priceFrom'] : null;
                }
                if (array_key_exists('priceTo', $args)) {
                    $args['price_max'] = is_numeric($args['priceTo']) ? (float)$args['priceTo'] : null;
                }
                // rooms range: поддержка "1-2 комнатные"
                if (isset($args['roomsFrom'])) {
                    $args['rooms_min'] = (int)$args['roomsFrom'];
                }
                if (isset($args['roomsTo'])) {
                    $args['rooms_max'] = (int)$args['roomsTo'];
                }

                // --- Normalize districts to strict DB values (safety net)
                if (!empty($args['districts']) && is_array($args['districts'])) {
                    $allowedDistricts = ['Сино', 'И Сомони', 'Шохмансур', 'Фирдавси'];

                    $normalized = [];
                    foreach ($args['districts'] as $input) {
                        $inputLower = mb_strtolower($input, 'UTF-8');
                        foreach ($allowedDistricts as $allowed) {
                            if (mb_strtolower($allowed, 'UTF-8') === $inputLower) {
                                $normalized[] = $allowed;
                                continue 2;
                            }
                        }
                    }

                    if (!empty($normalized)) {
                        $args['districts'] = array_values(array_unique($normalized));
                    }
                }

                $found = $this->props->search($args);

                // логируем tool-вызов
                $this->storeMessage($session->id, 'tool', null, [
                    'tool_name' => 'search_properties',
                    'tool_args' => $args,
                    'items'     => $found,
                ]);

                // Готовим "текстовую" вставку результатов для модели (без tool_outputs)
                $resultsEnvelope = [
                    'args'    => $args,
                    'results' => $found,
                    'total'   => count($found),
                ];

                // Добавляем в диалог сообщение для модели (assistant),
                // чтобы она на основе этих данных дала короткий ответ пользователю.
                $messages[] = [
                    'role'    => 'assistant',
                    'content' =>
                        "Here are the search results in JSON format. ".
                        "Use them to answer the user concisely in the user's language. ".
                        "Use only the returned listings and preserve their order. ".
                        "Repair condition, renovation permission, and area are separate database facts. Never infer them from photos or substitute listings that do not match. If results are empty, say no exact matches were found and offer to change a filter. ".
                        "For sort_by=liquidity, these are candidates from all published sale listings with a recent, sufficiently reliable market estimate, not a promise of resale. ".
                        "If liquidity results are empty, say no currently assessed candidates match the filters (rental estimates are unavailable); offer to adjust one filter. ".
                        "For other empty searches, politely ask a clarifying question.\n".
                        json_encode($resultsEnvelope, JSON_UNESCAPED_UNICODE),
                ];

                // Второй вызов: просто передаём обновлённый input (без tool_outputs и без role: tool)
                $res2 = $this->openai([
                    'model' => config('services.openai.model', 'gpt-5-mini'),
                    'input' => $messages,
                    'store' => false,
                ]);

                $assistantText = $this->extractAssistantText($res2);

                $this->storeMessage($session->id, 'assistant', $assistantText, ['items' => $found]);

                $session->update([
                    'last_user_message_at'      => now(),
                    'last_assistant_message_at' => now(),
                ]);

                return [
                    'session_id' => $session->session_uuid,
                    'answer'     => $assistantText ?? '',
                    'items'      => $found,
                    'locale'     => $locale,
                ];
            }

            if (($call['name'] ?? '') === 'create_lead_request') {
                $args = json_decode($call['arguments'] ?? '{}', true) ?: [];

                $leadResult = $this->createLeadRequest($args, $userMessage, $context, hash('sha256', $session->session_uuid.':'.($call['call_id'] ?? \Illuminate\Support\Str::uuid())));

                $this->storeMessage($session->id, 'tool', null, [
                    'tool_name' => 'create_lead_request',
                    'tool_args' => $args,
                    'items'     => $leadResult,
                ]);

                // Receipt wording must reflect the database result, not a second model response.
                $assistantText = match ($locale) {
                    'en' => $leadResult['ok'] ? 'Your request has been accepted by Aura.' : 'Your request was not accepted. Please check your name and phone number and try again.',
                    'tg' => $leadResult['ok'] ? 'Дархости шумо дар Aura қабул шуд.' : 'Дархост қабул нашуд. Ном ва рақами телефонро санҷида, дубора кӯшиш кунед.',
                    default => $leadResult['ok'] ? 'Заявка принята в Aura.' : 'Заявка не принята. Проверьте имя и телефон и повторите отправку.',
                };

                $this->storeMessage($session->id, 'assistant', $assistantText, ['items' => []]);

                $session->update([
                    'last_user_message_at'      => now(),
                    'last_assistant_message_at' => now(),
                ]);

                return [
                    'session_id' => $session->session_uuid,
                    'answer'     => $assistantText ?? '',
                    'items'      => [],
                    'locale'     => $locale,
                ];
            }

            if (($call['name'] ?? '') === 'escalate_to_support') {
                $args = json_decode($call['arguments'] ?? '{}', true) ?: [];

                $supportResult = $this->escalateToSupport(
                    $session,
                    $userId,
                    trim((string) ($args['summary'] ?? $userMessage))
                );

                $this->storeMessage($session->id, 'tool', null, [
                    'tool_name' => 'escalate_to_support',
                    'tool_args' => $args,
                    'items' => $supportResult,
                ]);

                $messages[] = [
                    'role' => 'assistant',
                    'content' =>
                        "Here is the support escalation result in JSON format. ".
                        "Explain the result concisely in the user's language.\n".
                        json_encode($supportResult, JSON_UNESCAPED_UNICODE),
                ];

                $res2 = $this->openai([
                    'model' => config('services.openai.model', 'gpt-5-mini'),
                    'input' => $messages,
                    'store' => false,
                ]);

                $assistantText = $this->extractAssistantText($res2);

                $this->storeMessage($session->id, 'assistant', $assistantText, ['items' => []]);

                $session->update([
                    'last_user_message_at' => now(),
                    'last_assistant_message_at' => now(),
                ]);

                return [
                    'session_id' => $session->session_uuid,
                    'answer' => $assistantText ?? '',
                    'items' => [],
                    'locale' => $locale,
                    'support' => $supportResult,
                ];
            }
        }

        // === 3) Tool не понадобился — просто логируем ответ ассистента ===
        $this->storeMessage($session->id, 'assistant', $assistantText ?? '');

        $session->update([
            'last_user_message_at'      => now(),
            'last_assistant_message_at' => now(),
        ]);

        return [
            'session_id' => $session->session_uuid,
            'answer'     => $assistantText ?? '',
            'items'      => [],
            'locale'     => $locale,
        ];
    }

    private function createLeadRequest(array $args, string $userMessage, array $context, string $requestKey): array
    {
        try {
            $result = $this->leadIntake->accept([
                'service_type' => $args['service_type'] ?? 'Подбор недвижимости',
                'name' => $args['name'] ?? '',
                'phone' => $args['phone'] ?? '',
                'email' => $args['email'] ?? null,
                'comment' => $args['comment'] ?? null,
                'source' => 'aura-chat-assistant',
                'idempotency_key' => $requestKey,
                'context' => array_merge($context, [
                    'property_id' => $args['property_id'] ?? null,
                    'user_message' => $userMessage,
                ]),
            ]);

            return ['ok' => true, 'lead_id' => $result['lead_id'], 'request_id' => $result['request_id']];
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return ['ok' => false, 'error' => 'validation_failed', 'errors' => $exception->errors()];
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'request_not_accepted'];
        }
    }

    private function escalateToSupport(ChatSession $session, ?int $userId, string $summary): array
    {
        if (! $userId) {
            return [
                'ok' => false,
                'error' => 'authentication_required',
            ];
        }

        $user = \App\Models\User::query()->find($userId);

        if (! $user) {
            return [
                'ok' => false,
                'error' => 'user_not_found',
            ];
        }

        $thread = $this->support->createOrGetSupportConversation(
            $user,
            $session,
            $user,
            $summary,
            [
                'source' => 'ai_chat',
            ]
        );

        return [
            'ok' => true,
            'support_thread_id' => $thread->id,
            'conversation_id' => $thread->conversation_id,
            'status' => $thread->status,
        ];
    }

    private function getOrCreateSession(?string $sessionUuid, ?int $userId, string $locale): ChatSession
    {
        if ($sessionUuid) {
            $s = ChatSession::where('session_uuid', $sessionUuid)->first();
            if ($s) {
                \App\Support\ChatSessionAccess::ensureVisible($userId ? \App\Models\User::find($userId) : null, $s);
                return $s;
            }
        }

        return ChatSession::create([
            'session_uuid' => $sessionUuid ?: null,
            'user_id'      => $userId,
            'language'     => $locale,
            'meta'         => ['ua' => request()->userAgent()],
        ]);
    }

    private function storeMessage(int $sessionId, string $role, ?string $content, array $extra = []): ChatMessage
    {
        return ChatMessage::create([
            'chat_session_id'   => $sessionId,
            'role'              => $role,
            'content'           => $content,
            'tool_name'         => $extra['tool_name'] ?? null,
            'tool_args'         => $extra['tool_args'] ?? null,
            'items'             => $extra['items'] ?? null,
            'prompt_tokens'     => $extra['prompt_tokens'] ?? null,
            'completion_tokens' => $extra['completion_tokens'] ?? null,
        ]);
    }

    private function openai(array $payload): array
    {
        try {
            $base = config('services.openai.base_url', 'https://api.openai.com');
            $url  = rtrim($base, '/') . '/v1/responses';

            $relayKey = config('services.openai.relay_shared_key');
            $openaiApiKey = config('services.openai.api_key');

            $requestHeaders = [];
            $safeHeaders = [];

            if (!empty($relayKey)) {
                $requestHeaders['X-Relay-Key'] = $relayKey;
                $safeHeaders['X-Relay-Key'] = '***set***';
            } elseif (!empty($openaiApiKey)) {
                $requestHeaders['Authorization'] = 'Bearer '.$openaiApiKey;
                $safeHeaders['Authorization'] = 'Bearer ***set***';
            } else {
                \Log::error('[OpenAI][CONFIG]', ['code' => 'credentials_missing']);

                return [
                    'error' => ['status' => 0, 'message' => 'Chat provider credentials are not configured'],
                    'raw' => null,
                ];
            }

            \Log::info('[OpenAI][REQ]', [
                'host' => parse_url($url, PHP_URL_HOST),
                'headers' => $safeHeaders,
                'model' => $payload['model'] ?? null,
            ]);

            $start = microtime(true);

            $resp = Http::withHeaders($requestHeaders)
                ->baseUrl($base)       // важно: без /v1
                ->withoutRedirecting()
                ->withOptions(['verify' => $relayKey ? (config('services.openai.relay_certificate') ?: true) : true])
                ->timeout(60)
                ->post('/v1/responses', $payload);

            $ms = (int) ((microtime(true) - $start) * 1000);

            $status   = $resp->status();
            $body     = $resp->body();

            // урежем тело, чтобы не превращать лог в простыню
            $bodyPreview = mb_substr($body ?? '', 0, 3000);

            \Log::info('[OpenAI][RESP]', [
                'status'  => $status,
                'ms'      => $ms,
            ]);

            if ($status < 200 || $status >= 300) {
                return [
                    'error' => [
                        'status'  => $status,
                        'message' => optional(json_decode($body, true))['error']['message'] ?? 'Unknown error',
                    ],
                    'raw' => $bodyPreview,
                ];
            }

            return json_decode($body, true) ?? ['raw' => $bodyPreview];

        } catch (\Throwable $e) {
            \Log::error('[OpenAI][EXCEPTION]', [
                'exception_type' => $e::class,
            ]);
            return [
                'error' => [
                    'status'  => 0,
                    'message' => 'Chat provider temporarily unavailable',
                ],
                'raw' => null,
            ];
        }
    }

    /**
     * Извлечь текст ассистента из структуры Responses API.
     * Пытаемся сначала взять короткий путь `output.text`, иначе парсим message/content.
     */
    private function extractAssistantText(array $res): ?string
    {
        // Короткий путь — иногда есть прямое поле
        if (!empty($res['output']['text']) && is_string($res['output']['text'])) {
            return $res['output']['text'];
        }

        // Универсальный путь — ищем message с output_text
        $output = $res['output'] ?? null;
        if (is_array($output)) {
            foreach ($output as $part) {
                if (($part['type'] ?? '') === 'message' && !empty($part['content'])) {
                    foreach ($part['content'] as $c) {
                        if (($c['type'] ?? '') === 'output_text' && isset($c['text'])) {
                            return $c['text'];
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Извлечь tool_calls из ответа Responses API.
     * Поддерживаем оба варианта расположения.
     */
    private function extractToolCalls(array $res): array
    {
        // Вариант A: некоторые модели кладут в output.tool_calls
        if (!empty($res['output']['tool_calls']) && is_array($res['output']['tool_calls'])) {
            return $res['output']['tool_calls'];
        }

        $calls = [];
        $output = $res['output'] ?? null;
        if (!is_array($output)) {
            return $calls;
        }

        foreach ($output as $part) {
            // Вариант B: новый формат — отдельные части с type: "function_call"
            if (($part['type'] ?? '') === 'function_call') {
                $calls[] = [
                    'id'        => $part['id']        ?? null,          // может отсутствовать
                    'call_id'   => $part['call_id']   ?? null,          // ВАЖНО: используем его
                    'name'      => $part['name']      ?? null,
                    'arguments' => $part['arguments'] ?? '{}',
                    'type'      => 'function',
                ];
                continue;
            }

            // Вариант C: старый формат — внутри message -> tool_calls
            if (($part['type'] ?? '') === 'message' && !empty($part['tool_calls'])) {
                foreach ($part['tool_calls'] as $tc) {
                    $calls[] = $tc;
                }
            }
        }

        return $calls;
    }

    private function normalizePhone(string $phone): string
    {
        return trim((string) preg_replace('/\s+/', '', $phone));
    }
}
