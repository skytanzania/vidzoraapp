<?php
/*
 * ============================================================================
 *  VIDZORA AI STUDIO — admin.php (full management panel)
 *  SKY TANZANIA TECHNOLOGY
 *
 *  Put this file in the SAME folder as api.php. It uses api.php's settings
 *  (database, fal.ai, Google Play…) so nothing has to be configured twice.
 *
 *  First visit: create the OWNER account. You need the setup key, which is
 *  ADMIN_PASSWORD in api.php (change it from CHANGE_ME_STRONG_PASSWORD first).
 *
 *  Roles:  owner   — everything, including staff accounts
 *          admin   — everything except staff accounts
 *          support — users (view), videos, reports
 *          finance — users (view), credits, payments, ledger
 * ============================================================================
 */

define('VIDZORA_NO_ROUTER', true);
require __DIR__ . '/api.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

session_name('VIDZORA_ADMIN');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = rand_token(16);

const A_ROLES = [
    'owner'   => ['*'],
    'admin'   => ['dash', 'users', 'users_edit', 'credits', 'jobs', 'jobs_edit', 'reports', 'models', 'products', 'payments', 'ledger', 'settings', 'system', 'log'],
    'support' => ['dash', 'users', 'jobs', 'jobs_edit', 'reports'],
    'finance' => ['dash', 'users', 'credits', 'payments', 'ledger'],
];
const A_PER = 50;

