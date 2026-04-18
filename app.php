<?php
declare(strict_types=1);

const NLSQL_SESSION_DB = 'nlsql_db';
const NLSQL_SESSION_OPENAI = 'nlsql_openai';
const NLSQL_SESSION_LEGACY_THREAD = 'nlsql_thread';
const NLSQL_SESSION_THREADS = 'nlsql_threads';
const NLSQL_SESSION_CURRENT_THREAD = 'nlsql_current_thread';
const NLSQL_MAX_RESULT_ROWS = 200;
const NLSQL_MAX_CONTEXT_TURNS = 6;
const NLSQL_MAX_CHART_ROWS = 60;
const NLSQL_MAX_CHART_SERIES = 4;

function nlsql_start_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

function nlsql_json_response(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    );
    exit;
}

function nlsql_error_response(string $message, int $statusCode = 400, array $extra = []): void
{
    nlsql_json_response(array_merge(['ok' => false, 'error' => $message], $extra), $statusCode);
}

function nlsql_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    try {
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        nlsql_error_response('Request body must be valid JSON.', 400);
    }

    return is_array($data) ? $data : [];
}

function nlsql_status_payload(): array
{
    nlsql_migrate_legacy_thread_session();

    $db = $_SESSION[NLSQL_SESSION_DB] ?? null;
    $openai = $_SESSION[NLSQL_SESSION_OPENAI] ?? null;
    $threads = nlsql_get_session_threads();
    $currentThreadId = nlsql_get_current_thread_id($threads);
    $currentThread = $currentThreadId !== null ? ($threads[$currentThreadId] ?? null) : null;
    $currentThreadUsage = is_array($currentThread) ? nlsql_get_thread_openai_usage($currentThread) : nlsql_empty_openai_usage_summary();
    $overallUsage = nlsql_aggregate_all_threads_openai_usage($threads);

    return [
        'ok' => true,
        'connected' => is_array($db),
        'connection' => is_array($db) ? [
            'driver' => $db['driver'],
            'display_name' => $db['display_name'],
            'schema_stats' => $db['schema_stats'],
            'connected_at' => $db['connected_at'],
            'model' => $openai['model'] ?? null,
            'supports_driver' => $db['supports_driver'],
        ] : null,
        'thread' => is_array($currentThread['messages'] ?? null) ? array_values($currentThread['messages']) : [],
        'threads' => nlsql_thread_list_payload($threads, $currentThreadId),
        'current_thread_id' => $currentThreadId,
        'usage_totals' => [
            'current_thread' => $currentThreadUsage,
            'overall' => $overallUsage,
        ],
        'available_pdo_drivers' => PDO::getAvailableDrivers(),
        'supported_drivers' => ['mysql', 'sqlite', 'pgsql', 'sqlsrv'],
    ];
}

function nlsql_handle_connect(array $input): array
{
    nlsql_migrate_legacy_thread_session();

    $driver = strtolower(trim((string) ($input['driver'] ?? 'mysql')));
    $openAiKey = trim((string) ($input['openai_key'] ?? ''));
    $model = trim((string) ($input['model'] ?? 'gpt-5.4-mini'));

    if ($openAiKey === '') {
        throw new RuntimeException('OpenAI API key is required.');
    }

    if ($model === '') {
        $model = 'gpt-5.4-mini';
    }

    $connection = nlsql_build_connection_details($driver, $input);
    $pdo = nlsql_create_pdo($connection['dsn'], $connection['username'], $connection['password']);
    $schema = nlsql_introspect_schema($pdo, $connection['driver'], $connection['database_name']);
    $schemaPrompt = nlsql_build_schema_prompt($schema, $connection['driver'], $connection['display_name']);

    $_SESSION[NLSQL_SESSION_DB] = [
        'driver' => $connection['driver'],
        'dsn' => $connection['dsn'],
        'username' => $connection['username'],
        'password' => $connection['password'],
        'display_name' => $connection['display_name'],
        'database_name' => $connection['database_name'],
        'supports_driver' => $connection['supports_driver'],
        'schema' => $schema,
        'schema_prompt' => $schemaPrompt,
        'schema_stats' => [
            'table_count' => count($schema['tables']),
            'column_count' => $schema['column_count'],
        ],
        'connected_at' => gmdate(DATE_ATOM),
    ];

    $_SESSION[NLSQL_SESSION_OPENAI] = [
        'api_key' => $openAiKey,
        'model' => $model,
    ];

    [$threads, $currentThreadId] = nlsql_initialize_thread_store();
    $_SESSION[NLSQL_SESSION_THREADS] = $threads;
    $_SESSION[NLSQL_SESSION_CURRENT_THREAD] = $currentThreadId;
    unset($_SESSION[NLSQL_SESSION_LEGACY_THREAD]);

    return nlsql_status_payload();
}

function nlsql_handle_disconnect(): array
{
    unset(
        $_SESSION[NLSQL_SESSION_DB],
        $_SESSION[NLSQL_SESSION_OPENAI],
        $_SESSION[NLSQL_SESSION_LEGACY_THREAD],
        $_SESSION[NLSQL_SESSION_THREADS],
        $_SESSION[NLSQL_SESSION_CURRENT_THREAD]
    );
    return nlsql_status_payload();
}

function nlsql_handle_clear_chat(): array
{
    nlsql_migrate_legacy_thread_session();
    $threads = nlsql_get_session_threads();
    $currentThreadId = nlsql_get_current_thread_id($threads);
    if ($currentThreadId === null || !isset($threads[$currentThreadId])) {
        throw new RuntimeException('No active thread to clear.');
    }

    $threads[$currentThreadId]['messages'] = [];
    $threads[$currentThreadId]['updated_at'] = gmdate(DATE_ATOM);
    $_SESSION[NLSQL_SESSION_THREADS] = $threads;

    return nlsql_status_payload();
}

function nlsql_handle_create_thread(): array
{
    nlsql_migrate_legacy_thread_session();
    nlsql_require_connection_state();

    $threads = nlsql_get_session_threads();
    $thread = nlsql_create_thread_record(nlsql_next_thread_title($threads));
    $threads[$thread['id']] = $thread;

    $_SESSION[NLSQL_SESSION_THREADS] = $threads;
    $_SESSION[NLSQL_SESSION_CURRENT_THREAD] = $thread['id'];

    return nlsql_status_payload();
}

function nlsql_handle_switch_thread(array $input): array
{
    nlsql_migrate_legacy_thread_session();
    nlsql_require_connection_state();

    $threadId = trim((string) ($input['thread_id'] ?? ''));
    if ($threadId === '') {
        throw new RuntimeException('Thread id is required.');
    }

    $threads = nlsql_get_session_threads();
    if (!isset($threads[$threadId])) {
        throw new RuntimeException('The requested thread does not exist.');
    }

    $_SESSION[NLSQL_SESSION_CURRENT_THREAD] = $threadId;
    return nlsql_status_payload();
}

