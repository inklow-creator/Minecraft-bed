<?php
declare(strict_types=1);

function config(): array {
    static $config;
    if (isset($config)) return $config;
    $root = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $path = getenv('GOLDCRAFT_CONFIG') ?: ($root ? dirname($root) . '/goldcraft-private/config.php' : '');
    if (!$path || !is_file($path)) throw new RuntimeException('Private configuration is missing. Follow README.md.');
    $config = require $path;
    if (!is_array($config)) throw new RuntimeException('Invalid private configuration.');
    return $config;
}

function db(): PDO {
    static $db;
    if (isset($db)) return $db;
    $c = config()['database'];
    $db = new PDO('mysql:host=' . $c['host'] . ';dbname=' . $c['name'] . ';charset=utf8mb4', $c['user'], $c['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec("SET time_zone = '+00:00'");
    return $db;
}

function secure_session(): void {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if (!$https && !$local) {
        http_response_code(400);
        exit('HTTPS is required for staff access. Open this page over HTTPS.');
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('goldcraft_staff');
    session_set_cookie_params(['httponly' => true, 'secure' => $https, 'samesite' => 'Strict', 'path' => '/']);
    session_start();
    if (isset($_SESSION['last_seen']) && (time() - $_SESSION['last_seen'] > 1800 || time() - ($_SESSION['created'] ?? 0) > 28800)) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = time();
    $_SESSION['created'] ??= time();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf(): void {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Your session changed. Reload the page and try again.');
    }
}

function current_user(): ?array {
    if (empty($_SESSION['user_id'])) return null;
    $q = db()->prepare('SELECT id, username, role FROM users WHERE id = ? AND active = 1');
    $q->execute([$_SESSION['user_id']]);
    return $q->fetch() ?: null;
}

function can(string $role, string $permission): bool {
    $roles = [
        'owner' => ['view', 'power', 'command', 'users'],
        'admin' => ['view', 'power'],
        'operator' => ['view'],
        'viewer' => ['view'],
    ];
    return in_array($permission, $roles[$role] ?? [], true);
}

function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function audit(array $user, string $action, string $details): void {
    $q = db()->prepare('INSERT INTO audit_log (user_id, action, details) VALUES (?, ?, ?)');
    $q->execute([$user['id'], $action, $details]);
}

function panel_ready(): bool {
    $c = config()['panel'] ?? [];
    return !empty($c['url']) && !empty($c['server']) && !empty($c['key']);
}

function panel_request(string $method, string $route, ?array $data = null): array {
    $c = config()['panel'] ?? [];
    if (!panel_ready()) throw new RuntimeException('Pterodactyl connection is not configured.');
    $u = parse_url($c['url']);
    if (($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment'])) {
        throw new RuntimeException('Panel URL must be a trusted HTTPS address.');
    }
    $ch = curl_init(rtrim($c['url'], '/') . '/api/client/servers/' . rawurlencode($c['server']) . $route);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c['key'], 'Accept: application/json', 'Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_THROW_ON_ERROR));
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false || $status < 200 || $status >= 300) throw new RuntimeException('Panel request failed. Check the private connection settings and panel permissions.');
    return $body === '' ? [] : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
}
