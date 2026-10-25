<?php
require __DIR__ . '/app/bootstrap.php';
secure_session();
$error = $_SESSION['login_error'] ?? '';
$status = $_SESSION['login_status'] ?? 200;
unset($_SESSION['login_error'], $_SESSION['login_status']);
$stage = 'configuration';
try {
    if (current_user()) { header('Location: dashboard.php', true, 303); exit; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
            $error = 'Your session changed. Reload the page and try again.';
            $status = 403;
        } else {
            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $ip = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
            $connection = db();
            $stage = 'schema';
            // Check the required tables before attempting authentication.
            foreach (['users', 'login_attempts', 'audit_log'] as $table) {
                $connection->query('SELECT 1 FROM ' . $table . ' LIMIT 0');
            }
            $stage = 'login_lock';
            $lockName = 'gc_login_' . substr($ip, 0, 40);
            $lock = $connection->prepare('SELECT GET_LOCK(?, 5)');
            $lock->execute([$lockName]);
            if ((int)$lock->fetchColumn() !== 1) {
                $error = 'Login is busy. Please try again shortly.';
                $status = 503;
            } else {
                try {
                    $stage = 'authentication';
                    $q = $connection->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip_hash = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE');
                    $q->execute([$ip]);
                    if ((int)$q->fetchColumn() >= 10) {
                        $status = 429;
                        $error = 'Too many attempts. Try again in 15 minutes.';
                    } else {
                        $q = $connection->prepare('INSERT INTO login_attempts (ip_hash) VALUES (?)');
                        $q->execute([$ip]);
                        $q = $connection->prepare('SELECT id, username, role, password_hash, active FROM users WHERE username = ?');
                        $q->execute([substr($username, 0, 32)]);
                        $user = $q->fetch();
                        $valid = password_verify(substr($password, 0, 72), $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
                        if ($valid && $user && $user['active'] && strlen($password) <= 72 && strlen($username) <= 32) {
                            session_regenerate_id(true);
                            $_SESSION = ['user_id' => $user['id'], 'credential_version' => hash('sha256', $user['username'] . "\0" . $user['role'] . "\0" . $user['password_hash']), 'csrf' => bin2hex(random_bytes(32)), 'created' => time(), 'last_seen' => time()];
                        } else {
                            $error = 'Invalid username or password.';
                        }
                    }
                    $connection->exec('DELETE FROM login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
                } finally {
                    $q = $connection->prepare('SELECT RELEASE_LOCK(?)');
                    $q->execute([$lockName]);
                }
            }
        }
    }
} catch (Throwable $ex) {
    $status = 503;
    $error = staff_setup_error($ex, $stage);
}
// POST/Redirect/GET applies to successes AND failures, including setup errors.
// Refreshing the resulting GET never resubmits a password or login attempt.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $destination = 'login.php';
    if (!$error && isset($_SESSION['user_id'])) {
        $destination = 'dashboard.php';
    } else {
        $_SESSION['login_error'] = $error;
        $_SESSION['login_status'] = $status;
    }
    session_write_close();
    header('Location: ' . $destination, true, 303);
    exit;
}
http_response_code($status);
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Staff login · GoldCraft</title><link rel="stylesheet" href="assets/site.css"></head>
<body class="staff-body"><a class="back-link" href="index.html">← Back to GoldCraft</a><main class="login-layout">
<div class="login-story"><span class="eyebrow">GOLDCRAFT / STAFF ACCESS</span><h1>Your world.<br><span>Your command.</span></h1><p>A private workspace for the people building something great.</p><div class="block-art" aria-hidden="true">▟<span>▟</span>▟</div><small>INVITE ONLY · ROLE-BASED ACCESS</small></div>
<section class="login-card"><span class="eyebrow">WELCOME BACK</span><h2>Enter the control room</h2><p>Sign in with the account your server owner gave you.</p>
<?php if ($error): ?><div class="notice error" role="alert"><?=e($error)?></div><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>"><label for="username">Username</label><input id="username" name="username" autocomplete="username" maxlength="32" required><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" maxlength="72" required><button class="gold-button" type="submit">Sign in <span>→</span></button></form>
<p class="fine-print">No public registration. Need access? Contact the server owner.</p></section></main></body></html>