function nlsql_handle_chat(array $input): array
{
    nlsql_migrate_legacy_thread_session();

    $message = trim((string) ($input['message'] ?? ''));
    if ($message === '') {
        throw new RuntimeException('Message cannot be empty.');
    }

    $db = $_SESSION[NLSQL_SESSION_DB] ?? null;
    $openai = $_SESSION[NLSQL_SESSION_OPENAI] ?? null;

    if (!is_array($db) || !is_array($openai)) {
        throw new RuntimeException('Connect to a database and save an OpenAI key first.');
    }

    $threads = nlsql_get_session_threads();
    if ($threads === []) {
        [$threads, $currentThreadId] = nlsql_initialize_thread_store();
        $_SESSION[NLSQL_SESSION_THREADS] = $threads;
        $_SESSION[NLSQL_SESSION_CURRENT_THREAD] = $currentThreadId;
    }

    $currentThreadId = nlsql_get_current_thread_id($threads);
    if ($currentThreadId === null || !isset($threads[$currentThreadId])) {
        throw new RuntimeException('No active chat thread is selected.');
    }

    $threadRecord = $threads[$currentThreadId];
    $thread = is_array($threadRecord['messages'] ?? null) ? $threadRecord['messages'] : [];
    $existingThreadUsage = nlsql_get_thread_openai_usage($threadRecord);
    $isFirstMessageInThread = $thread === [];

    $plan = nlsql_request_sql_plan(
        $openai['api_key'],
        $openai['model'],
        $db,
        $message,
        $thread
    );
    $turnOpenAiUsage = nlsql_normalize_openai_usage_summary($plan['openai_usage'] ?? []);

    $turn = [
        'id' => 'turn_' . bin2hex(random_bytes(6)),
        'created_at' => gmdate(DATE_ATOM),
        'user_message' => $message,
        'assistant_message' => '',
        'action' => $plan['action'],
        'sql' => null,
        'result' => null,
        'meta' => [
            'model' => $openai['model'],
            'confidence' => $plan['confidence'],
            'repaired' => false,
            'openai' => $turnOpenAiUsage,
        ],
    ];

    if ($plan['action'] === 'answer_only' || $plan['action'] === 'needs_clarification') {
        $turn['assistant_message'] = nlsql_clean_text($plan['assistant_message']);
        $thread[] = $turn;
        $threadRecord['messages'] = nlsql_trim_thread($thread);
        $threadRecord['updated_at'] = gmdate(DATE_ATOM);
        $threadRecord['openai_usage_totals'] = nlsql_merge_openai_usage_summary($existingThreadUsage, $turnOpenAiUsage);
        if ($isFirstMessageInThread) {
            $threadRecord['title'] = nlsql_suggest_thread_title($message);
        }
        $threads[$currentThreadId] = $threadRecord;
        $_SESSION[NLSQL_SESSION_THREADS] = $threads;

        return array_merge(nlsql_status_payload(), ['turn' => $turn]);
    }

    $sql = nlsql_normalize_sql($plan['sql']);
    nlsql_assert_read_only_sql($sql);

    try {
        $queryResult = nlsql_execute_sql($db, $sql);
    } catch (Throwable $exception) {
        $repairPlan = nlsql_request_sql_plan(
            $openai['api_key'],
            $openai['model'],
            $db,
            $message,
            $thread,
            [
                'sql' => $sql,
                'error' => $exception->getMessage(),
            ]
        );
        $turnOpenAiUsage = nlsql_merge_openai_usage_summary(
            $turnOpenAiUsage,
            nlsql_normalize_openai_usage_summary($repairPlan['openai_usage'] ?? [])
        );
        $turn['meta']['openai'] = $turnOpenAiUsage;

        if (($repairPlan['action'] ?? '') !== 'query') {
            $turn['action'] = 'needs_clarification';
            $turn['assistant_message'] = nlsql_clean_text(
                $repairPlan['assistant_message'] ?: 'I could not repair the SQL automatically. Please rephrase the request.'
            );
            $thread[] = $turn;
            $threadRecord['messages'] = nlsql_trim_thread($thread);
            $threadRecord['updated_at'] = gmdate(DATE_ATOM);
            $threadRecord['openai_usage_totals'] = nlsql_merge_openai_usage_summary($existingThreadUsage, $turnOpenAiUsage);
            if ($isFirstMessageInThread) {
                $threadRecord['title'] = nlsql_suggest_thread_title($message);
            }
            $threads[$currentThreadId] = $threadRecord;
            $_SESSION[NLSQL_SESSION_THREADS] = $threads;

            return array_merge(nlsql_status_payload(), ['turn' => $turn]);
        }

        $sql = nlsql_normalize_sql($repairPlan['sql']);
        nlsql_assert_read_only_sql($sql);
        $queryResult = nlsql_execute_sql($db, $sql);
        $plan = $repairPlan;
        $turn['meta']['repaired'] = true;
    }

    $chartDecision = nlsql_maybe_build_chart_payload(
        $openai['api_key'],
        $openai['model'],
        $message,
        $sql,
        $queryResult['result_payload']
    );
    $turnOpenAiUsage = nlsql_merge_openai_usage_summary($turnOpenAiUsage, $chartDecision['openai_usage']);
    $turn['meta']['openai'] = $turnOpenAiUsage;
    if (is_array($chartDecision['chart'])) {
        $queryResult['result_payload']['chart'] = $chartDecision['chart'];
    }

    $turn['assistant_message'] = nlsql_merge_result_summary(
        $plan['assistant_message'],
        $queryResult['summary_for_user']
    );
    $turn['sql'] = $sql;
    $turn['result'] = $queryResult['result_payload'];

    $thread[] = $turn;
    $threadRecord['messages'] = nlsql_trim_thread($thread);
    $threadRecord['updated_at'] = gmdate(DATE_ATOM);
    $threadRecord['openai_usage_totals'] = nlsql_merge_openai_usage_summary($existingThreadUsage, $turnOpenAiUsage);
    if ($isFirstMessageInThread) {
        $threadRecord['title'] = nlsql_suggest_thread_title($message);
    }
    $threads[$currentThreadId] = $threadRecord;
    $_SESSION[NLSQL_SESSION_THREADS] = $threads;

    return array_merge(nlsql_status_payload(), ['turn' => $turn]);
}

function nlsql_require_connection_state(): void
{
    if (!is_array($_SESSION[NLSQL_SESSION_DB] ?? null) || !is_array($_SESSION[NLSQL_SESSION_OPENAI] ?? null)) {
        throw new RuntimeException('Connect to a database first.');
    }
}

function nlsql_migrate_legacy_thread_session(): void
{
    if (isset($_SESSION[NLSQL_SESSION_THREADS])) {
        return;
    }

    $legacyThread = $_SESSION[NLSQL_SESSION_LEGACY_THREAD] ?? null;
    if (!is_array($legacyThread)) {
        return;
    }

    $thread = nlsql_create_thread_record('New thread');
    $thread['messages'] = array_values($legacyThread);
    if ($thread['messages'] !== []) {
        $thread['title'] = nlsql_suggest_thread_title((string) ($thread['messages'][0]['user_message'] ?? 'New thread'));
        $thread['updated_at'] = (string) (($thread['messages'][count($thread['messages']) - 1]['created_at'] ?? gmdate(DATE_ATOM)));
    }
    $thread['openai_usage_totals'] = nlsql_aggregate_messages_openai_usage($thread['messages']);

    $_SESSION[NLSQL_SESSION_THREADS] = [$thread['id'] => $thread];
    $_SESSION[NLSQL_SESSION_CURRENT_THREAD] = $thread['id'];
    unset($_SESSION[NLSQL_SESSION_LEGACY_THREAD]);
}

function nlsql_initialize_thread_store(): array
{
    $thread = nlsql_create_thread_record('New thread');
    return [
        [$thread['id'] => $thread],
        $thread['id'],
    ];
}

function nlsql_get_session_threads(): array
{
    $threads = $_SESSION[NLSQL_SESSION_THREADS] ?? [];
    return is_array($threads) ? $threads : [];
}

function nlsql_get_current_thread_id(array $threads): ?string
{
    $currentThreadId = $_SESSION[NLSQL_SESSION_CURRENT_THREAD] ?? null;
    if (is_string($currentThreadId) && isset($threads[$currentThreadId])) {
        return $currentThreadId;
    }

    foreach ($threads as $threadId => $thread) {
        if (is_string($threadId)) {
            $_SESSION[NLSQL_SESSION_CURRENT_THREAD] = $threadId;
            return $threadId;
        }
    }

    return null;
}

function nlsql_create_thread_record(string $title): array
{
    $timestamp = gmdate(DATE_ATOM);

    return [
        'id' => 'thread_' . bin2hex(random_bytes(6)),
        'title' => $title,
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
        'messages' => [],
        'openai_usage_totals' => nlsql_empty_openai_usage_summary(),
    ];
}

function nlsql_next_thread_title(array $threads): string
{
    $count = count($threads) + 1;
    return $count === 1 ? 'New thread' : 'New thread ' . $count;
}

function nlsql_suggest_thread_title(string $message): string
{
    $clean = trim(preg_replace('/\s+/', ' ', $message) ?? $message);
    if ($clean === '') {
        return 'New thread';
    }

    if (mb_strlen($clean) > 48) {
        return rtrim(mb_substr($clean, 0, 45)) . '...';
    }

    return $clean;
}

function nlsql_thread_list_payload(array $threads, ?string $currentThreadId): array
{
    $list = array_values($threads);

    usort($list, static function (array $left, array $right): int {
        return strcmp((string) ($right['updated_at'] ?? ''), (string) ($left['updated_at'] ?? ''));
    });

    return array_map(
        static function (array $thread) use ($currentThreadId): array {
            $messages = is_array($thread['messages'] ?? null) ? $thread['messages'] : [];
            $lastTurn = $messages !== [] ? $messages[count($messages) - 1] : null;
            $openAiUsage = nlsql_get_thread_openai_usage($thread);

            return [
                'id' => (string) $thread['id'],
                'title' => (string) ($thread['title'] ?? 'New thread'),
                'created_at' => (string) ($thread['created_at'] ?? ''),
                'updated_at' => (string) ($thread['updated_at'] ?? ''),
                'turn_count' => count($messages),
                'last_message' => is_array($lastTurn) ? (string) ($lastTurn['user_message'] ?? '') : '',
                'openai_usage' => $openAiUsage,
                'is_current' => (string) $thread['id'] === (string) $currentThreadId,
            ];
        },
        $list
    );
}

function nlsql_empty_openai_usage_summary(): array
{
    return [
        'request_count' => 0,
        'input_tokens' => 0,
        'cached_input_tokens' => 0,
        'billable_input_tokens' => 0,
        'output_tokens' => 0,
        'total_tokens' => 0,
        'estimated_cost_usd' => 0.0,
        'pricing_known_calls' => 0,
        'pricing_unknown_calls' => 0,
    ];
}

