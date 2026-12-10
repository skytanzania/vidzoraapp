<?php
/*
 * ============================================================================
 *  VIDZORA AI STUDIO — Backend (single file)
 *  SKY TANZANIA TECHNOLOGY
 *
 *  One file does everything:
 *    • JSON API for the Android app            api.php?action=...
 *    • AI video jobs through fal.ai (queue + webhook + polling fallback)
 *    • Google Play Billing verification (credit packs + Pro subscription)
 *    • AdMob rewarded-ad server-side verification  api.php/admob-ssv
 *    • Mobile money web top-up (SonicPesa)      api.php?page=topup
 *    • Admin panel                              api.php?page=admin
 *    • Privacy / Terms / Account-deletion pages (required by Google Play)
 *
 *  Tables are created automatically on first request.
 * ============================================================================
 */

// ============================== CONFIG ======================================
define('APP_NAME', 'VIDZORA AI STUDIO');
define('BASE_URL', 'https://vidzoraai.salesmaster.co.tz');        // public URL of the folder holding api.php (no trailing slash)

define('DB_HOST', 'localhost');
define('DB_NAME', 'vidzora');
define('DB_USER', 'vidzora_user');
define('DB_PASS', 'CHANGE_ME');

define('FAL_KEY', '');                                            // fal.ai → Dashboard → Keys
define('FAL_QUEUE', 'https://queue.fal.run');
define('WEBHOOK_SECRET', 'CHANGE_ME_LONG_RANDOM_STRING');         // protects fal webhook + cron URL
define('ACCOUNT_SALT', 'CHANGE_ME_ANOTHER_RANDOM_STRING');        // used for Play obfuscated account ids

define('ADMIN_USER', 'admin');
define('ADMIN_PASSWORD', 'CHANGE_ME_STRONG_PASSWORD');

// Google Play (Android Publisher API) — service-account JSON stored OUTSIDE public_html
define('PLAY_PACKAGE', 'tz.co.skytanzania.vidzora');
define('GOOGLE_SA_FILE', __DIR__ . '/../vidzora_private/play-service-account.json');

// Optional: prompt translation/enhancement (OpenRouter, OpenAI-compatible). Leave empty to disable.
define('OPENROUTER_KEY', '');
define('OPENROUTER_MODEL', 'openai/gpt-4o-mini');

// Mobile money (web top-up only — NOT inside the Play app)
define('SONICPESA_API_KEY', '');
define('SONICPESA_SECRET', '');
define('SONICPESA_BASE', 'https://api.sonicpesa.com');

define('SUPPORT_EMAIL', 'support@skytanzania.co.tz');
define('SUPPORT_PHONE', '0612710364');
define('MAIL_FROM', 'no-reply@skytanzania.co.tz');

define('SCHEMA_VERSION', 3);
define('UPLOAD_DIR', __DIR__ . '/uploads');
define('VIDEO_DIR', __DIR__ . '/videos');
define('MAX_UPLOAD_BYTES', 10 * 1024 * 1024);
define('JOB_TIMEOUT_MIN', 40);
// ============================================================================

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

// ------------------------------- helpers ------------------------------------
function json_out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400, string $errCode = 'error'): void {
    json_out(['ok' => false, 'error' => $msg, 'code' => $errCode], $code);
}
function input(): array {
    static $in = null;
    if ($in !== null) return $in;
    $in = $_POST;
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $j = json_decode(file_get_contents('php://input') ?: '', true);
        if (is_array($j)) $in = array_merge($in, $j);
    }
    $in = array_merge($_GET, $in);
    return $in;
}
function in_str(string $k, int $max = 2000): string {
    $v = input()[$k] ?? '';
    if (is_array($v)) return '';
    $v = trim((string)$v);
    return mb_substr($v, 0, $max);
}
function now(): string { return gmdate('Y-m-d H:i:s'); }
function client_ip(): string { return substr($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45); }
function rand_token(int $bytes = 32): string { return bin2hex(random_bytes($bytes)); }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64url_dec(string $s): string { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)) ?: ''; }

/** HTTP request → [status, body, decodedJsonOrNull] */
function http_req(string $method, string $url, array $headers = [], $body = null, int $timeout = 45): array {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
    ];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($resp === false) { $resp = ''; $code = 0; }
    curl_close($ch);
    $j = json_decode($resp, true);
    return [$code, $resp, is_array($j) ? $j : null];
}

// -------------------------------- database ----------------------------------
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    $ver = 0;
    try { $ver = (int)$pdo->query("SELECT v FROM settings WHERE k='schema_version'")->fetchColumn(); } catch (Throwable $e) {}
    if ($ver < SCHEMA_VERSION) migrate($pdo, $ver);
    return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $st = db()->prepare($sql); $st->execute($p); return $st; }
function row(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r ?: null; }
function val(string $sql, array $p = []) { return q($sql, $p)->fetchColumn(); }

function migrate(PDO $pdo, int $from): void {
    $E = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k VARCHAR(64) PRIMARY KEY, v MEDIUMTEXT) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(190) NOT NULL UNIQUE,
        name VARCHAR(120) NOT NULL DEFAULT '',
        pass_hash VARCHAR(255) NOT NULL,
        lang VARCHAR(8) NOT NULL DEFAULT 'en',
        credits INT NOT NULL DEFAULT 0,
        pro_until DATETIME NULL,
        is_banned TINYINT NOT NULL DEFAULT 0,
        reset_hash VARCHAR(64) NULL, reset_expires DATETIME NULL,
        signup_ip VARCHAR(45) NOT NULL DEFAULT '', device_id VARCHAR(128) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL, last_seen DATETIME NULL,
        INDEX(device_id)) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE,
        device VARCHAR(190) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, last_used DATETIME NOT NULL,
        INDEX(user_id)) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ledger (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, delta INT NOT NULL, balance_after INT NOT NULL,
        reason VARCHAR(32) NOT NULL, ref VARCHAR(190) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
        INDEX(user_id, id)) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS models (
        id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(48) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
        mode ENUM('t2v','i2v') NOT NULL, endpoint VARCHAR(190) NOT NULL, input_template TEXT NOT NULL,
        durations VARCHAR(190) NOT NULL DEFAULT '[\"5\"]', aspects VARCHAR(190) NOT NULL DEFAULT '[]',
        credits_per_sec INT NOT NULL DEFAULT 10, pro_only TINYINT NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1,
        badge VARCHAR(32) NOT NULL DEFAULT '', description VARCHAR(255) NOT NULL DEFAULT '', sort INT NOT NULL DEFAULT 0) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS jobs (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, uid VARCHAR(24) NOT NULL UNIQUE, user_id INT NOT NULL,
        model_code VARCHAR(48) NOT NULL, mode VARCHAR(8) NOT NULL, prompt TEXT NOT NULL, final_prompt TEXT NOT NULL,
        negative VARCHAR(500) NOT NULL DEFAULT '', style VARCHAR(32) NOT NULL DEFAULT '', image_file VARCHAR(190) NOT NULL DEFAULT '',
        aspect VARCHAR(8) NOT NULL DEFAULT '', duration VARCHAR(4) NOT NULL DEFAULT '5', cost INT NOT NULL DEFAULT 0,
        status ENUM('queued','processing','completed','failed') NOT NULL DEFAULT 'queued',
        fal_request_id VARCHAR(80) NOT NULL DEFAULT '', status_url VARCHAR(400) NOT NULL DEFAULT '', response_url VARCHAR(400) NOT NULL DEFAULT '',
        video_url VARCHAR(600) NOT NULL DEFAULT '', local_file VARCHAR(190) NOT NULL DEFAULT '',
        error VARCHAR(500) NOT NULL DEFAULT '', refunded TINYINT NOT NULL DEFAULT 0, hidden TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, checked_at DATETIME NULL,
        INDEX(user_id, id), INDEX(status), INDEX(fal_request_id)) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS products (
        id INT AUTO_INCREMENT PRIMARY KEY, product_id VARCHAR(100) NOT NULL UNIQUE,
        kind ENUM('consumable','subscription','web') NOT NULL, credits INT NOT NULL, title VARCHAR(120) NOT NULL DEFAULT '',
        price_tzs INT NOT NULL DEFAULT 0, badge VARCHAR(32) NOT NULL DEFAULT '', active TINYINT NOT NULL DEFAULT 1, sort INT NOT NULL DEFAULT 0) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS purchases (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, product_id VARCHAR(100) NOT NULL, kind VARCHAR(16) NOT NULL,
        uniq_key VARCHAR(190) NOT NULL UNIQUE, order_id VARCHAR(120) NOT NULL DEFAULT '', credits INT NOT NULL,
        created_at DATETIME NOT NULL, INDEX(user_id)) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS subs (
        token_hash CHAR(64) PRIMARY KEY, user_id INT NOT NULL, product_id VARCHAR(100) NOT NULL,
        expiry DATETIME NULL, state VARCHAR(48) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL, INDEX(user_id)) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ad_rewards (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, transaction_id VARCHAR(120) NOT NULL UNIQUE,
        credits INT NOT NULL, created_at DATETIME NOT NULL, INDEX(user_id, created_at)) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mm_orders (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, ref VARCHAR(40) NOT NULL UNIQUE, gateway_order_id VARCHAR(120) NOT NULL DEFAULT '',
        phone VARCHAR(20) NOT NULL, amount INT NOT NULL, credits INT NOT NULL,
        status ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending', raw TEXT NULL,
        created_at DATETIME NOT NULL, paid_at DATETIME NULL, INDEX(gateway_order_id), INDEX(user_id)) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS reports (
        id INT AUTO_INCREMENT PRIMARY KEY, job_id BIGINT NOT NULL, user_id INT NOT NULL, reason VARCHAR(500) NOT NULL,
        status ENUM('open','closed') NOT NULL DEFAULT 'open', created_at DATETIME NOT NULL) $E");
    $pdo->exec("CREATE TABLE IF NOT EXISTS attempts (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, INDEX(k, created_at)) $E");

    if ($from < 1) seed_defaults($pdo);
    $pdo->prepare("REPLACE INTO settings (k,v) VALUES ('schema_version',?)")->execute([(string)SCHEMA_VERSION]);
}

