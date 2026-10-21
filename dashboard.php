<?php
require __DIR__ . '/app/bootstrap.php';
secure_session();
try { $user = current_user(); } catch (Throwable $ex) { header('Location: login.php'); exit; }
if (!$user) { header('Location: login.php'); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'power') {
            if (!can($user['role'], 'power')) throw new RuntimeException('Your role cannot change server power.');
            $signal = (string)($_POST['signal'] ?? '');
            if (!in_array($signal, ['start', 'stop', 'restart'], true)) throw new RuntimeException('Invalid power action.');
            if (($_POST['confirm'] ?? '') !== 'yes') throw new RuntimeException('Confirm the power action first.');
            audit($user, 'power_requested', $signal);
            panel_request('POST', '/power', ['signal' => $signal]);
            audit($user, 'power_accepted', $signal);
            $_SESSION['notice'] = 'Power request accepted by Pterodactyl. Refresh to check the resulting state.';
        } elseif ($action === 'command') {
            if (!can($user['role'], 'command')) throw new RuntimeException('Only the owner can run console commands.');
            $command = trim((string)($_POST['command'] ?? ''));
            if (!$command || strlen($command) > 512 || preg_match('/[\x00-\x1f\x7f]/', $command)) throw new RuntimeException('Enter one command, up to 512 bytes.');
            if (($_POST['confirm'] ?? '') !== 'yes') throw new RuntimeException('Confirm the console command first.');
            audit($user, 'command_requested', $command);
            panel_request('POST', '/command', ['command' => $command]);
            audit($user, 'command_accepted', $command);
            $_SESSION['notice'] = 'Command accepted by Pterodactyl. This does not confirm its in-game result.';
        } elseif ($action === 'create_user') {
            if (!can($user['role'], 'users')) throw new RuntimeException('Only the owner can manage accounts.');
            $name = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $role = (string)($_POST['role'] ?? '');
            if (!preg_match('/\A[A-Za-z0-9_]{3,32}\z/', $name)) throw new RuntimeException('Username must contain 3–32 letters, numbers or underscores.');
            if (strlen($password) < 12 || strlen($password) > 72) throw new RuntimeException('Use a password between 12 and 72 bytes.');
            if (!in_array($role, ['admin', 'operator', 'viewer'], true)) throw new RuntimeException('Invalid role.');
            db()->beginTransaction();
            $q = db()->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)');
            $q->execute([$name, password_hash($password, PASSWORD_DEFAULT), $role]);
            audit($user, 'user_created', $name . ' (' . $role . ')');
            db()->commit();
            $_SESSION['notice'] = 'Staff account created. Share its credentials privately.';
        } elseif ($action === 'revoke_user') {
            if (!can($user['role'], 'users')) throw new RuntimeException('Only the owner can manage accounts.');
            $id = (int)($_POST['user_id'] ?? 0);
            db()->beginTransaction();
            $q = db()->prepare("UPDATE users SET active = 0 WHERE id = ? AND role <> 'owner' AND active = 1");
            $q->execute([$id]);
            if ($q->rowCount() !== 1) throw new RuntimeException('Account cannot be revoked.');
            audit($user, 'user_revoked', (string)$id);
            db()->commit();
            $_SESSION['notice'] = 'Access revoked. Existing sessions lose access on their next request.';
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        $_SESSION['error'] = $ex instanceof PDOException ? 'Database operation failed. Check for a duplicate username or incomplete schema.' : $ex->getMessage();
    }
    header('Location: dashboard.php', true, 303); exit;
}
$notice = $_SESSION['notice'] ?? ''; $error = $_SESSION['error'] ?? '';
unset($_SESSION['notice'], $_SESSION['error']);
$resources = null; $connection = false;
try {
    $connection = panel_ready();
    if ($connection) $resources = panel_request('GET', '/resources')['attributes'] ?? null;
} catch (Throwable $ex) { $error = $ex->getMessage(); }
$logs = db()->query('SELECT a.action, a.details, a.created_at, u.username FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 30')->fetchAll();
$users = can($user['role'], 'users') ? db()->query('SELECT id, username, role, active FROM users ORDER BY id')->fetchAll() : [];
$metrics = $resources['resources'] ?? [];
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Control room · GoldCraft</title><link rel="stylesheet" href="assets/site.css"></head>
<body class="staff-body"><div class="dashboard-shell"><aside class="sidebar"><a class="brand" href="index.html">▧ GoldCraft<span>CONTROL ROOM</span></a><nav aria-label="Dashboard navigation"><a href="#overview">◈ Overview</a><a href="#controls">▣ Server controls</a><a href="#activity">≡ Activity log</a><?php if (can($user['role'], 'users')): ?><a href="#team">♟ Staff accounts</a><?php endif; ?></nav><div class="sidebar-bottom"><strong><?=e($user['username'])?></strong><span class="role-tag"><?=e($user['role'])?></span><form action="logout.php" method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>"><button class="text-button">Sign out →</button></form></div></aside>
<main class="dashboard-main"><header class="page-heading" id="overview"><div><span class="eyebrow">YOUR SERVER, AT A GLANCE</span><h1>Control room<span class="gold-dot">.</span></h1><p>Welcome back, <?=e($user['username'])?>. Let's build something great.</p></div><a href="dashboard.php" class="outline-button">↻ Refresh status</a></header>
<?php if ($notice): ?><div class="notice" role="status"><?=e($notice)?></div><?php endif; ?><?php if ($error): ?><div class="notice error" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if (!$connection): ?><div class="notice">Pterodactyl is not connected. The owner must add the panel URL, server identifier and Client API key to the private configuration. Server actions remain unavailable.</div><?php endif; ?>
<div class="metric-grid"><article class="metric"><span>SERVER STATE</span><strong><?=e($resources['current_state'] ?? 'Unavailable')?></strong><small>Pterodactyl status</small></article><article class="metric"><span>CPU USAGE</span><strong><?=isset($metrics['cpu_absolute']) ? e(round($metrics['cpu_absolute'], 1)) . '%' : '—'?></strong><small>Current allocation usage</small></article><article class="metric"><span>MEMORY</span><strong><?=isset($metrics['memory_bytes']) ? e(round($metrics['memory_bytes'] / 1048576)) . ' MB' : '—'?></strong><small>Server process memory</small></article><article class="metric"><span>UPTIME</span><strong><?=isset($metrics['uptime']) ? e(round($metrics['uptime'] / 60000)) . ' min' : '—'?></strong><small>Since last start</small></article></div>
<section class="panel" id="controls"><div class="panel-heading"><div><span class="eyebrow">OPERATIONS</span><h2>Server controls</h2></div><span class="role-tag"><?=e($user['role'])?></span></div>
<?php if (can($user['role'], 'power')): ?><form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>"><input type="hidden" name="action" value="power"><label class="check-label"><input type="checkbox" name="confirm" value="yes" required> I understand this action can affect connected players.</label><div class="button-row"><button class="gold-button" name="signal" value="start" <?=!$connection ? 'disabled' : ''?>>Start server</button><button class="outline-button" name="signal" value="restart" <?=!$connection ? 'disabled' : ''?>>Restart</button><button class="danger-button" name="signal" value="stop" <?=!$connection ? 'disabled' : ''?>>Stop</button></div></form><?php else: ?><p>Your role has monitoring access. Ask the owner if you need power permissions.</p><?php endif; ?>
<?php if (can($user['role'], 'command')): ?><hr><form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>"><input type="hidden" name="action" value="command"><label for="command">Console command <span class="muted">· Owner only</span></label><div class="command-row"><input id="command" name="command" placeholder="say Welcome to GoldCraft!" maxlength="512" required autocomplete="off"><button class="gold-button" <?=!$connection ? 'disabled' : ''?>>Send command →</button></div><label class="check-label"><input type="checkbox" name="confirm" value="yes" required> I checked this command. World edits may be irreversible; no automatic undo is provided.</label><p class="fine-print">Use Minecraft server commands here. Natural-language control and live console output are not connected.</p></form><?php endif; ?></section>
<?php if (can($user['role'], 'users')): ?><section class="panel" id="team"><span class="eyebrow">YOUR PEOPLE</span><h2>Staff accounts</h2><p>Invite trusted friends by creating an account. Public registration is disabled.</p><form method="post" class="staff-form"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>"><input type="hidden" name="action" value="create_user"><div><label for="new-name">Username</label><input id="new-name" name="username" pattern="[A-Za-z0-9_]{3,32}" maxlength="32" autocomplete="off" required></div><div><label for="new-password">Initial password</label><input id="new-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></div><div><label for="new-role">Role</label><select id="new-role" name="role"><option value="viewer">Viewer · monitoring</option><option value="operator">Operator · monitoring</option><option value="admin">Admin · monitoring + power</option></select></div><button class="gold-button">Create account</button></form><p class="fine-print">Operators currently have the same access as viewers. Only owners can use the console and manage accounts.</p><div class="table-scroll"><table><thead><tr><th>Username</th><th>Role</th><th>Status</th><th>Access</th></tr></thead><tbody><?php foreach ($users as $member): ?><tr><td><?=e($member['username'])?></td><td><?=e($member['role'])?></td><td><?=$member['active'] ? 'Active' : 'Revoked'?></td><td><?php if ($member['role'] !== 'owner' && $member['active']): ?><form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>"><input type="hidden" name="action" value="revoke_user"><input type="hidden" name="user_id" value="<?=e($member['id'])?>"><button class="text-button">Revoke access</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
<section class="panel" id="activity"><span class="eyebrow">ACCOUNTABILITY, BUILT IN</span><h2>Recent activity</h2><p>Latest 30 actions. Times are UTC. “Accepted” means the panel received the request.</p><div class="table-scroll"><table><thead><tr><th>Staff member</th><th>Action</th><th>Details</th><th>Time (UTC)</th></tr></thead><tbody><?php foreach ($logs as $log): ?><tr><td><?=e($log['username'] ?? 'Unknown')?></td><td><?=e($log['action'])?></td><td class="log-detail"><?=e($log['details'])?></td><td><?=e($log['created_at'])?></td></tr><?php endforeach; ?><?php if (!$logs): ?><tr><td colspan="4">No activity yet. Staff actions will appear here.</td></tr><?php endif; ?></tbody></table></div></section><footer class="staff-footer">GOLDCRAFT NETWORK · PRIVATE STAFF WORKSPACE</footer></main></div></body></html>