function nlsql_normalize_openai_usage_summary(array $summary): array
{
    $base = nlsql_empty_openai_usage_summary();

    $base['request_count'] = max(0, (int) ($summary['request_count'] ?? 0));
    $base['input_tokens'] = max(0, (int) ($summary['input_tokens'] ?? 0));
    $base['cached_input_tokens'] = max(0, (int) ($summary['cached_input_tokens'] ?? 0));
    $base['billable_input_tokens'] = max(0, (int) ($summary['billable_input_tokens'] ?? ($base['input_tokens'] - $base['cached_input_tokens'])));
    $base['output_tokens'] = max(0, (int) ($summary['output_tokens'] ?? 0));
    $base['total_tokens'] = max(0, (int) ($summary['total_tokens'] ?? ($base['input_tokens'] + $base['output_tokens'])));
    $base['estimated_cost_usd'] = max(0, (float) ($summary['estimated_cost_usd'] ?? 0.0));
    $base['pricing_known_calls'] = max(0, (int) ($summary['pricing_known_calls'] ?? 0));
    $base['pricing_unknown_calls'] = max(0, (int) ($summary['pricing_unknown_calls'] ?? 0));
    $base['pricing_complete'] = $base['pricing_unknown_calls'] === 0;

    return $base;
}

function nlsql_merge_openai_usage_summary(array $left, array $right): array
{
    $left = nlsql_normalize_openai_usage_summary($left);
    $right = nlsql_normalize_openai_usage_summary($right);

    return nlsql_normalize_openai_usage_summary([
        'request_count' => $left['request_count'] + $right['request_count'],
        'input_tokens' => $left['input_tokens'] + $right['input_tokens'],
        'cached_input_tokens' => $left['cached_input_tokens'] + $right['cached_input_tokens'],
        'billable_input_tokens' => $left['billable_input_tokens'] + $right['billable_input_tokens'],
        'output_tokens' => $left['output_tokens'] + $right['output_tokens'],
        'total_tokens' => $left['total_tokens'] + $right['total_tokens'],
        'estimated_cost_usd' => $left['estimated_cost_usd'] + $right['estimated_cost_usd'],
        'pricing_known_calls' => $left['pricing_known_calls'] + $right['pricing_known_calls'],
        'pricing_unknown_calls' => $left['pricing_unknown_calls'] + $right['pricing_unknown_calls'],
    ]);
}

function nlsql_extract_turn_openai_usage(array $turn): array
{
    $summary = $turn['meta']['openai'] ?? null;
    return is_array($summary) ? nlsql_normalize_openai_usage_summary($summary) : nlsql_empty_openai_usage_summary();
}

function nlsql_aggregate_messages_openai_usage(array $messages): array
{
    $totals = nlsql_empty_openai_usage_summary();

    foreach ($messages as $turn) {
        if (!is_array($turn)) {
            continue;
        }

        $totals = nlsql_merge_openai_usage_summary($totals, nlsql_extract_turn_openai_usage($turn));
    }

    return $totals;
}

function nlsql_get_thread_openai_usage(array $thread): array
{
    $stored = $thread['openai_usage_totals'] ?? null;
    if (is_array($stored)) {
        return nlsql_normalize_openai_usage_summary($stored);
    }

    $messages = is_array($thread['messages'] ?? null) ? $thread['messages'] : [];
    return nlsql_aggregate_messages_openai_usage($messages);
}

function nlsql_aggregate_all_threads_openai_usage(array $threads): array
{
    $totals = nlsql_empty_openai_usage_summary();

    foreach ($threads as $thread) {
        if (!is_array($thread)) {
            continue;
        }

        $totals = nlsql_merge_openai_usage_summary($totals, nlsql_get_thread_openai_usage($thread));
    }

    return $totals;
}

function nlsql_build_openai_usage_from_response(array $response, string $requestedModel): array
{
    $usage = $response['usage'] ?? null;
    $hasUsage = is_array($usage);
    $inputTokens = $hasUsage ? max(0, (int) ($usage['input_tokens'] ?? 0)) : 0;
    $cachedInputTokens = $hasUsage ? max(0, (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0)) : 0;
    if ($cachedInputTokens > $inputTokens) {
        $cachedInputTokens = $inputTokens;
    }

    $billableInputTokens = max(0, $inputTokens - $cachedInputTokens);
    $outputTokens = $hasUsage ? max(0, (int) ($usage['output_tokens'] ?? 0)) : 0;
    $totalTokens = $hasUsage ? max(0, (int) ($usage['total_tokens'] ?? ($inputTokens + $outputTokens))) : 0;
    $model = strtolower(trim((string) ($response['model'] ?? $requestedModel)));
    $pricing = nlsql_lookup_model_pricing($model);
    $pricingKnown = false;
    $estimatedCost = 0.0;

    if ($hasUsage && is_array($pricing)) {
        $cachedRate = $pricing['cached_input'] ?? null;
        if ($cachedInputTokens === 0 || $cachedRate !== null) {
            $estimatedCost =
                ($billableInputTokens / 1000000) * (float) $pricing['input'] +
                ($cachedInputTokens / 1000000) * (float) ($cachedRate ?? 0.0) +
                ($outputTokens / 1000000) * (float) $pricing['output'];
            $pricingKnown = true;
        }
    }

    return nlsql_normalize_openai_usage_summary([
        'request_count' => 1,
        'input_tokens' => $inputTokens,
        'cached_input_tokens' => $cachedInputTokens,
        'billable_input_tokens' => $billableInputTokens,
        'output_tokens' => $outputTokens,
        'total_tokens' => $totalTokens,
        'estimated_cost_usd' => $estimatedCost,
        'pricing_known_calls' => $pricingKnown ? 1 : 0,
        'pricing_unknown_calls' => $pricingKnown ? 0 : 1,
    ]);
}

function nlsql_lookup_model_pricing(string $model): ?array
{
    $pricing = [
        'gpt-5.4' => ['input' => 2.50, 'cached_input' => 0.25, 'output' => 15.00],
        'gpt-5.4-mini' => ['input' => 0.75, 'cached_input' => 0.075, 'output' => 4.50],
        'gpt-5.4-nano' => ['input' => 0.20, 'cached_input' => 0.02, 'output' => 1.25],
        'gpt-5' => ['input' => 1.25, 'cached_input' => 0.125, 'output' => 10.00],
        'gpt-5-mini' => ['input' => 0.25, 'cached_input' => 0.025, 'output' => 2.00],
        'gpt-5-nano' => ['input' => 0.05, 'cached_input' => 0.005, 'output' => 0.40],
        'gpt-5-pro' => ['input' => 15.00, 'cached_input' => null, 'output' => 120.00],
        'gpt-5.2' => ['input' => 1.75, 'cached_input' => 0.175, 'output' => 14.00],
        'gpt-5.1' => ['input' => 1.25, 'cached_input' => 0.125, 'output' => 10.00],
        'gpt-5.2-chat-latest' => ['input' => 1.75, 'cached_input' => 0.175, 'output' => 14.00],
        'gpt-5.1-chat-latest' => ['input' => 1.25, 'cached_input' => 0.125, 'output' => 10.00],
        'gpt-5-chat-latest' => ['input' => 1.25, 'cached_input' => 0.125, 'output' => 10.00],
        'gpt-5.2-codex' => ['input' => 1.75, 'cached_input' => 0.175, 'output' => 14.00],
        'gpt-5.1-codex-max' => ['input' => 1.25, 'cached_input' => 0.125, 'output' => 10.00],
        'gpt-5.1-codex' => ['input' => 1.25, 'cached_input' => 0.125, 'output' => 10.00],
        'gpt-5-codex' => ['input' => 1.25, 'cached_input' => 0.125, 'output' => 10.00],
        'gpt-5.2-pro' => ['input' => 21.00, 'cached_input' => null, 'output' => 168.00],
        'gpt-4.1' => ['input' => 2.00, 'cached_input' => 0.50, 'output' => 8.00],
        'gpt-4.1-mini' => ['input' => 0.40, 'cached_input' => 0.10, 'output' => 1.60],
        'gpt-4.1-nano' => ['input' => 0.10, 'cached_input' => 0.025, 'output' => 0.40],
        'gpt-4o' => ['input' => 2.50, 'cached_input' => 1.25, 'output' => 10.00],
        'gpt-4o-mini' => ['input' => 0.15, 'cached_input' => 0.075, 'output' => 0.60],
    ];

    $key = strtolower(trim($model));
    if ($key === '') {
        return null;
    }

    if (isset($pricing[$key])) {
        return $pricing[$key];
    }

    if (preg_match('/^(.+)-\d{4}-\d{2}-\d{2}$/', $key, $matches) === 1 && isset($pricing[$matches[1]])) {
        return $pricing[$matches[1]];
    }

    return null;
}