function seed_defaults(PDO $pdo): void {
    $defaults = [
        'signup_credits' => '25',
        'ad_reward_credits' => '5',
        'ad_daily_limit' => '5',
        'admob_rewarded_android' => 'ca-app-pub-3940256099942544/5224354917', // Google TEST unit — replace before release
        'min_app_version' => '1.0.0',
        'maintenance' => '',
        'blocked_words' => 'nude,naked,nsfw,porn,porno,sex,sexual,xxx,erotic,hentai,topless,undress,gore,beheading,child abuse,uchi,ngono',
        'store_videos' => '0',
        'max_jobs_running' => '3',
        'max_signups_per_device' => '2',
        'auto_translate' => '1',
        'support_whatsapp' => '255612710364',
    ];
    $st = $pdo->prepare("INSERT IGNORE INTO settings (k,v) VALUES (?,?)");
    foreach ($defaults as $k => $v) $st->execute([$k, $v]);

    $models = [
        // code, name, mode, endpoint, template, durations, aspects, credits/sec, pro_only, active, badge, description, sort
        ['kling25_t2v', 'Kling 2.5 Turbo', 't2v', 'fal-ai/kling-video/v2.5-turbo/pro/text-to-video',
            '{"prompt":"{prompt}","negative_prompt":"{negative}","duration":"{duration}","aspect_ratio":"{aspect}"}',
            '["5","10"]', '["16:9","9:16","1:1"]', 10, 0, 1, 'POPULAR', 'Cinematic motion, great all-rounder', 1],
        ['wan26_t2v', 'Wan 2.6', 't2v', 'wan/v2.6/text-to-video',
            '{"prompt":"{prompt}","negative_prompt":"{negative}","duration":"{duration}","aspect_ratio":"{aspect}","resolution":"720p"}',
            '["5","10","15"]', '["16:9","9:16","1:1","4:3","3:4"]', 12, 0, 1, 'LONG', 'Up to 15 s, multi-shot storytelling', 2],
        ['h3turbo_t2v', 'MiniMax H3 Max Turbo', 't2v', 'minimax/h3-max-turbo/text-to-video',
            '{"prompt":"{prompt}"}', '["6"]', '[]', 8, 0, 0, 'FAST', 'Check the input schema on fal.ai, then activate', 3],
        ['kling25_i2v', 'Kling 2.5 Turbo', 'i2v', 'fal-ai/kling-video/v2.5-turbo/pro/image-to-video',
            '{"prompt":"{prompt}","image_url":"{image_url}","negative_prompt":"{negative}","duration":"{duration}"}',
            '["5","10"]', '[]', 10, 0, 1, 'POPULAR', 'Bring any photo to life', 10],
        ['kling3_i2v', 'Kling 3.0 Pro + Audio', 'i2v', 'fal-ai/kling-video/v3/pro/image-to-video',
            '{"prompt":"{prompt}","start_image_url":"{image_url}","negative_prompt":"{negative}","duration":"{duration}","generate_audio":true}',
            '["5","10","15"]', '[]', 20, 1, 1, 'PRO', 'Top quality with native sound', 11],
    ];
    $st = $pdo->prepare("INSERT IGNORE INTO models (code,name,mode,endpoint,input_template,durations,aspects,credits_per_sec,pro_only,active,badge,description,sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
    foreach ($models as $m) $st->execute($m);

    $products = [
        ['vidzora_credits_100', 'consumable', 100, 'Starter', 0, '', 1],
        ['vidzora_credits_550', 'consumable', 550, 'Creator', 0, 'BEST VALUE', 2],
        ['vidzora_credits_1200', 'consumable', 1200, 'Studio', 0, '', 3],
        ['vidzora_credits_3000', 'consumable', 3000, 'Agency', 0, '', 4],
        ['vidzora_pro_monthly', 'subscription', 1500, 'VIDZORA PRO', 0, 'PRO', 5],
        ['web_tzs_5000', 'web', 200, 'Kifurushi Kidogo', 5000, '', 10],
        ['web_tzs_12000', 'web', 550, 'Kifurushi cha Kati', 12000, 'BORA', 11],
        ['web_tzs_25000', 'web', 1200, 'Kifurushi Kikubwa', 25000, '', 12],
    ];
    $st = $pdo->prepare("INSERT IGNORE INTO products (product_id,kind,credits,title,price_tzs,badge,sort) VALUES (?,?,?,?,?,?,?)");
    foreach ($products as $p) $st->execute($p);
}

function setting(string $k, string $def = ''): string {
    static $cache = null;
    if ($cache === null) { $cache = []; foreach (q("SELECT k,v FROM settings")->fetchAll() as $r) $cache[$r['k']] = $r['v']; }
    return array_key_exists($k, $cache) ? (string)$cache[$k] : $def;
}
function setting_set(string $k, string $v): void { q("REPLACE INTO settings (k,v) VALUES (?,?)", [$k, $v]); }

// ------------------------------ rate limiting -------------------------------
function rate_limit(string $key, int $max, int $windowSec): void {
    q("DELETE FROM attempts WHERE created_at < ?", [gmdate('Y-m-d H:i:s', time() - 86400)]);
    $n = (int)val("SELECT COUNT(*) FROM attempts WHERE k=? AND created_at > ?", [$key, gmdate('Y-m-d H:i:s', time() - $windowSec)]);
    if ($n >= $max) fail('Too many attempts. Please wait a few minutes.', 429, 'rate_limited');
    q("INSERT INTO attempts (k,created_at) VALUES (?,?)", [$key, now()]);
}

// ---------------------------------- auth ------------------------------------
function bearer(): string {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!$h && function_exists('getallheaders')) { foreach (getallheaders() as $k => $v) if (strtolower($k) === 'authorization') $h = $v; }
    if (preg_match('/Bearer\s+([a-f0-9]{64})/i', $h, $m)) return strtolower($m[1]);
    $t = in_str('token', 80);
    return preg_match('/^[a-f0-9]{64}$/', $t) ? $t : '';
}
function issue_token(int $uid, string $device = ''): string {
    $t = rand_token();
    q("INSERT INTO sessions (user_id, token_hash, device, created_at, last_used) VALUES (?,?,?,?,?)", [$uid, hash('sha256', $t), mb_substr($device, 0, 190), now(), now()]);
    // keep at most 5 sessions per user
    $ids = q("SELECT id FROM sessions WHERE user_id=? ORDER BY id DESC LIMIT 100 OFFSET 5", [$uid])->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) q("DELETE FROM sessions WHERE id IN (" . implode(',', array_map('intval', $ids)) . ")");
    return $t;
}
function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    $t = bearer();
    $u = null;
    if ($t) {
        $u = row("SELECT u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token_hash=?", [hash('sha256', $t)]);
        if ($u) {
            if ((int)$u['is_banned'] === 1) fail('This account has been suspended. Contact support.', 403, 'banned');
            q("UPDATE sessions SET last_used=? WHERE token_hash=?", [now(), hash('sha256', $t)]);
            if (!$u['last_seen'] || strtotime($u['last_seen']) < time() - 300) q("UPDATE users SET last_seen=? WHERE id=?", [now(), $u['id']]);
        }
    }
    return $u;
}
function require_user(): array { $u = current_user(); if (!$u) fail('Please log in again.', 401, 'auth'); return $u; }
function is_pro(array $u): bool { return !empty($u['pro_until']) && strtotime($u['pro_until']) > time(); }
function account_ref(int $uid): string { return substr(hash_hmac('sha256', 'uid:' . $uid, ACCOUNT_SALT), 0, 40); }
function user_public(array $u): array {
    $u = row("SELECT * FROM users WHERE id=?", [$u['id']]);
    $adsToday = (int)val("SELECT COUNT(*) FROM ad_rewards WHERE user_id=? AND created_at >= ?", [$u['id'], gmdate('Y-m-d 00:00:00')]);
    return [
        'id' => (int)$u['id'], 'email' => $u['email'], 'name' => $u['name'], 'lang' => $u['lang'],
        'credits' => (int)$u['credits'], 'is_pro' => is_pro($u), 'pro_until' => $u['pro_until'],
        'account_ref' => account_ref((int)$u['id']), 'ads_today' => $adsToday,
        'created_at' => $u['created_at'],
    ];
}

// --------------------------------- credits ----------------------------------
/** Add (or remove, with negative delta) credits atomically. Returns new balance, or null if insufficient. */
function credit_change(int $uid, int $delta, string $reason, string $ref = '', bool $inTx = false): ?int {
    $pdo = db();
    $own = !$inTx && !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        if ($delta < 0) {
            $st = $pdo->prepare("UPDATE users SET credits = credits + ? WHERE id=? AND credits >= ?");
            $st->execute([$delta, $uid, -$delta]);
            if ($st->rowCount() === 0) { if ($own) $pdo->rollBack(); return null; }
        } else {
            $pdo->prepare("UPDATE users SET credits = credits + ? WHERE id=?")->execute([$delta, $uid]);
        }
        $bal = (int)val("SELECT credits FROM users WHERE id=?", [$uid]);
        q("INSERT INTO ledger (user_id, delta, balance_after, reason, ref, created_at) VALUES (?,?,?,?,?,?)", [$uid, $delta, $bal, $reason, mb_substr($ref, 0, 190), now()]);
        if ($own) $pdo->commit();
        return $bal;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ------------------------------ prompt tools --------------------------------
function style_presets(): array {
    return [
        'none' => '',
        'cinematic' => 'cinematic film look, dramatic lighting, shallow depth of field, smooth camera movement, 35mm',
        'realistic' => 'photorealistic, natural lighting, highly detailed, real-world physics',
        'anime' => 'anime style, vibrant colors, clean line art, expressive characters, studio-quality animation',
        'cartoon3d' => '3D animated cartoon style, soft lighting, playful characters, Pixar-like rendering quality',
        'fantasy' => 'epic fantasy, magical atmosphere, glowing particles, majestic scenery',
        'cyberpunk' => 'neon cyberpunk city, rain reflections, purple and cyan neon lights, futuristic',
        'vintage' => 'vintage 1970s film, warm grain, retro color grading',
        'documentary' => 'documentary footage, handheld camera, natural sound feel, authentic',
        'drone' => 'aerial drone shot, sweeping cinematic flyover, golden hour',
    ];
}
function prompt_blocked(string $text): ?string {
    $t = mb_strtolower($text);
    foreach (array_filter(array_map('trim', explode(',', setting('blocked_words')))) as $w) {
        $w = mb_strtolower($w);
        if (preg_match('/(^|[^\p{L}])' . preg_quote($w, '/') . '($|[^\p{L}])/u', $t)) return $w;
    }
    return null;
}
/** Translate any language to English and lightly enhance for video models (optional; needs OPENROUTER_KEY). */
function enhance_prompt(string $prompt, bool $creative): ?string {
    if (!OPENROUTER_KEY) return null;
    $sys = $creative
        ? "You write prompts for AI video generators. Rewrite the user's idea as ONE vivid English video prompt (max 90 words): subject, action, setting, camera movement, lighting, mood. Translate from any language. Keep the user's intent. Never add sexual, violent or hateful content. Output only the prompt."
        : "Translate the user's text to natural English for an AI video generator. If it is already English, return it unchanged. Output only the text.";
    [$code, , $j] = http_req('POST', 'https://openrouter.ai/api/v1/chat/completions', [
        'Authorization: Bearer ' . OPENROUTER_KEY, 'Content-Type: application/json',
        'HTTP-Referer: ' . BASE_URL, 'X-Title: ' . APP_NAME,
    ], json_encode(['model' => OPENROUTER_MODEL, 'temperature' => $creative ? 0.8 : 0.1, 'max_tokens' => 300,
        'messages' => [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $prompt]]]), 30);
    $out = $j['choices'][0]['message']['content'] ?? '';
    $out = trim(trim((string)$out), "\"' \n");
    return ($code === 200 && $out !== '') ? mb_substr($out, 0, 1500) : null;
}
function looks_english(string $s): bool {
    $letters = preg_match_all('/\p{L}/u', $s);
    if ($letters === 0) return true;
    $ascii = preg_match_all('/[A-Za-z]/', $s);
    if ($ascii / $letters < 0.9) return false;
    // common Swahili / French / Spanish / Portuguese markers
    return !preg_match('/\b(na|ya|wa|kwa|katika|mtu|watu|anaye|ana|kwenye|le|la|les|des|est|el|los|las|una|que|com|uma|não)\b/iu', $s);
}

