<?php
require __DIR__ . '/bootstrap.php';
secure_session();
$pages = [
    'overview' => ['title' => 'Overview', 'href' => 'dashboard.php', 'description' => 'Your world, at a glance.', 'icon' => 'grid'],
    'controls' => ['title' => 'Server controls', 'href' => 'controls.php', 'description' => 'Manage the next chapter of your server.', 'icon' => 'power'],
    'console' => ['title' => 'Console', 'href' => 'console.php', 'description' => 'Send a precise command to your world.', 'icon' => 'terminal', 'permission' => 'command'],
    'activity' => ['title' => 'Activity log', 'href' => 'activity.php', 'description' => 'A clear record of your team’s actions.', 'icon' => 'activity'],
    'team' => ['title' => 'Staff accounts', 'href' => 'staff.php', 'description' => 'The people building your world.', 'icon' => 'users', 'permission' => 'users'],
    'connection' => ['title' => 'Connection', 'href' => 'connection.php', 'description' => 'Connect GoldCraft to Pterodactyl.', 'icon' => 'link', 'permission' => 'users'],
];
if (!isset($staffPage, $pages[$staffPage])) { http_response_code(404); exit; }
try { $user = current_user(); } catch (Throwable $ex) { header('Location: login.php'); exit; }
if (!$user) { header('Location: login.php'); exit; }
$serverChoices = panel_servers();
if ($_SERVER['REQUEST_METHOD'] === 'POST') csrf();
$requestedServer = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['server'] ?? null) : ($_GET['server'] ?? null);
if ($requestedServer !== null) {
    if (!is_string($requestedServer) || !isset($serverChoices[$requestedServer])) { http_response_code(400); exit('Select a configured server.'); }
    $_SESSION['panel_server'] = $requestedServer;
}
$selectedServer = panel_server_id();
$selectedName = $serverChoices[$selectedServer] ?? 'GoldCraft Network';
$allowed = empty($pages[$staffPage]['permission']) || can($user['role'], $pages[$staffPage]['permission']);
if (!$allowed) { http_response_code(403); }
if (!$allowed && $_SERVER['REQUEST_METHOD'] === 'POST') { exit('Your role cannot access this page.'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'power') {
            if (!can($user['role'], 'power')) throw new RuntimeException('Your role cannot change server power.');
            if (!isset($_POST['server']) || !is_string($_POST['server']) || !isset($serverChoices[$_POST['server']])) throw new RuntimeException('Reload this page and select a configured server before sending an action.');
            $signal = (string)($_POST['signal'] ?? '');
            if (!in_array($signal, ['start', 'stop', 'restart'], true)) throw new RuntimeException('Invalid power action.');
            if (($_POST['confirm'] ?? '') !== 'yes') throw new RuntimeException('Confirm the power action first.');
            audit($user, 'power_requested', $selectedName . ' [' . $selectedServer . '] · ' . $signal);
            panel_request('POST', '/power', ['signal' => $signal]);
            audit($user, 'power_accepted', $selectedName . ' [' . $selectedServer . '] · ' . $signal);
            $_SESSION['notice'] = 'Request sent. Watch the live state and uptime below; acceptance does not confirm completion.';
        } elseif ($action === 'command') {
            if (!can($user['role'], 'command')) throw new RuntimeException('Only the owner can run console commands.');
            if (!isset($_POST['server']) || !is_string($_POST['server']) || !isset($serverChoices[$_POST['server']])) throw new RuntimeException('Reload this page and select a configured server before sending an action.');
            $command = trim((string)($_POST['command'] ?? ''));
            if (!$command || strlen($command) > 512 || preg_match('/[\x00-\x1f\x7f]/', $command)) throw new RuntimeException('Enter one command, up to 512 bytes.');
            if (($_POST['confirm'] ?? '') !== 'yes') throw new RuntimeException('Confirm the console command first.');
            audit($user, 'command_requested', $selectedName . ' [' . $selectedServer . '] · ' . $command);
            panel_request('POST', '/command', ['command' => $command]);
            audit($user, 'command_accepted', $selectedName . ' [' . $selectedServer . '] · ' . $command);
            $_SESSION['notice'] = 'Command accepted by Pterodactyl. This does not confirm its in-game result.';
        } elseif ($action === 'create_user') {
            if (!can($user['role'], 'users')) throw new RuntimeException('Only the owner can manage accounts.');
            $name = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $role = (string)($_POST['role'] ?? '');
            if (!preg_match('/\A[A-Za-z0-9_]{3,32}\z/', $name)) throw new RuntimeException('Username must contain 3–32 letters, numbers or underscores.');
            if (strlen($password) < 12 || strlen($password) > 72) throw new RuntimeException('Use a password between 12 and 72 bytes.');
            if (!in_array($role, ['owner', 'admin', 'operator', 'viewer'], true)) throw new RuntimeException('Invalid role.');
            db()->beginTransaction();
            staff_lock_owner($user);
            $q = db()->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)');
            $q->execute([$name, password_hash($password, PASSWORD_DEFAULT), $role]);
            audit($user, 'user_created', $name . ' (' . $role . ')');
            db()->commit();
            $_SESSION['notice'] = 'Staff account created. Share its credentials privately.';
        } elseif ($action === 'edit_user') {
            if (!can($user['role'], 'users')) throw new RuntimeException('Only the owner can manage accounts.');
            $id = (int)($_POST['user_id'] ?? 0);
            $name = trim((string)($_POST['username'] ?? ''));
            $role = (string)($_POST['role'] ?? '');
            $password = (string)($_POST['password'] ?? '');
            if (!preg_match('/\A[A-Za-z0-9_]{3,32}\z/', $name)) throw new RuntimeException('Username must contain 3–32 letters, numbers or underscores.');
            if (!in_array($role, ['owner', 'admin', 'operator', 'viewer'], true)) throw new RuntimeException('Invalid role.');
            if ($password !== '' && (strlen($password) < 12 || strlen($password) > 72)) throw new RuntimeException('Use a password between 12 and 72 bytes.');
            db()->beginTransaction();
            $q = db()->prepare('SELECT id, username, role, active, password_hash FROM users WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
            $q->execute([$user['id'], $id]);
            $locked = []; foreach ($q->fetchAll() as $row) $locked[(int)$row['id']] = $row;
            $actor = $locked[(int)$user['id']] ?? null; $target = $locked[$id] ?? null;
            if (!$actor || !$actor['active'] || $actor['role'] !== 'owner') throw new RuntimeException('Only the owner can manage accounts.');
            if (!$target || !$target['active']) throw new RuntimeException('Account is unavailable.');
            if ($target['role'] === 'owner' && $id !== (int)$user['id']) throw new RuntimeException('Another owner is protected. You cannot edit their account.');
            if ($id === (int)$user['id'] && $role !== 'owner') throw new RuntimeException('Your own account must remain an owner.');
            $hash = $password === '' ? $target['password_hash'] : password_hash($password, PASSWORD_DEFAULT);
            $q = db()->prepare('UPDATE users SET username = ?, role = ?, password_hash = ? WHERE id = ?');
            $q->execute([$name, $role, $hash, $id]);
            audit($user, 'user_updated', 'Account #' . $id . ': ' . $name . ' (' . $role . ')' . ($password !== '' ? '; password reset' : ''));
            db()->commit();
            if ($id === (int)$user['id']) $_SESSION['credential_version'] = hash('sha256', $name . "\0" . $role . "\0" . $hash);
            $_SESSION['notice'] = 'Account updated. Previous sessions must sign in again.';
        } elseif ($action === 'revoke_user') {
            if (!can($user['role'], 'users')) throw new RuntimeException('Only the owner can manage accounts.');
            $id = (int)($_POST['user_id'] ?? 0);
            db()->beginTransaction();
            staff_lock_owner($user, $id);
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
    header('Location: ' . $pages[$staffPage]['href'], true, 303); exit;
}
$notice = $_SESSION['notice'] ?? ''; $error = $_SESSION['error'] ?? '';
unset($_SESSION['notice'], $_SESSION['error']);
$configured = panel_ready(); $connected = false; $resources = null;
if ($allowed && $configured && in_array($staffPage, ['overview', 'controls', 'console', 'connection'], true)) {
    try {
        $resources = panel_request('GET', '/resources')['attributes'] ?? null;
        if (!is_array($resources) || !isset($resources['current_state'])) throw new RuntimeException('The panel returned an unexpected response. Check the server identifier.');
        $connected = true;
    } catch (Throwable $ex) { $error = $ex->getMessage(); }
}
$metrics = $resources['resources'] ?? [];
$logs = [];
if ($allowed && in_array($staffPage, ['overview', 'activity'], true)) {
    $limit = $staffPage === 'overview' ? 5 : 50;
    $q = db()->prepare('SELECT a.action, a.details, a.created_at, u.username FROM audit_log a LEFT JOIN users u ON u.id = a.user_id' . ($staffPage === 'activity' ? ' WHERE a.details LIKE ?' : '') . ' ORDER BY a.id DESC LIMIT ' . $limit);
    $q->execute($staffPage === 'activity' ? ['%[' . $selectedServer . ']%'] : []); $logs = $q->fetchAll();
}
$members = $allowed && $staffPage === 'team' ? db()->query('SELECT id, username, role, active FROM users ORDER BY active DESC, id')->fetchAll() : [];
$state = $resources['current_state'] ?? 'Unavailable';
$connectionLabel = $connected ? 'Connected' : ($configured ? 'Configured' : 'Not connected');
$connectionClass = $connected ? 'is-connected' : 'is-pending';
function staff_lock_owner(array $user, int $target = 0): void {
    $q = db()->prepare('SELECT id, role, active FROM users WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
    $q->execute([$user['id'], $target]);
    foreach ($q->fetchAll() as $row) if ((int)$row['id'] === (int)$user['id'] && $row['active'] && $row['role'] === 'owner') return;
    throw new RuntimeException('Only the owner can manage accounts.');
}
function staff_icon(string $name): string {
    $paths = [
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'power' => '<path d="M12 3v9m-6.4-6.4a9 9 0 1 0 12.8 0"/>',
        'terminal' => '<rect x="3" y="4" width="18" height="16" rx="3"/><path d="m7 9 3 3-3 3m6 0h4"/>',
        'activity' => '<path d="M4 5h16M4 12h10M4 19h16m-1-9 2 2-2 2"/>',
        'users' => '<circle cx="9" cy="8" r="3"/><path d="M3 21v-2a6 6 0 0 1 12 0v2m1-16a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 5v2"/>',
        'link' => '<path d="m10 13 4-4m-6 6-1 1a4.2 4.2 0 0 1-6-6l4-4a4.2 4.2 0 0 1 6 0m2 3 1-1a4.2 4.2 0 0 1 6 6l-4 4a4.2 4.2 0 0 1-6 0" transform="translate(1 1)"/>',
        'arrow' => '<path d="M5 12h14m-5-5 5 5-5 5"/>',
        'refresh' => '<path d="M20 7v5h-5M4 17v-5h5m-4-4a8 8 0 0 1 13-3l2 3M4 16l2 3a8 8 0 0 0 13-3"/>',
        'chip' => '<rect x="6" y="6" width="12" height="12" rx="3"/><path d="M9 2v4m6-4v4M9 18v4m6-4v4M2 9h4m-4 6h4m12-6h4m-4 6h4"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'memory' => '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M7 10v4m5-4v4m5-4v4M7 18v3m5-3v3m5-3v3"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a20 20 0 0 1 0 18 20 20 0 0 1 0-18"/>',
        'shield' => '<path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Zm-4 9 3 3 5-6"/>',
    ];
    return '<svg class="gc-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? $paths['grid']) . '</svg>';
}
function staff_csrf(): void {
    echo '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
    if (panel_server_id() !== '') echo '<input type="hidden" name="server" value="' . e(panel_server_id()) . '">';
}
function staff_activity(array $logs): void { ?>
<div class="gc-table-wrap"><table><thead><tr><th>Staff member</th><th>Action</th><th>Details</th><th>Time · UTC</th></tr></thead><tbody>
<?php foreach ($logs as $log): ?><tr><td><span class="gc-person-dot"><?=e(strtoupper(substr($log['username'] ?? '?', 0, 1)))?></span><?=e($log['username'] ?? 'Unknown')?></td><td><span class="gc-action-label"><?=e(str_replace('_', ' ', $log['action']))?></span></td><td class="gc-log-detail"><?=e($log['details'])?></td><td class="gc-time"><?=e($log['created_at'])?></td></tr><?php endforeach; ?>
<?php if (!$logs): ?><tr><td colspan="4"><div class="gc-empty">Your story starts here.<small>Staff actions will appear in this log.</small></div></td></tr><?php endif; ?>
</tbody></table></div><?php }
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?=e($pages[$staffPage]['title'])?> · GoldCraft</title><link rel="stylesheet" href="assets/dashboard.css?v=4"></head>
<body class="gc-workspace"><a class="gc-skip" href="#workspace">Skip to content</a><div class="gc-shell">
<aside class="gc-sidebar"><a class="gc-brand" href="dashboard.php"><span class="gc-brand-mark">G<span></span></span><span>GoldCraft<small>STAFF WORKSPACE</small></span></a>
<div class="gc-world"><span class="gc-world-mark"><?=staff_icon('globe')?></span><div><strong><?=e($selectedName)?></strong><small>Minecraft Bedrock</small></div><span class="gc-live-dot <?=$state === 'running' ? 'online' : ''?>"></span></div>
<p class="gc-nav-label">SERVERS</p><nav aria-label="Servers"><?php foreach ($serverChoices as $id=>$name): ?><a href="controls.php?server=<?=e($id)?>" class="gc-server-link" <?=$id === $selectedServer ? 'data-selected="true"' : ''?>><?=staff_icon('globe')?><span><?=e($name)?></span></a><?php endforeach; ?></nav><p class="gc-nav-label">WORKSPACE</p><nav aria-label="Dashboard navigation"><?php foreach ($pages as $key => $page): if (!empty($page['permission']) && !can($user['role'], $page['permission'])) continue; ?><a href="<?=e($page['href'])?>" <?=$staffPage === $key ? 'aria-current="page"' : ''?>><?=staff_icon($page['icon'])?><span><?=e($page['title'])?></span><?php if ($staffPage === $key): ?><i></i><?php endif; ?></a><?php endforeach; ?></nav>
<div class="gc-sidebar-bottom"><a class="gc-public-link" href="index.html"><?=staff_icon('globe')?>Public website<?=staff_icon('arrow')?></a><div class="gc-profile"><span class="gc-avatar"><?=e(strtoupper(substr($user['username'], 0, 2)))?></span><div><strong><?=e($user['username'])?></strong><small><?=e(ucfirst($user['role']))?></small></div><form action="logout.php" method="post"><?php staff_csrf(); ?><button title="Sign out" aria-label="Sign out"><?=staff_icon('arrow')?></button></form></div></div></aside>
<div class="gc-content"><header class="gc-topbar"><div><span>Workspace</span><b>/</b><strong><?=e($pages[$staffPage]['title'])?></strong></div><?php if ($serverChoices): ?><form class="gc-server-switch" method="get" action="<?=e($pages[$staffPage]['href'])?>"><label for="server-select">Server</label><select id="server-select" name="server" aria-label="Select server"><?php foreach ($serverChoices as $id => $name): ?><option value="<?=e($id)?>" <?=$id === $selectedServer ? 'selected' : ''?>><?=e($name)?></option><?php endforeach; ?></select><button class="gc-switch-button">Switch</button></form><?php endif; ?><span class="gc-connection <?=$connectionClass?>"><i></i>Pterodactyl · <?=e($connectionLabel)?></span></header>
<main class="gc-main" id="workspace"><header class="gc-page-heading"><div><span class="gc-kicker"><?= $staffPage === 'overview' ? 'WELCOME TO YOUR WORLD' : 'GOLDCRAFT WORKSPACE' ?></span><h1><?=$allowed ? e($pages[$staffPage]['title']) : 'Access restricted'?><span>.</span></h1><p><?=e($pages[$staffPage]['description'])?></p></div><?php if ($allowed && in_array($staffPage, ['overview', 'controls', 'console', 'connection'], true)): ?><a class="gc-button gc-button-secondary" href="<?=e($pages[$staffPage]['href'])?>"><?=staff_icon('refresh')?>Refresh status</a><?php endif; ?></header>
<?php if ($allowed && $serverChoices): ?><section class="gc-server-hub" data-server="<?=e($selectedServer)?>"><div class="gc-hub-heading"><div><span class="gc-kicker">SERVER WORKSPACE</span><h2><?=e($selectedName)?></h2><p data-live-note>Checking live status…</p></div><strong class="gc-state-badge" data-live="state"><?=e(ucfirst($state))?></strong></div><nav class="gc-server-tabs" aria-label="Selected server"><?php foreach (['controls'=>'Control room','console'=>'Commands','activity'=>'Activity'] as $key=>$label): if ($key === 'console' && !can($user['role'],'command')) continue; ?><a href="<?=e($pages[$key]['href'])?>?server=<?=e($selectedServer)?>" <?=$staffPage === $key ? 'aria-current="page"' : ''?>><?=e($label)?></a><?php endforeach; ?></nav></section><?php endif; ?>
<?php if ($notice): ?><div class="gc-notice" role="status"><?=staff_icon('shield')?><span><?=e($notice)?></span></div><?php endif; ?><?php if ($error): ?><div class="gc-notice gc-notice-error" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if (!$allowed): ?><section class="gc-card gc-restricted"><?=staff_icon('shield')?><h2>This page needs additional permissions.</h2><p>Ask the server owner if you need access.</p><a class="gc-button gc-button-primary" href="dashboard.php">Back to overview <?=staff_icon('arrow')?></a></section>
<?php elseif ($staffPage === 'overview'): ?>
<section class="gc-welcome"><div><span class="gc-eyebrow">YOUR NEXT CHAPTER</span><h2>Welcome back, <?=e($user['username'])?>.</h2><p>One world. Your people. Everything in its place.</p><a href="controls.php" class="gc-button gc-button-primary">Open server controls <?=staff_icon('arrow')?></a></div><div class="gc-voxel-art" aria-hidden="true"><span></span><span></span><span></span><i>BUILD SOMETHING GREAT</i></div></section>
<div class="gc-section-title"><h2>Server overview</h2><span>Live data from Pterodactyl</span></div><div class="gc-metrics">
<?php $cards = [['power', 'SERVER STATE', ucfirst($state), $connected ? 'Reported by your panel' : 'Connect your panel to begin'], ['chip', 'CPU USAGE', isset($metrics['cpu_absolute']) ? round($metrics['cpu_absolute'], 1) . '%' : '—', 'Current server usage'], ['memory', 'MEMORY', isset($metrics['memory_bytes']) ? round($metrics['memory_bytes'] / 1048576) . ' MB' : '—', 'Server process memory'], ['clock', 'UPTIME', isset($metrics['uptime']) ? round($metrics['uptime'] / 60000) . ' min' : '—', 'Time since last start']]; foreach ($cards as [$icon, $label, $value, $caption]): ?><article class="gc-metric"><div><?=staff_icon($icon)?><span><?=e($label)?></span></div><strong data-live="<?=e(match($label) { 'SERVER STATE'=>'state','CPU USAGE'=>'cpu','MEMORY'=>'memory','UPTIME'=>'uptime',default=>'' })?>"><?=e($value)?></strong><small><?=e($caption)?></small></article><?php endforeach; ?></div>
<?php if (!$configured): ?><section class="gc-setup-banner"><span class="gc-setup-icon"><?=staff_icon('link')?></span><div><h3>Your control room is ready. Connect your server.</h3><p>Pterodactyl is not connected. Live metrics and server actions become available after setup.</p></div><?php if (can($user['role'], 'users')): ?><a href="connection.php" class="gc-button gc-button-secondary">Set up connection <?=staff_icon('arrow')?></a><?php endif; ?></section><?php endif; ?>
<div class="gc-section-title"><h2>Jump back in</h2><span>Less searching. More building.</span></div><div class="gc-quick-grid"><?php foreach (['controls', 'activity', can($user['role'], 'users') ? 'team' : 'overview'] as $key): if ($key === 'overview') continue; $page = $pages[$key]; ?><a class="gc-quick-card" href="<?=e($page['href'])?>"><span><?=staff_icon($page['icon'])?></span><h3><?=e($page['title'])?></h3><p><?=e($page['description'])?></p><?=staff_icon('arrow')?></a><?php endforeach; ?></div>
<section class="gc-card"><div class="gc-card-heading"><div><h2>Recent activity</h2><p>The latest five actions in your workspace.</p></div><a class="gc-text-link" href="activity.php">View all <?=staff_icon('arrow')?></a></div><?php staff_activity($logs); ?></section>
<?php elseif ($staffPage === 'controls'): ?>
<?php if (can($user['role'], 'power')): ?><form method="post" class="gc-power-bar"><?php staff_csrf(); ?><input type="hidden" name="action" value="power"><label class="gc-check"><input type="checkbox" name="confirm" value="yes" required><span>Confirm power action for <?=e($selectedName)?></span></label><div><button class="gc-button gc-button-primary" name="signal" value="start" <?=!$connected ? 'disabled' : ''?>><?=staff_icon('power')?>Start server</button><button class="gc-button gc-button-secondary" name="signal" value="restart" <?=!$connected ? 'disabled' : ''?>><?=staff_icon('refresh')?>Restart server</button><button class="gc-button gc-button-danger" name="signal" value="stop" <?=!$connected ? 'disabled' : ''?>>Stop server</button></div></form><?php endif; ?>
<div class="gc-control-room"><section class="gc-card gc-stream"><div class="gc-card-heading"><div><span class="gc-kicker">LIVE CONSOLE</span><h2><?=e($selectedName)?></h2></div><span class="gc-pill" data-live="state"><?=e(ucfirst($state))?></span></div><?php if (can($user['role'],'command')): ?><pre class="gc-console-output" data-console>Connecting to server console…</pre><?php if ($configured): ?><a class="gc-text-link gc-panel-link" href="<?=e(panel_base_url(config()['panel']) . '/server/' . rawurlencode($selectedServer))?>" target="_blank" rel="noopener noreferrer">Open Pterodactyl ↗</a><?php endif; ?><form method="post"><?php staff_csrf(); ?><input type="hidden" name="action" value="command"><label for="command">Console command</label><div class="gc-command-row"><span aria-hidden="true">&gt;</span><input id="command" name="command" placeholder="say Welcome to GoldCraft!" maxlength="512" required autocomplete="off" spellcheck="false"><button class="gc-button gc-button-primary" <?=!$connected ? 'disabled' : ''?>>Send</button></div><label class="gc-check"><input type="checkbox" name="confirm" value="yes" required><span>I checked this command before sending.</span></label></form><?php else: ?><div class="gc-empty">Console access is reserved for owners.<small>Live server metrics are available alongside.</small></div><?php endif; ?></section><aside class="gc-resource-stack"><?php foreach (['uptime'=>'Uptime','cpu'=>'CPU usage','memory'=>'Memory','disk'=>'Disk usage','network'=>'Network traffic'] as $key=>$label): ?><article class="gc-metric"><span><?=e($label)?></span><strong data-live="<?=e($key)?>">—</strong></article><?php endforeach; ?></aside></div>
<?php elseif ($staffPage === 'console'): ?>
<section class="gc-card gc-console-card"><div class="gc-console-top"><span><i></i><i></i><i></i></span><strong>GOLDCRAFT / COMMAND WORKSPACE</strong><span class="gc-pill" data-live="state"><?=e(ucfirst($state))?></span></div><div class="gc-console-intro"><span>&gt;_</span><h2>Your command. Your world.</h2><p>Send a Minecraft server command through Pterodactyl. Live output is streamed below. Commands are recorded in the activity log.</p></div><pre class="gc-console-output" data-console>Connecting to server console…</pre><?php if ($configured): ?><a class="gc-text-link gc-panel-link" href="<?=e(panel_base_url(config()['panel']) . '/server/' . rawurlencode($selectedServer))?>" target="_blank" rel="noopener noreferrer">Open Pterodactyl ↗</a><?php endif; ?><form method="post"><?php staff_csrf(); ?><input type="hidden" name="action" value="command"><label for="command">Console command <small>Owner only</small></label><div class="gc-command-row"><span aria-hidden="true">&gt;</span><input id="command" name="command" placeholder="say Welcome to GoldCraft!" maxlength="512" required autocomplete="off" spellcheck="false"><button class="gc-button gc-button-primary" <?=!$connected ? 'disabled' : ''?>>Send command <?=staff_icon('arrow')?></button></div><label class="gc-check"><input type="checkbox" name="confirm" value="yes" required><span>I checked this command. World edits may be irreversible; automatic undo is not available.</span></label></form></section><div class="gc-note"><?=staff_icon('shield')?><p>Commands are recorded in the activity log. Keep passwords and API keys out of commands. Natural-language control will be added separately.</p></div>
<?php elseif ($staffPage === 'activity'): ?>
<section class="gc-card"><div class="gc-card-heading"><div><span class="gc-kicker">ACCOUNTABILITY, BUILT IN</span><h2>Every action has a story.</h2><p>Latest 50 actions · Times are UTC · “Accepted” means the panel received a request.</p></div><span class="gc-count"><?=count($logs)?> entries</span></div><?php staff_activity($logs); ?></section>
<?php elseif ($staffPage === 'team'): ?>
<div class="gc-team-summary"><div><?=staff_icon('users')?><strong><?=count(array_filter($members, fn($member) => (bool)$member['active']))?></strong><span>Active staff</span></div><div><?=staff_icon('shield')?><strong>Invite only</strong><span>You decide who gets access.</span></div></div>
<section class="gc-card"><div class="gc-card-heading"><div><span class="gc-kicker">GROW YOUR TEAM</span><h2>Create a staff account</h2><p>Give a trusted friend their own login and permissions.</p></div><span class="gc-pill">Owner only</span></div><form method="post" class="gc-staff-form"><?php staff_csrf(); ?><input type="hidden" name="action" value="create_user"><div><label for="new-name">Username</label><input id="new-name" name="username" pattern="[A-Za-z0-9_]{3,32}" maxlength="32" placeholder="e.g. alex_builder" autocomplete="off" required></div><div><label for="new-password">Initial password</label><input id="new-password" name="password" type="password" minlength="12" maxlength="72" placeholder="At least 12 characters" autocomplete="new-password" required></div><div><label for="new-role">Role</label><select id="new-role" name="role"><option value="viewer">Viewer · monitoring</option><option value="operator">Operator · monitoring</option><option value="admin">Admin · monitoring + power</option><option value="owner">Owner · full access</option></select></div><div class="gc-form-footer"><p>Only owners can send commands and manage accounts.</p><button class="gc-button gc-button-primary">Create account <?=staff_icon('arrow')?></button></div></form></section>
<section class="gc-card"><div class="gc-card-heading"><div><h2>Your team</h2><p>Revoked accounts lose access on their next request. Operators currently have monitoring access.</p></div><span class="gc-count"><?=count($members)?> members</span></div><div class="gc-table-wrap"><table><thead><tr><th>Staff member</th><th>Role</th><th>Status</th><th>Access</th></tr></thead><tbody><?php foreach ($members as $member): ?><tr><td><span class="gc-person-dot"><?=e(strtoupper(substr($member['username'], 0, 1)))?></span><strong><?=e($member['username'])?></strong></td><td><span class="gc-role"><?=e($member['role'])?></span></td><td><span class="gc-status <?=$member['active'] ? 'active' : ''?>"><i></i><?=$member['active'] ? 'Active' : 'Revoked'?></span></td><td><?php if ($member['role'] !== 'owner' && $member['active']): ?><form method="post"><?php staff_csrf(); ?><input type="hidden" name="action" value="revoke_user"><input type="hidden" name="user_id" value="<?=e($member['id'])?>"><button class="gc-revoke">Revoke access</button></form><?php else: ?><span class="gc-muted"><?=$member['role'] === 'owner' ? 'Owner account' : 'Access removed'?></span><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php if ($staffPage === 'team'): ?><section class="gc-card"><div class="gc-card-heading"><div><h2>Account settings</h2><p>Owners can manage staff and grant Owner. Another owner’s account is protected. Leave password empty to keep it.</p></div></div><div class="gc-account-grid"><?php foreach ($members as $member): if (!$member['active']) continue; ?><article class="gc-account"><h3><?=e($member['username'])?> <span class="gc-role"><?=e($member['role'])?></span></h3><?php if ($member['role'] === 'owner' && (int)$member['id'] !== (int)$user['id']): ?><p>Protected owner account</p><?php else: ?><form method="post"><?php staff_csrf(); ?><input type="hidden" name="action" value="edit_user"><input type="hidden" name="user_id" value="<?=e($member['id'])?>"><label>Username<input name="username" value="<?=e($member['username'])?>" pattern="[A-Za-z0-9_]{3,32}" required></label><label>Role<select name="role"><?php foreach (['owner','admin','operator','viewer'] as $role): if ((int)$member['id'] === (int)$user['id'] && $role !== 'owner') continue; ?><option value="<?=e($role)?>" <?=$member['role'] === $role ? 'selected' : ''?>><?=e(ucfirst($role))?></option><?php endforeach; ?></select></label><label>New password<input name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" placeholder="Keep current password"></label><button class="gc-button gc-button-primary">Save account</button></form><?php endif; ?></article><?php endforeach; ?></div></section><?php endif; ?>
<?php elseif ($staffPage === 'connection'): $panelConfig = config()['panel'] ?? []; ?>
<section class="gc-connection-hero"><span class="gc-setup-icon"><?=staff_icon('link')?></span><div><span class="gc-kicker">CONNECT YOUR WORLD</span><h2><?=$connected ? 'Your server is connected.' : 'A few details. One connected workspace.'?></h2><p><?=$connected ? 'GoldCraft can read the server’s live resources. Power and console actions still follow each staff member’s role.' : 'Use your Pterodactyl Client API to bring live metrics and server controls into GoldCraft.'?></p></div><span class="gc-pill <?=$connectionClass?>"><?=e($connectionLabel)?></span></section>
<div class="gc-connection-grid"><section class="gc-card"><div class="gc-card-heading"><div><h2>Connect in three steps</h2><p>Keep the API key in your protected configuration file.</p></div></div><ol class="gc-steps"><li><span>01</span><div><h3>Copy your panel URL and server ID</h3><p>Open your server in Pterodactyl. For <code>https://panel.example.com/server/1a7ce997</code>, use <code>https://panel.example.com</code> as the URL and <code>1a7ce997</code> as the server identifier.</p></div></li><li><span>02</span><div><h3>Create a Client API key</h3><p>In Pterodactyl, open <strong>Account → API Credentials</strong> (<code>/account/api</code>). Name the key “GoldCraft”. Use an account limited to this server with console, power and monitoring access.</p><p>Use a Client key, not an Application key. If you restrict IPs, allow the website hosting server’s outbound IP.</p></div></li><li><span>03</span><div><h3>Update your config and verify</h3><p>In <code>mine/config.php</code>, fill in the existing <code>panel</code> section shown below. Save the file, then refresh this page. Verification only reads server status.</p></div></li></ol><pre class="gc-code"><code>'panel' =&gt; [
    'url'    =&gt; 'https://panel.example.com',
    'server' =&gt; '1a7ce997',
    'key'    =&gt; 'YOUR_CLIENT_API_KEY',
],</code></pre><div class="gc-form-footer"><a class="gc-button gc-button-primary" href="connection.php"><?=staff_icon('refresh')?>Verify connection</a><a class="gc-text-link" href="https://docs.pterodactyl.io/v1/api" target="_blank" rel="noopener noreferrer">Pterodactyl API documentation ↗</a></div></section>
<div><section class="gc-card gc-config-status"><span class="gc-kicker">CONNECTION CHECKLIST</span><h2>Your configuration</h2><?php foreach (['url' => 'Panel URL', 'server' => 'Server identifier', 'key' => 'Client API key'] as $field => $label): ?><div><span><?=e($label)?></span><strong class="<?=empty($panelConfig[$field]) ? '' : 'complete'?>"><?=($field === 'server' ? !$serverChoices : empty($panelConfig[$field])) ? 'Not set' : 'Added'?></strong></div><?php endforeach; ?><div><span>Configured servers</span><strong><?=count($serverChoices)?></strong></div><div><span>API transport</span><strong><?=e(strtoupper(parse_url($panelConfig['url'] ?? '', PHP_URL_SCHEME) ?: 'Not set'))?></strong></div><div><span>Live API response</span><strong class="<?=$connected ? 'complete' : ''?>"><?=$connected ? 'Verified' : 'Not verified'?></strong></div><p>The API key is never displayed here or sent to the browser.</p></section><section class="gc-help-card"><?=staff_icon('shield')?><h3>Built for your team</h3><p>GoldCraft roles control who can monitor, change power, run commands or manage staff. The API key stays on the backend.</p></section></div></div>
<?php endif; ?>
<footer class="gc-footer"><span><i></i>GOLDCRAFT NETWORK</span><span>YOUR WORLD. YOUR WORKSPACE.</span></footer></main></div></div><script src="assets/workspace.js?v=1" defer></script></body></html>