function nlsql_build_connection_details(string $driver, array $input): array
{
    $availableDrivers = PDO::getAvailableDrivers();
    $username = null;
    $password = null;
    $databaseName = '';
    $displayName = '';
    $dsn = '';
    $normalizedDriver = $driver;

    switch ($driver) {
        case 'mysql':
            $host = trim((string) ($input['host'] ?? '127.0.0.1'));
            $port = trim((string) ($input['port'] ?? '3306'));
            $database = trim((string) ($input['database'] ?? ''));
            $username = trim((string) ($input['username'] ?? ''));
            $password = (string) ($input['password'] ?? '');

            if ($database === '') {
                throw new RuntimeException('Database name is required for MySQL.');
            }
            if ($username === '') {
                throw new RuntimeException('Username is required for MySQL.');
            }

            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                $host !== '' ? $host : '127.0.0.1',
                $port !== '' ? $port : '3306',
                $database
            );
            $databaseName = $database;
            $displayName = sprintf('mysql://%s:%s/%s', $host !== '' ? $host : '127.0.0.1', $port !== '' ? $port : '3306', $database);
            break;

        case 'sqlite':
            $sqlitePath = trim((string) ($input['sqlite_path'] ?? ''));
            if ($sqlitePath === '') {
                throw new RuntimeException('SQLite file path is required.');
            }
            $dsn = 'sqlite:' . $sqlitePath;
            $databaseName = $sqlitePath;
            $displayName = 'sqlite://' . $sqlitePath;
            break;

        case 'pgsql':
            $host = trim((string) ($input['host'] ?? '127.0.0.1'));
            $port = trim((string) ($input['port'] ?? '5432'));
            $database = trim((string) ($input['database'] ?? ''));
            $username = trim((string) ($input['username'] ?? ''));
            $password = (string) ($input['password'] ?? '');

            if ($database === '' || $username === '') {
                throw new RuntimeException('Database name and username are required for PostgreSQL.');
            }

            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $host !== '' ? $host : '127.0.0.1',
                $port !== '' ? $port : '5432',
                $database
            );
            $databaseName = $database;
            $displayName = sprintf('pgsql://%s:%s/%s', $host !== '' ? $host : '127.0.0.1', $port !== '' ? $port : '5432', $database);
            break;

        case 'sqlsrv':
            $host = trim((string) ($input['host'] ?? '127.0.0.1'));
            $port = trim((string) ($input['port'] ?? '1433'));
            $database = trim((string) ($input['database'] ?? ''));
            $username = trim((string) ($input['username'] ?? ''));
            $password = (string) ($input['password'] ?? '');

            if ($database === '' || $username === '') {
                throw new RuntimeException('Database name and username are required for SQL Server.');
            }

            $server = $host !== '' ? $host : '127.0.0.1';
            if ($port !== '') {
                $server .= ',' . $port;
            }

            $dsn = sprintf('sqlsrv:Server=%s;Database=%s', $server, $database);
            $databaseName = $database;
            $displayName = sprintf('sqlsrv://%s/%s', $server, $database);
            break;

        default:
            throw new RuntimeException('Unsupported driver. Choose mysql, sqlite, pgsql, or sqlsrv.');
    }

    $supportsDriver = in_array($normalizedDriver, $availableDrivers, true);
    if (!$supportsDriver) {
        throw new RuntimeException(
            sprintf(
                'PDO driver "%s" is not enabled in this PHP build. Available drivers: %s.',
                $normalizedDriver,
                implode(', ', $availableDrivers)
            )
        );
    }

    return [
        'driver' => $normalizedDriver,
        'dsn' => $dsn,
        'username' => $username,
        'password' => $password,
        'database_name' => $databaseName,
        'display_name' => $displayName,
        'supports_driver' => $supportsDriver,
    ];
}

function nlsql_create_pdo(string $dsn, ?string $username, ?string $password): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    if (defined('PDO::ATTR_EMULATE_PREPARES')) {
        $options[PDO::ATTR_EMULATE_PREPARES] = false;
    }

    return new PDO($dsn, $username, $password, $options);
}

function nlsql_introspect_schema(PDO $pdo, string $driver, string $databaseName): array
{
    return match ($driver) {
        'mysql' => nlsql_introspect_mysql_schema($pdo),
        'sqlite' => nlsql_introspect_sqlite_schema($pdo, $databaseName),
        'pgsql' => nlsql_introspect_pgsql_schema($pdo),
        'sqlsrv' => nlsql_introspect_sqlsrv_schema($pdo),
        default => throw new RuntimeException('Schema introspection is not implemented for this driver.'),
    };
}

function nlsql_introspect_mysql_schema(PDO $pdo): array
{
    $sql = <<<'SQL'
SELECT
    t.TABLE_NAME,
    t.TABLE_TYPE,
    c.COLUMN_NAME,
    c.DATA_TYPE,
    c.COLUMN_TYPE,
    c.IS_NULLABLE,
    c.COLUMN_DEFAULT,
    c.COLUMN_KEY,
    c.EXTRA,
    c.ORDINAL_POSITION
FROM information_schema.TABLES t
INNER JOIN information_schema.COLUMNS c
    ON c.TABLE_SCHEMA = t.TABLE_SCHEMA
    AND c.TABLE_NAME = t.TABLE_NAME
WHERE t.TABLE_SCHEMA = DATABASE()
ORDER BY t.TABLE_NAME, c.ORDINAL_POSITION
SQL;

    $rows = $pdo->query($sql)->fetchAll();
    $foreignKeys = $pdo->query(<<<'SQL'
SELECT
    TABLE_NAME,
    COLUMN_NAME,
    REFERENCED_TABLE_NAME,
    REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
  AND REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY TABLE_NAME, COLUMN_NAME
SQL)->fetchAll();

    return nlsql_group_schema_rows($rows, $foreignKeys, 'MySQL');
}

function nlsql_introspect_pgsql_schema(PDO $pdo): array
{
    $sql = <<<'SQL'
SELECT
    t.table_schema AS TABLE_SCHEMA,
    t.table_name AS TABLE_NAME,
    t.table_type AS TABLE_TYPE,
    c.column_name AS COLUMN_NAME,
    c.data_type AS DATA_TYPE,
    COALESCE(c.udt_name, c.data_type) AS COLUMN_TYPE,
    c.is_nullable AS IS_NULLABLE,
    c.column_default AS COLUMN_DEFAULT,
    CASE
        WHEN tc.constraint_type = 'PRIMARY KEY' THEN 'PRI'
        ELSE ''
    END AS COLUMN_KEY,
    '' AS EXTRA,
    c.ordinal_position AS ORDINAL_POSITION
FROM information_schema.tables t
INNER JOIN information_schema.columns c
    ON c.table_schema = t.table_schema
    AND c.table_name = t.table_name
LEFT JOIN information_schema.key_column_usage kcu
    ON kcu.table_schema = c.table_schema
    AND kcu.table_name = c.table_name
    AND kcu.column_name = c.column_name
LEFT JOIN information_schema.table_constraints tc
    ON tc.constraint_name = kcu.constraint_name
    AND tc.table_schema = kcu.table_schema
    AND tc.table_name = kcu.table_name
WHERE t.table_schema NOT IN ('information_schema', 'pg_catalog')
  AND t.table_type IN ('BASE TABLE', 'VIEW')
ORDER BY t.table_schema, t.table_name, c.ordinal_position
SQL;

    $foreignKeys = $pdo->query(<<<'SQL'
SELECT
    tc.table_schema AS TABLE_SCHEMA,
    tc.table_name AS TABLE_NAME,
    kcu.column_name AS COLUMN_NAME,
    ccu.table_schema AS REFERENCED_TABLE_SCHEMA,
    ccu.table_name AS REFERENCED_TABLE_NAME,
    ccu.column_name AS REFERENCED_COLUMN_NAME
FROM information_schema.table_constraints tc
INNER JOIN information_schema.key_column_usage kcu
    ON tc.constraint_name = kcu.constraint_name
    AND tc.table_schema = kcu.table_schema
INNER JOIN information_schema.constraint_column_usage ccu
    ON ccu.constraint_name = tc.constraint_name
    AND ccu.table_schema = tc.table_schema
WHERE tc.constraint_type = 'FOREIGN KEY'
  AND tc.table_schema NOT IN ('information_schema', 'pg_catalog')
ORDER BY tc.table_schema, tc.table_name, kcu.column_name
SQL)->fetchAll();

    return nlsql_group_schema_rows($pdo->query($sql)->fetchAll(), $foreignKeys, 'PostgreSQL');
}