// ------------------------------------------------------------------ helpers
function a_schema(): void {
    if (setting('admin_schema') === '2') return;
    $E = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    db()->exec("CREATE TABLE IF NOT EXISTS admins (
        id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(60) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL DEFAULT '',
        pass_hash VARCHAR(255) NOT NULL, role ENUM('owner','admin','support','finance') NOT NULL DEFAULT 'support',
        active TINYINT NOT NULL DEFAULT 1, last_login DATETIME NULL, last_ip VARCHAR(45) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL) $E");
    db()->exec("CREATE TABLE IF NOT EXISTS admin_log (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, admin_id INT NOT NULL, admin_name VARCHAR(60) NOT NULL DEFAULT '',
        action VARCHAR(60) NOT NULL, detail VARCHAR(1000) NOT NULL DEFAULT '', ip VARCHAR(45) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL, INDEX(admin_id), INDEX(created_at)) $E");
    setting_set('admin_schema', '2');
}
function a_me(): ?array {
    static $me = false;
    if ($me !== false) return $me;
    $me = null;
    if (!empty($_SESSION['aid'])) {
        $me = row("SELECT * FROM admins WHERE id=? AND active=1", [(int)$_SESSION['aid']]);
        if (!$me || ($_SESSION['aver'] ?? '') !== substr($me['pass_hash'], -12)) { $me = null; unset($_SESSION['aid']); }
    }
    return $me;
}
function a_can(string $perm): bool {
    $me = a_me();
    if (!$me) return false;
    $perms = A_ROLES[$me['role']] ?? [];
    return in_array('*', $perms, true) || in_array($perm, $perms, true);
}
function a_need(string $perm): void {
    if (a_can($perm)) return;
    a_head('No access');
    echo '<div class="card"><h2>No access</h2><p class="mute">Your role (' . h(a_me()['role'] ?? '') . ') cannot open this page.</p></div>';
    a_foot(); exit;
}
function a_audit(string $action, string $detail = ''): void {
    $me = a_me();
    q("INSERT INTO admin_log (admin_id, admin_name, action, detail, ip, created_at) VALUES (?,?,?,?,?,?)",
        [$me['id'] ?? 0, $me['username'] ?? '-', $action, mb_substr($detail, 0, 1000), client_ip(), now()]);
}
function a_url(array $p = []): string { return 'admin.php' . ($p ? '?' . http_build_query($p) : ''); }
function a_flash(string $msg, string $type = 'ok'): void { $_SESSION['flash'] = [$msg, $type]; }
function a_go(string $url): void { header('Location: ' . $url); exit; }
function a_back(string $msg, string $type = 'ok'): void {
    a_flash($msg, $type);
    $ref = (string)($_POST['back'] ?? '');
    a_go($ref !== '' && strpos($ref, 'admin.php') === 0 ? $ref : a_url());
}
function a_csrf(): string { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><input type="hidden" name="back" value="' . h(basename($_SERVER['PHP_SELF']) . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '')) . '">'; }
function a_post_ok(): bool { return $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']); }
function a_int(string $k, int $def = 0): int { return isset($_REQUEST[$k]) ? (int)$_REQUEST[$k] : $def; }
function a_str(string $k, int $max = 500): string { $v = $_REQUEST[$k] ?? ''; return is_array($v) ? '' : mb_substr(trim((string)$v), 0, $max); }
function a_num($n): string { return number_format((float)$n); }
function a_ago(?string $dt): string {
    if (!$dt) return '—';
    $s = time() - strtotime($dt . ' UTC');
    if ($s < 60) return 'just now';
    if ($s < 3600) return floor($s / 60) . ' min ago';
    if ($s < 86400) return floor($s / 3600) . ' h ago';
    if ($s < 86400 * 30) return floor($s / 86400) . ' d ago';
    return substr($dt, 0, 10);
}
function a_tag(string $status): string {
    $c = ['completed' => 'ok', 'paid' => 'ok', 'open' => 'w', 'failed' => 'bad', 'processing' => 'info', 'queued' => 'w', 'pending' => 'w', 'closed' => ''][$status] ?? '';
    return '<span class="tag ' . $c . '">' . h($status) . '</span>';
}
function a_page(): int { return max(1, a_int('pg', 1)); }
function a_pager(int $total, int $per = A_PER): string {
    $pages = (int)ceil($total / $per);
    if ($pages <= 1) return '<p class="mute">' . a_num($total) . ' total</p>';
    $cur = a_page();
    $q = $_GET; $out = '<div class="pager"><span class="mute">' . a_num($total) . ' total · page ' . $cur . ' of ' . $pages . '</span> ';
    foreach ([1, $cur - 1, $cur + 1, $pages] as $i => $p) {
        if ($p < 1 || $p > $pages || ($i === 1 && $p === 1) || ($i === 2 && $p === $pages)) continue;
        $q['pg'] = $p;
        $label = [0 => '« First', 1 => '‹ Prev', 2 => 'Next ›', 3 => 'Last »'][$i];
        if ($p !== $cur) $out .= '<a class="btn s g" href="' . h(a_url($q)) . '">' . $label . '</a> ';
    }
    return $out . '</div>';
}
function a_csv(string $name, array $header, iterable $rows): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '-' . gmdate('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header);
    foreach ($rows as $r) fputcsv($out, array_values($r));
    fclose($out); exit;
}
function a_video_url(array $j): string { return $j['local_file'] ? BASE_URL . '/videos/' . $j['local_file'] : (string)$j['video_url']; }
function a_dir_size(string $dir): int {
    if (!is_dir($dir)) return 0;
    $size = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) $size += $f->getSize();
    return $size;
}
function a_bytes(int $b): string { foreach (['B', 'KB', 'MB', 'GB'] as $u) { if ($b < 1024) return round($b, 1) . ' ' . $u; $b /= 1024; } return round($b, 1) . ' TB'; }
function a_limit(string $key, int $max, int $win): bool {
    q("DELETE FROM attempts WHERE created_at < ?", [gmdate('Y-m-d H:i:s', time() - 86400)]);
    $n = (int)val("SELECT COUNT(*) FROM attempts WHERE k=? AND created_at > ?", [$key, gmdate('Y-m-d H:i:s', time() - $win)]);
    if ($n >= $max) return false;
    q("INSERT INTO attempts (k, created_at) VALUES (?,?)", [$key, now()]);
    return true;
}

// ------------------------------------------------------------------ layout
function a_head(string $title): void {
    $me = a_me(); $p = $_GET['p'] ?? 'dash';
    $open = $me ? (int)val("SELECT COUNT(*) FROM reports WHERE status='open'") : 0;
    $nav = [
        'dash' => ['Dashboard', '▦', 'dash'], 'users' => ['Users', '👤', 'users'], 'jobs' => ['Videos', '🎬', 'jobs'],
        'reports' => ['Reports' . ($open ? ' <b class="badge">' . $open . '</b>' : ''), '⚑', 'reports'],
        'models' => ['AI Models', '✦', 'models'], 'products' => ['Products', '🏷', 'products'],
        'payments' => ['Payments', '💳', 'payments'], 'ledger' => ['Credits ledger', '⚡', 'ledger'],
        'settings' => ['Settings', '⚙', 'settings'], 'system' => ['System', '🛠', 'system'],
        'admins' => ['Staff', '🛡', '*'], 'log' => ['Activity log', '🧾', 'log'],
    ];
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>' . h($title) . ' · VIDZORA Admin</title><style>
:root{--bg:#07060d;--side:#0d0b18;--card:#12101f;--card2:#191629;--line:#262238;--text:#eeeaf8;--mute:#9a93b5;--a:#8b5cf6;--b:#22d3ee;--ok:#22c55e;--bad:#ef4444;--w:#f59e0b}
*{box-sizing:border-box}html,body{margin:0}body{font:14px/1.5 Inter,system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--text)}
a{color:var(--b);text-decoration:none}a:hover{text-decoration:underline}
.layout{display:flex;min-height:100vh}.side{width:230px;background:var(--side);border-right:1px solid var(--line);padding:18px 12px;position:sticky;top:0;height:100vh;overflow:auto;flex-shrink:0}
.logo{font-weight:900;font-size:19px;letter-spacing:1px;background:linear-gradient(90deg,var(--a),var(--b));-webkit-background-clip:text;color:transparent;padding:4px 10px 16px}
.side a.nav{display:flex;gap:10px;align-items:center;padding:9px 12px;border-radius:10px;color:var(--mute);font-weight:600;margin:2px 0}.side a.nav:hover{background:var(--card);text-decoration:none;color:var(--text)}
.side a.nav.on{background:linear-gradient(90deg,rgba(139,92,246,.28),rgba(34,211,238,.10));color:var(--text)}.side .ico{width:20px;text-align:center}
.badge{background:var(--bad);color:#fff;border-radius:99px;padding:0 7px;font-size:11px;margin-left:auto}
.me{border-top:1px solid var(--line);margin-top:14px;padding:12px 10px 0;color:var(--mute);font-size:13px}
.main{flex:1;min-width:0;padding:22px 26px}.top{display:flex;align-items:center;gap:12px;margin-bottom:14px}.top h1{font-size:22px;margin:0;flex:1}
.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:18px;margin:0 0 16px}.card h3{margin:0 0 12px;font-size:15px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px}.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:16px}
.stat{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px}.stat .v{font-size:26px;font-weight:800;display:block;margin-top:4px}.stat .s{color:var(--mute);font-size:12px}
input,select,textarea{width:100%;padding:9px 11px;border-radius:10px;border:1px solid var(--line);background:#0b0915;color:var(--text);font:inherit;margin:3px 0 10px}
textarea{min-height:80px;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px}label{color:var(--mute);font-size:12.5px;font-weight:600}
input[type=checkbox]{width:auto;margin:0 6px 0 0}
.btn{display:inline-block;border:0;border-radius:10px;padding:9px 16px;font-weight:700;cursor:pointer;color:#fff;background:linear-gradient(90deg,var(--a),#6d28d9);font-size:13.5px;text-decoration:none!important;white-space:nowrap}
.btn.s{padding:5px 10px;font-size:12px;border-radius:8px}.btn.g{background:#2a2540}.btn.r{background:var(--bad)}.btn.o{background:#14532d}.btn.w{background:#78350f}
table{width:100%;border-collapse:collapse}th,td{padding:9px 8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}th{color:var(--mute);font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:.4px}
tr:hover td{background:rgba(255,255,255,.015)}.mute{color:var(--mute)}.small{font-size:12px}.mono{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12px;word-break:break-all}
.tag{display:inline-block;padding:2px 9px;border-radius:99px;font-size:11.5px;font-weight:700;background:#2a2540}.tag.ok{background:#14532d;color:#bbf7d0}.tag.bad{background:#7f1d1d;color:#fecaca}.tag.w{background:#713f12;color:#fde68a}.tag.info{background:#164e63;color:#a5f3fc}.tag.pro{background:linear-gradient(90deg,var(--a),var(--b));color:#fff}
.msg{padding:11px 14px;border-radius:12px;margin:0 0 14px;font-weight:600}.msg.ok{background:#052e16;border:1px solid #14532d}.msg.bad{background:#450a0a;border:1px solid #7f1d1d}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}.row>*{flex:1;min-width:140px}.row>.btn,.row>button{flex:0}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px}.filters input,.filters select{width:auto;min-width:150px;margin:0}
.chip{padding:6px 12px;border-radius:99px;background:var(--card2);color:var(--mute);font-weight:600;font-size:12.5px}.chip.on{background:var(--a);color:#fff}
.pager{display:flex;gap:6px;align-items:center;margin-top:12px;flex-wrap:wrap}video{max-width:100%;border-radius:12px;background:#000}
.kv{display:grid;grid-template-columns:150px 1fr;gap:6px 12px}.kv div:nth-child(odd){color:var(--mute)}
.inline{display:inline}.right{text-align:right}.danger{border-color:#7f1d1d}
@media(max-width:900px){.layout{display:block}.side{position:static;width:auto;height:auto}.main{padding:16px}}
</style></head><body>';
    if (!$me) { echo '<div class="main" style="max-width:440px;margin:60px auto">'; return; }
    echo '<div class="layout"><aside class="side"><div class="logo">VIDZORA · ADMIN</div>';
    foreach ($nav as $k => [$label, $ico, $perm]) {
        if (!($perm === '*' ? a_me()['role'] === 'owner' : a_can($perm))) continue;
        echo '<a class="nav' . ($p === $k || ($k === 'users' && $p === 'user') || ($k === 'jobs' && $p === 'job') || ($k === 'models' && $p === 'model') ? ' on' : '') . '" href="' . a_url(['p' => $k]) . '"><span class="ico">' . $ico . '</span>' . $label . '</a>';
    }
    echo '<div class="me">Signed in as <b>' . h($me['name'] ?: $me['username']) . '</b><br>' . h($me['role']) . ' · <a href="' . a_url(['p' => 'account']) . '">My account</a> · <a href="' . a_url(['p' => 'logout']) . '">Log out</a></div></aside><main class="main">';
    echo '<div class="top"><h1>' . h($title) . '</h1><a class="btn g s" href="' . h(BASE_URL) . '/api.php?action=config" target="_blank">API status ↗</a></div>';
    if (!empty($_SESSION['flash'])) { [$m, $t] = $_SESSION['flash']; unset($_SESSION['flash']); echo '<div class="msg ' . h($t) . '">' . h($m) . '</div>'; }
}
function a_foot(): void { echo (a_me() ? '</main></div>' : '</div>') . '</body></html>'; }

// ------------------------------------------------------------------ boot
try {
    a_schema();
} catch (Throwable $e) {
    http_response_code(500);
    echo '<h2 style="font-family:sans-serif">Cannot connect to the database.</h2><p style="font-family:sans-serif">Check DB_HOST, DB_NAME, DB_USER and DB_PASS at the top of api.php.</p>';
    error_log('VIDZORA admin DB: ' . $e->getMessage());
    exit;
}
$p = $_GET['p'] ?? 'dash';

// ---------- first run: create the owner
if ((int)val("SELECT COUNT(*) FROM admins") === 0) {
    $err = '';
    if (a_post_ok() && ($_POST['do'] ?? '') === 'setup') {
        if (!a_limit('asetup:' . client_ip(), 10, 3600)) $err = 'Too many attempts. Wait an hour.';
        elseif (ADMIN_PASSWORD === 'CHANGE_ME_STRONG_PASSWORD') $err = 'First change ADMIN_PASSWORD in api.php — it is the setup key.';
        elseif (!hash_equals(ADMIN_PASSWORD, (string)($_POST['key'] ?? ''))) $err = 'Wrong setup key.';
        elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,60}$/', (string)$_POST['username'])) $err = 'Username: 3–60 letters, numbers, dot, dash or underscore.';
        elseif (strlen((string)$_POST['password']) < 8) $err = 'Password must be at least 8 characters.';
        else {
            q("INSERT INTO admins (username, name, pass_hash, role, created_at) VALUES (?,?,?,'owner',?)",
                [$_POST['username'], mb_substr((string)$_POST['name'], 0, 120), password_hash((string)$_POST['password'], PASSWORD_DEFAULT), now()]);
            a_flash('Owner account created. Log in now.');
            a_go(a_url());
        }
    }
    a_head('Set up admin');
    echo '<div class="logo" style="font-size:24px">VIDZORA · ADMIN</div><div class="card"><h3>Create the owner account</h3>
    <p class="mute small">The setup key is <b>ADMIN_PASSWORD</b> in api.php. It is only needed this once.</p>' .
        ($err ? '<div class="msg bad">' . h($err) . '</div>' : '') . '
    <form method="post">' . a_csrf() . '<input type="hidden" name="do" value="setup">
    <label>Setup key</label><input type="password" name="key" required>
    <label>Your name</label><input name="name" required><label>Username</label><input name="username" required autocomplete="username">
    <label>Password (min 8)</label><input type="password" name="password" required autocomplete="new-password">
    <button class="btn">Create owner</button></form></div>';
    a_foot(); exit;
}

// ---------- login / logout
if ($p === 'logout') { if (a_me()) a_audit('logout'); session_destroy(); a_go(a_url()); }
if (!a_me()) {
    $err = '';
    if (a_post_ok() && ($_POST['do'] ?? '') === 'login') {
        if (!a_limit('alogin:' . client_ip(), 10, 900)) $err = 'Too many attempts. Wait 15 minutes.';
        else {
            $a = row("SELECT * FROM admins WHERE username=?", [(string)($_POST['username'] ?? '')]);
            if ($a && (int)$a['active'] && password_verify((string)($_POST['password'] ?? ''), $a['pass_hash'])) {
                session_regenerate_id(true);
                $_SESSION['aid'] = (int)$a['id'];
                $_SESSION['aver'] = substr($a['pass_hash'], -12);
                q("UPDATE admins SET last_login=?, last_ip=? WHERE id=?", [now(), client_ip(), $a['id']]);
                a_audit('login');
                a_go(a_url());
            }
            $err = 'Wrong username or password.';
        }
    }
    a_head('Log in');
    if (!empty($_SESSION['flash'])) { [$m, $t] = $_SESSION['flash']; unset($_SESSION['flash']); echo '<div class="msg ' . h($t) . '">' . h($m) . '</div>'; }
    echo '<div class="logo" style="font-size:24px">VIDZORA · ADMIN</div><div class="card">' . ($err ? '<div class="msg bad">' . h($err) . '</div>' : '') . '
    <form method="post">' . a_csrf() . '<input type="hidden" name="do" value="login">
    <label>Username</label><input name="username" required autofocus autocomplete="username">
    <label>Password</label><input type="password" name="password" required autocomplete="current-password">
    <button class="btn" style="width:100%">Log in</button></form></div>';
    a_foot(); exit;
}

// =================================================================== ACTIONS (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!a_post_ok()) a_back('Your session expired. Try again.', 'bad');
    $do = (string)($_POST['do'] ?? '');
    try {
        switch ($do) {

        // ---------- users
        case 'user_credits':
            a_need('credits');
            $uid = a_int('uid'); $d = a_int('delta'); $note = a_str('note', 150);
            if (!$d) a_back('Enter a number such as 100 or -50.', 'bad');
            if ($d < 0) { $bal = (int)val("SELECT credits FROM users WHERE id=?", [$uid]); $d = -min(-$d, $bal); if (!$d) a_back('This user has no credits to remove.', 'bad'); }
            credit_change($uid, $d, 'admin', 'admin:' . a_me()['username'] . ($note ? ' — ' . $note : ''));
            a_audit('user_credits', "user $uid: " . ($d > 0 ? '+' : '') . "$d $note");
            a_back("Credits changed by $d.");
        case 'user_pro':
            a_need('users_edit');
            $uid = a_int('uid'); $until = a_str('until', 20);
            if ($until === '') { q("UPDATE users SET pro_until=NULL WHERE id=?", [$uid]); a_audit('user_pro', "user $uid: removed"); a_back('PRO removed.'); }
            $t = strtotime($until . ' 23:59:59 UTC');
            if (!$t) a_back('Pick a valid date.', 'bad');
            q("UPDATE users SET pro_until=? WHERE id=?", [gmdate('Y-m-d H:i:s', $t), $uid]);
            a_audit('user_pro', "user $uid: until $until");
            a_back('PRO set until ' . $until . '.');
        case 'user_edit':
            a_need('users_edit');
            $uid = a_int('uid'); $email = strtolower(a_str('email', 190));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) a_back('Invalid email.', 'bad');
            if (row("SELECT id FROM users WHERE email=? AND id<>?", [$email, $uid])) a_back('Another account already uses this email.', 'bad');
            q("UPDATE users SET name=?, email=?, lang=? WHERE id=?", [a_str('name', 120), $email, preg_replace('/[^a-z_]/', '', a_str('lang', 8)) ?: 'en', $uid]);
            a_audit('user_edit', "user $uid: $email");
            a_back('Profile saved.');
        case 'user_password':
            a_need('users_edit');
            $uid = a_int('uid'); $pw = (string)($_POST['password'] ?? '');
            if (strlen($pw) < 6) a_back('Password must be at least 6 characters.', 'bad');
            q("UPDATE users SET pass_hash=? WHERE id=?", [password_hash($pw, PASSWORD_DEFAULT), $uid]);
            q("DELETE FROM sessions WHERE user_id=?", [$uid]);
            a_audit('user_password', "user $uid");
            a_back('New password set. The user was logged out on all devices.');
        case 'user_ban':
            a_need('users_edit');
            $uid = a_int('uid');
            q("UPDATE users SET is_banned = 1 - is_banned WHERE id=?", [$uid]);
            $banned = (int)val("SELECT is_banned FROM users WHERE id=?", [$uid]);
            if ($banned) q("DELETE FROM sessions WHERE user_id=?", [$uid]);
            a_audit($banned ? 'user_ban' : 'user_unban', "user $uid");
            a_back($banned ? 'User banned and logged out.' : 'User unbanned.');
        case 'user_logout':
            a_need('users_edit');
            q("DELETE FROM sessions WHERE user_id=?", [a_int('uid')]);
            a_audit('user_logout', 'user ' . a_int('uid'));
            a_back('User logged out on all devices.');
        case 'user_delete':
            a_need('users_edit');
            $u = row("SELECT * FROM users WHERE id=?", [a_int('uid')]);
            if (!$u) a_back('User not found.', 'bad');
            if (strtolower(a_str('confirm', 190)) !== $u['email']) a_back('Type the user\'s email exactly to confirm deletion.', 'bad');
            delete_user((int)$u['id']);
            a_audit('user_delete', $u['email']);
            a_flash('Account ' . $u['email'] . ' and all its data were deleted.');
            a_go(a_url(['p' => 'users']));

        // ---------- videos
        case 'job_refresh':
            a_need('jobs_edit');
            $j = row("SELECT * FROM jobs WHERE id=?", [a_int('jid')]);
            if (!$j) a_back('Video not found.', 'bad');
            $j = job_refresh($j, true);
            a_audit('job_refresh', $j['uid'] . ' → ' . $j['status']);
            a_back('Checked with the engine. Status: ' . $j['status'] . '.');
        case 'job_fail':
            a_need('jobs_edit');
            $j = row("SELECT * FROM jobs WHERE id=?", [a_int('jid')]);
            if (!$j || !in_array($j['status'], ['queued', 'processing'], true)) a_back('Only queued or generating videos can be stopped.', 'bad');
            job_fail($j, 'Stopped by support. Your credits were refunded.');
            a_audit('job_fail', $j['uid']);
            a_back('Video stopped and ' . (int)$j['cost'] . ' credits refunded.');
        case 'job_refund':
            a_need('credits');
            $j = row("SELECT * FROM jobs WHERE id=?", [a_int('jid')]);
            if (!$j || (int)$j['refunded'] || (int)$j['cost'] <= 0) a_back('Nothing to refund.', 'bad');
            credit_change((int)$j['user_id'], (int)$j['cost'], 'refund', $j['uid'] . ' (admin)');
            q("UPDATE jobs SET refunded=1 WHERE id=?", [$j['id']]);
            a_audit('job_refund', $j['uid'] . ' +' . $j['cost']);
            a_back((int)$j['cost'] . ' credits refunded to the user.');
        case 'job_hide':
            a_need('jobs_edit');
            q("UPDATE jobs SET hidden = 1 - hidden WHERE id=?", [a_int('jid')]);
            a_audit('job_hide', 'job ' . a_int('jid'));
            a_back('Visibility changed.');
        case 'job_delete':
            a_need('jobs_edit');
            $j = row("SELECT * FROM jobs WHERE id=?", [a_int('jid')]);
            if ($j) {
                if ($j['local_file']) @unlink(VIDEO_DIR . '/' . $j['local_file']);
                if ($j['image_file'] && !(int)val("SELECT COUNT(*) FROM jobs WHERE image_file=? AND id<>?", [$j['image_file'], $j['id']])) @unlink(UPLOAD_DIR . '/' . $j['image_file']);
                q("DELETE FROM reports WHERE job_id=?", [$j['id']]);
                q("DELETE FROM jobs WHERE id=?", [$j['id']]);
                a_audit('job_delete', $j['uid']);
            }
            a_flash('Video deleted.');
            a_go(a_url(['p' => 'jobs']));

        // ---------- reports
        case 'report_close':
            a_need('reports');
            $r = row("SELECT r.*, j.user_id AS owner FROM reports r LEFT JOIN jobs j ON j.id=r.job_id WHERE r.id=?", [a_int('rid')]);
            if (!$r) a_back('Report not found.', 'bad');
            $act = a_str('act', 20);
            if ($act === 'hide' || $act === 'ban') q("UPDATE jobs SET hidden=1 WHERE id=?", [$r['job_id']]);
            if ($act === 'ban' && $r['owner']) { q("UPDATE users SET is_banned=1 WHERE id=?", [$r['owner']]); q("DELETE FROM sessions WHERE user_id=?", [$r['owner']]); }
            q("UPDATE reports SET status='closed' WHERE job_id=?", [$r['job_id']]);
            a_audit('report_' . ($act ?: 'close'), 'report ' . $r['id'] . ' job ' . $r['job_id']);
            a_back(['hide' => 'Video hidden and report closed.', 'ban' => 'Video hidden, creator banned, report closed.'][$act] ?? 'Report closed.');
        case 'report_reopen':
            a_need('reports');
            q("UPDATE reports SET status='open' WHERE id=?", [a_int('rid')]);
            a_back('Report reopened.');

        // ---------- models
        case 'model_save':
            a_need('models');
            $id = a_int('id');
            $tpl = (string)($_POST['tpl'] ?? '');
            if (!is_array(json_decode($tpl, true))) a_back('Input template must be valid JSON.', 'bad');
            foreach (['durations', 'aspects'] as $k) if (!is_array(json_decode((string)($_POST[$k] ?? ''), true))) a_back("$k must be a JSON list, for example [\"5\",\"10\"].", 'bad');
            $code = preg_replace('/[^a-z0-9_]/i', '', a_str('code', 48));
            if ($code === '' || a_str('endpoint') === '' || a_str('name') === '') a_back('Code, name and endpoint are required.', 'bad');
            if (row("SELECT id FROM models WHERE code=? AND id<>?", [$code, $id])) a_back('Another model already uses this code.', 'bad');
            $vals = [$code, a_str('name', 120), a_str('mode') === 'i2v' ? 'i2v' : 't2v', a_str('endpoint', 190), $tpl, (string)$_POST['durations'], (string)$_POST['aspects'],
                max(1, a_int('cps')), empty($_POST['pro_only']) ? 0 : 1, empty($_POST['active']) ? 0 : 1, a_str('badge', 32), a_str('description', 255), a_int('sort')];
            if ($id) { $vals[] = $id; q("UPDATE models SET code=?,name=?,mode=?,endpoint=?,input_template=?,durations=?,aspects=?,credits_per_sec=?,pro_only=?,active=?,badge=?,description=?,sort=? WHERE id=?", $vals); }
            else { q("INSERT INTO models (code,name,mode,endpoint,input_template,durations,aspects,credits_per_sec,pro_only,active,badge,description,sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)", $vals); $id = (int)db()->lastInsertId(); }
            a_audit('model_save', $code);
            a_flash('Model saved. Changes show in the app the next time it opens.');
            a_go(a_url(['p' => 'model', 'id' => $id]));
        case 'model_toggle':
            a_need('models');
            q("UPDATE models SET active = 1 - active WHERE id=?", [a_int('id')]);
            a_audit('model_toggle', 'model ' . a_int('id'));
            a_back('Model switched.');
        case 'model_copy':
            a_need('models');
            $m = row("SELECT * FROM models WHERE id=?", [a_int('id')]);
            if (!$m) a_back('Model not found.', 'bad');
            $code = substr($m['code'], 0, 40) . '_copy' . random_int(10, 99);
            q("INSERT INTO models (code,name,mode,endpoint,input_template,durations,aspects,credits_per_sec,pro_only,active,badge,description,sort) VALUES (?,?,?,?,?,?,?,?,?,0,?,?,?)",
                [$code, $m['name'] . ' (copy)', $m['mode'], $m['endpoint'], $m['input_template'], $m['durations'], $m['aspects'], $m['credits_per_sec'], $m['pro_only'], $m['badge'], $m['description'], (int)$m['sort'] + 1]);
            a_audit('model_copy', $m['code'] . ' → ' . $code);
            a_flash('Copy created (switched off). Edit it, then switch it on.');
            a_go(a_url(['p' => 'model', 'id' => (int)db()->lastInsertId()]));
        case 'model_delete':
            a_need('models');
            $m = row("SELECT * FROM models WHERE id=?", [a_int('id')]);
            if ($m) { q("DELETE FROM models WHERE id=?", [$m['id']]); a_audit('model_delete', $m['code']); }
            a_flash('Model deleted. Existing videos made with it are kept.');
            a_go(a_url(['p' => 'models']));

        // ---------- products
        case 'product_save':
            a_need('products');
            $id = a_int('id');
            $kind = in_array(a_str('kind'), ['consumable', 'subscription', 'web'], true) ? a_str('kind') : 'consumable';
            $vals = [$kind, max(0, a_int('credits')), a_str('title', 120), max(0, a_int('price_tzs')), a_str('badge', 32), empty($_POST['active']) ? 0 : 1, a_int('sort')];
            if ($id) { $vals[] = $id; q("UPDATE products SET kind=?,credits=?,title=?,price_tzs=?,badge=?,active=?,sort=? WHERE id=?", $vals); }
            else {
                $pid = preg_replace('/[^a-z0-9_.]/i', '', a_str('product_id', 100));
                if ($pid === '') a_back('Product ID is required.', 'bad');
                if (row("SELECT id FROM products WHERE product_id=?", [$pid])) a_back('That product ID already exists.', 'bad');
                $vals[] = $pid;
                q("INSERT INTO products (kind,credits,title,price_tzs,badge,active,sort,product_id) VALUES (?,?,?,?,?,?,?,?)", $vals);
            }
            a_audit('product_save', $id ? "product $id" : a_str('product_id'));
            a_back('Product saved.');
        case 'product_delete':
            a_need('products');
            $pr = row("SELECT * FROM products WHERE id=?", [a_int('id')]);
            if ($pr) { q("DELETE FROM products WHERE id=?", [$pr['id']]); a_audit('product_delete', $pr['product_id']); }
            a_back('Product deleted.');

        // ---------- payments
        case 'mm_recheck':
            a_need('payments');
            $o = row("SELECT * FROM mm_orders WHERE id=?", [a_int('oid')]);
            if (!$o) a_back('Order not found.', 'bad');
            $o = mm_check_order($o);
            a_audit('mm_recheck', $o['ref'] . ' → ' . $o['status']);
            a_back('SonicPesa says: ' . $o['status'] . '.');
        case 'mm_mark_paid':
            a_need('payments');
            $pdo = db(); $pdo->beginTransaction();
            $o = row("SELECT * FROM mm_orders WHERE id=? FOR UPDATE", [a_int('oid')]);
            if (!$o || $o['status'] === 'paid' || !(int)$o['user_id']) { $pdo->rollBack(); a_back('This order cannot be marked as paid.', 'bad'); }
            q("UPDATE mm_orders SET status='paid', paid_at=?, raw=CONCAT(COALESCE(raw,''), ?) WHERE id=?", [now(), "\n[marked paid by " . a_me()['username'] . "]", $o['id']]);
            credit_change((int)$o['user_id'], (int)$o['credits'], 'mobile_money', $o['ref'] . ' (manual)', true);
            $pdo->commit();
            a_audit('mm_mark_paid', $o['ref'] . ' TZS ' . $o['amount']);
            a_back('Order marked as paid and ' . (int)$o['credits'] . ' credits added.');

        // ---------- ledger: bulk credits
        case 'bulk_credits':
            a_need('credits');
            if (!in_array(a_me()['role'], ['owner', 'admin'], true)) a_back('Only owner or admin can give bulk credits.', 'bad');
            $amt = a_int('amount'); $note = a_str('note', 120);
            if ($amt < 1 || $amt > 100000) a_back('Amount must be between 1 and 100,000.', 'bad');
            if (!empty($_POST['all'])) {
                if (a_str('confirm') !== 'ALL') a_back('Type ALL to confirm giving credits to every user.', 'bad');
                $ids = q("SELECT id FROM users WHERE is_banned=0")->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $emails = array_filter(array_map(fn($e) => strtolower(trim($e)), preg_split('/[\s,;]+/', (string)($_POST['emails'] ?? ''))));
                if (!$emails) a_back('Enter at least one email.', 'bad');
                $in = implode(',', array_fill(0, count($emails), '?'));
                $ids = q("SELECT id FROM users WHERE email IN ($in)", array_values($emails))->fetchAll(PDO::FETCH_COLUMN);
            }
            foreach ($ids as $id) credit_change((int)$id, $amt, 'admin', 'bulk:' . a_me()['username'] . ($note ? ' — ' . $note : ''));
            a_audit('bulk_credits', count($ids) . " users × $amt $note");
            a_back('Gave ' . $amt . ' credits to ' . count($ids) . ' user(s).');

        // ---------- settings
        case 'settings':
            a_need('settings');
            foreach ((array)($_POST['s'] ?? []) as $k => $v) {
                $k = preg_replace('/[^a-z0-9_]/', '', (string)$k);
                if ($k !== '' && !in_array($k, ['schema_version', 'admin_schema', 'g_token', 'g_token_exp', 'admob_keys', 'admob_keys_at'], true)) setting_set($k, trim((string)$v));
            }
            a_audit('settings', implode(',', array_keys((array)($_POST['s'] ?? []))));
            a_back('Settings saved.');

        // ---------- system tools
        case 'tool':
            a_need('system');
            $t = a_str('tool', 30);
            if ($t === 'refresh_jobs') {
                $n = 0;
                foreach (q("SELECT * FROM jobs WHERE status IN ('queued','processing') ORDER BY id LIMIT 100")->fetchAll() as $j) { job_refresh($j, true); $n++; }
                a_audit('tool', "refresh_jobs $n"); a_back("Checked $n generating video(s) with the engine.");
            }
            if ($t === 'purge_attempts') { $n = q("DELETE FROM attempts")->rowCount(); a_audit('tool', 'purge_attempts'); a_back("Cleared $n rate-limit records. Blocked users can try again now."); }
            if ($t === 'purge_sessions') {
                $n = q("DELETE FROM sessions WHERE last_used < ?", [gmdate('Y-m-d H:i:s', time() - 90 * 86400)])->rowCount();
                a_audit('tool', "purge_sessions $n"); a_back("Removed $n app sessions unused for 90+ days.");
            }
            if ($t === 'orphan_uploads') {
                $used = array_flip(q("SELECT image_file FROM jobs WHERE image_file<>''")->fetchAll(PDO::FETCH_COLUMN));
                $n = 0; $cut = time() - 2 * 86400;
                if (is_dir(UPLOAD_DIR)) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(UPLOAD_DIR, FilesystemIterator::SKIP_DOTS)) as $f) {
                    $rel = substr($f->getPathname(), strlen(UPLOAD_DIR) + 1);
                    if (preg_match('~^\d{6}/[a-f0-9]{24}\.(jpg|png|webp)$~', $rel) && !isset($used[$rel]) && $f->getMTime() < $cut) { @unlink($f->getPathname()); $n++; }
                }
                a_audit('tool', "orphan_uploads $n"); a_back("Deleted $n uploaded photos that were never used in a video (older than 2 days).");
            }
            if ($t === 'old_failed') {
                $days = max(7, a_int('days', 30));
                $n = q("DELETE FROM jobs WHERE status='failed' AND created_at < ?", [gmdate('Y-m-d H:i:s', time() - $days * 86400)])->rowCount();
                a_audit('tool', "old_failed $days d: $n"); a_back("Deleted $n failed video records older than $days days.");
            }
            if ($t === 'google_token') { setting_set('g_token', ''); setting_set('g_token_exp', '0'); a_audit('tool', 'google_token'); a_back('Google token cleared. A new one is fetched on the next purchase check.'); }
            a_back('Unknown tool.', 'bad');

        // ---------- staff
        case 'admin_save':
            if (a_me()['role'] !== 'owner') a_back('Only the owner manages staff.', 'bad');
            $id = a_int('id'); $role = in_array(a_str('role'), array_keys(A_ROLES), true) ? a_str('role') : 'support';
            $pw = (string)($_POST['password'] ?? '');
            if ($id) {
                if ($id === (int)a_me()['id'] && $role !== 'owner') a_back('You cannot remove your own owner role.', 'bad');
                q("UPDATE admins SET name=?, role=?, active=? WHERE id=?", [a_str('name', 120), $role, ($id === (int)a_me()['id'] || !empty($_POST['active'])) ? 1 : 0, $id]);
                if ($pw !== '') { if (strlen($pw) < 8) a_back('Password must be at least 8 characters.', 'bad'); q("UPDATE admins SET pass_hash=? WHERE id=?", [password_hash($pw, PASSWORD_DEFAULT), $id]); }
                a_audit('admin_save', "admin $id role $role");
            } else {
                $un = a_str('username', 60);
                if (!preg_match('/^[a-zA-Z0-9_.-]{3,60}$/', $un)) a_back('Username: 3–60 letters, numbers, dot, dash or underscore.', 'bad');
                if (strlen($pw) < 8) a_back('Password must be at least 8 characters.', 'bad');
                if (row("SELECT id FROM admins WHERE username=?", [$un])) a_back('Username already taken.', 'bad');
                q("INSERT INTO admins (username, name, pass_hash, role, created_at) VALUES (?,?,?,?,?)", [$un, a_str('name', 120), password_hash($pw, PASSWORD_DEFAULT), $role, now()]);
                a_audit('admin_add', "$un ($role)");
            }
            a_back('Staff account saved.');
        case 'admin_delete':
            if (a_me()['role'] !== 'owner') a_back('Only the owner manages staff.', 'bad');
            if (a_int('id') === (int)a_me()['id']) a_back('You cannot delete yourself.', 'bad');
            $ad = row("SELECT * FROM admins WHERE id=?", [a_int('id')]);
            if ($ad) { q("DELETE FROM admins WHERE id=?", [$ad['id']]); a_audit('admin_delete', $ad['username']); }
            a_back('Staff account deleted.');
        case 'my_password':
            $me = a_me();
            if (!password_verify((string)($_POST['old'] ?? ''), $me['pass_hash'])) a_back('Current password is wrong.', 'bad');
            $pw = (string)($_POST['new'] ?? '');
            if (strlen($pw) < 8) a_back('New password must be at least 8 characters.', 'bad');
            $hash = password_hash($pw, PASSWORD_DEFAULT);
            q("UPDATE admins SET pass_hash=? WHERE id=?", [$hash, $me['id']]);
            $_SESSION['aver'] = substr($hash, -12);
            a_audit('my_password');
            a_back('Your password was changed.');
        }
        a_back('Unknown action.', 'bad');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        error_log('VIDZORA admin: ' . $e->getMessage() . ' @' . $e->getLine());
        a_back('Error: ' . $e->getMessage(), 'bad');
    }
}

// =================================================================== PAGES (GET)
$F = a_csrf();
$today = gmdate('Y-m-d 00:00:00');

switch ($p) {

// ------------------------------------------------------------------ dashboard
default:
case 'dash':
    a_need('dash');
    $d7 = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
    $st = [
        ['Users', val("SELECT COUNT(*) FROM users"), '+' . a_num(val("SELECT COUNT(*) FROM users WHERE created_at>=?", [$today])) . ' today · +' . a_num(val("SELECT COUNT(*) FROM users WHERE created_at>=?", [$d7])) . ' this week'],
        ['Active today', val("SELECT COUNT(*) FROM users WHERE last_seen>=?", [$today]), 'opened the app today'],
        ['PRO members', val("SELECT COUNT(*) FROM users WHERE pro_until > UTC_TIMESTAMP()"), 'active subscriptions'],
        ['Videos today', val("SELECT COUNT(*) FROM jobs WHERE created_at>=?", [$today]), a_num(val("SELECT COUNT(*) FROM jobs WHERE created_at>=?", [$d7])) . ' this week'],
        ['Generating now', val("SELECT COUNT(*) FROM jobs WHERE status IN ('queued','processing')"), 'queued or in progress'],
    ];
    $done7 = (int)val("SELECT COUNT(*) FROM jobs WHERE status='completed' AND created_at>=?", [$d7]);
    $fail7 = (int)val("SELECT COUNT(*) FROM jobs WHERE status='failed' AND created_at>=?", [$d7]);
    $st[] = ['Success rate (7 d)', ($done7 + $fail7) ? round($done7 * 100 / ($done7 + $fail7)) . '%' : '—', a_num($fail7) . ' failed (refunded)'];
    $st[] = ['Credits spent today', a_num(-(int)val("SELECT COALESCE(SUM(delta),0) FROM ledger WHERE reason='generate' AND created_at>=?", [$today]) - (int)val("SELECT COALESCE(SUM(delta),0) FROM ledger WHERE reason='refund' AND created_at>=?", [$today])), 'net of refunds'];
    $st[] = ['Credits held by users', a_num(val("SELECT COALESCE(SUM(credits),0) FROM users")), 'unspent balance'];
    $st[] = ['Play purchases today', val("SELECT COUNT(*) FROM purchases WHERE created_at>=?", [$today]), a_num(val("SELECT COALESCE(SUM(credits),0) FROM purchases WHERE created_at>=?", [$today])) . ' credits sold'];
    $st[] = ['Mobile money today', 'TZS ' . a_num(val("SELECT COALESCE(SUM(amount),0) FROM mm_orders WHERE status='paid' AND paid_at>=?", [$today])), 'TZS ' . a_num(val("SELECT COALESCE(SUM(amount),0) FROM mm_orders WHERE status='paid' AND paid_at>=?", [gmdate('Y-m-01 00:00:00')])) . ' this month'];
    $st[] = ['Ads watched today', val("SELECT COUNT(*) FROM ad_rewards WHERE created_at>=?", [$today]), 'rewarded ads'];
    $st[] = ['Open reports', val("SELECT COUNT(*) FROM reports WHERE status='open'"), 'need review'];
    a_head('Dashboard');
    $warn = [];
    if (!FAL_KEY) $warn[] = 'FAL_KEY is empty in api.php — videos cannot be generated.';
    if (WEBHOOK_SECRET === 'CHANGE_ME_LONG_RANDOM_STRING') $warn[] = 'Change WEBHOOK_SECRET in api.php.';
    if (ACCOUNT_SALT === 'CHANGE_ME_ANOTHER_RANDOM_STRING') $warn[] = 'Change ACCOUNT_SALT in api.php (before the first purchase, never after).';
    if (!is_file(GOOGLE_SA_FILE)) $warn[] = 'Google Play service-account file not found — in-app purchases cannot be confirmed.';
    if (strpos(setting('admob_rewarded_android'), 'ca-app-pub-3940256099942544') === 0) $warn[] = 'AdMob ad unit is Google\'s TEST unit — set yours in Settings.';
    $cron = setting('cron_last');
    if (!$cron || strtotime($cron . ' UTC') < time() - 3600) $warn[] = 'The cron job has not run in the last hour (see System).';
    if ($warn) echo '<div class="msg bad">⚠ ' . implode('<br>⚠ ', array_map('h', $warn)) . '</div>';
    echo '<div class="grid" style="margin-bottom:16px">';
    foreach ($st as [$k, $v, $s]) echo '<div class="stat"><span class="mute">' . h($k) . '</span><span class="v">' . h(is_numeric($v) ? a_num($v) : $v) . '</span><span class="s">' . h($s) . '</span></div>';
    echo '</div>';
    // 14-day chart
    $days = [];
    for ($i = 13; $i >= 0; $i--) $days[gmdate('Y-m-d', time() - $i * 86400)] = ['u' => 0, 'v' => 0, 'f' => 0];
    $from = array_key_first($days) . ' 00:00:00';
    foreach (q("SELECT DATE(created_at) d, COUNT(*) n FROM users WHERE created_at>=? GROUP BY d", [$from]) as $r) if (isset($days[$r['d']])) $days[$r['d']]['u'] = (int)$r['n'];
    foreach (q("SELECT DATE(created_at) d, SUM(status='completed') ok, SUM(status='failed') bad FROM jobs WHERE created_at>=? GROUP BY d", [$from]) as $r) if (isset($days[$r['d']])) { $days[$r['d']]['v'] = (int)$r['ok']; $days[$r['d']]['f'] = (int)$r['bad']; }
    $max = max(1, max(array_map(fn($d) => max($d['u'], $d['v'] + $d['f']), $days)));
    $svg = '<svg viewBox="0 0 700 200" style="width:100%;height:220px">';
    $i = 0;
    foreach ($days as $date => $d) {
        $x = 10 + $i * 49; $hu = $d['u'] / $max * 150; $hv = $d['v'] / $max * 150; $hf = $d['f'] / $max * 150;
        $svg .= '<rect x="' . $x . '" y="' . (165 - $hu) . '" width="18" height="' . $hu . '" rx="3" fill="#22d3ee"><title>' . $date . ': ' . $d['u'] . ' sign-ups</title></rect>';
        $svg .= '<rect x="' . ($x + 20) . '" y="' . (165 - $hv) . '" width="18" height="' . $hv . '" rx="3" fill="#8b5cf6"><title>' . $date . ': ' . $d['v'] . ' videos</title></rect>';
        $svg .= '<rect x="' . ($x + 20) . '" y="' . (165 - $hv - $hf) . '" width="18" height="' . $hf . '" rx="3" fill="#ef4444"><title>' . $date . ': ' . $d['f'] . ' failed</title></rect>';
        $svg .= '<text x="' . ($x + 19) . '" y="185" fill="#9a93b5" font-size="10" text-anchor="middle">' . substr($date, 8) . '/' . substr($date, 5, 2) . '</text>';
        $i++;
    }
    $svg .= '</svg>';
    echo '<div class="grid2"><div class="card"><h3>Last 14 days</h3><span class="tag info">sign-ups</span> <span class="tag pro">videos</span> <span class="tag bad">failed</span>' . $svg . '</div>';
    $top = q("SELECT model_code, COUNT(*) n, SUM(status='failed') f, SUM(CASE WHEN refunded=0 THEN cost ELSE 0 END) c FROM jobs WHERE created_at>=? GROUP BY model_code ORDER BY n DESC", [$d7])->fetchAll();
    echo '<div class="card"><h3>Models this week</h3><table><tr><th>Model</th><th class="right">Videos</th><th class="right">Failed</th><th class="right">Credits</th></tr>';
    foreach ($top as $t) echo '<tr><td>' . h($t['model_code']) . '</td><td class="right">' . a_num($t['n']) . '</td><td class="right">' . a_num($t['f']) . '</td><td class="right">' . a_num($t['c']) . '</td></tr>';
    if (!$top) echo '<tr><td colspan="4" class="mute">No videos yet.</td></tr>';
    echo '</table></div></div>';
    echo '<div class="grid2"><div class="card"><h3>Latest videos</h3><table>';
    foreach (q("SELECT j.*, u.email FROM jobs j LEFT JOIN users u ON u.id=j.user_id ORDER BY j.id DESC LIMIT 8") as $j)
        echo '<tr><td><a href="' . a_url(['p' => 'job', 'id' => $j['id']]) . '">' . h(mb_substr($j['prompt'], 0, 70)) . '</a><br><span class="mute small">' . h($j['email']) . ' · ' . a_ago($j['created_at']) . '</span></td><td>' . a_tag($j['status']) . '</td></tr>';
    echo '</table></div><div class="card"><h3>Newest users</h3><table>';
    foreach (q("SELECT * FROM users ORDER BY id DESC LIMIT 8") as $u)
        echo '<tr><td><a href="' . a_url(['p' => 'user', 'id' => $u['id']]) . '">' . h($u['email']) . '</a><br><span class="mute small">' . h($u['name']) . ' · ' . h($u['lang']) . '</span></td><td class="right">⚡ ' . a_num($u['credits']) . '<br><span class="mute small">' . a_ago($u['created_at']) . '</span></td></tr>';
    echo '</table></div></div>';
    a_foot(); break;

// ------------------------------------------------------------------ users
case 'users':
    a_need('users');
    $s = a_str('s', 100); $f = a_str('f', 20);
    $where = ['1=1']; $args = [];
    if ($s !== '') { $where[] = '(email LIKE ? OR name LIKE ? OR id=? OR device_id=? OR signup_ip=?)'; array_push($args, "%$s%", "%$s%", (int)$s, $s, $s); }
    if ($f === 'pro') $where[] = 'pro_until > UTC_TIMESTAMP()';
    if ($f === 'banned') $where[] = 'is_banned=1';
    if ($f === 'today') { $where[] = 'created_at >= ?'; $args[] = $today; }
    if ($f === 'active') { $where[] = 'last_seen >= ?'; $args[] = gmdate('Y-m-d H:i:s', time() - 7 * 86400); }
    if ($f === 'credits') $where[] = 'credits > 0';
    $w = implode(' AND ', $where);
    if (isset($_GET['export'])) {
        a_audit('export_users');
        a_csv('vidzora-users', ['id', 'email', 'name', 'lang', 'credits', 'pro_until', 'banned', 'created_at', 'last_seen'],
            q("SELECT id, email, name, lang, credits, pro_until, is_banned, created_at, last_seen FROM users WHERE $w ORDER BY id DESC", $args));
    }
    $total = (int)val("SELECT COUNT(*) FROM users WHERE $w", $args);
    $rows = q("SELECT u.*, (SELECT COUNT(*) FROM jobs j WHERE j.user_id=u.id) AS videos FROM users u WHERE $w ORDER BY u.id DESC LIMIT " . A_PER . " OFFSET " . ((a_page() - 1) * A_PER), $args)->fetchAll();
    a_head('Users');
    echo '<div class="card"><form class="filters"><input type="hidden" name="p" value="users"><input name="s" value="' . h($s) . '" placeholder="Email, name, ID, device or IP">';
    foreach (['' => 'All', 'today' => 'New today', 'active' => 'Active 7 d', 'pro' => 'PRO', 'credits' => 'Has credits', 'banned' => 'Banned'] as $k => $v)
        echo '<a class="chip' . ($f === $k ? ' on' : '') . '" href="' . h(a_url(['p' => 'users', 'f' => $k, 's' => $s])) . '">' . $v . '</a>';
    echo '<button class="btn s">Search</button> <a class="btn s g" href="' . h(a_url(['p' => 'users', 'f' => $f, 's' => $s, 'export' => 1])) . '">⬇ CSV</a></form>
    <table><tr><th>ID</th><th>User</th><th class="right">Credits</th><th class="right">Videos</th><th>Status</th><th>Joined</th><th>Last seen</th></tr>';
    foreach ($rows as $u) {
        echo '<tr><td>' . $u['id'] . '</td><td><a href="' . a_url(['p' => 'user', 'id' => $u['id']]) . '"><b>' . h($u['email']) . '</b></a><br><span class="mute small">' . h($u['name']) . ' · ' . h($u['lang']) . '</span></td>
        <td class="right">⚡ ' . a_num($u['credits']) . '</td><td class="right">' . a_num($u['videos']) . '</td><td>' . (is_pro($u) ? '<span class="tag pro">PRO</span> ' : '') . ((int)$u['is_banned'] ? '<span class="tag bad">BANNED</span>' : '') . '</td>
        <td class="small">' . h(substr($u['created_at'], 0, 16)) . '</td><td class="small">' . a_ago($u['last_seen']) . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="7" class="mute">No users found.</td></tr>';
    echo '</table>' . a_pager($total) . '</div>';
    a_foot(); break;

case 'user':
    a_need('users');
    $u = row("SELECT * FROM users WHERE id=?", [a_int('id')]);
    if (!$u) { a_flash('User not found.', 'bad'); a_go(a_url(['p' => 'users'])); }
    $uid = (int)$u['id'];
    a_head($u['email']);
    $stats = row("SELECT COUNT(*) n, SUM(status='completed') ok, SUM(status='failed') bad, SUM(CASE WHEN status<>'failed' THEN cost ELSE 0 END) spent FROM jobs WHERE user_id=?", [$uid]);
    $paid = row("SELECT COUNT(*) n, COALESCE(SUM(credits),0) c FROM purchases WHERE user_id=?", [$uid]);
    $mm = (int)val("SELECT COALESCE(SUM(amount),0) FROM mm_orders WHERE user_id=? AND status='paid'", [$uid]);
    echo '<div class="grid" style="margin-bottom:16px">
    <div class="stat"><span class="mute">Credits</span><span class="v">⚡ ' . a_num($u['credits']) . '</span><span class="s">' . (is_pro($u) ? 'PRO until ' . h(substr($u['pro_until'], 0, 10)) : 'Free plan') . '</span></div>
    <div class="stat"><span class="mute">Videos</span><span class="v">' . a_num($stats['n']) . '</span><span class="s">' . a_num($stats['ok']) . ' ready · ' . a_num($stats['bad']) . ' failed</span></div>
    <div class="stat"><span class="mute">Credits spent</span><span class="v">' . a_num($stats['spent']) . '</span><span class="s">on videos</span></div>
    <div class="stat"><span class="mute">Play purchases</span><span class="v">' . a_num($paid['n']) . '</span><span class="s">' . a_num($paid['c']) . ' credits</span></div>
    <div class="stat"><span class="mute">Mobile money</span><span class="v">TZS ' . a_num($mm) . '</span><span class="s">paid on the website</span></div></div>';
    echo '<div class="grid2"><div class="card"><h3>Profile</h3><div class="kv">
    <div>User ID</div><div>' . $uid . '</div><div>Email</div><div>' . h($u['email']) . '</div><div>Name</div><div>' . h($u['name']) . '</div><div>Language</div><div>' . h($u['lang']) . '</div>
    <div>Status</div><div>' . ((int)$u['is_banned'] ? '<span class="tag bad">BANNED</span>' : '<span class="tag ok">active</span>') . (is_pro($u) ? ' <span class="tag pro">PRO</span>' : '') . '</div>
    <div>Joined</div><div>' . h($u['created_at']) . ' UTC</div><div>Last seen</div><div>' . a_ago($u['last_seen']) . '</div>
    <div>Sign-up IP</div><div class="mono">' . h($u['signup_ip']) . '</div><div>Device ID</div><div class="mono">' . h($u['device_id'] ?: '—') . ' (' . a_num($u['device_id'] ? val("SELECT COUNT(*) FROM users WHERE device_id=?", [$u['device_id']]) : 0) . ' account(s))</div>
    <div>Play account ref</div><div class="mono">' . h(account_ref($uid)) . '</div></div></div>';
    echo '<div class="card"><h3>Actions</h3>';
    if (a_can('credits')) echo '<form method="post" class="row">' . $F . '<input type="hidden" name="do" value="user_credits"><input type="hidden" name="uid" value="' . $uid . '">
        <div><label>Add / remove credits</label><input name="delta" placeholder="100 or -50" required></div><div><label>Note (shown in ledger)</label><input name="note" placeholder="e.g. compensation"></div><button class="btn">Apply</button></form>';
    if (a_can('users_edit')) {
        echo '<form method="post" class="row">' . $F . '<input type="hidden" name="do" value="user_pro"><input type="hidden" name="uid" value="' . $uid . '">
        <div><label>PRO until (empty = remove)</label><input type="date" name="until" value="' . h($u['pro_until'] ? substr($u['pro_until'], 0, 10) : '') . '"></div><button class="btn g">Save PRO</button></form>
        <div class="row" style="margin-top:6px">
        <form method="post" class="inline">' . $F . '<input type="hidden" name="do" value="user_ban"><input type="hidden" name="uid" value="' . $uid . '"><button class="btn ' . ((int)$u['is_banned'] ? 'o' : 'r') . '" onclick="return confirm(\'Are you sure?\')">' . ((int)$u['is_banned'] ? 'Unban user' : 'Ban user') . '</button></form>
        <form method="post" class="inline">' . $F . '<input type="hidden" name="do" value="user_logout"><input type="hidden" name="uid" value="' . $uid . '"><button class="btn g">Log out all devices</button></form></div>';
    }
    echo '</div></div>';
    if (a_can('users_edit')) {
        echo '<div class="grid2"><div class="card"><h3>Edit profile</h3><form method="post">' . $F . '<input type="hidden" name="do" value="user_edit"><input type="hidden" name="uid" value="' . $uid . '">
        <div class="row"><div><label>Name</label><input name="name" value="' . h($u['name']) . '"></div><div><label>Language</label><input name="lang" value="' . h($u['lang']) . '"></div></div>
        <label>Email</label><input name="email" type="email" value="' . h($u['email']) . '" required><button class="btn g">Save profile</button></form></div>
        <div class="card"><h3>Set a new password</h3><form method="post">' . $F . '<input type="hidden" name="do" value="user_password"><input type="hidden" name="uid" value="' . $uid . '">
        <label>New password (min 6) — tell the user</label><input name="password" required><button class="btn g">Set password</button></form>
        <h3 style="margin-top:18px;color:#f87171">Delete account</h3><form method="post" onsubmit="return confirm(\'Delete this account and ALL its data permanently?\')">' . $F . '<input type="hidden" name="do" value="user_delete"><input type="hidden" name="uid" value="' . $uid . '">
        <label>Type the email to confirm</label><input name="confirm" placeholder="' . h($u['email']) . '"><button class="btn r">Delete permanently</button></form></div></div>';
    }
    echo '<div class="card"><h3>Videos</h3><table><tr><th>When</th><th>Prompt</th><th>Model</th><th class="right">Cost</th><th>Status</th></tr>';
    foreach (q("SELECT * FROM jobs WHERE user_id=? ORDER BY id DESC LIMIT 25", [$uid]) as $j)
        echo '<tr><td class="small">' . h(substr($j['created_at'], 0, 16)) . '</td><td><a href="' . a_url(['p' => 'job', 'id' => $j['id']]) . '">' . h(mb_substr($j['prompt'], 0, 90)) . '</a></td><td class="small">' . h($j['model_code']) . '</td><td class="right">' . (int)$j['cost'] . '</td><td>' . a_tag($j['status']) . ((int)$j['hidden'] ? ' <span class="tag">hidden</span>' : '') . '</td></tr>';
    echo '</table><p><a href="' . a_url(['p' => 'jobs', 'uid' => $uid]) . '">All videos of this user →</a></p></div>';
    echo '<div class="grid2"><div class="card"><h3>Credit history</h3><table><tr><th>When</th><th>Reason</th><th class="right">Change</th><th class="right">Balance</th></tr>';
    foreach (q("SELECT * FROM ledger WHERE user_id=? ORDER BY id DESC LIMIT 40", [$uid]) as $l)
        echo '<tr><td class="small">' . h(substr($l['created_at'], 0, 16)) . '</td><td>' . h($l['reason']) . '<br><span class="mute small">' . h(mb_substr($l['ref'], 0, 60)) . '</span></td><td class="right" style="color:' . ((int)$l['delta'] >= 0 ? '#4ade80' : '#f87171') . '">' . ((int)$l['delta'] > 0 ? '+' : '') . (int)$l['delta'] . '</td><td class="right">' . (int)$l['balance_after'] . '</td></tr>';
    echo '</table></div><div class="card"><h3>Payments</h3><table>';
    foreach (q("SELECT * FROM purchases WHERE user_id=? ORDER BY id DESC LIMIT 20", [$uid]) as $pp)
        echo '<tr><td class="small">' . h(substr($pp['created_at'], 0, 16)) . '</td><td>Google Play · ' . h($pp['product_id']) . '<br><span class="mono">' . h($pp['order_id']) . '</span></td><td class="right">+' . (int)$pp['credits'] . '</td></tr>';
    foreach (q("SELECT * FROM mm_orders WHERE user_id=? ORDER BY id DESC LIMIT 20", [$uid]) as $o)
        echo '<tr><td class="small">' . h(substr($o['created_at'], 0, 16)) . '</td><td>Mobile money · TZS ' . a_num($o['amount']) . ' · ' . h($o['phone']) . '<br><span class="mono">' . h($o['ref']) . '</span></td><td class="right">' . a_tag($o['status']) . '</td></tr>';
    $subs = q("SELECT * FROM subs WHERE user_id=?", [$uid])->fetchAll();
    foreach ($subs as $sb) echo '<tr><td class="small">' . h(substr($sb['updated_at'], 0, 16)) . '</td><td>Subscription · ' . h($sb['product_id']) . '<br><span class="mute small">' . h(str_replace('SUBSCRIPTION_STATE_', '', $sb['state'])) . '</span></td><td class="right small">until ' . h(substr((string)$sb['expiry'], 0, 10)) . '</td></tr>';
    echo '</table><p class="mute small">Rewarded ads watched: ' . a_num(val("SELECT COUNT(*) FROM ad_rewards WHERE user_id=?", [$uid])) . ' · App sessions: ' . a_num(val("SELECT COUNT(*) FROM sessions WHERE user_id=?", [$uid])) . '</p></div></div>';
    a_foot(); break;

// ------------------------------------------------------------------ videos
case 'jobs':
    a_need('jobs');
    $s = a_str('s', 100); $f = a_str('f', 20); $mdl = a_str('m', 48); $uidF = a_int('uid');
    $where = ['1=1']; $args = [];
    if ($s !== '') { $where[] = '(j.prompt LIKE ? OR j.uid=? OR u.email LIKE ? OR j.fal_request_id=?)'; array_push($args, "%$s%", $s, "%$s%", $s); }
    if (in_array($f, ['queued', 'processing', 'completed', 'failed'], true)) { $where[] = 'j.status=?'; $args[] = $f; }
    if ($f === 'hidden') $where[] = 'j.hidden=1';
    if ($f === 'reported') $where[] = 'EXISTS (SELECT 1 FROM reports r WHERE r.job_id=j.id)';
    if ($mdl !== '') { $where[] = 'j.model_code=?'; $args[] = $mdl; }
    if ($uidF) { $where[] = 'j.user_id=?'; $args[] = $uidF; }
    $w = implode(' AND ', $where);
    if (isset($_GET['export'])) {
        a_audit('export_jobs');
        a_csv('vidzora-videos', ['id', 'created_at', 'email', 'model', 'mode', 'duration', 'aspect', 'cost', 'status', 'refunded', 'prompt', 'error', 'video_url'],
            q("SELECT j.uid, j.created_at, u.email, j.model_code, j.mode, j.duration, j.aspect, j.cost, j.status, j.refunded, j.prompt, j.error, j.video_url FROM jobs j LEFT JOIN users u ON u.id=j.user_id WHERE $w ORDER BY j.id DESC LIMIT 20000", $args));
    }
    $total = (int)val("SELECT COUNT(*) FROM jobs j LEFT JOIN users u ON u.id=j.user_id WHERE $w", $args);
    $rows = q("SELECT j.*, u.email FROM jobs j LEFT JOIN users u ON u.id=j.user_id WHERE $w ORDER BY j.id DESC LIMIT " . A_PER . " OFFSET " . ((a_page() - 1) * A_PER), $args)->fetchAll();
    a_head('Videos');
    echo '<div class="card"><form class="filters"><input type="hidden" name="p" value="jobs">' . ($uidF ? '<input type="hidden" name="uid" value="' . $uidF . '"><span class="tag info">user #' . $uidF . '</span>' : '') . '<input name="s" value="' . h($s) . '" placeholder="Prompt, video ID, email or fal request ID">
    <select name="m"><option value="">All models</option>';
    foreach (q("SELECT code, name, mode FROM models ORDER BY sort") as $mm) echo '<option value="' . h($mm['code']) . '"' . ($mdl === $mm['code'] ? ' selected' : '') . '>' . h($mm['name'] . ' (' . $mm['mode'] . ')') . '</option>';
    echo '</select><select name="f"><option value="">All statuses</option>';
    foreach (['queued', 'processing', 'completed', 'failed', 'hidden', 'reported'] as $k) echo '<option' . ($f === $k ? ' selected' : '') . '>' . $k . '</option>';
    echo '</select><button class="btn s">Filter</button> <a class="btn s g" href="' . h(a_url(array_merge($_GET, ['export' => 1]))) . '">⬇ CSV</a></form>
    <table><tr><th>Video</th><th>Prompt</th><th>User</th><th>Model</th><th class="right">Cost</th><th>Status</th></tr>';
    foreach ($rows as $j) {
        echo '<tr><td><a href="' . a_url(['p' => 'job', 'id' => $j['id']]) . '" class="mono">' . h($j['uid']) . '</a><br><span class="mute small">' . h(substr($j['created_at'], 0, 16)) . '</span></td>
        <td style="max-width:420px">' . h(mb_substr($j['prompt'], 0, 140)) . ($j['error'] ? '<br><span class="small" style="color:#f87171">' . h(mb_substr($j['error'], 0, 120)) . '</span>' : '') . '</td>
        <td class="small"><a href="' . a_url(['p' => 'user', 'id' => $j['user_id']]) . '">' . h($j['email'] ?? '#' . $j['user_id']) . '</a></td><td class="small">' . h($j['model_code']) . '<br>' . h($j['duration']) . 's ' . h($j['aspect']) . '</td>
        <td class="right">' . (int)$j['cost'] . ((int)$j['refunded'] ? '<br><span class="tag">refunded</span>' : '') . '</td><td>' . a_tag($j['status']) . ((int)$j['hidden'] ? ' <span class="tag">hidden</span>' : '') . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="6" class="mute">No videos found.</td></tr>';
    echo '</table>' . a_pager($total) . '</div>';
    a_foot(); break;

case 'job':
    a_need('jobs');
    $j = row("SELECT j.*, u.email FROM jobs j LEFT JOIN users u ON u.id=j.user_id WHERE j.id=?", [a_int('id')]);
    if (!$j) { a_flash('Video not found.', 'bad'); a_go(a_url(['p' => 'jobs'])); }
    $jid = (int)$j['id'];
    a_head('Video ' . $j['uid']);
    $v = a_video_url($j);
    echo '<div class="grid2"><div class="card">';
    if ($j['status'] === 'completed' && $v) echo '<video src="' . h($v) . '" controls loop playsinline style="max-height:520px;width:100%"></video><p><a href="' . h($v) . '" target="_blank">Open video file ↗</a></p>';
    elseif ($j['image_file']) echo '<img src="' . h(BASE_URL . '/uploads/' . $j['image_file']) . '" style="max-width:100%;border-radius:12px">';
    else echo '<p class="mute">No preview yet.</p>';
    if ($j['image_file'] && $j['status'] === 'completed') echo '<p class="mute small">Source photo: <a href="' . h(BASE_URL . '/uploads/' . $j['image_file']) . '" target="_blank">open</a></p>';
    echo '</div><div class="card"><h3>Details</h3><div class="kv">
    <div>Status</div><div>' . a_tag($j['status']) . ((int)$j['hidden'] ? ' <span class="tag">hidden from user</span>' : '') . ((int)$j['refunded'] ? ' <span class="tag">refunded</span>' : '') . '</div>
    <div>User</div><div><a href="' . a_url(['p' => 'user', 'id' => $j['user_id']]) . '">' . h($j['email'] ?? '#' . $j['user_id']) . '</a></div>
    <div>Model</div><div>' . h($j['model_code']) . ' (' . h($j['mode']) . ')</div><div>Length / format</div><div>' . h($j['duration']) . ' s · ' . h($j['aspect'] ?: 'auto') . ' · style ' . h($j['style']) . '</div>
    <div>Cost</div><div>⚡ ' . (int)$j['cost'] . '</div><div>Created</div><div>' . h($j['created_at']) . ' UTC</div><div>Updated</div><div>' . h($j['updated_at']) . ' UTC</div>
    <div>Prompt</div><div>' . nl2br(h($j['prompt'])) . '</div><div>Sent to engine</div><div class="small">' . nl2br(h($j['final_prompt'])) . '</div>' .
    ($j['negative'] ? '<div>Negative</div><div>' . h($j['negative']) . '</div>' : '') . ($j['error'] ? '<div>Error</div><div style="color:#f87171">' . h($j['error']) . '</div>' : '') . '
    <div>fal request</div><div class="mono">' . h($j['fal_request_id'] ?: '—') . '</div></div>';
    $reps = q("SELECT r.*, u.email FROM reports r LEFT JOIN users u ON u.id=r.user_id WHERE job_id=? ORDER BY r.id DESC", [$jid])->fetchAll();
    if ($reps) { echo '<h3 style="margin-top:16px">Reports</h3>'; foreach ($reps as $r) echo '<p class="small">' . a_tag($r['status']) . ' ' . h($r['reason']) . ' — ' . h($r['email']) . ' · ' . a_ago($r['created_at']) . '</p>'; }
    if (a_can('jobs_edit')) {
        echo '<div class="row" style="margin-top:14px">';
        if (in_array($j['status'], ['queued', 'processing'], true)) {
            echo '<form method="post" class="inline">' . $F . '<input type="hidden" name="do" value="job_refresh"><input type="hidden" name="jid" value="' . $jid . '"><button class="btn">↻ Check with engine</button></form>';
            echo '<form method="post" class="inline" onsubmit="return confirm(\'Stop this video and refund the user?\')">' . $F . '<input type="hidden" name="do" value="job_fail"><input type="hidden" name="jid" value="' . $jid . '"><button class="btn w">Stop + refund</button></form>';
        }
        if ($j['status'] === 'completed' && !(int)$j['refunded'] && a_can('credits'))
            echo '<form method="post" class="inline" onsubmit="return confirm(\'Give the ' . (int)$j['cost'] . ' credits back?\')">' . $F . '<input type="hidden" name="do" value="job_refund"><input type="hidden" name="jid" value="' . $jid . '"><button class="btn g">Refund credits</button></form>';
        echo '<form method="post" class="inline">' . $F . '<input type="hidden" name="do" value="job_hide"><input type="hidden" name="jid" value="' . $jid . '"><button class="btn g">' . ((int)$j['hidden'] ? 'Unhide' : 'Hide from user') . '</button></form>';
        echo '<form method="post" class="inline" onsubmit="return confirm(\'Delete this video record permanently?\')">' . $F . '<input type="hidden" name="do" value="job_delete"><input type="hidden" name="jid" value="' . $jid . '"><button class="btn r">Delete</button></form></div>';
    }
    echo '</div></div>';
    a_foot(); break;

// ------------------------------------------------------------------ reports
case 'reports':
    a_need('reports');
    $f = a_str('f', 10) ?: 'open';
    $total = (int)val("SELECT COUNT(*) FROM reports WHERE status=?", [$f]);
    $rows = q("SELECT r.*, j.uid, j.prompt, j.video_url, j.local_file, j.hidden, j.user_id AS owner, j.status AS jstatus, u.email AS reporter, o.email AS creator, o.is_banned
        FROM reports r LEFT JOIN jobs j ON j.id=r.job_id LEFT JOIN users u ON u.id=r.user_id LEFT JOIN users o ON o.id=j.user_id
        WHERE r.status=? ORDER BY r.id DESC LIMIT " . A_PER . " OFFSET " . ((a_page() - 1) * A_PER), [$f])->fetchAll();
    a_head('Reports');
    echo '<div class="card"><p class="mute">Google Play requires you to review reports about AI-generated content. Hide anything sexual, violent, hateful, or deceptive about real people; ban repeat offenders.</p>
    <div class="filters"><a class="chip' . ($f === 'open' ? ' on' : '') . '" href="' . a_url(['p' => 'reports', 'f' => 'open']) . '">Open</a><a class="chip' . ($f === 'closed' ? ' on' : '') . '" href="' . a_url(['p' => 'reports', 'f' => 'closed']) . '">Closed</a></div>';
    foreach ($rows as $r) {
        $v = $r['uid'] ? a_video_url($r) : '';
        echo '<div class="card" style="background:var(--card2)"><div class="grid2"><div>' . ($v && $r['jstatus'] === 'completed' ? '<video src="' . h($v) . '" controls preload="metadata" style="max-height:300px;width:100%"></video>' : '<p class="mute">No video file.</p>') . '</div><div>
        <div class="kv"><div>Reason</div><div><b>' . h($r['reason']) . '</b></div><div>Reported by</div><div>' . h($r['reporter']) . ' · ' . a_ago($r['created_at']) . '</div>
        <div>Creator</div><div>' . ($r['owner'] ? '<a href="' . a_url(['p' => 'user', 'id' => $r['owner']]) . '">' . h($r['creator']) . '</a>' . ((int)$r['is_banned'] ? ' <span class="tag bad">banned</span>' : '') : '—') . '</div>
        <div>Prompt</div><div>' . h(mb_substr((string)$r['prompt'], 0, 300)) . '</div><div>Video</div><div>' . ($r['uid'] ? '<a href="' . a_url(['p' => 'job', 'id' => $r['job_id']]) . '">' . h($r['uid']) . '</a>' . ((int)$r['hidden'] ? ' <span class="tag">hidden</span>' : '') : 'deleted') . '</div></div>';
        if ($f === 'open') echo '<form method="post" class="row" style="margin-top:12px">' . $F . '<input type="hidden" name="do" value="report_close"><input type="hidden" name="rid" value="' . $r['id'] . '">
            <button class="btn r" name="act" value="ban" onclick="return confirm(\'Hide video and ban the creator?\')">Hide + ban creator</button><button class="btn w" name="act" value="hide">Hide video</button><button class="btn g" name="act" value="ok">Nothing wrong — close</button></form>';
        else echo '<form method="post" style="margin-top:12px">' . $F . '<input type="hidden" name="do" value="report_reopen"><input type="hidden" name="rid" value="' . $r['id'] . '"><button class="btn s g">Reopen</button></form>';
        echo '</div></div></div>';
    }
    if (!$rows) echo '<p class="mute">No ' . h($f) . ' reports. 🎉</p>';
    echo a_pager($total) . '</div>';
    a_foot(); break;

// ------------------------------------------------------------------ models
case 'models':
    a_need('models');
    a_head('AI Models');
    $use = [];
    foreach (q("SELECT model_code, COUNT(*) n FROM jobs WHERE created_at>=? GROUP BY model_code", [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]) as $r) $use[$r['model_code']] = (int)$r['n'];
    echo '<div class="card"><p class="mute">These are the models users see in the app. Cost = credits/second × seconds. Changes reach the app the next time it opens — no app update needed.</p>
    <p><a class="btn" href="' . a_url(['p' => 'model']) . '">＋ Add model</a></p><table><tr><th>Model</th><th>Mode</th><th>fal endpoint</th><th class="right">Credits/s</th><th>Lengths</th><th class="right">Videos (30 d)</th><th>Status</th><th></th></tr>';
    foreach (q("SELECT * FROM models ORDER BY mode, sort, id") as $m) {
        echo '<tr><td><a href="' . a_url(['p' => 'model', 'id' => $m['id']]) . '"><b>' . h($m['name']) . '</b></a> ' . ($m['badge'] ? '<span class="tag info">' . h($m['badge']) . '</span>' : '') . ((int)$m['pro_only'] ? ' <span class="tag pro">PRO</span>' : '') . '<br><span class="mute small">' . h($m['code']) . '</span></td>
        <td>' . ($m['mode'] === 'i2v' ? 'Photo → Video' : 'Text → Video') . '</td><td class="mono">' . h($m['endpoint']) . '</td><td class="right">' . (int)$m['credits_per_sec'] . '</td>
        <td class="small">' . h(implode(', ', json_decode($m['durations'], true) ?: [])) . ' s</td><td class="right">' . a_num($use[$m['code']] ?? 0) . '</td><td>' . ((int)$m['active'] ? '<span class="tag ok">on</span>' : '<span class="tag">off</span>') . '</td>
        <td><form method="post" class="inline">' . $F . '<input type="hidden" name="do" value="model_toggle"><input type="hidden" name="id" value="' . $m['id'] . '"><button class="btn s g">' . ((int)$m['active'] ? 'Switch off' : 'Switch on') . '</button></form></td></tr>';
    }
    echo '</table></div>';
    a_foot(); break;

case 'model':
    a_need('models');
    $m = a_int('id') ? row("SELECT * FROM models WHERE id=?", [a_int('id')]) : null;
    $m = $m ?: ['id' => 0, 'code' => '', 'name' => '', 'mode' => 't2v', 'endpoint' => '', 'input_template' => '{"prompt":"{prompt}","duration":"{duration}","aspect_ratio":"{aspect}"}',
        'durations' => '["5","10"]', 'aspects' => '["16:9","9:16","1:1"]', 'credits_per_sec' => 10, 'pro_only' => 0, 'active' => 0, 'badge' => '', 'description' => '', 'sort' => 50];
    a_head($m['id'] ? 'Edit model: ' . $m['name'] : 'Add model');
    $sample = '';
    try {
        $durs = json_decode($m['durations'], true) ?: ['5']; $asps = json_decode($m['aspects'], true) ?: [];
        $sample = json_encode(build_input($m['input_template'], ['prompt' => 'A lion walking at sunset. cinematic film look', 'negative' => 'blur', 'duration' => (string)$durs[0], 'aspect' => (string)($asps[0] ?? ''), 'image_url' => BASE_URL . '/uploads/202612/example.jpg']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) { $sample = 'Template error: ' . $e->getMessage(); }
    echo '<div class="grid2"><div class="card"><form method="post">' . $F . '<input type="hidden" name="do" value="model_save"><input type="hidden" name="id" value="' . (int)$m['id'] . '">
    <div class="row"><div><label>Name shown in app</label><input name="name" value="' . h($m['name']) . '" required></div><div><label>Code (unique, letters/_)</label><input name="code" value="' . h($m['code']) . '" required></div></div>
    <div class="row"><div><label>Mode</label><select name="mode"><option value="t2v"' . ($m['mode'] === 't2v' ? ' selected' : '') . '>Text → Video</option><option value="i2v"' . ($m['mode'] === 'i2v' ? ' selected' : '') . '>Photo → Video</option></select></div>
    <div><label>Credits per second</label><input name="cps" type="number" min="1" value="' . (int)$m['credits_per_sec'] . '"></div><div><label>Sort order</label><input name="sort" type="number" value="' . (int)$m['sort'] . '"></div></div>
    <label>fal.ai endpoint ID (from the model\'s API page on fal.ai)</label><input name="endpoint" value="' . h($m['endpoint']) . '" placeholder="fal-ai/kling-video/v2.5-turbo/pro/text-to-video" required>
    <div class="row"><div><label>Badge (e.g. NEW, POPULAR)</label><input name="badge" value="' . h($m['badge']) . '"></div><div><label>Short description</label><input name="description" value="' . h($m['description']) . '"></div></div>
    <label>Input template (JSON). Placeholders: {prompt} {negative} {image_url} {duration} {duration_int} {aspect}</label><textarea name="tpl" rows="7">' . h($m['input_template']) . '</textarea>
    <div class="row"><div><label>Lengths in seconds (JSON list)</label><input name="durations" value="' . h($m['durations']) . '"></div><div><label>Aspect ratios (JSON list, [] = from photo)</label><input name="aspects" value="' . h($m['aspects']) . '"></div></div>
    <p><label><input type="checkbox" name="pro_only" value="1"' . ((int)$m['pro_only'] ? ' checked' : '') . '> PRO members only</label> &nbsp; <label><input type="checkbox" name="active" value="1"' . ((int)$m['active'] ? ' checked' : '') . '> Active (shown in app)</label></p>
    <button class="btn">Save model</button></form></div>
    <div class="card"><h3>Request preview</h3><p class="mute small">What the server sends to fal.ai with sample values (empty fields are left out so the model uses its default). Field names must match the "Input" schema on the model\'s fal.ai API page.</p><pre class="mono" style="white-space:pre-wrap;background:#0b0915;padding:12px;border-radius:10px">' . h($sample) . '</pre>';
    if ($m['id']) {
        $c = json_decode($m['durations'], true) ?: [];
        echo '<h3>Price per video</h3><table>';
        foreach ($c as $d) echo '<tr><td>' . h($d) . ' seconds</td><td class="right">⚡ ' . ((int)$m['credits_per_sec'] * (int)$d) . ' credits</td></tr>';
        echo '</table><div class="row" style="margin-top:14px"><form method="post" class="inline">' . $F . '<input type="hidden" name="do" value="model_copy"><input type="hidden" name="id" value="' . $m['id'] . '"><button class="btn g">Duplicate</button></form>
        <form method="post" class="inline" onsubmit="return confirm(\'Delete this model?\')">' . $F . '<input type="hidden" name="do" value="model_delete"><input type="hidden" name="id" value="' . $m['id'] . '"><button class="btn r">Delete</button></form></div>';
    }
    echo '</div></div>';
    a_foot(); break;

// ------------------------------------------------------------------ products
case 'products':
    a_need('products');
    a_head('Products');
    echo '<div class="card"><p class="mute"><b>consumable</b> and <b>subscription</b> IDs must match the products in Google Play Console exactly (Monetize → Products). Prices for those are set in Play Console. <b>web</b> packs are sold only on the mobile money page <a href="' . h(BASE_URL) . '/api.php?page=topup" target="_blank">?page=topup</a> at the TZS price below.</p>';
    $rows = q("SELECT p.*, (SELECT COUNT(*) FROM purchases x WHERE x.product_id=p.product_id) AS sold FROM products p ORDER BY FIELD(kind,'consumable','subscription','web'), sort, id")->fetchAll();
    $rows[] = ['id' => 0, 'product_id' => '', 'kind' => 'consumable', 'credits' => 100, 'title' => '', 'price_tzs' => 0, 'badge' => '', 'active' => 1, 'sort' => 50, 'sold' => 0];
    foreach ($rows as $pr) {
        echo '<form method="post" class="card" style="background:var(--card2)">' . $F . '<input type="hidden" name="do" value="product_save"><input type="hidden" name="id" value="' . (int)$pr['id'] . '">
        <div class="row"><div><label>' . ($pr['id'] ? 'Product ID' : '＋ New product ID') . '</label><input name="product_id" value="' . h($pr['product_id']) . '"' . ($pr['id'] ? ' readonly' : ' placeholder="vidzora_credits_5000"') . '></div>
        <div><label>Kind</label><select name="kind">';
        foreach (['consumable', 'subscription', 'web'] as $k) echo '<option' . ($pr['kind'] === $k ? ' selected' : '') . '>' . $k . '</option>';
        echo '</select></div><div><label>Credits' . ($pr['kind'] === 'subscription' ? ' per month' : '') . '</label><input name="credits" type="number" value="' . (int)$pr['credits'] . '"></div>
        <div><label>Title</label><input name="title" value="' . h($pr['title']) . '"></div><div><label>Price TZS (web)</label><input name="price_tzs" type="number" value="' . (int)$pr['price_tzs'] . '"></div>
        <div><label>Badge</label><input name="badge" value="' . h($pr['badge']) . '"></div><div><label>Sort</label><input name="sort" type="number" value="' . (int)$pr['sort'] . '"></div></div>
        <label><input type="checkbox" name="active" value="1"' . ((int)$pr['active'] ? ' checked' : '') . '> Active</label> &nbsp; <button class="btn s">' . ($pr['id'] ? 'Save' : 'Add product') . '</button>' .
        ($pr['id'] ? ' <span class="mute small">· sold ' . a_num($pr['sold']) . ' times</span>' : '') . '</form>';
        if ($pr['id']) echo '<form method="post" style="margin:-10px 0 16px" onsubmit="return confirm(\'Delete product ' . h($pr['product_id']) . '?\')">' . $F . '<input type="hidden" name="do" value="product_delete"><input type="hidden" name="id" value="' . $pr['id'] . '"><button class="btn s r">Delete ' . h($pr['product_id']) . '</button></form>';
    }
    echo '</div>';
    a_foot(); break;

// ------------------------------------------------------------------ payments
case 'payments':
    a_need('payments');
    $t = a_str('t', 10) ?: 'play'; $s = a_str('s', 100); $f = a_str('f', 10);
    $off = (a_page() - 1) * A_PER;
    if ($t === 'mm') {
        $w = '1=1'; $args = [];
        if ($s !== '') { $w .= ' AND (m.ref LIKE ? OR m.phone LIKE ? OR u.email LIKE ? OR m.gateway_order_id=?)'; array_push($args, "%$s%", "%$s%", "%$s%", $s); }
        if (in_array($f, ['pending', 'paid', 'failed'], true)) { $w .= ' AND m.status=?'; $args[] = $f; }
        if (isset($_GET['export'])) a_csv('vidzora-mobile-money', ['ref', 'order_id', 'created_at', 'paid_at', 'email', 'phone', 'amount_tzs', 'credits', 'status'], q("SELECT m.ref, m.gateway_order_id, m.created_at, m.paid_at, u.email, m.phone, m.amount, m.credits, m.status FROM mm_orders m LEFT JOIN users u ON u.id=m.user_id WHERE $w ORDER BY m.id DESC", $args));
        $total = (int)val("SELECT COUNT(*) FROM mm_orders m LEFT JOIN users u ON u.id=m.user_id WHERE $w", $args);
        $rows = q("SELECT m.*, u.email FROM mm_orders m LEFT JOIN users u ON u.id=m.user_id WHERE $w ORDER BY m.id DESC LIMIT " . A_PER . " OFFSET $off", $args)->fetchAll();
    } elseif ($t === 'subs') {
        $total = (int)val("SELECT COUNT(*) FROM subs");
        $rows = q("SELECT s.*, u.email, u.pro_until FROM subs s LEFT JOIN users u ON u.id=s.user_id ORDER BY s.updated_at DESC LIMIT " . A_PER . " OFFSET $off")->fetchAll();
    } elseif ($t === 'ads') {
        $total = (int)val("SELECT COUNT(*) FROM ad_rewards");
        $rows = q("SELECT a.*, u.email FROM ad_rewards a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT " . A_PER . " OFFSET $off")->fetchAll();
    } else {
        $w = '1=1'; $args = [];
        if ($s !== '') { $w .= ' AND (p.order_id LIKE ? OR p.product_id LIKE ? OR u.email LIKE ?)'; array_push($args, "%$s%", "%$s%", "%$s%"); }
        if (isset($_GET['export'])) a_csv('vidzora-play-purchases', ['created_at', 'email', 'product', 'kind', 'order_id', 'credits'], q("SELECT p.created_at, u.email, p.product_id, p.kind, p.order_id, p.credits FROM purchases p LEFT JOIN users u ON u.id=p.user_id WHERE $w ORDER BY p.id DESC", $args));
        $total = (int)val("SELECT COUNT(*) FROM purchases p LEFT JOIN users u ON u.id=p.user_id WHERE $w", $args);
        $rows = q("SELECT p.*, u.email FROM purchases p LEFT JOIN users u ON u.id=p.user_id WHERE $w ORDER BY p.id DESC LIMIT " . A_PER . " OFFSET $off", $args)->fetchAll();
    }
    a_head('Payments');
    $m30 = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    echo '<div class="grid" style="margin-bottom:16px">
    <div class="stat"><span class="mute">Play orders (30 d)</span><span class="v">' . a_num(val("SELECT COUNT(*) FROM purchases WHERE created_at>=? AND kind='consumable'", [$m30])) . '</span><span class="s">' . a_num(val("SELECT COALESCE(SUM(credits),0) FROM purchases WHERE created_at>=? AND kind='consumable'", [$m30])) . ' credits sold</span></div>
    <div class="stat"><span class="mute">PRO renewals (30 d)</span><span class="v">' . a_num(val("SELECT COUNT(*) FROM purchases WHERE created_at>=? AND kind='subscription'", [$m30])) . '</span><span class="s">' . a_num(val("SELECT COUNT(*) FROM users WHERE pro_until > UTC_TIMESTAMP()")) . ' PRO now</span></div>
    <div class="stat"><span class="mute">Mobile money (30 d)</span><span class="v">TZS ' . a_num(val("SELECT COALESCE(SUM(amount),0) FROM mm_orders WHERE status='paid' AND paid_at>=?", [$m30])) . '</span><span class="s">' . a_num(val("SELECT COUNT(*) FROM mm_orders WHERE status='pending'")) . ' pending</span></div>
    <div class="stat"><span class="mute">Ads (30 d)</span><span class="v">' . a_num(val("SELECT COUNT(*) FROM ad_rewards WHERE created_at>=?", [$m30])) . '</span><span class="s">' . a_num(val("SELECT COALESCE(SUM(credits),0) FROM ad_rewards WHERE created_at>=?", [$m30])) . ' credits given</span></div></div>';
    echo '<div class="card"><div class="filters">';
    foreach (['play' => 'Google Play', 'subs' => 'Subscriptions', 'mm' => 'Mobile money', 'ads' => 'Rewarded ads'] as $k => $v) echo '<a class="chip' . ($t === $k ? ' on' : '') . '" href="' . a_url(['p' => 'payments', 't' => $k]) . '">' . $v . '</a>';
    echo '</div>';
    if ($t === 'play' || $t === 'mm') {
        echo '<form class="filters"><input type="hidden" name="p" value="payments"><input type="hidden" name="t" value="' . h($t) . '"><input name="s" value="' . h($s) . '" placeholder="' . ($t === 'mm' ? 'Ref, phone, email or order ID' : 'Order ID, product or email') . '">';
        if ($t === 'mm') { echo '<select name="f"><option value="">All</option>'; foreach (['pending', 'paid', 'failed'] as $k) echo '<option' . ($f === $k ? ' selected' : '') . '>' . $k . '</option>'; echo '</select>'; }
        echo '<button class="btn s">Search</button> <a class="btn s g" href="' . h(a_url(array_merge($_GET, ['export' => 1]))) . '">⬇ CSV</a></form>';
    }
    echo '<table>';
    if ($t === 'mm') {
        echo '<tr><th>When</th><th>User</th><th>Ref / order</th><th>Phone</th><th class="right">TZS</th><th class="right">Credits</th><th>Status</th><th></th></tr>';
        foreach ($rows as $o) {
            echo '<tr><td class="small">' . h(substr($o['created_at'], 0, 16)) . ($o['paid_at'] ? '<br>paid ' . h(substr($o['paid_at'], 11, 5)) : '') . '</td><td class="small">' . ($o['user_id'] ? '<a href="' . a_url(['p' => 'user', 'id' => $o['user_id']]) . '">' . h($o['email']) . '</a>' : 'deleted') . '</td>
            <td class="mono">' . h($o['ref']) . '<br>' . h($o['gateway_order_id']) . '</td><td>' . h($o['phone']) . '</td><td class="right">' . a_num($o['amount']) . '</td><td class="right">' . a_num($o['credits']) . '</td><td>' . a_tag($o['status']) . '</td><td>';
            if ($o['status'] === 'pending' && $o['gateway_order_id']) echo '<form method="post" class="inline">' . $F . '<input type="hidden" name="do" value="mm_recheck"><input type="hidden" name="oid" value="' . $o['id'] . '"><button class="btn s g">Re-check</button></form> ';
            if ($o['status'] !== 'paid' && $o['user_id']) echo '<form method="post" class="inline" onsubmit="return confirm(\'Only do this if you SAW the money arrive. Add ' . (int)$o['credits'] . ' credits?\')">' . $F . '<input type="hidden" name="do" value="mm_mark_paid"><input type="hidden" name="oid" value="' . $o['id'] . '"><button class="btn s w">Mark paid</button></form>';
            echo '</td></tr>';
        }
    } elseif ($t === 'subs') {
        echo '<tr><th>Updated</th><th>User</th><th>Product</th><th>State</th><th>Expires</th></tr>';
        foreach ($rows as $sb) echo '<tr><td class="small">' . h(substr($sb['updated_at'], 0, 16)) . '</td><td><a href="' . a_url(['p' => 'user', 'id' => $sb['user_id']]) . '">' . h($sb['email'] ?? '#' . $sb['user_id']) . '</a></td><td>' . h($sb['product_id']) . '</td><td>' . a_tag(strtolower(str_replace('SUBSCRIPTION_STATE_', '', $sb['state']))) . '</td><td>' . h(substr((string)$sb['expiry'], 0, 16)) . '</td></tr>';
    } elseif ($t === 'ads') {
        echo '<tr><th>When</th><th>User</th><th>Transaction</th><th class="right">Credits</th></tr>';
        foreach ($rows as $a) echo '<tr><td class="small">' . h($a['created_at']) . '</td><td><a href="' . a_url(['p' => 'user', 'id' => $a['user_id']]) . '">' . h($a['email'] ?? '#' . $a['user_id']) . '</a></td><td class="mono">' . h($a['transaction_id']) . '</td><td class="right">' . (int)$a['credits'] . ((int)$a['credits'] === 0 ? ' <span class="mute small">(daily limit)</span>' : '') . '</td></tr>';
    } else {
        echo '<tr><th>When</th><th>User</th><th>Product</th><th>Order ID</th><th class="right">Credits</th></tr>';
        foreach ($rows as $pp) echo '<tr><td class="small">' . h($pp['created_at']) . '</td><td>' . ($pp['user_id'] ? '<a href="' . a_url(['p' => 'user', 'id' => $pp['user_id']]) . '">' . h($pp['email']) . '</a>' : 'deleted') . '</td><td>' . h($pp['product_id']) . ' <span class="tag">' . h($pp['kind']) . '</span></td><td class="mono">' . h($pp['order_id']) . '</td><td class="right">+' . a_num($pp['credits']) . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="8" class="mute">Nothing here yet.</td></tr>';
    echo '</table>' . a_pager($total) . '</div>';
    a_foot(); break;

// ------------------------------------------------------------------ ledger
case 'ledger':
    a_need('ledger');
    $r = a_str('r', 32); $s = a_str('s', 100);
    $w = '1=1'; $args = [];
    if ($r !== '') { $w .= ' AND l.reason=?'; $args[] = $r; }
    if ($s !== '') { $w .= ' AND (u.email LIKE ? OR l.ref LIKE ?)'; array_push($args, "%$s%", "%$s%"); }
    if (isset($_GET['export'])) a_csv('vidzora-ledger', ['created_at', 'email', 'reason', 'delta', 'balance_after', 'ref'], q("SELECT l.created_at, u.email, l.reason, l.delta, l.balance_after, l.ref FROM ledger l LEFT JOIN users u ON u.id=l.user_id WHERE $w ORDER BY l.id DESC LIMIT 50000", $args));
    $total = (int)val("SELECT COUNT(*) FROM ledger l LEFT JOIN users u ON u.id=l.user_id WHERE $w", $args);
    $rows = q("SELECT l.*, u.email FROM ledger l LEFT JOIN users u ON u.id=l.user_id WHERE $w ORDER BY l.id DESC LIMIT " . A_PER . " OFFSET " . ((a_page() - 1) * A_PER), $args)->fetchAll();
    a_head('Credits ledger');
    $sum = q("SELECT reason, SUM(delta) s, COUNT(*) n FROM ledger WHERE created_at>=? GROUP BY reason ORDER BY s DESC", [gmdate('Y-m-d H:i:s', time() - 30 * 86400)])->fetchAll();
    echo '<div class="grid" style="margin-bottom:16px">';
    foreach ($sum as $x) echo '<div class="stat"><span class="mute">' . h($x['reason']) . ' (30 d)</span><span class="v" style="color:' . ((int)$x['s'] >= 0 ? '#4ade80' : '#f87171') . '">' . ((int)$x['s'] > 0 ? '+' : '') . a_num($x['s']) . '</span><span class="s">' . a_num($x['n']) . ' entries</span></div>';
    echo '</div>';
    if (a_can('credits') && in_array(a_me()['role'], ['owner', 'admin'], true)) {
        echo '<div class="card"><h3>Give credits to several users</h3><form method="post" onsubmit="return confirm(\'Give these credits now?\')">' . $F . '<input type="hidden" name="do" value="bulk_credits">
        <div class="row"><div><label>Credits each</label><input name="amount" type="number" min="1" required></div><div><label>Note (in ledger)</label><input name="note" placeholder="e.g. Eid promo"></div></div>
        <label>Emails (comma or one per line)</label><textarea name="emails" rows="3"></textarea>
        <div class="row"><div><label><input type="checkbox" name="all" value="1"> Instead: ALL users who are not banned</label></div><div><label>Type ALL to confirm the all-users option</label><input name="confirm"></div></div>
        <button class="btn">Give credits</button></form></div>';
    }
    echo '<div class="card"><form class="filters"><input type="hidden" name="p" value="ledger"><select name="r"><option value="">All reasons</option>';
    foreach (q("SELECT DISTINCT reason FROM ledger ORDER BY reason")->fetchAll(PDO::FETCH_COLUMN) as $x) echo '<option' . ($r === $x ? ' selected' : '') . '>' . h($x) . '</option>';
    echo '</select><input name="s" value="' . h($s) . '" placeholder="Email or reference"><button class="btn s">Filter</button> <a class="btn s g" href="' . h(a_url(array_merge($_GET, ['export' => 1]))) . '">⬇ CSV</a></form>
    <table><tr><th>When</th><th>User</th><th>Reason</th><th>Reference</th><th class="right">Change</th><th class="right">Balance</th></tr>';
    foreach ($rows as $l) echo '<tr><td class="small">' . h($l['created_at']) . '</td><td><a href="' . a_url(['p' => 'user', 'id' => $l['user_id']]) . '">' . h($l['email'] ?? '#' . $l['user_id']) . '</a></td><td>' . h($l['reason']) . '</td><td class="mono">' . h(mb_substr($l['ref'], 0, 80)) . '</td><td class="right" style="color:' . ((int)$l['delta'] >= 0 ? '#4ade80' : '#f87171') . '">' . ((int)$l['delta'] > 0 ? '+' : '') . a_num($l['delta']) . '</td><td class="right">' . a_num($l['balance_after']) . '</td></tr>';
    if (!$rows) echo '<tr><td colspan="6" class="mute">No entries.</td></tr>';
    echo '</table>' . a_pager($total) . '</div>';
    a_foot(); break;

// ------------------------------------------------------------------ settings
case 'settings':
    a_need('settings');
    a_head('Settings');
    $groups = [
        'Credits & sign-up' => [
            'signup_credits' => ['Free credits for new accounts', 'number'], 'max_signups_per_device' => ['Accounts per phone that still get the free credits', 'number'],
        ],
        'Rewarded ads' => [
            'admob_rewarded_android' => ['AdMob rewarded ad unit ID (Android)', 'text'], 'ad_reward_credits' => ['Credits per ad watched', 'number'], 'ad_daily_limit' => ['Ads per user per day', 'number'],
        ],
        'Video generation' => [
            'max_jobs_running' => ['Videos a free user can generate at the same time (PRO gets +2)', 'number'],
            'auto_translate' => ['Translate non-English prompts to English (needs OPENROUTER_KEY)', 'bool'],
            'store_videos' => ['Copy finished videos to this server (uses disk space; fal links may expire)', 'bool'],
            'blocked_words' => ['Blocked words in prompts (comma separated)', 'area'],
        ],
        'App' => [
            'min_app_version' => ['Minimum app version — older apps must update (e.g. 1.0.0)', 'text'],
            'support_whatsapp' => ['Support WhatsApp number (255…)', 'text'],
            'maintenance' => ['Maintenance message — when filled, the app shows it and blocks use. Leave empty for normal operation.', 'area'],
        ],
    ];
    echo '<form method="post">' . $F . '<input type="hidden" name="do" value="settings">';
    foreach ($groups as $title => $keys) {
        echo '<div class="card"><h3>' . h($title) . '</h3>';
        foreach ($keys as $k => [$label, $type]) {
            $v = setting($k);
            echo '<label>' . h($label) . '</label>';
            if ($type === 'area') echo '<textarea name="s[' . $k . ']" rows="3">' . h($v) . '</textarea>';
            elseif ($type === 'bool') echo '<select name="s[' . $k . ']"><option value="1"' . ($v === '1' ? ' selected' : '') . '>Yes</option><option value="0"' . ($v !== '1' ? ' selected' : '') . '>No</option></select>';
            else echo '<input name="s[' . $k . ']" type="' . ($type === 'number' ? 'number' : 'text') . '" value="' . h($v) . '">';
        }
        echo '</div>';
    }
    echo '<button class="btn">Save all settings</button></form>';
    a_foot(); break;

// ------------------------------------------------------------------ system
case 'system':
    a_need('system');
    a_head('System');
    $ok = fn($b) => $b ? '<span class="tag ok">OK</span>' : '<span class="tag bad">missing</span>';
    $cron = setting('cron_last');
    $checks = [
        ['PHP version', PHP_VERSION, version_compare(PHP_VERSION, '8.0', '>=')],
        ['PHP extensions', 'pdo_mysql, curl, openssl, gd, mbstring', extension_loaded('pdo_mysql') && extension_loaded('curl') && extension_loaded('openssl') && extension_loaded('mbstring')],
        ['GD (photo re-encoding)', extension_loaded('gd') ? 'loaded' : 'not loaded — photos are stored as uploaded', extension_loaded('gd')],
        ['fal.ai key (FAL_KEY)', FAL_KEY ? 'set (…' . substr(FAL_KEY, -4) . ')' : 'empty — no videos can be made', FAL_KEY !== ''],
        ['Webhook secret', WEBHOOK_SECRET === 'CHANGE_ME_LONG_RANDOM_STRING' ? 'still the default' : 'set', WEBHOOK_SECRET !== 'CHANGE_ME_LONG_RANDOM_STRING'],
        ['Account salt', ACCOUNT_SALT === 'CHANGE_ME_ANOTHER_RANDOM_STRING' ? 'still the default' : 'set', ACCOUNT_SALT !== 'CHANGE_ME_ANOTHER_RANDOM_STRING'],
        ['Google Play service account', is_file(GOOGLE_SA_FILE) ? 'found' : 'not found at ' . GOOGLE_SA_FILE, is_file(GOOGLE_SA_FILE)],
        ['OpenRouter (translate / enhance)', OPENROUTER_KEY ? 'set' : 'off (optional)', true],
        ['SonicPesa (web top-up)', SONICPESA_API_KEY ? 'set' : 'off (optional)', true],
        ['Uploads folder writable', UPLOAD_DIR, is_dir(UPLOAD_DIR) ? is_writable(UPLOAD_DIR) : is_writable(__DIR__)],
        ['Cron job', $cron ? 'last run ' . a_ago($cron) : 'never ran', $cron && strtotime($cron . ' UTC') > time() - 3600],
        ['HTTPS', BASE_URL, stripos(BASE_URL, 'https://') === 0],
    ];
    echo '<div class="grid2"><div class="card"><h3>Health checks</h3><table>';
    foreach ($checks as [$k, $v, $b]) echo '<tr><td>' . h($k) . '<br><span class="mute small">' . h($v) . '</span></td><td class="right">' . $ok($b) . '</td></tr>';
    echo '</table></div><div class="card"><h3>URLs to configure</h3><div class="kv">
    <div>Cron (every 5 min)</div><div class="mono">curl -s "' . h(BASE_URL . '/api.php?action=cron&k=' . WEBHOOK_SECRET) . '" &gt;/dev/null</div>
    <div>AdMob SSV callback</div><div class="mono">' . h(BASE_URL . '/api.php/admob-ssv') . '</div>
    <div>SonicPesa webhook</div><div class="mono">' . h(BASE_URL . '/api.php?action=mm_webhook') . '</div>
    <div>Privacy policy</div><div class="mono"><a href="' . h(BASE_URL . '/api.php?page=privacy') . '" target="_blank">' . h(BASE_URL . '/api.php?page=privacy') . '</a></div>
    <div>Delete-account page</div><div class="mono">' . h(BASE_URL . '/api.php?page=delete-account') . '</div>
    <div>Top-up page</div><div class="mono">' . h(BASE_URL . '/api.php?page=topup') . '</div></div>
    <h3 style="margin-top:16px">Storage</h3><div class="kv"><div>Uploaded photos</div><div>' . a_bytes(a_dir_size(UPLOAD_DIR)) . '</div><div>Stored videos</div><div>' . a_bytes(a_dir_size(VIDEO_DIR)) . '</div>
    <div>Database rows</div><div>' . a_num(val("SELECT COUNT(*) FROM users")) . ' users · ' . a_num(val("SELECT COUNT(*) FROM jobs")) . ' videos · ' . a_num(val("SELECT COUNT(*) FROM ledger")) . ' ledger</div></div></div></div>';
    $tool = fn($t, $label, $desc, $extra = '') => '<form method="post" class="card" style="background:var(--card2)" onsubmit="return confirm(\'Run: ' . $label . '?\')">' . a_csrf() . '<input type="hidden" name="do" value="tool"><input type="hidden" name="tool" value="' . $t . '"><b>' . $label . '</b><p class="mute small">' . $desc . '</p>' . $extra . '<button class="btn s">Run</button></form>';
    echo '<div class="card"><h3>Maintenance tools</h3><div class="grid2">' .
        $tool('refresh_jobs', 'Check all generating videos', 'Asks fal.ai for the status of every queued or generating video now (the cron job does this every 5 minutes).') .
        $tool('purge_attempts', 'Clear rate limits', 'Unblocks users and IPs that hit "Too many attempts".') .
        $tool('purge_sessions', 'Remove old app sessions', 'Deletes app logins not used for 90 days.') .
        $tool('orphan_uploads', 'Delete unused photos', 'Deletes uploaded photos older than 2 days that were never used to make a video.') .
        $tool('old_failed', 'Delete old failed videos', 'Deletes failed video records (already refunded).', '<label>Older than (days)</label><input name="days" type="number" value="30" min="7">') .
        $tool('google_token', 'Reset Google Play token', 'Use after replacing the service-account JSON file.') . '</div></div>';
    a_foot(); break;

// ------------------------------------------------------------------ staff
case 'admins':
    if (a_me()['role'] !== 'owner') a_need('__owner_only__');
    a_head('Staff accounts');
    echo '<div class="card"><p class="mute"><b>owner</b>: everything · <b>admin</b>: everything except staff · <b>support</b>: view users, videos, reports · <b>finance</b>: view users, credits, payments, ledger.</p><table><tr><th>Staff</th><th>Role</th><th>Last login</th><th>Edit</th><th></th></tr>';
    $list = q("SELECT * FROM admins ORDER BY id")->fetchAll();
    foreach ($list as $ad) {
        $self = (int)$ad['id'] === (int)a_me()['id'];
        echo '<tr><td><b>' . h($ad['username']) . '</b>' . ($self ? ' <span class="tag info">you</span>' : '') . '<br><span class="mute small">' . h($ad['name']) . '</span></td><td>' . h($ad['role']) . ((int)$ad['active'] ? '' : ' <span class="tag bad">disabled</span>') . '</td>
        <td class="small">' . a_ago($ad['last_login']) . '<br>' . h($ad['last_ip']) . '</td><td><form method="post" class="row">' . $F . '<input type="hidden" name="do" value="admin_save"><input type="hidden" name="id" value="' . $ad['id'] . '">
        <div><input name="name" value="' . h($ad['name']) . '" placeholder="Name"></div><div><select name="role">';
        foreach (array_keys(A_ROLES) as $ro) echo '<option' . ($ad['role'] === $ro ? ' selected' : '') . '>' . $ro . '</option>';
        echo '</select></div><div><input name="password" type="password" placeholder="New password (optional)" autocomplete="new-password"></div>' . ($self ? '' : '<div style="flex:0;min-width:80px"><label><input type="checkbox" name="active" value="1"' . ((int)$ad['active'] ? ' checked' : '') . '>active</label></div>') . '<button class="btn s">Save</button></form></td>
        <td>' . ($self ? '' : '<form method="post" onsubmit="return confirm(\'Delete ' . h($ad['username']) . '?\')">' . $F . '<input type="hidden" name="do" value="admin_delete"><input type="hidden" name="id" value="' . $ad['id'] . '"><button class="btn s r">Delete</button></form>') . '</td></tr>';
    }
    echo '</table></div><div class="card"><h3>Add staff</h3><form method="post" class="row">' . $F . '<input type="hidden" name="do" value="admin_save"><input type="hidden" name="id" value="0">
    <div><label>Username</label><input name="username" required></div><div><label>Name</label><input name="name"></div><div><label>Role</label><select name="role">';
    foreach (array_keys(A_ROLES) as $ro) echo '<option' . ($ro === 'support' ? ' selected' : '') . '>' . $ro . '</option>';
    echo '</select></div><div><label>Password (min 8)</label><input name="password" type="password" required autocomplete="new-password"></div><button class="btn">Add</button></form></div>';
    a_foot(); break;

case 'account':
    a_head('My account');
    $me = a_me();
    echo '<div class="card" style="max-width:520px"><div class="kv"><div>Username</div><div>' . h($me['username']) . '</div><div>Role</div><div>' . h($me['role']) . '</div><div>Last login</div><div>' . h($me['last_login']) . ' UTC</div></div>
    <h3 style="margin-top:18px">Change my password</h3><form method="post">' . $F . '<input type="hidden" name="do" value="my_password">
    <label>Current password</label><input type="password" name="old" required autocomplete="current-password"><label>New password (min 8)</label><input type="password" name="new" required autocomplete="new-password">
    <button class="btn">Change password</button></form></div>';
    a_foot(); break;

// ------------------------------------------------------------------ activity log
case 'log':
    a_need('log');
    $total = (int)val("SELECT COUNT(*) FROM admin_log");
    $rows = q("SELECT * FROM admin_log ORDER BY id DESC LIMIT " . A_PER . " OFFSET " . ((a_page() - 1) * A_PER))->fetchAll();
    a_head('Activity log');
    echo '<div class="card"><p class="mute">Everything staff did in this panel.</p><table><tr><th>When (UTC)</th><th>Staff</th><th>Action</th><th>Details</th><th>IP</th></tr>';
    foreach ($rows as $l) echo '<tr><td class="small">' . h($l['created_at']) . '</td><td>' . h($l['admin_name']) . '</td><td><span class="tag">' . h($l['action']) . '</span></td><td class="small">' . h($l['detail']) . '</td><td class="mono">' . h($l['ip']) . '</td></tr>';
    if (!$rows) echo '<tr><td colspan="5" class="mute">Nothing yet.</td></tr>';
    echo '</table>' . a_pager($total) . '</div>';
    a_foot(); break;
}
