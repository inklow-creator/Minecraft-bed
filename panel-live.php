<?php
require __DIR__ . '/app/bootstrap.php';
secure_session();
header('Content-Type: application/json; charset=utf-8');
try {
    $user = current_user();
    if (!$user) { http_response_code(401); echo json_encode(['error'=>'Sign in again.']); exit; }
    $server = $_GET['server'] ?? '';
    if (!is_string($server) || !isset(panel_servers()[$server])) { http_response_code(400); echo json_encode(['error'=>'Select a configured server.']); exit; }
    $console = ($_GET['console'] ?? '') === '1';
    if ($console && !can($user['role'], 'command')) { http_response_code(403); echo json_encode(['error'=>'Owner access required.']); exit; }
    session_write_close();
    if ($console) {
        require __DIR__ . '/app/console-reader.php';
        echo json_encode(['lines'=>panel_console($server),'checked_at'=>gmdate('c')],JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    } else {
        $result = panel_request('GET', '/resources', null, $server)['attributes'] ?? [];
        if (!in_array($result['current_state'] ?? '', ['running','offline','starting','stopping'],true)) throw new RuntimeException('Unexpected server status.');
        echo json_encode(['state'=>$result['current_state'],'resources'=>$result['resources']??[],'checked_at'=>gmdate('c')],JSON_THROW_ON_ERROR);
    }
} catch (Throwable $error) { http_response_code(502); echo json_encode(['error'=>'Live connection unavailable. Retry shortly.']); }