function nlsql_introspect_sqlsrv_schema(PDO $pdo): array
{
    $sql = <<<'SQL'
SELECT
    t.TABLE_SCHEMA,
    t.TABLE_NAME,
    t.TABLE_TYPE,
    c.COLUMN_NAME,
    c.DATA_TYPE,
    c.DATA_TYPE AS COLUMN_TYPE,
    c.IS_NULLABLE,
    c.COLUMN_DEFAULT,
    CASE
        WHEN k.COLUMN_NAME IS NOT NULL THEN 'PRI'
        ELSE ''
    END AS COLUMN_KEY,
    '' AS EXTRA,
    c.ORDINAL_POSITION
FROM INFORMATION_SCHEMA.TABLES t
INNER JOIN INFORMATION_SCHEMA.COLUMNS c
    ON c.TABLE_NAME = t.TABLE_NAME
    AND c.TABLE_SCHEMA = t.TABLE_SCHEMA
LEFT JOIN (
    SELECT ku.TABLE_SCHEMA, ku.TABLE_NAME, ku.COLUMN_NAME
    FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS tc
    INNER JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE ku
        ON ku.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
        AND ku.TABLE_SCHEMA = tc.TABLE_SCHEMA
    WHERE tc.CONSTRAINT_TYPE = 'PRIMARY KEY'
) k
    ON k.TABLE_SCHEMA = c.TABLE_SCHEMA
    AND k.TABLE_NAME = c.TABLE_NAME
    AND k.COLUMN_NAME = c.COLUMN_NAME
WHERE t.TABLE_TYPE IN ('BASE TABLE', 'VIEW')
  AND t.TABLE_SCHEMA NOT IN ('INFORMATION_SCHEMA')
ORDER BY t.TABLE_SCHEMA, t.TABLE_NAME, c.ORDINAL_POSITION
SQL;

    $foreignKeys = $pdo->query(<<<'SQL'
SELECT
    fk.TABLE_SCHEMA,
    fk.TABLE_NAME,
    fk.COLUMN_NAME,
    pk.TABLE_SCHEMA AS REFERENCED_TABLE_SCHEMA,
    pk.TABLE_NAME AS REFERENCED_TABLE_NAME,
    pk.COLUMN_NAME AS REFERENCED_COLUMN_NAME
FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS rc
INNER JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE fk
    ON fk.CONSTRAINT_CATALOG = rc.CONSTRAINT_CATALOG
    AND fk.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA
    AND fk.CONSTRAINT_NAME = rc.CONSTRAINT_NAME
INNER JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE pk
    ON pk.CONSTRAINT_CATALOG = rc.UNIQUE_CONSTRAINT_CATALOG
    AND pk.CONSTRAINT_SCHEMA = rc.UNIQUE_CONSTRAINT_SCHEMA
    AND pk.CONSTRAINT_NAME = rc.UNIQUE_CONSTRAINT_NAME
    AND pk.ORDINAL_POSITION = fk.ORDINAL_POSITION
WHERE fk.TABLE_SCHEMA NOT IN ('INFORMATION_SCHEMA')
ORDER BY fk.TABLE_SCHEMA, fk.TABLE_NAME, fk.COLUMN_NAME
SQL)->fetchAll();

    return nlsql_group_schema_rows($pdo->query($sql)->fetchAll(), $foreignKeys, 'SQL Server');
}

function nlsql_introspect_sqlite_schema(PDO $pdo, string $databaseName): array
{
    $tablesStmt = $pdo->query(<<<'SQL'
SELECT name, type
FROM sqlite_master
WHERE type IN ('table', 'view')
  AND name NOT LIKE 'sqlite_%'
ORDER BY name
SQL);

    $tables = [];
    $columnCount = 0;

    foreach ($tablesStmt->fetchAll() as $table) {
        $tableName = (string) $table['name'];
        $type = strtolower((string) $table['type']) === 'view' ? 'VIEW' : 'BASE TABLE';
        $quotedTableName = '"' . str_replace('"', '""', $tableName) . '"';

        $columns = $pdo->query('PRAGMA table_info(' . $quotedTableName . ')')->fetchAll();
        $foreignKeys = $pdo->query('PRAGMA foreign_key_list(' . $quotedTableName . ')')->fetchAll();
        $columnItems = [];

        foreach ($columns as $column) {
            $columnCount++;
            $columnItems[] = [
                'name' => (string) $column['name'],
                'data_type' => (string) ($column['type'] ?? ''),
                'column_type' => (string) ($column['type'] ?? ''),
                'nullable' => ((int) ($column['notnull'] ?? 0)) === 0,
                'default' => $column['dflt_value'] ?? null,
                'key' => ((int) ($column['pk'] ?? 0)) > 0 ? 'PRI' : '',
                'extra' => '',
            ];
        }

        $relationships = [];
        foreach ($foreignKeys as $foreignKey) {
            $relationships[] = [
                'column' => (string) ($foreignKey['from'] ?? ''),
                'referenced_table' => (string) ($foreignKey['table'] ?? ''),
                'referenced_column' => (string) ($foreignKey['to'] ?? ''),
            ];
        }

        $tables[] = [
            'name' => $tableName,
            'type' => $type,
            'columns' => $columnItems,
            'foreign_keys' => $relationships,
        ];
    }

    return [
        'engine' => 'SQLite',
        'database_name' => $databaseName,
        'tables' => $tables,
        'column_count' => $columnCount,
    ];
}

function nlsql_group_schema_rows(array $rows, array $foreignKeys, string $engine): array
{
    $tables = [];
    $columnCount = 0;

    foreach ($rows as $row) {
        $tableName = nlsql_qualified_table_name($row['TABLE_NAME'] ?? '', $row['TABLE_SCHEMA'] ?? null);
        if (!isset($tables[$tableName])) {
            $tables[$tableName] = [
                'name' => $tableName,
                'type' => (string) $row['TABLE_TYPE'],
                'columns' => [],
                'foreign_keys' => [],
            ];
        }

        $columnCount++;
        $tables[$tableName]['columns'][] = [
            'name' => (string) $row['COLUMN_NAME'],
            'data_type' => (string) ($row['DATA_TYPE'] ?? ''),
            'column_type' => (string) ($row['COLUMN_TYPE'] ?? $row['DATA_TYPE'] ?? ''),
            'nullable' => strtoupper((string) ($row['IS_NULLABLE'] ?? 'YES')) === 'YES',
            'default' => $row['COLUMN_DEFAULT'] ?? null,
            'key' => (string) ($row['COLUMN_KEY'] ?? ''),
            'extra' => (string) ($row['EXTRA'] ?? ''),
        ];
    }

    foreach ($foreignKeys as $foreignKey) {
        $tableName = nlsql_qualified_table_name($foreignKey['TABLE_NAME'] ?? '', $foreignKey['TABLE_SCHEMA'] ?? null);
        if ($tableName === '' || !isset($tables[$tableName])) {
            continue;
        }

        $tables[$tableName]['foreign_keys'][] = [
            'column' => (string) ($foreignKey['COLUMN_NAME'] ?? ''),
            'referenced_table' => nlsql_qualified_table_name(
                $foreignKey['REFERENCED_TABLE_NAME'] ?? '',
                $foreignKey['REFERENCED_TABLE_SCHEMA'] ?? null
            ),
            'referenced_column' => (string) ($foreignKey['REFERENCED_COLUMN_NAME'] ?? ''),
        ];
    }

    return [
        'engine' => $engine,
        'database_name' => '',
        'tables' => array_values($tables),
        'column_count' => $columnCount,
    ];
}

function nlsql_qualified_table_name(mixed $tableName, mixed $schemaName = null): string
{
    $table = trim((string) $tableName);
    $schema = trim((string) ($schemaName ?? ''));

    if ($table === '') {
        return '';
    }

    if ($schema === '' || strtolower($schema) === 'public') {
        return $table;
    }

    return $schema . '.' . $table;
}

function nlsql_build_schema_prompt(array $schema, string $driver, string $displayName): string
{
    $lines = [
        'Connection: ' . $displayName,
        'Dialect: ' . strtoupper($driver),
        'Schema snapshot:',
    ];

    foreach ($schema['tables'] as $table) {
        $lines[] = '';
        $lines[] = sprintf('TABLE %s [%s]', $table['name'], $table['type']);

        foreach ($table['columns'] as $column) {
            $line = sprintf(
                '- %s %s%s',
                $column['name'],
                $column['column_type'] !== '' ? $column['column_type'] : $column['data_type'],
                $column['nullable'] ? ' NULL' : ' NOT NULL'
            );

            if ($column['key'] !== '') {
                $line .= ' KEY=' . $column['key'];
            }

            if ($column['default'] !== null && $column['default'] !== '') {
                $line .= ' DEFAULT=' . nlsql_schema_value_preview($column['default']);
            }

            if ($column['extra'] !== '') {
                $line .= ' EXTRA=' . $column['extra'];
            }

            $lines[] = $line;
        }

        if (!empty($table['foreign_keys'])) {
            $lines[] = 'Relationships:';
            foreach ($table['foreign_keys'] as $foreignKey) {
                $lines[] = sprintf(
                    '- %s -> %s.%s',
                    $foreignKey['column'],
                    $foreignKey['referenced_table'],
                    $foreignKey['referenced_column']
                );
            }
        }
    }

    return implode("\n", $lines);
}