// ---------------------------------- fal.ai ----------------------------------
function fal_headers(): array { return ['Authorization: Key ' . FAL_KEY, 'Content-Type: application/json', 'Accept: application/json']; }
function build_input(string $template, array $vars): array {
    $tpl = json_decode($template, true);
    if (!is_array($tpl)) throw new RuntimeException('Model input template is not valid JSON');
    $out = [];
    foreach ($tpl as $k => $v) {
        if (is_string($v) && preg_match('/^\{(\w+)\}$/', $v, $m)) {
            $key = $m[1];
            if ($key === 'duration_int') { $out[$k] = (int)($vars['duration'] ?? 5); continue; }
            $val = (string)($vars[$key] ?? '');
            if ($val === '') continue;              // drop empty optional fields so the model default is used
            $out[$k] = $val;
        } elseif (is_string($v)) {
            $out[$k] = preg_replace_callback('/\{(\w+)\}/', fn($m) => (string)($vars[$m[1]] ?? ''), $v);
        } else {
            $out[$k] = $v;
        }
    }
    return $out;
}
function fal_submit(array $model, array $input, string $jobUid): array {
    if (!FAL_KEY) throw new RuntimeException('AI engine not configured');
    $url = FAL_QUEUE . '/' . $model['endpoint'];
    if (stripos(BASE_URL, 'https://') === 0) {
        $hook = BASE_URL . '/api.php?action=fal_webhook&job=' . $jobUid . '&k=' . urlencode(WEBHOOK_SECRET);
        $url .= '?fal_webhook=' . urlencode($hook);
    }
    [$code, $body, $j] = http_req('POST', $url, fal_headers(), json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 40);
    if ($code < 200 || $code >= 300 || empty($j['request_id'])) {
        $detail = is_array($j) ? json_encode($j['detail'] ?? $j) : substr($body, 0, 300);
        throw new RuntimeException("Engine rejected the request ($code): " . mb_substr((string)$detail, 0, 300));
    }
    return $j;
}
function fal_error_text($j, string $body): string {
    if (is_array($j)) {
        $d = $j['detail'] ?? $j['error'] ?? $j;
        if (is_array($d)) { $first = $d[0] ?? $d; $d = is_array($first) ? ($first['msg'] ?? json_encode($first)) : $first; }
        return mb_substr((string)$d, 0, 400);
    }
    return mb_substr($body, 0, 400);
}
function extract_video_url($res): string {
    if (!is_array($res)) return '';
    if (!empty($res['video']['url'])) return $res['video']['url'];
    if (!empty($res['videos'][0]['url'])) return $res['videos'][0]['url'];
    if (!empty($res['video_url']) && is_string($res['video_url'])) return $res['video_url'];
    $found = '';
    array_walk_recursive($res, function ($v, $k) use (&$found) {
        if (!$found && is_string($v) && preg_match('~^https?://\S+\.(mp4|webm|mov)(\?\S*)?$~i', $v)) $found = $v;
    });
    return $found;
}
function job_fail(array $job, string $error): array {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $fresh = row("SELECT * FROM jobs WHERE id=? FOR UPDATE", [$job['id']]);
        if ($fresh && in_array($fresh['status'], ['queued', 'processing'], true)) {
            q("UPDATE jobs SET status='failed', error=?, updated_at=? WHERE id=?", [mb_substr($error, 0, 500), now(), $job['id']]);
            if (!(int)$fresh['refunded'] && (int)$fresh['cost'] > 0) {
                credit_change((int)$fresh['user_id'], (int)$fresh['cost'], 'refund', $fresh['uid'], true);
                q("UPDATE jobs SET refunded=1 WHERE id=?", [$job['id']]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return row("SELECT * FROM jobs WHERE id=?", [$job['id']]);
}
function job_complete(array $job, string $videoUrl): array {
    $local = '';
    if (setting('store_videos') === '1') {
        if (!is_dir(VIDEO_DIR)) @mkdir(VIDEO_DIR, 0755, true);
        $name = $job['uid'] . '.mp4';
        $fp = @fopen(VIDEO_DIR . '/' . $name, 'wb');
        if ($fp) {
            $ch = curl_init($videoUrl);
            curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_TIMEOUT => 180, CURLOPT_FOLLOWLOCATION => true]);
            $ok = curl_exec($ch) && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
            curl_close($ch); fclose($fp);
            if ($ok && filesize(VIDEO_DIR . '/' . $name) > 1000) $local = $name; else @unlink(VIDEO_DIR . '/' . $name);
        }
    }
    q("UPDATE jobs SET status='completed', video_url=?, local_file=?, error='', updated_at=? WHERE id=? AND status IN ('queued','processing')", [$videoUrl, $local, now(), $job['id']]);
    return row("SELECT * FROM jobs WHERE id=?", [$job['id']]);
}
/** Ask fal for the latest state of a job (throttled), finishing or failing it as needed. */
function job_refresh(array $job, bool $force = false): array {
    if (!in_array($job['status'], ['queued', 'processing'], true)) return $job;
    if (!$force && $job['checked_at'] && time() - strtotime($job['checked_at']) < 4) return $job;
    q("UPDATE jobs SET checked_at=? WHERE id=?", [now(), $job['id']]);
    if (!$job['status_url']) return job_fail($job, 'Job was not submitted');

    [$code, $body, $st] = http_req('GET', $job['status_url'], fal_headers(), null, 20);
    if ($code === 200 && is_array($st) && isset($st['status'])) {
        if ($st['status'] === 'COMPLETED') {
            if (!empty($st['error'])) return job_fail($job, fal_error_text($st, $body));
            [$c2, $b2, $res] = http_req('GET', $job['response_url'], fal_headers(), null, 30);
            if ($c2 === 200) {
                $url = extract_video_url($res);
                return $url ? job_complete($job, $url) : job_fail($job, 'The engine returned no video.');
            }
            if ($c2 >= 400 && $c2 < 500 && $c2 !== 429) return job_fail($job, 'Generation failed: ' . fal_error_text($res, $b2));
            if ($c2 >= 500) return job_fail($job, 'Generation failed on the engine: ' . fal_error_text($res, $b2));
        } elseif ($st['status'] === 'IN_PROGRESS' && $job['status'] !== 'processing') {
            q("UPDATE jobs SET status='processing', updated_at=? WHERE id=?", [now(), $job['id']]);
            $job['status'] = 'processing';
        }
    } elseif ($code === 404 || ($code >= 400 && $code < 500 && $code !== 429 && $code !== 405)) {
        return job_fail($job, 'Generation failed: ' . fal_error_text($st, $body));
    }
    if (time() - strtotime($job['created_at']) > JOB_TIMEOUT_MIN * 60) {
        if (!empty($job['fal_request_id'])) {
            $cancel = preg_replace('~/status$~', '/cancel', $job['status_url']);
            http_req('PUT', $cancel, fal_headers(), '', 10);
        }
        return job_fail($job, 'Timed out. Your credits were refunded.');
    }
    return row("SELECT * FROM jobs WHERE id=?", [$job['id']]);
}
function job_public(array $j): array {
    $video = $j['local_file'] ? BASE_URL . '/videos/' . $j['local_file'] : $j['video_url'];
    return [
        'id' => $j['uid'], 'model' => $j['model_code'], 'mode' => $j['mode'], 'prompt' => $j['prompt'],
        'style' => $j['style'], 'aspect' => $j['aspect'], 'duration' => $j['duration'], 'cost' => (int)$j['cost'],
        'status' => $j['status'], 'video_url' => $j['status'] === 'completed' ? $video : '',
        'image_url' => $j['image_file'] ? BASE_URL . '/uploads/' . $j['image_file'] : '',
        'error' => $j['status'] === 'failed' ? $j['error'] : '', 'refunded' => (bool)$j['refunded'],
        'created_at' => $j['created_at'], 'updated_at' => $j['updated_at'],
    ];
}
function model_public(array $m): array {
    return [
        'code' => $m['code'], 'name' => $m['name'], 'mode' => $m['mode'],
        'durations' => json_decode($m['durations'], true) ?: ['5'], 'aspects' => json_decode($m['aspects'], true) ?: [],
        'credits_per_sec' => (int)$m['credits_per_sec'], 'pro_only' => (bool)$m['pro_only'],
        'badge' => $m['badge'], 'description' => $m['description'],
    ];
}

// ------------------------------- Google Play --------------------------------
function google_access_token(): string {
    $tok = setting('g_token'); $exp = (int)setting('g_token_exp', '0');
    if ($tok && $exp > time() + 120) return $tok;
    if (!is_file(GOOGLE_SA_FILE)) throw new RuntimeException('Play service account file missing');
    $sa = json_decode((string)file_get_contents(GOOGLE_SA_FILE), true);
    if (empty($sa['client_email']) || empty($sa['private_key'])) throw new RuntimeException('Play service account file invalid');
    $now = time();
    $head = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claim = b64url(json_encode([
        'iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/androidpublisher',
        'aud' => $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
    ]));
    $sig = '';
    if (!openssl_sign("$head.$claim", $sig, $sa['private_key'], OPENSSL_ALGO_SHA256)) throw new RuntimeException('Could not sign Google JWT');
    $jwt = "$head.$claim." . b64url($sig);
    [$code, $body, $j] = http_req('POST', $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]), 20);
    if ($code !== 200 || empty($j['access_token'])) throw new RuntimeException('Google auth failed: ' . substr($body, 0, 200));
    setting_set('g_token', $j['access_token']);
    setting_set('g_token_exp', (string)($now + (int)($j['expires_in'] ?? 3600)));
    return $j['access_token'];
}
function play_api(string $method, string $path, $body = null): array {
    $url = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/' . rawurlencode(PLAY_PACKAGE) . '/' . $path;
    return http_req($method, $url, ['Authorization: Bearer ' . google_access_token(), 'Content-Type: application/json'], $body, 25);
}
function verify_play_consumable(array $u, array $prod, string $token): array {
    [$code, $body, $r] = play_api('GET', 'purchases/products/' . rawurlencode($prod['product_id']) . '/tokens/' . rawurlencode($token));
    if ($code !== 200 || !is_array($r)) fail('Google could not confirm this purchase. Try again shortly.', 400, 'play_unverified');
    $state = (int)($r['purchaseState'] ?? 1);
    if ($state === 2) fail('Payment is still pending. Credits will be added once Google confirms it.', 400, 'play_pending');
    if ($state !== 0) fail('This purchase was cancelled or refunded.', 400, 'play_cancelled');
    $acct = $r['obfuscatedExternalAccountId'] ?? '';
    if ($acct && !hash_equals(account_ref((int)$u['id']), $acct)) fail('This purchase belongs to another account.', 403, 'play_wrong_account');

    $uniq = 'p:' . hash('sha256', $token);
    $existing = row("SELECT * FROM purchases WHERE uniq_key=?", [$uniq]);
    if ($existing) {
        if ((int)$existing['user_id'] !== (int)$u['id']) fail('This purchase was already used by another account.', 403, 'play_reused');
        return ['credited' => 0, 'already' => true];
    }
    $pdo = db(); $pdo->beginTransaction();
    try {
        q("INSERT INTO purchases (user_id, product_id, kind, uniq_key, order_id, credits, created_at) VALUES (?,?,?,?,?,?,?)",
            [$u['id'], $prod['product_id'], 'consumable', $uniq, (string)($r['orderId'] ?? ''), (int)$prod['credits'], now()]);
        credit_change((int)$u['id'], (int)$prod['credits'], 'play_purchase', (string)($r['orderId'] ?? $prod['product_id']), true);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000') return ['credited' => 0, 'already' => true];
        throw $e;
    }
    if ((int)($r['acknowledgementState'] ?? 1) === 0 && (int)($r['consumptionState'] ?? 0) === 0) {
        play_api('POST', 'purchases/products/' . rawurlencode($prod['product_id']) . '/tokens/' . rawurlencode($token) . ':acknowledge', '{}');
    }
    return ['credited' => (int)$prod['credits'], 'already' => false];
}
function verify_play_subscription(array $u, array $prod, string $token): array {
    [$code, $body, $r] = play_api('GET', 'purchases/subscriptionsv2/tokens/' . rawurlencode($token));
    if ($code !== 200 || !is_array($r)) fail('Google could not confirm this subscription. Try again shortly.', 400, 'play_unverified');
    $th = hash('sha256', $token);
    $owner = row("SELECT user_id FROM subs WHERE token_hash=?", [$th]);
    if ($owner && (int)$owner['user_id'] !== (int)$u['id']) fail('This subscription belongs to another account.', 403, 'play_wrong_account');
    $acct = $r['externalAccountIdentifiers']['obfuscatedExternalAccountId'] ?? '';
    if ($acct && !hash_equals(account_ref((int)$u['id']), $acct)) fail('This subscription belongs to another account.', 403, 'play_wrong_account');

    $state = (string)($r['subscriptionState'] ?? '');
    $line = null;
    foreach (($r['lineItems'] ?? []) as $li) { if (($li['productId'] ?? '') === $prod['product_id']) { $line = $li; break; } }
    if (!$line) $line = $r['lineItems'][0] ?? [];
    $expiry = !empty($line['expiryTime']) ? strtotime($line['expiryTime']) : 0;
    q("REPLACE INTO subs (token_hash, user_id, product_id, expiry, state, updated_at) VALUES (?,?,?,?,?,?)",
        [$th, $u['id'], $prod['product_id'], $expiry ? gmdate('Y-m-d H:i:s', $expiry) : null, $state, now()]);

    $active = in_array($state, ['SUBSCRIPTION_STATE_ACTIVE', 'SUBSCRIPTION_STATE_IN_GRACE_PERIOD'], true) && $expiry > time();
    $credited = 0;
    if ($active) {
        q("UPDATE users SET pro_until = GREATEST(COALESCE(pro_until,'2000-01-01'), ?) WHERE id=?", [gmdate('Y-m-d H:i:s', $expiry), $u['id']]);
        $orderId = (string)($line['latestSuccessfulOrderId'] ?? $r['latestOrderId'] ?? ('exp' . $expiry . ':' . substr($th, 0, 16)));
        $pdo = db(); $pdo->beginTransaction();
        try {
            q("INSERT INTO purchases (user_id, product_id, kind, uniq_key, order_id, credits, created_at) VALUES (?,?,?,?,?,?,?)",
                [$u['id'], $prod['product_id'], 'subscription', 's:' . $orderId, $orderId, (int)$prod['credits'], now()]);
            credit_change((int)$u['id'], (int)$prod['credits'], 'subscription', $orderId, true);
            $pdo->commit();
            $credited = (int)$prod['credits'];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e->getCode() !== '23000') throw $e;            // duplicate = this billing period was already credited
        }
        if (($r['acknowledgementState'] ?? '') === 'ACKNOWLEDGEMENT_STATE_PENDING') {
            play_api('POST', 'purchases/subscriptions/' . rawurlencode($prod['product_id']) . '/tokens/' . rawurlencode($token) . ':acknowledge', '{}');
        }
    }
    return ['credited' => $credited, 'active' => $active, 'state' => $state, 'expiry' => $expiry ? gmdate('c', $expiry) : null];
}

// ------------------------------ AdMob SSV -----------------------------------
function admob_ssv(): void {
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    parse_str($qs, $p);
    if (empty($p['signature']) || empty($p['key_id'])) { http_response_code(200); echo 'ok'; exit; } // AdMob console URL check
    $pos = strpos($qs, '&signature=');
    if ($pos === false) { http_response_code(400); echo 'bad'; exit; }
    $message = substr($qs, 0, $pos);
    $sig = b64url_dec((string)$p['signature']);
    $keysJson = setting('admob_keys'); $keysAt = (int)setting('admob_keys_at', '0');
    if (!$keysJson || $keysAt < time() - 86400) {
        [$c, $b] = http_req('GET', 'https://www.gstatic.com/admob/reward/verifier-keys.json', [], null, 15);
        if ($c === 200) { $keysJson = $b; setting_set('admob_keys', $b); setting_set('admob_keys_at', (string)time()); }
    }
    $pem = '';
    foreach ((json_decode($keysJson, true)['keys'] ?? []) as $k) { if ((string)$k['keyId'] === (string)$p['key_id']) $pem = $k['pem']; }
    if (!$pem || openssl_verify($message, $sig, $pem, OPENSSL_ALGO_SHA256) !== 1) { http_response_code(403); echo 'invalid signature'; exit; }

    $uid = (int)($p['user_id'] ?? 0);
    $tx = (string)($p['transaction_id'] ?? '');
    $u = $uid ? row("SELECT * FROM users WHERE id=?", [$uid]) : null;
    if (!$u || !$tx) { http_response_code(200); echo 'ignored'; exit; }
    $today = (int)val("SELECT COUNT(*) FROM ad_rewards WHERE user_id=? AND created_at >= ?", [$uid, gmdate('Y-m-d 00:00:00')]);
    $credits = (int)setting('ad_reward_credits', '5');
    if ($today >= (int)setting('ad_daily_limit', '5')) $credits = 0;
    try {
        $pdo = db(); $pdo->beginTransaction();
        q("INSERT INTO ad_rewards (user_id, transaction_id, credits, created_at) VALUES (?,?,?,?)", [$uid, mb_substr($tx, 0, 120), $credits, now()]);
        if ($credits > 0) credit_change($uid, $credits, 'ad_reward', $tx, true);
        $pdo->commit();
    } catch (PDOException $e) { if (db()->inTransaction()) db()->rollBack(); }
    http_response_code(200); echo 'ok'; exit;
}

