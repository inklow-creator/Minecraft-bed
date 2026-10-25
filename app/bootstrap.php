<?php
declare(strict_types=1);

final class StaffSetupException extends RuntimeException {}
defined('GOLDCRAFT_INTERNAL') || define('GOLDCRAFT_INTERNAL', true);

function staff_setup_error(Throwable $error, string $stage): string {
    // Only fixed, public-safe messages leave the backend. Never expose SQL,
    // exception messages, credentials, filesystem paths or stack traces.
    if ($error instanceof StaffSetupException) return match ($error->getMessage()) {
        'CONFIG_MISSING' => 'CONFIG_MISSING: Configuration was not found. Create config.php in the site directory; editing config.example.php does not configure the site.',
        'CONFIG_INVALID' => 'CONFIG_INVALID: The private configuration must return an array containing database host, name, user and password.',
        'MYSQL_DRIVER_MISSING' => 'MYSQL_DRIVER_MISSING: Enable the PDO MySQL extension in your hosting PHP settings.',
        default => 'CONFIG_INVALID: Check the private PHP configuration file.',
    };
    if ($error instanceof PDOException) {
        $driverCode = (int)($error->errorInfo[1] ?? 0);
        if ($driverCode === 1045) return 'DB_ACCESS_DENIED: Check the database username and password in the private configuration.';
        if ($driverCode === 1049) return 'DB_NAME_INVALID: Check the selected database name in the private configuration.';
        if (in_array($driverCode, [1146, 1054], true)) return 'DB_SCHEMA_MISSING: Import database/schema.sql into the selected database. Creating only the users table is not enough.';
    }
    if ($stage === 'login_lock') return 'LOGIN_LOCK_UNAVAILABLE: The database could not provide the login lock. Ask your hosting provider whether GET_LOCK is supported.';
    if ($stage === 'configuration') return 'DB_CONNECTION_FAILED: Check the private config location, PHP syntax, database host and database access from this hosting account.';
    return 'LOGIN_DATABASE_ERROR: Check the database schema and database user permissions.';
}

function config(): array {
    static $config;
    if (isset($config)) return $config;
    $path = getenv('GOLDCRAFT_CONFIG') ?: dirname(__DIR__) . '/config.php';
    if (!$path || !is_file($path) || !is_readable($path)) throw new StaffSetupException('CONFIG_MISSING');
    $loaded = require $path;
    if (!is_array($loaded) || !is_array($loaded['database'] ?? null)) throw new StaffSetupException('CONFIG_INVALID');
    foreach (['host', 'name', 'user', 'password'] as $field) {
        if (!isset($loaded['database'][$field]) || !is_string($loaded['database'][$field])) throw new StaffSetupException('CONFIG_INVALID');
    }
    $config = $loaded;
    return $config;
}

function db(): PDO {
    static $db;
    if (isset($db)) return $db;
    if (!class_exists('PDO') || !in_array('mysql', PDO::getAvailableDrivers(), true)) throw new StaffSetupException('MYSQL_DRIVER_MISSING');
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
    $q = db()->prepare('SELECT id, username, role, password_hash FROM users WHERE id = ? AND active = 1');
    $q->execute([$_SESSION['user_id']]);
    $user = $q->fetch();
    if (!$user) return null;
    $version = hash('sha256', $user['username'] . "\0" . $user['role'] . "\0" . $user['password_hash']);
    if (isset($_SESSION['credential_version']) && !hash_equals($_SESSION['credential_version'], $version)) {
        unset($_SESSION['user_id'], $_SESSION['credential_version']); return null;
    }
    $_SESSION['credential_version'] = $version;
    unset($user['password_hash']);
    return $user;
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

function panel_servers(): array {
    $c = config()['panel'] ?? [];
    $servers = $c['servers'] ?? [];
    if (!is_array($servers)) return [];
    $servers = array_filter($servers, fn($name, $id) => is_string($id) && preg_match('/\A[a-zA-Z0-9-]{1,64}\z/', $id) && is_string($name) && $name !== '', ARRAY_FILTER_USE_BOTH);
    if (!$servers && !empty($c['server']) && is_string($c['server']) && preg_match('/\A[a-zA-Z0-9-]{1,64}\z/', $c['server'])) $servers[$c['server']] = 'GoldCraft';
    return $servers;
}

function panel_server_id(): string {
    $servers = panel_servers();
    $selected = $_SESSION['panel_server'] ?? (config()['panel']['server'] ?? '');
    return isset($servers[$selected]) ? $selected : (string)(array_key_first($servers) ?? '');
}

function panel_ready(): bool {
    $c = config()['panel'] ?? [];
    return !empty($c['url']) && !empty($c['key']) && panel_server_id() !== '';
}

function panel_base_url(array $c): string {
    $u = parse_url($c['url'] ?? '');
    $scheme = $u['scheme'] ?? '';
    $allowed = $scheme === 'https' || ($scheme === 'http' && ($c['allow_http'] ?? false) === true);
    if (!$allowed || empty($u['host']) || isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment'])) {
        throw new RuntimeException('Panel URL must use HTTPS, or explicitly enabled HTTP in the protected config.');
    }
    return rtrim($c['url'], '/');
}

function panel_request(string $method, string $route, ?array $data = null, ?string $server = null): array {
    $c = config()['panel'] ?? [];
    if (!panel_ready()) throw new RuntimeException('Pterodactyl connection is not configured.');
    $server ??= panel_server_id();
    if (!isset(panel_servers()[$server])) throw new RuntimeException('Select a configured server.');
    $ch = curl_init(panel_base_url($c) . '/api/client/servers/' . rawurlencode($server) . $route);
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