function nlsql_schema_value_preview(mixed $value): string
{
    $text = trim((string) $value);
    if (mb_strlen($text) > 60) {
        return mb_substr($text, 0, 57) . '...';
    }

    return $text;
}

function nlsql_request_sql_plan(
    string $apiKey,
    string $model,
    array $db,
    string $message,
    array $thread,
    ?array $repairContext = null
): array {
    $recentThread = nlsql_build_thread_context($thread);
    $instruction = nlsql_build_openai_instruction($db, $recentThread, $repairContext);
    $schema = [
        'type' => 'object',
        'properties' => [
            'action' => [
                'type' => 'string',
                'enum' => ['query', 'answer_only', 'needs_clarification'],
            ],
            'assistant_message' => ['type' => 'string'],
            'sql' => ['type' => 'string'],
            'confidence' => [
                'type' => 'string',
                'enum' => ['low', 'medium', 'high'],
            ],
        ],
        'required' => ['action', 'assistant_message', 'sql', 'confidence'],
        'additionalProperties' => false,
    ];

    $payload = [
        'model' => $model,
        'store' => false,
        'input' => [
            [
                'role' => 'system',
                'content' => $instruction,
            ],
            [
                'role' => 'user',
                'content' => $message,
            ],
        ],
        'text' => [
            'format' => [
                'type' => 'json_schema',
                'name' => 'sql_chat_turn',
                'schema' => $schema,
                'strict' => true,
            ],
        ],
        'max_output_tokens' => 1000,
    ];

    $response = nlsql_openai_request($apiKey, $payload);
    $outputText = nlsql_extract_response_output_text($response);
    $openAiUsage = nlsql_build_openai_usage_from_response($response, $model);
    $rawText = nlsql_clean_text($outputText);

    try {
        $decoded = json_decode($outputText, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        if ($rawText !== '') {
            return nlsql_normalize_sql_plan(
                [
                    'action' => 'needs_clarification',
                    'assistant_message' => $rawText,
                    'sql' => '',
                    'confidence' => 'low',
                ],
                $openAiUsage
            );
        }

        throw new RuntimeException('OpenAI returned malformed structured output.');
    }

    if (!is_array($decoded)) {
        if ($rawText !== '') {
            return nlsql_normalize_sql_plan(
                [
                    'action' => 'needs_clarification',
                    'assistant_message' => $rawText,
                    'sql' => '',
                    'confidence' => 'low',
                ],
                $openAiUsage
            );
        }

        throw new RuntimeException('OpenAI structured output was empty.');
    }

    return nlsql_normalize_sql_plan(
        $decoded,
        $openAiUsage
    );
}

function nlsql_request_chart_plan(
    string $apiKey,
    string $model,
    string $message,
    string $sql,
    array $resultPayload
): array {
    $schema = [
        'type' => 'object',
        'properties' => [
            'action' => [
                'type' => 'string',
                'enum' => ['show_chart', 'skip_chart'],
            ],
            'reason' => ['type' => 'string'],
            'type' => [
                'type' => 'string',
                'enum' => ['bar', 'line', 'pie', 'doughnut'],
            ],
            'title' => ['type' => 'string'],
            'label_column' => ['type' => 'string'],
            'value_columns' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => NLSQL_MAX_CHART_SERIES,
            ],
            'x_axis_label' => ['type' => 'string'],
            'y_axis_label' => ['type' => 'string'],
            'stacked' => ['type' => 'boolean'],
        ],
        'required' => [
            'action',
            'reason',
            'type',
            'title',
            'label_column',
            'value_columns',
            'x_axis_label',
            'y_axis_label',
            'stacked',
        ],
        'additionalProperties' => false,
    ];

    $instruction = implode("\n", [
        'You decide whether an already-executed SQL result should be visualized in the chat UI.',
        'Choose action="show_chart" only when the exact returned rows are directly chartable without any extra SQL, reshaping, or follow-up questions.',
        'Never ask the user a question. Never request more data. If unsure, choose action="skip_chart".',
        'Skip raw transactional records, free-text results, single-row results, very wide tables, and results with no clear category/value relationship.',
        'Prefer bar or line charts. Use pie or doughnut only for one numeric series with a small number of categories.',
        'Use only the returned columns. Do not invent labels, measures, or aggregations.',
        'When action="skip_chart", keep title, label_column, x_axis_label, and y_axis_label empty, keep value_columns empty, and set stacked to false.',
        'When action="show_chart", label_column must be one returned column and value_columns must contain one to ' . NLSQL_MAX_CHART_SERIES . ' returned numeric columns.',
        'User request: ' . nlsql_one_line($message),
        'SQL: ' . nlsql_one_line($sql),
        'Result data:',
        nlsql_compact_result_for_chart_prompt($resultPayload),
    ]);

    $payload = [
        'model' => $model,
        'store' => false,
        'input' => [
            [
                'role' => 'system',
                'content' => $instruction,
            ],
            [
                'role' => 'user',
                'content' => 'Decide whether this result should render with a chart.',
            ],
        ],
        'text' => [
            'format' => [
                'type' => 'json_schema',
                'name' => 'chart_render_decision',
                'schema' => $schema,
                'strict' => true,
            ],
        ],
        'max_output_tokens' => 500,
    ];

    $response = nlsql_openai_request($apiKey, $payload);
    $outputText = nlsql_extract_response_output_text($response);
    $openAiUsage = nlsql_build_openai_usage_from_response($response, $model);

    try {
        $decoded = json_decode($outputText, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        return nlsql_normalize_chart_plan(
            [
                'action' => 'skip_chart',
                'reason' => 'Malformed chart response.',
                'type' => 'bar',
                'title' => '',
                'label_column' => '',
                'value_columns' => [],
                'x_axis_label' => '',
                'y_axis_label' => '',
                'stacked' => false,
            ],
            $openAiUsage
        );
    }

    if (!is_array($decoded)) {
        return nlsql_normalize_chart_plan(
            [
                'action' => 'skip_chart',
                'reason' => 'Empty chart response.',
                'type' => 'bar',
                'title' => '',
                'label_column' => '',
                'value_columns' => [],
                'x_axis_label' => '',
                'y_axis_label' => '',
                'stacked' => false,
            ],
            $openAiUsage
        );
    }

    return nlsql_normalize_chart_plan($decoded, $openAiUsage);
}

function nlsql_normalize_sql_plan(array $decoded, array $openAiUsage): array
{
    $action = (string) ($decoded['action'] ?? 'needs_clarification');
    $assistantMessage = nlsql_clean_text((string) ($decoded['assistant_message'] ?? ''));
    $sql = trim((string) ($decoded['sql'] ?? ''));
    $confidence = (string) ($decoded['confidence'] ?? 'low');

    if (!in_array($action, ['query', 'answer_only', 'needs_clarification'], true)) {
        $action = 'needs_clarification';
    }

    if (!in_array($confidence, ['low', 'medium', 'high'], true)) {
        $confidence = 'low';
    }

    if ($action !== 'query') {
        $sql = '';
    }

    if ($action === 'query' && $sql === '') {
        $action = 'needs_clarification';
    }

    if ($action === 'query' && nlsql_looks_like_clarifying_question($assistantMessage)) {
        $action = 'needs_clarification';
        $sql = '';
    }

    if ($action === 'needs_clarification' && $assistantMessage === '') {
        $assistantMessage = 'What exactly would you like to filter, compare, or rank?';
    }

    if ($action === 'answer_only' && $assistantMessage === '') {
        $assistantMessage = 'Please clarify what you want to know about the current result.';
        $action = 'needs_clarification';
    }

    return [
        'action' => $action,
        'assistant_message' => $assistantMessage,
        'sql' => $sql,
        'confidence' => $confidence,
        'openai_usage' => $openAiUsage,
    ];
}

function nlsql_normalize_chart_plan(array $decoded, array $openAiUsage): array
{
    $action = (string) ($decoded['action'] ?? 'skip_chart');
    if (!in_array($action, ['show_chart', 'skip_chart'], true)) {
        $action = 'skip_chart';
    }

    $type = (string) ($decoded['type'] ?? 'bar');
    if (!in_array($type, ['bar', 'line', 'pie', 'doughnut'], true)) {
        $type = 'bar';
    }

    $reason = nlsql_clean_text((string) ($decoded['reason'] ?? ''));
    $title = nlsql_clean_text((string) ($decoded['title'] ?? ''));
    $labelColumn = trim((string) ($decoded['label_column'] ?? ''));
    $valueColumns = [];

    if (is_array($decoded['value_columns'] ?? null)) {
        foreach ($decoded['value_columns'] as $column) {
            $columnName = trim((string) $column);
            if ($columnName !== '' && !in_array($columnName, $valueColumns, true)) {
                $valueColumns[] = $columnName;
            }
        }
    }

    if (count($valueColumns) > NLSQL_MAX_CHART_SERIES) {
        $valueColumns = array_slice($valueColumns, 0, NLSQL_MAX_CHART_SERIES);
    }

    $xAxisLabel = nlsql_clean_text((string) ($decoded['x_axis_label'] ?? ''));
    $yAxisLabel = nlsql_clean_text((string) ($decoded['y_axis_label'] ?? ''));
    $stacked = (bool) ($decoded['stacked'] ?? false);

    if ($action !== 'show_chart') {
        $title = '';
        $labelColumn = '';
        $valueColumns = [];
        $xAxisLabel = '';
        $yAxisLabel = '';
        $stacked = false;
    }

    return [
        'action' => $action,
        'reason' => $reason,
        'type' => $type,
        'title' => $title,
        'label_column' => $labelColumn,
        'value_columns' => $valueColumns,
        'x_axis_label' => $xAxisLabel,
        'y_axis_label' => $yAxisLabel,
        'stacked' => $stacked,
        'openai_usage' => $openAiUsage,
    ];
}

function nlsql_maybe_build_chart_payload(
    string $apiKey,
    string $model,
    string $message,
    string $sql,
    array $resultPayload
): array {
    if (!nlsql_should_consider_chart($resultPayload)) {
        return [
            'chart' => null,
            'openai_usage' => nlsql_empty_openai_usage_summary(),
        ];
    }

    try {
        $plan = nlsql_request_chart_plan($apiKey, $model, $message, $sql, $resultPayload);
        return [
            'chart' => nlsql_build_chart_payload_from_plan($plan, $resultPayload),
            'openai_usage' => nlsql_normalize_openai_usage_summary($plan['openai_usage'] ?? []),
        ];
    } catch (Throwable $exception) {
        return [
            'chart' => null,
            'openai_usage' => nlsql_empty_openai_usage_summary(),
        ];
    }
}

function nlsql_should_consider_chart(array $resultPayload): bool
{
    $columns = is_array($resultPayload['columns'] ?? null) ? array_values($resultPayload['columns']) : [];
    $rows = is_array($resultPayload['rows'] ?? null) ? array_values($resultPayload['rows']) : [];

    if (($resultPayload['truncated'] ?? false) === true) {
        return false;
    }

    if (count($columns) < 2 || count($rows) < 2 || count($rows) > NLSQL_MAX_CHART_ROWS) {
        return false;
    }

    foreach ($columns as $column) {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            if (nlsql_is_numeric_like($row[(string) $column] ?? null)) {
                return true;
            }
        }
    }

    return false;
}

