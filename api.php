<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';

nlsql_start_session();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$input = $method === 'POST' ? nlsql_read_json_body() : [];
$action = strtolower((string) ($input['action'] ?? $_GET['action'] ?? 'status'));

try {
    $payload = match ($action) {
        'status' => nlsql_status_payload(),
        'connect' => nlsql_handle_connect($input),
        'disconnect' => nlsql_handle_disconnect(),
        'clear_chat' => nlsql_handle_clear_chat(),
        'create_thread' => nlsql_handle_create_thread(),
        'switch_thread' => nlsql_handle_switch_thread($input),
        'chat' => nlsql_handle_chat($input),
        default => throw new RuntimeException('Unknown action.'),
    };

    nlsql_json_response($payload);
} catch (Throwable $exception) {
    $statusCode = $action === 'chat' && !isset($_SESSION[NLSQL_SESSION_DB]) ? 409 : 400;
    nlsql_error_response($exception->getMessage(), $statusCode);
}
