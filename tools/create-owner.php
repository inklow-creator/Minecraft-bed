<?php
// Run with PHP CLI, never through a browser.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
if ($argc !== 2 || !preg_match('/\A[A-Za-z0-9_]{3,32}\z/', $argv[1])) {
    fwrite(STDERR, "Usage: GOLDCRAFT_CONFIG=/private/config.php php tools/create-owner.php username\nPassword is read from standard input; do not place it in command arguments.\n"); exit(1);
}
$password = rtrim(stream_get_contents(STDIN), "\r\n");
if (strlen($password) < 12 || strlen($password) > 72) { fwrite(STDERR, "Password must be 12–72 bytes.\n"); exit(1); }
try {
    $q = db()->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, ?, 'owner')");
    $q->execute([$argv[1], password_hash($password, PASSWORD_DEFAULT)]);
    echo "Owner created. No public signup is enabled.\n";
} catch (Throwable $ex) { fwrite(STDERR, "Owner creation failed. Check database configuration, schema and username uniqueness.\n"); exit(1); }