// ------------------------------- SonicPesa ----------------------------------
function phone_255(string $p): string {
    $d = preg_replace('/\D/', '', $p);
    if (strlen($d) === 10 && $d[0] === '0') $d = '255' . substr($d, 1);
    if (strlen($d) === 9) $d = '255' . $d;
    return (strlen($d) === 12 && strpos($d, '255') === 0) ? $d : '';
}
function sp_call(string $path, array $data): array {
    return http_req('POST', rtrim(SONICPESA_BASE, '/') . $path, [
        'X-API-KEY: ' . SONICPESA_API_KEY, 'X-SECRET-KEY: ' . SONICPESA_SECRET,
        'Accept: application/json', 'Content-Type: application/json',
    ], json_encode($data), 40);
}
function deep_find(array $a, array $keys) {
    foreach ($keys as $k) if (isset($a[$k]) && !is_array($a[$k]) && $a[$k] !== '') return $a[$k];
    foreach ($a as $v) if (is_array($v)) { $r = deep_find($v, $keys); if ($r !== null) return $r; }
    return null;
}
/** Returns 'paid' | 'failed' | 'pending' from a SonicPesa order_status response. */
function sp_state(?array $j): string {
    if (!$j) return 'pending';
    $s = deep_find($j, ['payment_status', 'order_status', 'transaction_status']);
    if ($s === null && isset($j['data']) && is_array($j['data'])) $s = $j['data']['status'] ?? null;
    $s = strtoupper((string)$s);
    if (in_array($s, ['COMPLETED', 'COMPLETE', 'SUCCESS', 'SUCCESSFUL', 'PAID', 'SETTLED', 'APPROVED'], true)) return 'paid';
    if (in_array($s, ['FAILED', 'FAIL', 'CANCELLED', 'CANCELED', 'REJECTED', 'EXPIRED', 'DECLINED'], true)) return 'failed';
    return 'pending';
}
function mm_check_order(array $o): array {
    if ($o['status'] !== 'pending' || !$o['gateway_order_id']) return $o;
    [$c, $b, $j] = sp_call('/api/v1/payment/order_status', ['order_id' => $o['gateway_order_id']]);
    $state = sp_state($j);
    if ($state === 'paid') {
        $paidAmt = deep_find($j ?? [], ['amount', 'paid_amount']);
        if ($paidAmt !== null && (float)$paidAmt + 0.5 < (float)$o['amount']) $state = 'pending';
    }
    if ($state === 'paid') {
        $pdo = db(); $pdo->beginTransaction();
        try {
            $fresh = row("SELECT * FROM mm_orders WHERE id=? FOR UPDATE", [$o['id']]);
            if ($fresh['status'] === 'pending') {
                q("UPDATE mm_orders SET status='paid', paid_at=?, raw=? WHERE id=?", [now(), mb_substr($b, 0, 4000), $o['id']]);
                credit_change((int)$o['user_id'], (int)$o['credits'], 'mobile_money', $o['ref'], true);
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    } elseif ($state === 'failed') {
        q("UPDATE mm_orders SET status='failed', raw=? WHERE id=? AND status='pending'", [mb_substr($b, 0, 4000), $o['id']]);
    }
    return row("SELECT * FROM mm_orders WHERE id=?", [$o['id']]);
}

// =============================== ROUTER ======================================
try {
    $path = trim($_SERVER['PATH_INFO'] ?? '', '/');
    if ($path === 'admob-ssv') admob_ssv();

    $page = $_GET['page'] ?? '';
    $action = $_GET['action'] ?? (input()['action'] ?? '');
    if ($page !== '') { render_page((string)$page); exit; }
    if ($action === '') { render_page('home'); exit; }

    // CORS (harmless for app; useful for web testing)
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') exit;

    $m = setting('maintenance');
    if ($m !== '' && !in_array($action, ['config', 'fal_webhook', 'mm_webhook', 'cron'], true)) fail($m, 503, 'maintenance');

    switch ($action) {

    case 'config': {
        $models = array_map('model_public', q("SELECT * FROM models WHERE active=1 ORDER BY sort, id")->fetchAll());
        $products = q("SELECT product_id, kind, credits, title, badge FROM products WHERE active=1 AND kind IN ('consumable','subscription') ORDER BY sort, id")->fetchAll();
        foreach ($products as &$p) $p['credits'] = (int)$p['credits'];
        $styles = array_keys(style_presets());
        json_out(['ok' => true,
            'models' => $models, 'products' => $products, 'styles' => $styles,
            'ad_reward_credits' => (int)setting('ad_reward_credits', '5'), 'ad_daily_limit' => (int)setting('ad_daily_limit', '5'),
            'admob_rewarded_android' => setting('admob_rewarded_android'),
            'min_app_version' => setting('min_app_version', '1.0.0'),
            'prompt_assist' => OPENROUTER_KEY !== '',
            'privacy_url' => BASE_URL . '/api.php?page=privacy', 'terms_url' => BASE_URL . '/api.php?page=terms',
            'delete_url' => BASE_URL . '/api.php?page=delete-account',
            'support_email' => SUPPORT_EMAIL, 'support_whatsapp' => setting('support_whatsapp'),
        ]);
    }

    case 'register': {
        rate_limit('reg:' . client_ip(), 8, 3600);
        $email = strtolower(in_str('email', 190));
        $pass = (string)(input()['password'] ?? '');
        $name = in_str('name', 120);
        $lang = preg_replace('/[^a-z_]/i', '', in_str('lang', 8)) ?: 'en';
        $device = in_str('device_id', 128);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address.', 400, 'bad_email');
        if (strlen($pass) < 6) fail('Password must be at least 6 characters.', 400, 'weak_password');
        if (row("SELECT id FROM users WHERE email=?", [$email])) fail('This email is already registered. Please log in.', 409, 'email_taken');
        $bonus = (int)setting('signup_credits', '25');
        if ($device !== '' && (int)val("SELECT COUNT(*) FROM users WHERE device_id=?", [$device]) >= (int)setting('max_signups_per_device', '2')) $bonus = 0;
        q("INSERT INTO users (email, name, pass_hash, lang, credits, signup_ip, device_id, created_at, last_seen) VALUES (?,?,?,?,0,?,?,?,?)",
            [$email, $name ?: explode('@', $email)[0], password_hash($pass, PASSWORD_DEFAULT), $lang, client_ip(), $device, now(), now()]);
        $uid = (int)db()->lastInsertId();
        if ($bonus > 0) credit_change($uid, $bonus, 'signup_bonus');
        $u = row("SELECT * FROM users WHERE id=?", [$uid]);
        json_out(['ok' => true, 'token' => issue_token($uid, in_str('device', 190)), 'user' => user_public($u)]);
    }

    case 'login': {
        rate_limit('login:' . client_ip(), 15, 900);
        $email = strtolower(in_str('email', 190));
        $u = row("SELECT * FROM users WHERE email=?", [$email]);
        if (!$u || !password_verify((string)(input()['password'] ?? ''), $u['pass_hash'])) fail('Wrong email or password.', 401, 'bad_login');
        if ((int)$u['is_banned']) fail('This account has been suspended. Contact support.', 403, 'banned');
        json_out(['ok' => true, 'token' => issue_token((int)$u['id'], in_str('device', 190)), 'user' => user_public($u)]);
    }

    case 'forgot_password': {
        rate_limit('forgot:' . client_ip(), 5, 3600);
        $email = strtolower(in_str('email', 190));
        $u = row("SELECT * FROM users WHERE email=?", [$email]);
        if ($u) {
            $code = (string)random_int(100000, 999999);
            q("UPDATE users SET reset_hash=?, reset_expires=? WHERE id=?", [hash('sha256', $code . $u['id']), gmdate('Y-m-d H:i:s', time() + 1800), $u['id']]);
            $body = "Your " . APP_NAME . " password reset code is: $code\n\nIt expires in 30 minutes. If you did not ask for this, ignore this email.\n\n— " . APP_NAME;
            @mail($email, APP_NAME . ' password reset code', $body, "From: " . APP_NAME . " <" . MAIL_FROM . ">\r\nContent-Type: text/plain; charset=UTF-8");
        }
        json_out(['ok' => true]); // same answer whether or not the email exists
    }

    case 'reset_password': {
        rate_limit('reset:' . client_ip(), 10, 3600);
        $u = row("SELECT * FROM users WHERE email=?", [strtolower(in_str('email', 190))]);
        $code = in_str('code', 10); $pass = (string)(input()['password'] ?? '');
        if (!$u || !$u['reset_hash'] || strtotime((string)$u['reset_expires']) < time() || !hash_equals($u['reset_hash'], hash('sha256', $code . $u['id']))) fail('The code is wrong or expired.', 400, 'bad_code');
        if (strlen($pass) < 6) fail('Password must be at least 6 characters.', 400, 'weak_password');
        q("UPDATE users SET pass_hash=?, reset_hash=NULL, reset_expires=NULL WHERE id=?", [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
        q("DELETE FROM sessions WHERE user_id=?", [$u['id']]);
        json_out(['ok' => true, 'token' => issue_token((int)$u['id']), 'user' => user_public($u)]);
    }

    case 'me': {
        $u = require_user();
        json_out(['ok' => true, 'user' => user_public($u)]);
    }

    case 'update_profile': {
        $u = require_user();
        $name = in_str('name', 120); $lang = preg_replace('/[^a-z_]/i', '', in_str('lang', 8));
        if ($name !== '') q("UPDATE users SET name=? WHERE id=?", [$name, $u['id']]);
        if ($lang !== '') q("UPDATE users SET lang=? WHERE id=?", [$lang, $u['id']]);
        json_out(['ok' => true, 'user' => user_public($u)]);
    }

    case 'change_password': {
        $u = require_user();
        if (!password_verify((string)(input()['old_password'] ?? ''), $u['pass_hash'])) fail('Current password is wrong.', 400, 'bad_password');
        $new = (string)(input()['new_password'] ?? '');
        if (strlen($new) < 6) fail('Password must be at least 6 characters.', 400, 'weak_password');
        q("UPDATE users SET pass_hash=? WHERE id=?", [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
        q("DELETE FROM sessions WHERE user_id=? AND token_hash<>?", [$u['id'], hash('sha256', bearer())]);
        json_out(['ok' => true]);
    }

    case 'logout': {
        $t = bearer();
        if ($t) q("DELETE FROM sessions WHERE token_hash=?", [hash('sha256', $t)]);
        json_out(['ok' => true]);
    }

    case 'delete_account': {
        $u = require_user();
        if (!password_verify((string)(input()['password'] ?? ''), $u['pass_hash'])) fail('Password is wrong.', 400, 'bad_password');
        delete_user((int)$u['id']);
        json_out(['ok' => true]);
    }

    case 'upload_image': {
        $u = require_user();
        rate_limit('upl:' . $u['id'], 60, 3600);
        $f = $_FILES['image'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('Image upload failed.', 400, 'upload_failed');
        if ($f['size'] > MAX_UPLOAD_BYTES) fail('Image is too large (max 10 MB).', 400, 'too_large');
        $info = @getimagesize($f['tmp_name']);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) fail('Use a JPG, PNG or WEBP image.', 400, 'bad_type');
        if ($info[0] < 300 || $info[1] < 300) fail('Image is too small (min 300×300).', 400, 'too_small');
        $dir = UPLOAD_DIR . '/' . gmdate('Ym');
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (!is_file(UPLOAD_DIR . '/.htaccess')) @file_put_contents(UPLOAD_DIR . '/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|php[0-9])$\">\nRequire all denied\n</FilesMatch>\n");
        $name = gmdate('Ym') . '/' . rand_token(12) . '.jpg';
        $saved = false;
        if (function_exists('imagecreatefromstring')) {        // re-encode: strips metadata and anything hidden in the file
            $img = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
            if ($img) {
                $w = imagesx($img); $hgt = imagesy($img); $max = 2048;
                if ($w > $max || $hgt > $max) {
                    $r = min($max / $w, $max / $hgt);
                    $dst = imagecreatetruecolor((int)($w * $r), (int)($hgt * $r));
                    imagecopyresampled($dst, $img, 0, 0, 0, 0, (int)($w * $r), (int)($hgt * $r), $w, $hgt);
                    imagedestroy($img); $img = $dst;
                }
                $saved = imagejpeg($img, UPLOAD_DIR . '/' . $name, 90);
                imagedestroy($img);
            }
        }
        if (!$saved) {
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2]];
            $name = preg_replace('/\.jpg$/', '.' . $ext, $name);
            if (!move_uploaded_file($f['tmp_name'], UPLOAD_DIR . '/' . $name)) fail('Could not save image.', 500, 'save_failed');
        }
        json_out(['ok' => true, 'file' => $name, 'url' => BASE_URL . '/uploads/' . $name]);
    }

    case 'enhance_prompt': {
        $u = require_user();
        rate_limit('enh:' . $u['id'], 30, 3600);
        $p = in_str('prompt', 1500);
        if ($p === '') fail('Write an idea first.', 400, 'empty_prompt');
        if ($w = prompt_blocked($p)) fail('This prompt is not allowed by our content rules.', 400, 'blocked');
        $out = enhance_prompt($p, true);
        if (!$out) fail('Prompt assistant is not available right now.', 503, 'assist_unavailable');
        if (prompt_blocked($out)) fail('This prompt is not allowed by our content rules.', 400, 'blocked');
        json_out(['ok' => true, 'prompt' => $out]);
    }

    case 'generate': {
        $u = require_user();
        rate_limit('gen:' . $u['id'], 40, 3600);
        $model = row("SELECT * FROM models WHERE code=? AND active=1", [in_str('model', 48)]);
        if (!$model) fail('This AI model is not available.', 400, 'bad_model');
        if ((int)$model['pro_only'] && !is_pro($u)) fail('This model is for PRO members.', 403, 'pro_required');

        $prompt = in_str('prompt', 1500);
        $negative = in_str('negative', 400);
        $styleKey = in_str('style', 32) ?: 'none';
        $styles = style_presets();
        if (!isset($styles[$styleKey])) $styleKey = 'none';
        if (mb_strlen($prompt) < 3) fail('Describe your video (at least a few words).', 400, 'empty_prompt');
        if (prompt_blocked($prompt . ' ' . $negative)) fail('This prompt is not allowed by our content rules.', 400, 'blocked');

        $durations = json_decode($model['durations'], true) ?: ['5'];
        $duration = in_str('duration', 4) ?: (string)$durations[0];
        if (!in_array($duration, array_map('strval', $durations), true)) $duration = (string)$durations[0];
        $aspects = json_decode($model['aspects'], true) ?: [];
        $aspect = in_str('aspect', 8);
        if ($aspects && !in_array($aspect, $aspects, true)) $aspect = $aspects[0];
        if (!$aspects) $aspect = '';

        $imageFile = '';
        if ($model['mode'] === 'i2v') {
            $imageFile = in_str('image', 190);
            if (!preg_match('~^\d{6}/[a-f0-9]{24}\.(jpg|png|webp)$~', $imageFile) || !is_file(UPLOAD_DIR . '/' . $imageFile)) fail('Choose a photo first.', 400, 'no_image');
        }

        $running = (int)val("SELECT COUNT(*) FROM jobs WHERE user_id=? AND status IN ('queued','processing')", [$u['id']]);
        $maxRun = (int)setting('max_jobs_running', '3') + (is_pro($u) ? 2 : 0);
        if ($running >= $maxRun) fail("You already have $running videos generating. Wait for one to finish.", 429, 'too_many_running');

        $cost = (int)$model['credits_per_sec'] * max(1, (int)$duration);

        // Build final English prompt (translate if needed) + style
        $final = $prompt;
        if (setting('auto_translate') === '1' && !looks_english($prompt)) { $tr = enhance_prompt($prompt, false); if ($tr) $final = $tr; }
        if (prompt_blocked($final)) fail('This prompt is not allowed by our content rules.', 400, 'blocked');
        if ($styles[$styleKey] !== '') $final .= '. ' . $styles[$styleKey];

        $uid = 'v' . rand_token(10);
        $pdo = db(); $pdo->beginTransaction();
        try {
            if (credit_change((int)$u['id'], -$cost, 'generate', $uid, true) === null) {
                $pdo->rollBack();
                fail("Not enough credits. This video needs $cost credits.", 402, 'no_credits');
            }
            q("INSERT INTO jobs (uid, user_id, model_code, mode, prompt, final_prompt, negative, style, image_file, aspect, duration, cost, status, created_at, updated_at)
               VALUES (?,?,?,?,?,?,?,?,?,?,?,?, 'queued', ?, ?)",
                [$uid, $u['id'], $model['code'], $model['mode'], $prompt, $final, $negative, $styleKey, $imageFile, $aspect, $duration, $cost, now(), now()]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        $job = row("SELECT * FROM jobs WHERE uid=?", [$uid]);

        try {
            $input = build_input($model['input_template'], [
                'prompt' => $final, 'negative' => $negative, 'duration' => $duration, 'aspect' => $aspect,
                'image_url' => $imageFile ? BASE_URL . '/uploads/' . $imageFile : '',
            ]);
            $sub = fal_submit($model, $input, $uid);
            q("UPDATE jobs SET fal_request_id=?, status_url=?, response_url=?, updated_at=? WHERE id=?",
                [(string)$sub['request_id'], (string)($sub['status_url'] ?? ''), (string)($sub['response_url'] ?? ''), now(), $job['id']]);
            $job = row("SELECT * FROM jobs WHERE id=?", [$job['id']]);
        } catch (Throwable $e) {
            error_log('VIDZORA submit: ' . $e->getMessage());
            $job = job_fail($job, 'Could not start generation. Your credits were refunded.');
        }
        json_out(['ok' => true, 'job' => job_public($job), 'credits' => (int)val("SELECT credits FROM users WHERE id=?", [$u['id']])]);
    }

    case 'job': {
        $u = require_user();
        $job = row("SELECT * FROM jobs WHERE uid=? AND user_id=?", [in_str('id', 24), $u['id']]);
        if (!$job) fail('Video not found.', 404, 'not_found');
        $job = job_refresh($job);
        json_out(['ok' => true, 'job' => job_public($job), 'credits' => (int)val("SELECT credits FROM users WHERE id=?", [$u['id']])]);
    }

    case 'jobs': {
        $u = require_user();
        $before = (int)(input()['before'] ?? 0);
        $rows = $before > 0
            ? q("SELECT * FROM jobs WHERE user_id=? AND hidden=0 AND id < ? ORDER BY id DESC LIMIT 30", [$u['id'], $before])->fetchAll()
            : q("SELECT * FROM jobs WHERE user_id=? AND hidden=0 ORDER BY id DESC LIMIT 30", [$u['id']])->fetchAll();
        $n = 0;
        foreach ($rows as &$r) { if (in_array($r['status'], ['queued', 'processing'], true) && $n++ < 3) $r = job_refresh($r); }
        $out = array_map('job_public', $rows);
        $last = $rows ? (int)end($rows)['id'] : 0;
        json_out(['ok' => true, 'jobs' => $out, 'next' => count($rows) === 30 ? $last : 0,
            'credits' => (int)val("SELECT credits FROM users WHERE id=?", [$u['id']])]);
    }

    case 'delete_job': {
        $u = require_user();
        $job = row("SELECT * FROM jobs WHERE uid=? AND user_id=?", [in_str('id', 24), $u['id']]);
        if (!$job) fail('Video not found.', 404, 'not_found');
        if ($job['local_file']) @unlink(VIDEO_DIR . '/' . $job['local_file']);
        q("UPDATE jobs SET hidden=1 WHERE id=?", [$job['id']]);
        json_out(['ok' => true]);
    }

    case 'report': {
        $u = require_user();
        $job = row("SELECT * FROM jobs WHERE uid=?", [in_str('id', 24)]);
        if (!$job) fail('Video not found.', 404, 'not_found');
        q("INSERT INTO reports (job_id, user_id, reason, created_at) VALUES (?,?,?,?)", [$job['id'], $u['id'], in_str('reason', 500) ?: 'unspecified', now()]);
        json_out(['ok' => true]);
    }

    case 'ledger': {
        $u = require_user();
        $rows = q("SELECT delta, balance_after, reason, ref, created_at FROM ledger WHERE user_id=? ORDER BY id DESC LIMIT 100", [$u['id']])->fetchAll();
        foreach ($rows as &$r) { $r['delta'] = (int)$r['delta']; $r['balance_after'] = (int)$r['balance_after']; }
        json_out(['ok' => true, 'items' => $rows]);
    }

    case 'play_verify': {
        $u = require_user();
        rate_limit('play:' . $u['id'], 40, 3600);
        $prod = row("SELECT * FROM products WHERE product_id=? AND kind IN ('consumable','subscription')", [in_str('product_id', 100)]);
        $token = in_str('purchase_token', 4000);
        if (!$prod || $token === '') fail('Unknown product.', 400, 'bad_product');
        try {
            $res = $prod['kind'] === 'subscription' ? verify_play_subscription($u, $prod, $token) : verify_play_consumable($u, $prod, $token);
        } catch (RuntimeException $e) {
            error_log('VIDZORA play: ' . $e->getMessage());
            fail('Purchase check is temporarily unavailable. Your purchase is safe — it will be added automatically when you reopen the app.', 503, 'play_unavailable');
        }
        json_out(['ok' => true, 'result' => $res, 'user' => user_public($u)]);
    }

    case 'fal_webhook': {
        if (!hash_equals(WEBHOOK_SECRET, (string)($_GET['k'] ?? ''))) fail('forbidden', 403);
        $job = row("SELECT * FROM jobs WHERE uid=?", [(string)($_GET['job'] ?? '')]);
        $payload = json_decode(file_get_contents('php://input') ?: '', true);
        if ($job && (!is_array($payload) || ($payload['request_id'] ?? '') === $job['fal_request_id'])) {
            job_refresh($job, true);   // never trust the payload: re-read the result from fal
        }
        json_out(['ok' => true]);
    }

    case 'cron': {   // optional: call every 5 min → https://.../api.php?action=cron&k=WEBHOOK_SECRET
        if (!hash_equals(WEBHOOK_SECRET, (string)($_GET['k'] ?? ''))) fail('forbidden', 403);
        $n = 0;
        foreach (q("SELECT * FROM jobs WHERE status IN ('queued','processing') ORDER BY id LIMIT 50")->fetchAll() as $j) { job_refresh($j, true); $n++; }
        foreach (q("SELECT * FROM mm_orders WHERE status='pending' AND created_at > ? LIMIT 30", [gmdate('Y-m-d H:i:s', time() - 86400)])->fetchAll() as $o) mm_check_order($o);
        q("UPDATE mm_orders SET status='failed' WHERE status='pending' AND created_at < ?", [gmdate('Y-m-d H:i:s', time() - 86400)]);
        json_out(['ok' => true, 'refreshed' => $n]);
    }

    case 'mm_webhook': {
        $raw = file_get_contents('php://input') ?: '';
        $j = json_decode($raw, true);
        if (!is_array($j)) $j = $_POST;
        $oid = (string)(deep_find($j, ['order_id', 'orderId']) ?? '');
        if ($oid !== '') { $o = row("SELECT * FROM mm_orders WHERE gateway_order_id=?", [$oid]); if ($o) mm_check_order($o); } // verified against SonicPesa, never trusted
        json_out(['ok' => true]);
    }

    case 'mm_check': {   // used by the web top-up page (session login)
        web_session();
        $wu = $_SESSION['web_uid'] ?? 0;
        $o = row("SELECT * FROM mm_orders WHERE ref=? AND user_id=?", [in_str('ref', 40), $wu]);
        if (!$o) fail('Order not found', 404);
        $o = mm_check_order($o);
        json_out(['ok' => true, 'status' => $o['status'], 'credits' => (int)val("SELECT credits FROM users WHERE id=?", [$wu])]);
    }

    default:
        fail('Unknown action', 404, 'unknown_action');
    }
} catch (PDOException $e) {
    error_log('VIDZORA DB: ' . $e->getMessage());
    if (($_GET['page'] ?? '') !== '') { echo 'Database error. Check DB settings in api.php.'; exit; }
    fail('Server database error. Please try again.', 500, 'server_error');
} catch (Throwable $e) {
    error_log('VIDZORA: ' . $e->getMessage() . ' @' . $e->getLine());
    if (($_GET['page'] ?? '') !== '') { echo 'Server error.'; exit; }
    fail('Server error. Please try again.', 500, 'server_error');
}

function delete_user(int $uid): void {
    foreach (q("SELECT image_file, local_file FROM jobs WHERE user_id=?", [$uid])->fetchAll() as $j) {
        if ($j['image_file']) @unlink(UPLOAD_DIR . '/' . $j['image_file']);
        if ($j['local_file']) @unlink(VIDEO_DIR . '/' . $j['local_file']);
    }
    foreach (['jobs', 'sessions', 'ledger', 'ad_rewards', 'reports', 'subs'] as $t) q("DELETE FROM $t WHERE user_id=?", [$uid]);
    q("UPDATE purchases SET user_id=0 WHERE user_id=?", [$uid]);   // keep anti-reuse records, unlinked from the person
    q("UPDATE mm_orders SET user_id=0, phone='deleted' WHERE user_id=?", [$uid]);
    q("DELETE FROM users WHERE id=?", [$uid]);
}

// ============================== WEB PAGES ====================================
function web_session(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
        session_name('VIDZORA_SID');
        session_start();
    }
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = rand_token(16);
}
function csrf_ok(): bool { return isset($_POST['csrf']) && hash_equals($_SESSION['csrf'] ?? '', (string)$_POST['csrf']); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'; }

function page_head(string $title): void {
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . h($title) . ' — ' . APP_NAME . '</title><style>
    :root{--bg:#07060d;--card:#12101f;--line:#262238;--text:#eeeaf8;--mute:#9a93b5;--a:#8b5cf6;--b:#22d3ee;--ok:#22c55e;--bad:#ef4444}
    *{box-sizing:border-box}body{margin:0;font:15px/1.55 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--text)}
    a{color:var(--b)}.wrap{max-width:1100px;margin:0 auto;padding:24px}.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:20px;margin:14px 0}
    .brand{font-weight:800;letter-spacing:.5px;background:linear-gradient(90deg,var(--a),var(--b));-webkit-background-clip:text;color:transparent}
    input,select,textarea{width:100%;padding:11px 12px;border-radius:10px;border:1px solid var(--line);background:#0c0a16;color:var(--text);font:inherit;margin:4px 0 12px}
    textarea{min-height:90px}.btn{display:inline-block;border:0;border-radius:10px;padding:10px 18px;font-weight:700;cursor:pointer;color:#fff;background:linear-gradient(90deg,var(--a),#6d28d9);text-decoration:none}
    .btn.s{padding:6px 12px;font-size:13px}.btn.g{background:#2a2540}.btn.r{background:var(--bad)}
    table{width:100%;border-collapse:collapse;font-size:14px}th,td{padding:9px 8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}th{color:var(--mute);font-weight:600}
    .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}.stat b{font-size:26px;display:block}.mute{color:var(--mute)}
    .tag{display:inline-block;padding:2px 8px;border-radius:99px;font-size:12px;background:#2a2540}.tag.ok{background:#14532d}.tag.bad{background:#7f1d1d}.tag.w{background:#713f12}
    nav a{margin-right:14px;text-decoration:none;color:var(--mute);font-weight:600}nav a.on{color:var(--text)}.msg{padding:10px 14px;border-radius:10px;background:#1e1b4b;margin:10px 0}
    .pk{display:flex;gap:12px;flex-wrap:wrap}.pk label{flex:1;min-width:150px;border:1px solid var(--line);border-radius:14px;padding:14px;cursor:pointer}.pk input{width:auto;margin:0 6px 0 0}
    </style></head><body><div class="wrap">';
}
function page_foot(): void { echo '<p class="mute" style="margin-top:40px">© ' . gmdate('Y') . ' ' . APP_NAME . ' · SKY TANZANIA TECHNOLOGY</p></div></body></html>'; }

function render_page(string $page): void {
    header('Content-Type: text/html; charset=utf-8');
    switch ($page) {
        case 'privacy': page_privacy(); return;
        case 'terms': page_terms(); return;
        case 'delete-account': page_delete_account(); return;
        case 'topup': page_topup(); return;
        case 'admin': page_admin(); return;
        default:
            page_head('AI Video Studio');
            echo '<div class="card" style="text-align:center;padding:60px 20px"><h1 class="brand" style="font-size:42px;margin:0">' . APP_NAME . '</h1>
            <p style="font-size:19px">Turn text and photos into stunning AI videos — in your language.</p>
            <p class="mute">Get the app on Google Play.</p>
            <p><a href="?page=privacy">Privacy Policy</a> · <a href="?page=terms">Terms</a> · <a href="?page=delete-account">Delete account</a></p></div>';
            page_foot();
    }
}

function page_privacy(): void {
    page_head('Privacy Policy');
    $d = gmdate('F j, Y');
    echo '<div class="card"><h1>Privacy Policy</h1><p class="mute">Last updated: ' . $d . '</p>
    <p>' . APP_NAME . ' ("we") is operated by SKY TANZANIA TECHNOLOGY, Tanzania. This policy explains what we collect when you use our app and website.</p>
    <h3>What we collect</h3><ul>
    <li><b>Account data:</b> email address, display name, password (stored only as a secure hash), language choice.</li>
    <li><b>Content you create:</b> text prompts, photos you upload for image-to-video, and the videos generated for you.</li>
    <li><b>Purchases:</b> Google Play purchase tokens and order IDs to deliver credits and subscriptions. We never see your card details. Mobile money top-ups store your phone number and payment reference.</li>
    <li><b>Technical data:</b> IP address, device identifier for fraud prevention, and basic usage logs.</li>
    <li><b>Ads:</b> the app shows optional rewarded ads from Google AdMob, which may use your advertising ID as described in Google\'s policy (https://policies.google.com/technologies/ads). In the EEA/UK you are asked for consent.</li></ul>
    <h3>How we use it</h3><p>To run your account, generate videos, deliver purchased credits, prevent fraud and abuse, enforce our content rules, and support you.</p>
    <h3>Who processes it</h3><p>Prompts and uploaded photos are sent to our AI video provider (fal.ai and the model makers it hosts) only to create your video. Payments are processed by Google Play or by our mobile money provider. Optional prompt translation uses OpenRouter. We do not sell your personal data.</p>
    <h3>Retention and deletion</h3><p>Data is kept while your account exists. You can delete a video in the app at any time, and you can delete your whole account in the app (Profile → Delete account) or on <a href="?page=delete-account">this page</a>. Deletion removes your account, prompts, uploads and videos; we keep minimal anonymised purchase records required for accounting and fraud prevention.</p>
    <h3>Children</h3><p>The app is not directed at children under 13 and we do not knowingly collect their data.</p>
    <h3>Contact</h3><p>' . h(SUPPORT_EMAIL) . ' · ' . h(SUPPORT_PHONE) . '</p></div>';
    page_foot();
}

function page_terms(): void {
    page_head('Terms of Use');
    echo '<div class="card"><h1>Terms of Use</h1>
    <p>By using ' . APP_NAME . ' you agree to these terms.</p>
    <h3>Content rules</h3><p>You must not create or upload content that is sexual or nude; involves minors in any harmful or sexualised way; depicts real people without their consent or in a deceptive, defamatory or harassing way; promotes violence, terrorism, hate or self-harm; infringes copyright or trademarks; or is intended to mislead (for example fake news or impersonation). We may block prompts, remove videos and suspend accounts that break these rules. You can report any video from inside the app.</p>
    <h3>AI output</h3><p>Videos are generated automatically and may be inaccurate or unexpected. You are responsible for how you use and share them. Subject to these terms you may use videos you create, including commercially.</p>
    <h3>Credits and subscriptions</h3><p>Credits are a virtual currency used only inside ' . APP_NAME . ', have no cash value and are not transferable. Credits for failed generations are refunded automatically. Subscriptions renew automatically through Google Play until cancelled in Google Play.</p>
    <h3>Liability</h3><p>The service is provided "as is". To the extent permitted by law we are not liable for indirect losses.</p>
    <h3>Contact</h3><p>' . h(SUPPORT_EMAIL) . '</p></div>';
    page_foot();
}

function page_delete_account(): void {
    web_session();
    page_head('Delete account');
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok()) {
        rate_limit('webdel:' . client_ip(), 10, 3600);
        $u = row("SELECT * FROM users WHERE email=?", [strtolower(trim((string)($_POST['email'] ?? '')))]);
        if ($u && password_verify((string)($_POST['password'] ?? ''), $u['pass_hash']) && !empty($_POST['confirm'])) {
            delete_user((int)$u['id']);
            $msg = 'Your account and all its data have been deleted.';
        } else $msg = 'Wrong email or password, or the confirmation box was not ticked.';
    }
    echo '<div class="card" style="max-width:520px"><h1>Delete your ' . APP_NAME . ' account</h1>';
    if ($msg) echo '<div class="msg">' . h($msg) . '</div>';
    echo '<p class="mute">This permanently deletes your account, prompts, uploaded photos, generated videos and remaining credits. Active Google Play subscriptions must be cancelled separately in Google Play.</p>
    <form method="post">' . csrf_field() . '<label>Email</label><input name="email" type="email" required><label>Password</label><input name="password" type="password" required>
    <label><input type="checkbox" name="confirm" value="1" style="width:auto"> I understand this cannot be undone</label><br><br>
    <button class="btn r">Delete my account</button></form></div>';
    page_foot();
}

// ----------------------------- mobile money top-up ---------------------------
function page_topup(): void {
    web_session();
    $sw = ($_GET['lang'] ?? ($_SESSION['lang'] ?? 'sw')) === 'sw';
    $_SESSION['lang'] = $sw ? 'sw' : 'en';
    $T = fn($s, $e) => $sw ? $s : $e;
    page_head($T('Ongeza Credits', 'Top up credits'));
    echo '<p style="text-align:right"><a href="?page=topup&lang=sw">Kiswahili</a> · <a href="?page=topup&lang=en">English</a></p>';
    echo '<h1 class="brand">' . APP_NAME . '</h1>';
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok()) {
        if (($_POST['do'] ?? '') === 'login') {
            rate_limit('weblogin:' . client_ip(), 15, 900);
            $u = row("SELECT * FROM users WHERE email=?", [strtolower(trim((string)($_POST['email'] ?? '')))]);
            if ($u && !(int)$u['is_banned'] && password_verify((string)($_POST['password'] ?? ''), $u['pass_hash'])) { session_regenerate_id(true); $_SESSION['web_uid'] = (int)$u['id']; }
            else $msg = $T('Barua pepe au nenosiri si sahihi.', 'Wrong email or password.');
        } elseif (($_POST['do'] ?? '') === 'logout') { $_SESSION['web_uid'] = 0; }
        elseif (($_POST['do'] ?? '') === 'pay' && !empty($_SESSION['web_uid'])) {
            rate_limit('mm:' . $_SESSION['web_uid'], 6, 3600);
            $p = row("SELECT * FROM products WHERE product_id=? AND kind='web' AND active=1", [(string)($_POST['pack'] ?? '')]);
            $phone = phone_255((string)($_POST['phone'] ?? ''));
            if (!$p) $msg = $T('Chagua kifurushi.', 'Choose a package.');
            elseif (!$phone) $msg = $T('Namba ya simu si sahihi. Mfano: 0712345678', 'Invalid phone number. Example: 0712345678');
            elseif (!SONICPESA_API_KEY) $msg = $T('Malipo ya simu bado hayajawashwa.', 'Mobile money is not enabled yet.');
            else {
                $u = row("SELECT * FROM users WHERE id=?", [$_SESSION['web_uid']]);
                $ref = 'VZ' . strtoupper(rand_token(6));
                [$c, $b, $j] = sp_call('/api/v1/payment/create_order', [
                    'buyer_email' => $u['email'], 'buyer_name' => $u['name'] ?: 'Vidzora user', 'buyer_phone' => $phone,
                    'amount' => (int)$p['price_tzs'], 'currency' => 'TZS',
                ]);
                $oid = is_array($j) ? (string)(deep_find($j, ['order_id', 'orderId', 'reference']) ?? '') : '';
                $okResp = is_array($j) && $oid !== '' && $c >= 200 && $c < 300;
                q("INSERT INTO mm_orders (user_id, ref, gateway_order_id, phone, amount, credits, status, raw, created_at) VALUES (?,?,?,?,?,?,?,?,?)",
                    [$u['id'], $ref, $oid, $phone, (int)$p['price_tzs'], (int)$p['credits'], $okResp ? 'pending' : 'failed', mb_substr($b, 0, 4000), now()]);
                if ($okResp) $_SESSION['last_ref'] = $ref;
                else {
                    $err = strtolower((string)(is_array($j) ? (deep_find($j, ['message', 'error']) ?? '') : ''));
                    $msg = strpos($err, 'balance') !== false ? $T('Salio halitoshi kwenye simu yako.', 'Insufficient balance on your phone.')
                        : $T('Imeshindikana kuanzisha malipo. Jaribu tena.', 'Could not start the payment. Try again.');
                }
            }
        }
    }
    if ($msg) echo '<div class="msg">' . h($msg) . '</div>';
    $wu = !empty($_SESSION['web_uid']) ? row("SELECT * FROM users WHERE id=?", [$_SESSION['web_uid']]) : null;
    if (!$wu) {
        echo '<div class="card" style="max-width:460px"><h2>' . $T('Ingia kwenye akaunti yako ya VIDZORA', 'Log in to your VIDZORA account') . '</h2>
        <p class="mute">' . $T('Tumia barua pepe na nenosiri ulilotumia kwenye app.', 'Use the same email and password as in the app.') . '</p>
        <form method="post">' . csrf_field() . '<input type="hidden" name="do" value="login"><input name="email" type="email" placeholder="Email" required><input name="password" type="password" placeholder="' . $T('Nenosiri', 'Password') . '" required><button class="btn">' . $T('Ingia', 'Log in') . '</button></form></div>';
        page_foot(); return;
    }
    echo '<div class="card"><form method="post" style="float:right">' . csrf_field() . '<input type="hidden" name="do" value="logout"><button class="btn g s">' . $T('Toka', 'Log out') . '</button></form>
    <b>' . h($wu['email']) . '</b><br><span class="mute">' . $T('Credits ulizonazo', 'Your credits') . ':</span> <b id="bal">' . (int)$wu['credits'] . '</b></div>';
    if (!empty($_SESSION['last_ref'])) {
        $ref = h($_SESSION['last_ref']);
        echo '<div class="card" id="waiting"><h3>📱 ' . $T('Angalia simu yako na uweke PIN kuthibitisha malipo.', 'Check your phone and enter your PIN to confirm.') . '</h3>
        <p class="mute" id="st">' . $T('Tunasubiri uthibitisho…', 'Waiting for confirmation…') . '</p></div>
        <script>(function(){var n=0,t=setInterval(function(){n++;fetch("?action=mm_check&ref=' . $ref . '",{credentials:"same-origin"}).then(r=>r.json()).then(function(j){
        if(j.status==="paid"){clearInterval(t);document.getElementById("st").innerHTML="✅ ' . $T('Malipo yamepokelewa! Credits zimeongezwa.', 'Payment received! Credits added.') . '";document.getElementById("bal").textContent=j.credits;}
        else if(j.status==="failed"){clearInterval(t);document.getElementById("st").textContent="❌ ' . $T('Malipo hayakukamilika.', 'Payment was not completed.') . '";}
        if(n>60)clearInterval(t);}).catch(function(){})},5000)})();</script>';
        unset($_SESSION['last_ref']);
    }
    $packs = q("SELECT * FROM products WHERE kind='web' AND active=1 ORDER BY sort, id")->fetchAll();
    echo '<div class="card"><h2>' . $T('Chagua kifurushi', 'Choose a package') . '</h2><form method="post">' . csrf_field() . '<input type="hidden" name="do" value="pay"><div class="pk">';
    foreach ($packs as $i => $p) {
        echo '<label><input type="radio" name="pack" value="' . h($p['product_id']) . '"' . ($i === 0 ? ' checked' : '') . '><b>' . h($p['title']) . '</b> ' . ($p['badge'] ? '<span class="tag ok">' . h($p['badge']) . '</span>' : '') .
            '<br><span style="font-size:22px;font-weight:800">' . number_format((int)$p['credits']) . '</span> credits<br><span class="mute">TZS ' . number_format((int)$p['price_tzs']) . '</span></label>';
    }
    echo '</div><br><label>' . $T('Namba ya simu (M-Pesa, Airtel Money, Mixx by Yas, HaloPesa)', 'Phone number (M-Pesa, Airtel Money, Mixx by Yas, HaloPesa)') . '</label>
    <input name="phone" inputmode="tel" placeholder="07XXXXXXXX" required><button class="btn">' . $T('LIPIA SASA', 'PAY NOW') . '</button></form></div>';
    page_foot();
}

// ---------------------------------- admin -----------------------------------
function page_admin(): void {
    web_session();
    if (($_GET['logout'] ?? '') === '1') { $_SESSION['admin'] = false; }
    if (empty($_SESSION['admin'])) {
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok()) {
            rate_limit('admin:' . client_ip(), 8, 900);
            if (hash_equals(ADMIN_USER, (string)($_POST['u'] ?? '')) && hash_equals(ADMIN_PASSWORD, (string)($_POST['p'] ?? '')) && ADMIN_PASSWORD !== 'CHANGE_ME_STRONG_PASSWORD') {
                session_regenerate_id(true); $_SESSION['admin'] = true; header('Location: ?page=admin'); exit;
            }
            $err = ADMIN_PASSWORD === 'CHANGE_ME_STRONG_PASSWORD' ? 'Set ADMIN_PASSWORD in api.php first.' : 'Wrong login.';
        }
        page_head('Admin');
        echo '<div class="card" style="max-width:420px;margin:80px auto"><h2 class="brand">' . APP_NAME . ' Admin</h2>' . ($err ? '<div class="msg">' . h($err) . '</div>' : '') .
            '<form method="post">' . csrf_field() . '<input name="u" placeholder="Username"><input name="p" type="password" placeholder="Password"><button class="btn">Log in</button></form></div>';
        page_foot(); return;
    }
    $tab = $_GET['tab'] ?? 'dash';
    $flash = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) { $flash = 'Session expired, try again.'; }
        else $flash = admin_post((string)($_POST['op'] ?? ''));
    }
    page_head('Admin');
    $tabs = ['dash' => 'Dashboard', 'users' => 'Users', 'jobs' => 'Videos', 'reports' => 'Reports', 'models' => 'AI Models', 'products' => 'Products', 'payments' => 'Payments', 'settings' => 'Settings'];
    echo '<h2 class="brand" style="margin:0 0 10px">' . APP_NAME . ' · Admin</h2><nav>';
    foreach ($tabs as $k => $v) echo '<a href="?page=admin&tab=' . $k . '" class="' . ($tab === $k ? 'on' : '') . '">' . $v . '</a>';
    echo '<a href="?page=admin&logout=1">Log out</a></nav>';
    if ($flash) echo '<div class="msg">' . h($flash) . '</div>';
    $F = csrf_field();

    switch ($tab) {
    case 'users':
        $s = trim((string)($_GET['s'] ?? ''));
        $rows = $s !== '' ? q("SELECT * FROM users WHERE email LIKE ? OR name LIKE ? OR id=? ORDER BY id DESC LIMIT 100", ["%$s%", "%$s%", (int)$s])->fetchAll()
                          : q("SELECT * FROM users ORDER BY id DESC LIMIT 100")->fetchAll();
        echo '<div class="card"><form><input type="hidden" name="page" value="admin"><input type="hidden" name="tab" value="users"><input name="s" value="' . h($s) . '" placeholder="Search email, name or id"></form>
        <table><tr><th>ID</th><th>User</th><th>Credits</th><th>PRO until</th><th>Joined</th><th>Actions</th></tr>';
        foreach ($rows as $u) {
            echo '<tr><td>' . $u['id'] . '</td><td>' . h($u['email']) . '<br><span class="mute">' . h($u['name']) . ' · ' . h($u['lang']) . '</span>' . ((int)$u['is_banned'] ? ' <span class="tag bad">BANNED</span>' : '') . '</td>
            <td><b>' . (int)$u['credits'] . '</b></td><td>' . h($u['pro_until'] ?: '—') . '</td><td>' . h($u['created_at']) . '</td><td>
            <form method="post" style="display:flex;gap:6px">' . $F . '<input type="hidden" name="op" value="credit"><input type="hidden" name="uid" value="' . $u['id'] . '"><input name="delta" placeholder="+/- credits" style="width:110px;margin:0"><button class="btn s">Apply</button></form>
            <form method="post" style="margin-top:6px">' . $F . '<input type="hidden" name="op" value="ban"><input type="hidden" name="uid" value="' . $u['id'] . '"><button class="btn s ' . ((int)$u['is_banned'] ? 'g' : 'r') . '">' . ((int)$u['is_banned'] ? 'Unban' : 'Ban') . '</button></form></td></tr>';
        }
        echo '</table></div>'; break;

    case 'jobs':
        $st = $_GET['st'] ?? '';
        $rows = in_array($st, ['queued', 'processing', 'completed', 'failed'], true)
            ? q("SELECT j.*, u.email FROM jobs j LEFT JOIN users u ON u.id=j.user_id WHERE j.status=? ORDER BY j.id DESC LIMIT 100", [$st])->fetchAll()
            : q("SELECT j.*, u.email FROM jobs j LEFT JOIN users u ON u.id=j.user_id ORDER BY j.id DESC LIMIT 100")->fetchAll();
        echo '<div class="card"><p>Filter: <a href="?page=admin&tab=jobs">all</a> · <a href="?page=admin&tab=jobs&st=processing">processing</a> · <a href="?page=admin&tab=jobs&st=completed">completed</a> · <a href="?page=admin&tab=jobs&st=failed">failed</a></p>
        <table><tr><th>Video</th><th>User</th><th>Model</th><th>Prompt</th><th>Cost</th><th>Status</th><th></th></tr>';
        foreach ($rows as $j) {
            $v = $j['local_file'] ? BASE_URL . '/videos/' . $j['local_file'] : $j['video_url'];
            $tag = ['completed' => 'ok', 'failed' => 'bad'][$j['status']] ?? 'w';
            echo '<tr><td>' . h($j['uid']) . '<br><span class="mute">' . h($j['created_at']) . '</span></td><td>' . h($j['email']) . '</td><td>' . h($j['model_code']) . '<br>' . h($j['duration']) . 's ' . h($j['aspect']) . '</td>
            <td style="max-width:320px">' . h(mb_substr($j['prompt'], 0, 200)) . ($j['error'] ? '<br><span style="color:#f87171">' . h($j['error']) . '</span>' : '') . '</td><td>' . (int)$j['cost'] . ((int)$j['refunded'] ? ' <span class="tag">refunded</span>' : '') . '</td>
            <td><span class="tag ' . $tag . '">' . h($j['status']) . '</span>' . ((int)$j['hidden'] ? ' <span class="tag">hidden</span>' : '') . '</td><td>' . ($v && $j['status'] === 'completed' ? '<a href="' . h($v) . '" target="_blank">▶ View</a><br>' : '') .
            '<form method="post">' . $F . '<input type="hidden" name="op" value="hide"><input type="hidden" name="jid" value="' . $j['id'] . '"><button class="btn s g">Hide</button></form></td></tr>';
        }
        echo '</table></div>'; break;

    case 'reports':
        $rows = q("SELECT r.*, j.uid, j.prompt, j.video_url, j.local_file, j.hidden, u.email FROM reports r LEFT JOIN jobs j ON j.id=r.job_id LEFT JOIN users u ON u.id=r.user_id ORDER BY r.status='open' DESC, r.id DESC LIMIT 100")->fetchAll();
        echo '<div class="card"><p class="mute">Google Play requires you to review reports of AI-generated content.</p><table><tr><th>When</th><th>Reporter</th><th>Video</th><th>Reason</th><th>Status</th><th></th></tr>';
        foreach ($rows as $r) {
            $v = $r['local_file'] ? BASE_URL . '/videos/' . $r['local_file'] : $r['video_url'];
            echo '<tr><td>' . h($r['created_at']) . '</td><td>' . h($r['email']) . '</td><td>' . h($r['uid']) . ' ' . ($v ? '<a href="' . h($v) . '" target="_blank">▶</a>' : '') . '<br><span class="mute">' . h(mb_substr((string)$r['prompt'], 0, 120)) . '</span></td><td>' . h($r['reason']) . '</td><td>' . h($r['status']) . '</td><td>
            <form method="post">' . $F . '<input type="hidden" name="op" value="report_close"><input type="hidden" name="rid" value="' . $r['id'] . '"><input type="hidden" name="jid" value="' . (int)$r['job_id'] . '">
            <button class="btn s r" name="hide" value="1">Hide video + close</button> <button class="btn s g">Close</button></form></td></tr>';
        }
        echo '</table></div>'; break;

    case 'models':
        $rows = q("SELECT * FROM models ORDER BY sort, id")->fetchAll();
        echo '<div class="card"><p class="mute">Placeholders for the input template: {prompt} {negative} {image_url} {duration} {duration_int} {aspect}. Empty values are left out so the model default is used.
        Check each model\'s input schema on its fal.ai API page. Cost = credits/sec × seconds.</p>';
        $rows[] = ['id' => 0, 'code' => '', 'name' => '', 'mode' => 't2v', 'endpoint' => '', 'input_template' => '{"prompt":"{prompt}"}', 'durations' => '["5"]', 'aspects' => '[]', 'credits_per_sec' => 10, 'pro_only' => 0, 'active' => 1, 'badge' => '', 'description' => '', 'sort' => 50];
        foreach ($rows as $m) {
            echo '<form method="post" class="card" style="background:#0d0b18">' . $F . '<input type="hidden" name="op" value="model"><input type="hidden" name="id" value="' . $m['id'] . '">
            <b>' . ($m['id'] ? h($m['name']) : '➕ Add new model') . '</b><div class="grid">
            <div><label>Code</label><input name="code" value="' . h($m['code']) . '"></div><div><label>Name</label><input name="name" value="' . h($m['name']) . '"></div>
            <div><label>Mode</label><select name="mode"><option value="t2v"' . ($m['mode'] === 't2v' ? ' selected' : '') . '>Text → Video</option><option value="i2v"' . ($m['mode'] === 'i2v' ? ' selected' : '') . '>Image → Video</option></select></div>
            <div><label>Credits / second</label><input name="cps" value="' . (int)$m['credits_per_sec'] . '"></div><div><label>Badge</label><input name="badge" value="' . h($m['badge']) . '"></div><div><label>Sort</label><input name="sort" value="' . (int)$m['sort'] . '"></div></div>
            <label>fal endpoint id</label><input name="endpoint" value="' . h($m['endpoint']) . '"><label>Description</label><input name="description" value="' . h($m['description']) . '">
            <label>Input template (JSON)</label><textarea name="tpl">' . h($m['input_template']) . '</textarea>
            <div class="grid"><div><label>Durations (JSON)</label><input name="durations" value="' . h($m['durations']) . '"></div><div><label>Aspect ratios (JSON)</label><input name="aspects" value="' . h($m['aspects']) . '"></div></div>
            <label><input type="checkbox" name="pro_only" value="1" style="width:auto"' . ((int)$m['pro_only'] ? ' checked' : '') . '> PRO only</label> &nbsp;
            <label><input type="checkbox" name="active" value="1" style="width:auto"' . ((int)$m['active'] ? ' checked' : '') . '> Active</label><br><br><button class="btn s">Save</button></form>';
        }
        echo '</div>'; break;

    case 'products':
        $rows = q("SELECT * FROM products ORDER BY kind, sort, id")->fetchAll();
        echo '<div class="card"><p class="mute">consumable / subscription IDs must match the products you create in Google Play Console. "web" packs are sold only on the mobile money top-up page (TZS price). Subscription credits are given once per billing period.</p>';
        $rows[] = ['id' => 0, 'product_id' => '', 'kind' => 'consumable', 'credits' => 0, 'title' => '', 'price_tzs' => 0, 'badge' => '', 'active' => 1, 'sort' => 50];
        foreach ($rows as $p) {
            echo '<form method="post" class="card" style="background:#0d0b18">' . $F . '<input type="hidden" name="op" value="product"><input type="hidden" name="id" value="' . $p['id'] . '"><div class="grid">
            <div><label>Product ID</label><input name="product_id" value="' . h($p['product_id']) . '"' . ($p['id'] ? ' readonly' : ' placeholder="new product id"') . '></div>
            <div><label>Kind</label><select name="kind">' . implode('', array_map(fn($k) => '<option' . ($p['kind'] === $k ? ' selected' : '') . '>' . $k . '</option>', ['consumable', 'subscription', 'web'])) . '</select></div>
            <div><label>Credits</label><input name="credits" value="' . (int)$p['credits'] . '"></div><div><label>Title</label><input name="title" value="' . h($p['title']) . '"></div>
            <div><label>Price TZS (web only)</label><input name="price_tzs" value="' . (int)$p['price_tzs'] . '"></div><div><label>Badge</label><input name="badge" value="' . h($p['badge']) . '"></div></div>
            <label><input type="checkbox" name="active" value="1" style="width:auto"' . ((int)$p['active'] ? ' checked' : '') . '> Active</label> &nbsp; <button class="btn s">' . ($p['id'] ? 'Save' : 'Add product') . '</button></form>';
        }
        echo '</div>'; break;

    case 'payments':
        echo '<div class="card"><h3>Google Play</h3><table><tr><th>When</th><th>User</th><th>Product</th><th>Order</th><th>Credits</th></tr>';
        foreach (q("SELECT p.*, u.email FROM purchases p LEFT JOIN users u ON u.id=p.user_id ORDER BY p.id DESC LIMIT 60")->fetchAll() as $p)
            echo '<tr><td>' . h($p['created_at']) . '</td><td>' . h($p['email'] ?? 'deleted') . '</td><td>' . h($p['product_id']) . '</td><td>' . h($p['order_id']) . '</td><td>' . (int)$p['credits'] . '</td></tr>';
        echo '</table></div><div class="card"><h3>Mobile money (web)</h3><table><tr><th>When</th><th>User</th><th>Ref</th><th>Phone</th><th>TZS</th><th>Credits</th><th>Status</th></tr>';
        foreach (q("SELECT m.*, u.email FROM mm_orders m LEFT JOIN users u ON u.id=m.user_id ORDER BY m.id DESC LIMIT 60")->fetchAll() as $o) {
            $tag = ['paid' => 'ok', 'failed' => 'bad'][$o['status']] ?? 'w';
            echo '<tr><td>' . h($o['created_at']) . '</td><td>' . h($o['email'] ?? 'deleted') . '</td><td>' . h($o['ref']) . '</td><td>' . h($o['phone']) . '</td><td>' . number_format((int)$o['amount']) . '</td><td>' . (int)$o['credits'] . '</td><td><span class="tag ' . $tag . '">' . h($o['status']) . '</span>' .
                ($o['status'] === 'pending' ? '<form method="post" style="display:inline">' . $F . '<input type="hidden" name="op" value="mm_recheck"><input type="hidden" name="oid" value="' . $o['id'] . '"> <button class="btn s g">Re-check</button></form>' : '') . '</td></tr>';
        }
        echo '</table></div>'; break;

    case 'settings':
        $keys = [
            'signup_credits' => 'Free credits on sign-up', 'ad_reward_credits' => 'Credits per rewarded ad', 'ad_daily_limit' => 'Rewarded ads per user per day',
            'admob_rewarded_android' => 'AdMob rewarded ad unit ID (Android)', 'max_jobs_running' => 'Max videos generating at once (free users; PRO +2)',
            'max_signups_per_device' => 'Sign-ups per device that still get the bonus', 'min_app_version' => 'Minimum app version (forces update)',
            'auto_translate' => 'Auto-translate non-English prompts (1/0, needs OpenRouter key)', 'store_videos' => 'Copy finished videos to this server (1/0)',
            'support_whatsapp' => 'Support WhatsApp number', 'blocked_words' => 'Blocked prompt words (comma separated)', 'maintenance' => 'Maintenance message (empty = off)',
        ];
        echo '<form method="post" class="card">' . $F . '<input type="hidden" name="op" value="settings">';
        foreach ($keys as $k => $label) {
            echo '<label>' . h($label) . '</label>' . ($k === 'blocked_words' ? '<textarea name="s[' . $k . ']">' . h(setting($k)) . '</textarea>' : '<input name="s[' . $k . ']" value="' . h(setting($k)) . '">');
        }
        echo '<button class="btn">Save settings</button></form>
        <div class="card"><h3>Status</h3><ul>
        <li>fal.ai key: ' . (FAL_KEY ? '✅ set' : '❌ missing') . '</li><li>Play service account: ' . (is_file(GOOGLE_SA_FILE) ? '✅ found' : '❌ missing') . '</li>
        <li>OpenRouter (translate/enhance): ' . (OPENROUTER_KEY ? '✅ set' : '— off') . '</li><li>SonicPesa: ' . (SONICPESA_API_KEY ? '✅ set' : '— off') . '</li>
        <li>Webhook/cron secret: ' . (WEBHOOK_SECRET !== 'CHANGE_ME_LONG_RANDOM_STRING' ? '✅ set' : '❌ change it') . '</li></ul>
        <p class="mute">Cron (every 5 min): <code>' . h(BASE_URL . '/api.php?action=cron&k=' . WEBHOOK_SECRET) . '</code><br>
        AdMob SSV callback URL: <code>' . h(BASE_URL . '/api.php/admob-ssv') . '</code><br>SonicPesa webhook: <code>' . h(BASE_URL . '/api.php?action=mm_webhook') . '</code></p></div>';
        break;

    default:
        $today = gmdate('Y-m-d 00:00:00');
        $s = [
            'Users' => val("SELECT COUNT(*) FROM users"), 'New today' => val("SELECT COUNT(*) FROM users WHERE created_at>=?", [$today]),
            'PRO members' => val("SELECT COUNT(*) FROM users WHERE pro_until > UTC_TIMESTAMP()"),
            'Videos today' => val("SELECT COUNT(*) FROM jobs WHERE created_at>=?", [$today]),
            'Generating now' => val("SELECT COUNT(*) FROM jobs WHERE status IN ('queued','processing')"),
            'Failed today' => val("SELECT COUNT(*) FROM jobs WHERE status='failed' AND created_at>=?", [$today]),
            'Credits spent today' => (int)val("SELECT COALESCE(-SUM(delta),0) FROM ledger WHERE reason='generate' AND created_at>=?", [$today]) - (int)val("SELECT COALESCE(SUM(delta),0) FROM ledger WHERE reason='refund' AND created_at>=?", [$today]),
            'Play purchases today' => val("SELECT COUNT(*) FROM purchases WHERE created_at>=? AND user_id>0", [$today]),
            'Mobile money today (TZS)' => number_format((int)val("SELECT COALESCE(SUM(amount),0) FROM mm_orders WHERE status='paid' AND paid_at>=?", [$today])),
            'Open reports' => val("SELECT COUNT(*) FROM reports WHERE status='open'"),
        ];
        echo '<div class="grid" style="margin-top:14px">';
        foreach ($s as $k => $v) echo '<div class="card stat"><span class="mute">' . h($k) . '</span><b>' . h($v) . '</b></div>';
        echo '</div><div class="card"><h3>Latest videos</h3><table><tr><th>When</th><th>Model</th><th>Prompt</th><th>Status</th></tr>';
        foreach (q("SELECT * FROM jobs ORDER BY id DESC LIMIT 12")->fetchAll() as $j) echo '<tr><td>' . h($j['created_at']) . '</td><td>' . h($j['model_code']) . '</td><td>' . h(mb_substr($j['prompt'], 0, 110)) . '</td><td>' . h($j['status']) . '</td></tr>';
        echo '</table></div>';
    }
    page_foot();
}

function admin_post(string $op): string {
    switch ($op) {
        case 'credit':
            $d = (int)($_POST['delta'] ?? 0); $uid = (int)($_POST['uid'] ?? 0);
            if (!$d || !$uid) return 'Enter a number like 100 or -50.';
            if ($d < 0) { $bal = (int)val("SELECT credits FROM users WHERE id=?", [$uid]); $d = -min(-$d, $bal); if (!$d) return 'User has no credits.'; }
            credit_change($uid, $d, 'admin', 'admin panel');
            return "Credits updated ($d).";
        case 'ban':
            q("UPDATE users SET is_banned = 1 - is_banned WHERE id=?", [(int)$_POST['uid']]);
            q("DELETE FROM sessions WHERE user_id=? AND (SELECT is_banned FROM users WHERE id=?)=1", [(int)$_POST['uid'], (int)$_POST['uid']]);
            return 'User updated.';
        case 'hide':
            q("UPDATE jobs SET hidden=1 WHERE id=?", [(int)$_POST['jid']]); return 'Video hidden from the user\'s library.';
        case 'report_close':
            if (!empty($_POST['hide'])) q("UPDATE jobs SET hidden=1 WHERE id=?", [(int)$_POST['jid']]);
            q("UPDATE reports SET status='closed' WHERE id=?", [(int)$_POST['rid']]); return 'Report closed.';
        case 'model':
            $tpl = (string)($_POST['tpl'] ?? '');
            if (!is_array(json_decode($tpl, true))) return 'Input template must be valid JSON.';
            foreach (['durations', 'aspects'] as $k) if (!is_array(json_decode((string)($_POST[$k] ?? ''), true))) return "$k must be a JSON list, e.g. [\"5\",\"10\"].";
            $code = preg_replace('/[^a-z0-9_]/i', '', (string)$_POST['code']);
            if (!$code || empty($_POST['endpoint'])) return 'Code and endpoint are required.';
            $vals = [$code, trim((string)$_POST['name']), $_POST['mode'] === 'i2v' ? 'i2v' : 't2v', trim((string)$_POST['endpoint']), $tpl, (string)$_POST['durations'], (string)$_POST['aspects'],
                max(1, (int)$_POST['cps']), empty($_POST['pro_only']) ? 0 : 1, empty($_POST['active']) ? 0 : 1, trim((string)$_POST['badge']), trim((string)$_POST['description']), (int)$_POST['sort']];
            if ((int)$_POST['id']) { $vals[] = (int)$_POST['id']; q("UPDATE models SET code=?,name=?,mode=?,endpoint=?,input_template=?,durations=?,aspects=?,credits_per_sec=?,pro_only=?,active=?,badge=?,description=?,sort=? WHERE id=?", $vals); }
            else q("INSERT INTO models (code,name,mode,endpoint,input_template,durations,aspects,credits_per_sec,pro_only,active,badge,description,sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)", $vals);
            return 'Model saved.';
        case 'product':
            $kind = in_array($_POST['kind'] ?? '', ['consumable', 'subscription', 'web'], true) ? $_POST['kind'] : 'consumable';
            $vals = [$kind, max(0, (int)$_POST['credits']), trim((string)$_POST['title']), max(0, (int)$_POST['price_tzs']), trim((string)$_POST['badge']), empty($_POST['active']) ? 0 : 1];
            if ((int)$_POST['id']) { $vals[] = (int)$_POST['id']; q("UPDATE products SET kind=?,credits=?,title=?,price_tzs=?,badge=?,active=? WHERE id=?", $vals); }
            else { $pid = preg_replace('/[^a-z0-9_.]/i', '', (string)$_POST['product_id']); if (!$pid) return 'Product ID required.'; q("INSERT INTO products (kind,credits,title,price_tzs,badge,active,product_id) VALUES (?,?,?,?,?,?,?)", array_merge($vals, [$pid])); }
            return 'Product saved.';
        case 'mm_recheck':
            $o = row("SELECT * FROM mm_orders WHERE id=?", [(int)$_POST['oid']]);
            if ($o) { $o = mm_check_order($o); return 'Order is now: ' . $o['status']; }
            return 'Order not found.';
        case 'settings':
            foreach ((array)($_POST['s'] ?? []) as $k => $v) setting_set(preg_replace('/[^a-z0-9_]/', '', (string)$k), trim((string)$v));
            return 'Settings saved.';
    }
    return '';
}