function nlsql_compact_result_for_chart_prompt(array $resultPayload): string
{
    $payload = [
        'columns' => array_values(is_array($resultPayload['columns'] ?? null) ? $resultPayload['columns'] : []),
        'returned_rows' => (int) ($resultPayload['returned_rows'] ?? 0),
        'truncated' => (bool) ($resultPayload['truncated'] ?? false),
        'rows' => array_slice(
            array_values(is_array($resultPayload['rows'] ?? null) ? $resultPayload['rows'] : []),
            0,
            NLSQL_MAX_CHART_ROWS
        ),
    ];

    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($json) ? $json : '{}';
}

function nlsql_build_chart_payload_from_plan(array $plan, array $resultPayload): ?array
{
    if (($plan['action'] ?? 'skip_chart') !== 'show_chart') {
        return null;
    }

    $columns = is_array($resultPayload['columns'] ?? null) ? array_values($resultPayload['columns']) : [];
    $rows = is_array($resultPayload['rows'] ?? null) ? array_values($resultPayload['rows']) : [];
    $labelColumn = (string) ($plan['label_column'] ?? '');
    $valueColumns = array_values(array_filter(
        is_array($plan['value_columns'] ?? null) ? $plan['value_columns'] : [],
        static fn ($column): bool => is_string($column) && trim($column) !== ''
    ));

    if (count($rows) < 2 || count($rows) > NLSQL_MAX_CHART_ROWS) {
        return null;
    }

    if (!in_array($labelColumn, $columns, true)) {
        return null;
    }

    $valueColumns = array_values(array_filter(
        array_unique($valueColumns),
        static fn (string $column): bool => in_array($column, $columns, true) && $column !== $labelColumn
    ));

    if ($valueColumns === [] || count($valueColumns) > NLSQL_MAX_CHART_SERIES) {
        return null;
    }

    $type = (string) ($plan['type'] ?? 'bar');
    if (($type === 'pie' || $type === 'doughnut') && count($valueColumns) !== 1) {
        return null;
    }

    $labels = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            return null;
        }

        $labels[] = nlsql_chart_label_value($row[$labelColumn] ?? null);
    }

    if (count(array_unique($labels)) < 2) {
        return null;
    }

    if (($type === 'pie' || $type === 'doughnut') && count($labels) > 12) {
        return null;
    }

    $datasets = [];
    foreach ($valueColumns as $valueColumn) {
        $points = [];
        $hasNumericValue = false;

        foreach ($rows as $row) {
            $number = nlsql_to_chart_number($row[$valueColumn] ?? null);
            if ($number !== null) {
                $hasNumericValue = true;
            }
            $points[] = $number;
        }

        if ($hasNumericValue) {
            $datasets[] = [
                'label' => $valueColumn,
                'data' => $points,
            ];
        }
    }

    if ($datasets === []) {
        return null;
    }

    $title = trim((string) ($plan['title'] ?? ''));
    if ($title === '') {
        $title = count($datasets) === 1
            ? ($datasets[0]['label'] . ' by ' . $labelColumn)
            : ('Comparison by ' . $labelColumn);
    }

    return [
        'type' => $type,
        'title' => $title,
        'reason' => nlsql_clean_text((string) ($plan['reason'] ?? '')),
        'label_column' => $labelColumn,
        'labels' => $labels,
        'datasets' => $datasets,
        'x_axis_label' => trim((string) ($plan['x_axis_label'] ?? '')) !== ''
            ? nlsql_clean_text((string) $plan['x_axis_label'])
            : $labelColumn,
        'y_axis_label' => trim((string) ($plan['y_axis_label'] ?? '')) !== ''
            ? nlsql_clean_text((string) $plan['y_axis_label'])
            : (count($datasets) === 1 ? (string) $datasets[0]['label'] : 'Value'),
        'stacked' => $type === 'bar' ? (bool) ($plan['stacked'] ?? false) : false,
        'row_count' => count($rows),
    ];
}

function nlsql_chart_label_value(mixed $value): string
{
    if ($value === null) {
        return 'NULL';
    }

    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }

    if (is_scalar($value)) {
        return trim((string) $value) !== '' ? (string) $value : '(blank)';
    }

    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($json) && $json !== '' ? $json : '(value)';
}

function nlsql_is_numeric_like(mixed $value): bool
{
    return nlsql_to_chart_number($value) !== null;
}

function nlsql_to_chart_number(mixed $value): int|float|null
{
    if ($value === null || $value === '' || is_bool($value)) {
        return null;
    }

    if (is_int($value)) {
        return $value;
    }

    if (is_float($value)) {
        return is_finite($value) ? $value : null;
    }

    if (!is_string($value)) {
        return null;
    }

    $trimmed = trim($value);
    if ($trimmed === '' || !is_numeric($trimmed)) {
        return null;
    }

    if (preg_match('/^-?\d+$/', $trimmed) === 1) {
        return (int) $trimmed;
    }

    $number = (float) $trimmed;
    return is_finite($number) ? $number : null;
}

function nlsql_looks_like_clarifying_question(string $text): bool
{
    $clean = trim($text);
    if ($clean === '') {
        return false;
    }

    if (str_contains($clean, '?')) {
        return true;
    }

    return preg_match(
        '/^(which|what|who|where|when|why|how|do you|could you|can you|should i|would you|please clarify|please specify|tell me)/i',
        $clean
    ) === 1;
}

function nlsql_build_openai_instruction(array $db, string $recentThread, ?array $repairContext): string
{
    $sections = [
        'You are a read-only SQL assistant inside a chat application.',
        'Generate SQL only for the provided database dialect and schema.',
        'Use only tables and columns from the schema snapshot.',
        'Never produce write operations. Refuse any request that would modify data or schema.',
        'Prefer queries that return at most 100 rows unless the user explicitly requests more.',
        'Output contract:',
        '- action="query": only when you can produce one complete runnable read-only SQL statement right now.',
        '- action="query": sql must be a single executable SQL statement with no placeholders, no ellipsis, no comments, and no markdown fences.',
        '- action="query": assistant_message must be a short statement, not a follow-up question.',
        '- action="query": assistant_message should summarize intent or outcome in one short sentence, not explain the process.',
        '- action="needs_clarification": use this whenever the request is ambiguous, underspecified, or you are about to ask the user a follow-up question.',
        '- action="needs_clarification": assistant_message must contain exactly one concise follow-up question and sql must be an empty string.',
        '- action="answer_only": use this only when the user wants an explanation of prior results and no fresh SQL is needed.',
        '- action="answer_only": assistant_message must answer directly and sql must be an empty string.',
        'Do not output partial SQL, pseudo-SQL, field lists, analysis, or markdown in any field.',
        'Follow the response schema exactly. Any extra text or mismatched action will be rejected.',
        'If there is any doubt, choose action="needs_clarification" instead of action="query".',
        '',
        'Database dialect: ' . strtoupper((string) $db['driver']),
        'Connection label: ' . (string) $db['display_name'],
        '',
        'Recent thread context:',
        $recentThread !== '' ? $recentThread : 'No prior turns.',
        '',
        'Schema snapshot:',
        (string) $db['schema_prompt'],
    ];

    if ($repairContext !== null) {
        $sections[] = '';
        $sections[] = 'The previously generated SQL failed. Produce a corrected read-only SQL statement if possible.';
        $sections[] = 'Failed SQL: ' . $repairContext['sql'];
        $sections[] = 'Database error: ' . $repairContext['error'];
    }

    return implode("\n", $sections);
}

function nlsql_build_thread_context(array $thread): string
{
    if ($thread === []) {
        return '';
    }

    $recentTurns = array_slice($thread, -NLSQL_MAX_CONTEXT_TURNS);
    $lines = [];

    foreach ($recentTurns as $index => $turn) {
        $lines[] = 'Turn ' . ($index + 1) . ':';
        $lines[] = 'User: ' . nlsql_one_line($turn['user_message'] ?? '');
        $lines[] = 'Assistant: ' . nlsql_one_line($turn['assistant_message'] ?? '');

        if (!empty($turn['sql'])) {
            $lines[] = 'SQL: ' . nlsql_one_line($turn['sql']);
        }

        if (!empty($turn['result']['summary_for_model'])) {
            $lines[] = 'Result: ' . nlsql_one_line($turn['result']['summary_for_model']);
        }

        $lines[] = '';
    }

    return trim(implode("\n", $lines));
}

function nlsql_one_line(string $text): string
{
    $cleaned = preg_replace('/\s+/', ' ', trim($text));
    return $cleaned !== null ? $cleaned : trim($text);
}

function nlsql_openai_request(string $apiKey, array $payload): array
{
    $ch = curl_init('https://api.openai.com/v1/responses');
    if ($ch === false) {
        throw new RuntimeException('Could not initialize cURL for OpenAI request.');
    }

    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        throw new RuntimeException('Failed to encode OpenAI request payload.');
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT => 60,
    ]);

    $raw = curl_exec($ch);
    if ($raw === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('OpenAI request failed: ' . $error);
    }

    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    try {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('OpenAI returned a non-JSON response.');
    }

    if ($status < 200 || $status >= 300) {
        $errorMessage = $decoded['error']['message'] ?? 'Unexpected OpenAI API error.';
        throw new RuntimeException('OpenAI error: ' . $errorMessage);
    }

    if (!is_array($decoded)) {
        throw new RuntimeException('OpenAI returned an empty response.');
    }

    return $decoded;
}

function nlsql_extract_response_output_text(array $response): string
{
    if (!empty($response['output_text']) && is_string($response['output_text'])) {
        return $response['output_text'];
    }

    foreach (($response['output'] ?? []) as $item) {
        if (($item['type'] ?? '') !== 'message') {
            continue;
        }

        foreach (($item['content'] ?? []) as $content) {
            if (($content['type'] ?? '') === 'output_text' && isset($content['text'])) {
                return (string) $content['text'];
            }
        }
    }

    throw new RuntimeException('Could not extract output text from the OpenAI response.');
}

function nlsql_normalize_sql(string $sql): string
{
    $normalized = trim($sql);
    $normalized = preg_replace('/;+$/', '', $normalized);

    if (!is_string($normalized) || trim($normalized) === '') {
        throw new RuntimeException('OpenAI did not return a SQL statement.');
    }

    return trim($normalized);
}

function nlsql_assert_read_only_sql(string $sql): void
{
    $sanitized = preg_replace('/\/\*.*?\*\//s', ' ', $sql);
    $sanitized = preg_replace('/--.*$/m', ' ', $sanitized);
    $sanitized = trim((string) $sanitized);
    $lower = strtolower($sanitized);

    if ($lower === '') {
        throw new RuntimeException('SQL statement was empty after normalization.');
    }

    if (!preg_match('/^(select|with|show|describe|desc|pragma|explain)\b/i', $sanitized)) {
        throw new RuntimeException('Only read-only SQL statements are allowed.');
    }

    if (preg_match('/;\s*\S/', $sanitized)) {
        throw new RuntimeException('Multiple SQL statements are not allowed.');
    }

    $forbidden = '/\b(insert|update|delete|drop|alter|truncate|create|replace|grant|revoke|commit|rollback|merge|call|execute|exec|attach|detach|vacuum|reindex|analyze|copy)\b/i';
    if (preg_match($forbidden, $sanitized)) {
        throw new RuntimeException('Generated SQL was rejected because it is not read-only.');
    }

    if (str_contains($lower, 'into outfile') || str_contains($lower, 'load_extension')) {
        throw new RuntimeException('Generated SQL was rejected as unsafe.');
    }
}

function nlsql_execute_sql(array $db, string $sql): array
{
    $pdo = nlsql_create_pdo($db['dsn'], $db['username'], $db['password']);
    $startedAt = microtime(true);
    $statement = $pdo->query($sql);
    $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

    if ($statement === false) {
        throw new RuntimeException('Database returned an empty statement handle.');
    }

    $columns = [];
    $columnCount = $statement->columnCount();
    for ($index = 0; $index < $columnCount; $index++) {
        $meta = $statement->getColumnMeta($index);
        $name = $meta['name'] ?? 'column_' . ($index + 1);
        $columns[] = (string) $name;
    }

    $rows = [];
    $hasMore = false;

    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        if (count($rows) >= NLSQL_MAX_RESULT_ROWS) {
            $hasMore = true;
            break;
        }
        $rows[] = nlsql_normalize_row($row);
    }

    $summaryForUser = nlsql_build_user_result_summary($columns, $rows, $hasMore);
    $summaryForModel = nlsql_build_model_result_summary($columns, $rows, $hasMore);

    return [
        'summary_for_user' => $summaryForUser,
        'result_payload' => [
            'columns' => $columns,
            'rows' => $rows,
            'returned_rows' => count($rows),
            'truncated' => $hasMore,
            'duration_ms' => $durationMs,
            'summary_for_model' => $summaryForModel,
        ],
    ];
}

function nlsql_normalize_row(array $row): array
{
    $normalized = [];

    foreach ($row as $key => $value) {
        if (is_resource($value)) {
            $normalized[(string) $key] = '[resource]';
            continue;
        }

        if ($value instanceof DateTimeInterface) {
            $normalized[(string) $key] = $value->format(DATE_ATOM);
            continue;
        }

        $normalized[(string) $key] = $value;
    }

    return $normalized;
}

function nlsql_build_user_result_summary(array $columns, array $rows, bool $hasMore): string
{
    if ($columns === [] && $rows === []) {
        return 'The statement completed successfully but did not return a result set.';
    }

    if ($rows === []) {
        return 'The query ran successfully but returned no rows.';
    }

    $columnText = implode(', ', $columns);
    if ($hasMore) {
        return sprintf(
            'Showing the first %d rows across columns: %s.',
            count($rows),
            $columnText
        );
    }

    return sprintf(
        'Returned %d row%s across columns: %s.',
        count($rows),
        count($rows) === 1 ? '' : 's',
        $columnText
    );
}

function nlsql_build_model_result_summary(array $columns, array $rows, bool $hasMore): string
{
    if ($rows === []) {
        return 'No rows returned.';
    }

    $sample = array_slice($rows, 0, 3);
    $json = json_encode($sample, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        $json = '[]';
    }

    return sprintf(
        'Columns: %s. Rows shown: %d. Truncated: %s. Sample: %s',
        implode(', ', $columns),
        count($rows),
        $hasMore ? 'yes' : 'no',
        $json
    );
}

function nlsql_merge_result_summary(string $assistantMessage, string $summary): string
{
    $assistantMessage = trim($assistantMessage);
    $summary = trim($summary);

    if ($assistantMessage === '') {
        return $summary;
    }

    return $assistantMessage . "\n\n" . $summary;
}

function nlsql_trim_thread(array $thread): array
{
    $maxTurns = 20;
    if (count($thread) <= $maxTurns) {
        return array_values($thread);
    }

    return array_values(array_slice($thread, -$maxTurns));
}

function nlsql_clean_text(string $text): string
{
    return trim(str_replace("\r\n", "\n", $text));
}
