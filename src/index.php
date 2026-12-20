<?php
/**
 * LiteBase — a lightweight, PocketBase-compatible backend for shared hosting (PHP 8.0+, SQLite with JSON1).
 * https://github.com/YOUR_GITHUB_USERNAME/litebase  ·  SPDX-License-Identifier: MIT
 * Independent project, not affiliated with PocketBase. API shapes and messages follow the public PocketBase docs.
 */
declare(strict_types=1);

function lbDataDir(): string {   // hidden, unguessable data directory (defense in depth if .htaccess is ignored)
    $env = getenv('LITEBASE_DATA_DIR') ?: ($_SERVER['LITEBASE_DATA_DIR'] ?? '');   // best: a directory OUTSIDE the web root (Apache: SetEnv LITEBASE_DATA_DIR /home/user/litebase-data)
    if ($env !== '') { $env = rtrim((string)$env, '/'); if (!is_dir($env)) @mkdir($env, 0700, true); return $env; }
    $root = __DIR__;
    $a = glob($root . '/.lbdata-*', GLOB_ONLYDIR) ?: [];
    if ($a) { sort($a); return $a[0]; }
    $new = $root . '/.lbdata-' . bin2hex(random_bytes(12));
    if (is_dir($root . '/data')) return @rename($root . '/data', $new) ? $new : $root . '/data';   // migrate an existing install
    @mkdir($new, 0700);
    $a = glob($root . '/.lbdata-*', GLOB_ONLYDIR) ?: [];
    sort($a);
    if ($a && $a[0] !== $new) @rmdir($new);
    return $a[0] ?? $new;
}
define('DATA', lbDataDir());
const TRUSTED_IP_HEADER = '';   // behind Cloudflare use 'HTTP_CF_CONNECTING_IP'; otherwise keep '' (never trust spoofable headers)
const CORS_ORIGIN = '*';
const MAIL_FROM = '';                         // e.g. 'noreply@yourdomain.com' (default: noreply@<host>)
const RULES = ['list', 'view', 'create', 'update', 'delete'];
const FTYPES = ['text', 'number', 'bool', 'email', 'phone', 'url', 'date', 'json', 'select', 'relation', 'file'];
const RESERVED = ['id', 'created', 'updated', 'email', 'emailVisibility', 'passwordHash', 'tokenKey', 'verified', 'password', 'passwordConfirm', 'oldPassword'];
const DEFAULT_ADMIN_EMAIL = 'admin@litebase.local';   // seeded on first run; must be changed at first login
const DEFAULT_ADMIN_PASSWORD = 'Admin@12345';   // legacy value, only used to detect and rotate old installs
const DUMMY_HASH = '$2b$10$P2Huntrm5PaHIQ6L4.fwD.6M00K.G5Hoa7rGKf4xBF9167ue0pzCa';   // equalises login timing for unknown users
const VERSION = '1.3.0';
const MISSING = 'Missing required value.';
const E_VALIDATE = 'An error occurred while validating the submitted data.';
const E_FORM = 'An error occurred while submitting the form.';
const E_BAD = 'Something went wrong while processing your request.';
const E_FILTER = 'Something went wrong while processing your request. Invalid filter.';
const E_NOAUTH = 'The request requires valid record authorization token to be set.';
const E_MODEL = 'The authorized record model is not allowed to perform this action.';
const E_SU = 'Only superusers can perform this action.';

class ApiError extends Exception {
    public int $status;
    public array $data;
    public function __construct(int $status, string $msg, array $data = []) {
        parent::__construct($msg);
        $this->status = $status;
        $this->data = $data;
    }
}

class Captured extends Exception {
    public int $status; public $payload;
    public function __construct(int $status, $payload) { parent::__construct('captured'); $this->status = $status; $this->payload = $payload; }
}
class BatchFail extends Exception {
    public $idx; public $res;
    public function __construct($idx, $res) { parent::__construct('batch'); $this->idx = $idx; $this->res = $res; }
}

/* ================= helpers ================= */
function fail(int $s, string $m, array $d = []) { throw new ApiError($s, $m, $d); }
function out($d, int $s = 200) {
    if (!empty($GLOBALS['CAPTURE'])) throw new Captured($s, $d);
    if ($s >= 400) $GLOBALS['RESP'] = ['status' => $s, 'body' => $d];
    http_response_code($s);
    if ($s !== 204) echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}
function verr(string $f, string $code, string $msg, ?array $params = null): array {
    $e = ['code' => "validation_$code", 'message' => $msg];
    if ($params) $e['params'] = $params;
    return [$f => $e];
}
function q(string $n): string { return '"' . str_replace('"', '""', $n) . '"'; }
function now(): string { return gmdate('Y-m-d H:i:s') . '.' . sprintf('%03d', (int)(microtime(true) * 1000) % 1000) . 'Z'; }
function rid(): string { return substr(bin2hex(random_bytes(8)), 0, 15); }
function notFound() { fail(404, "The requested resource wasn't found."); }
function isMulti(array $f): bool { return in_array($f['type'] ?? '', ['select', 'relation', 'file'], true) && (int)($f['maxSelect'] ?? 1) > 1; }
function listOf($v): array {
    if ($v === null || $v === '') return [];
    if (is_array($v)) return array_values($v);
    $d = json_decode((string)$v, true);
    return is_array($d) ? array_values($d) : [(string)$v];
}
function rrmdir(string $d): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) as $x) if ($x !== '.' && $x !== '..') { is_dir("$d/$x") ? rrmdir("$d/$x") : @unlink("$d/$x"); }
    @rmdir($d);
}
function iniBytes(string $k): int {
    $v = trim((string)ini_get($k)); $n = (int)$v;
    return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
}
function bearer(): string {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return trim((string)preg_replace('/^Bearer\s+/i', '', $h));
}
function ip(): string {
    if (TRUSTED_IP_HEADER !== '' && !empty($_SERVER[TRUSTED_IP_HEADER])) {
        $v = trim(explode(',', (string)$_SERVER[TRUSTED_IP_HEADER])[0]);
        if (filter_var($v, FILTER_VALIDATE_IP)) return $v;
    }
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

/* ================= logging (file based: works even when the database is broken) ================= */
function reqId(): string { static $id = null; return $id ??= substr(bin2hex(random_bytes(6)), 0, 12); }
function logSanitize($v, int $d = 0) {
    static $secret = ['password', 'passwordconfirm', 'oldpassword', 'apiaccesskey', 'api-access-key', 'authorization', 'cookie', 'token', 'secret', 'otp', 'x-api-key', 'hash', 'passwordhash', 'tokenkey'];
    if (is_array($v)) {
        if ($d > 6) return '[max depth]';
        $o = [];
        foreach ($v as $k => $x) $o[$k] = in_array(strtolower((string)$k), $secret, true) ? '***' : logSanitize($x, $d + 1);
        return $o;
    }
    if (is_string($v) && strlen($v) > 2000) return substr($v, 0, 2000) . '…[+' . (strlen($v) - 2000) . ' bytes]';
    return $v;
}
function traceLines(array $tr, int $n = 12): array {
    $o = [];
    foreach (array_slice($tr, 0, $n) as $f) $o[] = ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? '') . '() @ ' . basename((string)($f['file'] ?? '?')) . ':' . ($f['line'] ?? 0);
    return $o;
}
function logEvent(string $level, string $type, string $msg, array $ctx = []): void {
    try {
        $dir = DATA . '/logs';
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $f = $dir . '/app-' . gmdate('Y-m-d') . '.log';
        if (is_file($f) && filesize($f) > 20 * 1048576) return;
        $row = ['t' => now(), 'rid' => reqId(), 'level' => $level, 'type' => $type, 'msg' => $msg] + $ctx;
        @file_put_contents($f, json_encode(logSanitize($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
        if (random_int(1, 100) === 1) foreach (glob($dir . '/app-*.log') ?: [] as $old) if (filemtime($old) < time() - 14 * 86400) @unlink($old);
    } catch (Throwable $e) {}
}
function reqHeaders(): array {
    $o = [];
    foreach ($_SERVER as $k => $v) if (str_starts_with((string)$k, 'HTTP_')) $o[strtolower(str_replace('_', '-', substr((string)$k, 5)))] = $v;
    foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $k => $n) if (!empty($_SERVER[$k])) $o[$n] = $_SERVER[$k];
    return $o;
}
function installLogging(float $T0, array $seg): void {
    @ini_set('display_errors', '0');
    set_error_handler(function (int $no, string $str, string $file, int $line) {
        if (!(error_reporting() & $no)) return false;
        $warn = in_array($no, [E_WARNING, E_USER_WARNING, E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED], true);
        logEvent($warn ? 'warn' : 'error', 'php_error', $str, ['code' => $no, 'file' => basename($file), 'line' => $line, 'trace' => traceLines(array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 1))]);
        return true;
    });
    register_shutdown_function(function () use ($T0, $seg) {
        foreach ($GLOBALS['TMPFILES'] ?? [] as $tf) @unlink($tf);   // leftover multipart temp files
        $e = error_get_last();
        if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
            logEvent('error', 'fatal', $e['message'], ['file' => basename($e['file']), 'line' => $e['line']]);
        }
        $m = $_SERVER['REQUEST_METHOD'] ?? '';
        if (in_array($seg[1], ['realtime', 'logs'], true) && $m === 'GET') return;
        $status = http_response_code() ?: 200;
        try { $a = authCtx(); } catch (Throwable $x) { $a = null; }
        $ctx = ['method' => $m, 'url' => (string)preg_replace('/([?&](?:token|password|key|secret|otp)=)[^&]*/i', '$1***', substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 500)), 'status' => $status, 'ms' => (int)((microtime(true) - $T0) * 1000),
            'ip' => ip(), 'ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), 'mem_kb' => (int)(memory_get_peak_usage(true) / 1024),
            'auth' => $a ? $a['col'] . ':' . $a['rec']['id'] : '',
            'req' => ['headers' => reqHeaders(), 'query' => $_GET, 'body' => $GLOBALS['REQBODY'] ?? null, 'files' => $GLOBALS['REQFILES'] ?? null]];
        if (bearer() !== '' && !$a) $ctx['auth_invalid'] = true;
        if ($status >= 400) $ctx['res'] = $GLOBALS['RESP']['body'] ?? null;
        if (!empty($GLOBALS['ERRCTX'])) $ctx['error'] = $GLOBALS['ERRCTX'];
        logEvent($status >= 500 ? 'error' : ($status >= 400 ? 'warn' : 'info'), 'request', $m . ' ' . parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) . ' → ' . $status, $ctx);
    });
}


/* ================= database ================= */
function db(): PDO {
    static $db = null;
    if (!$db) $db = dbInit();
    return $db;
}
function dbInit(): PDO {
    if (!is_dir(DATA)) {
        @mkdir(DATA, 0750, true);
        file_put_contents(DATA . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    $p = new PDO('sqlite:' . DATA . '/app.db');
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $p->exec('PRAGMA busy_timeout=5000');
    $p->exec('CREATE TABLE IF NOT EXISTS _collections(id TEXT PRIMARY KEY,name TEXT UNIQUE NOT NULL,type TEXT NOT NULL,fields TEXT NOT NULL,listRule TEXT,viewRule TEXT,createRule TEXT,updateRule TEXT,deleteRule TEXT,created TEXT,folder TEXT,options TEXT);
        CREATE TABLE IF NOT EXISTS _superusers(id TEXT PRIMARY KEY,email TEXT UNIQUE NOT NULL,passwordHash TEXT NOT NULL,created TEXT,tokenKey TEXT,mustChange INTEGER DEFAULT 0);
        CREATE TABLE IF NOT EXISTS _logs(id TEXT PRIMARY KEY,created TEXT,method TEXT,url TEXT,status INTEGER,ip TEXT,auth TEXT,ua TEXT,ms INTEGER,error TEXT);
        CREATE TABLE IF NOT EXISTS _events(seq INTEGER PRIMARY KEY AUTOINCREMENT,t INTEGER,col TEXT,rid TEXT,action TEXT,rec TEXT);
        CREATE TABLE IF NOT EXISTS _clients(id TEXT PRIMARY KEY,t INTEGER,authId TEXT,token TEXT,subs TEXT);
        CREATE TABLE IF NOT EXISTS _throttle(k TEXT,t INTEGER);
        CREATE TABLE IF NOT EXISTS _settings(k TEXT PRIMARY KEY,v TEXT);
        CREATE TABLE IF NOT EXISTS _folders(slug TEXT PRIMARY KEY,title TEXT NOT NULL,created TEXT);
        CREATE TABLE IF NOT EXISTS _otps(id TEXT PRIMARY KEY,col TEXT,rid TEXT,hash TEXT,channel TEXT,sentTo TEXT,created INTEGER,attempts INTEGER DEFAULT 0,signup INTEGER DEFAULT 0)');
    if ((int)$p->query('PRAGMA user_version')->fetchColumn() < 2) {   // migration from v1
        $ens = function (string $t, array $defs) use ($p) {
            $have = array_column($p->query('PRAGMA table_info(' . q($t) . ')')->fetchAll(), 'name');
            foreach ($defs as $n => $d) if (!in_array($n, $have, true)) $p->exec('ALTER TABLE ' . q($t) . ' ADD COLUMN ' . q($n) . " $d");
            $p->exec('UPDATE ' . q($t) . " SET tokenKey=lower(hex(randomblob(16))) WHERE tokenKey IS NULL");
        };
        $ens('_superusers', ['tokenKey' => 'TEXT']);
        foreach ($p->query("SELECT name FROM _collections WHERE type='auth'")->fetchAll() as $c) $ens($c['name'], ['tokenKey' => 'TEXT', 'emailVisibility' => 'INTEGER DEFAULT 0']);
        $p->exec('PRAGMA user_version=2');
    }
    if ((int)$p->query('PRAGMA user_version')->fetchColumn() < 3) {
        $have = array_column($p->query('PRAGMA table_info(_superusers)')->fetchAll(), 'name');
        if (!in_array('mustChange', $have, true)) $p->exec('ALTER TABLE _superusers ADD COLUMN mustChange INTEGER DEFAULT 0');
        $p->exec('PRAGMA user_version=3');
    }
    if ((int)$p->query('PRAGMA user_version')->fetchColumn() < 4) {
        $have = array_column($p->query('PRAGMA table_info(_collections)')->fetchAll(), 'name');
        if (!in_array('folder', $have, true)) $p->exec('ALTER TABLE _collections ADD COLUMN folder TEXT');
        $p->exec('PRAGMA user_version=4');
    }
    $ens6 = function (string $t, string $c, string $d) use ($p) {
        $have = array_column($p->query('PRAGMA table_info(' . q($t) . ')')->fetchAll(), 'name');
        if (!in_array($c, $have, true)) $p->exec('ALTER TABLE ' . q($t) . ' ADD COLUMN ' . q($c) . " $d");
    };
    $ens6('_otps', 'signup', 'INTEGER DEFAULT 0'); $ens6('_collections', 'options', 'TEXT');
    $pw0 = null;
    if ((int)$p->query('SELECT COUNT(*) FROM _superusers')->fetchColumn() === 0) {   // first run: admin with a RANDOM one-time password
        $pw0 = initialAdminPassword();
        $st = $p->prepare('INSERT INTO _superusers(id,email,passwordHash,created,tokenKey,mustChange) VALUES(?,?,?,?,?,1)');
        $st->execute([rid(), DEFAULT_ADMIN_EMAIL, password_hash($pw0, PASSWORD_DEFAULT), now(), bin2hex(random_bytes(16))]);
        $p->exec('PRAGMA user_version=5');
    } elseif ((int)$p->query('PRAGMA user_version')->fetchColumn() < 5) {   // upgrade (runs once): an install still using the old well-known default password gets a random one
        $row = $p->query('SELECT id,passwordHash FROM _superusers WHERE mustChange=1 LIMIT 1')->fetch();
        if ($row && password_verify(DEFAULT_ADMIN_PASSWORD, $row['passwordHash'])) {
            $pw0 = initialAdminPassword();
            $p->prepare('UPDATE _superusers SET passwordHash=?, tokenKey=? WHERE id=?')->execute([password_hash($pw0, PASSWORD_DEFAULT), bin2hex(random_bytes(16)), $row['id']]);
        }
        $p->exec('PRAGMA user_version=5');
    }
    $p->exec('PRAGMA user_version=6');
    if ($pw0 !== null) { @file_put_contents(DATA . '/INITIAL_ADMIN.txt', "LiteBase first-login credentials. Delete this file after changing the password.\nemail: " . DEFAULT_ADMIN_EMAIL . "\npassword: $pw0\n"); @chmod(DATA . '/INITIAL_ADMIN.txt', 0600); }
    @chmod(DATA . '/app.db', 0600);
    return $p;
}
function initialAdminPassword(): string {
    $a = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789'; $o = '';
    for ($i = 0; $i < 16; $i++) $o .= $a[random_int(0, strlen($a) - 1)];
    return $o;
}
function run(string $sql, array $params = []): PDOStatement {
    $t = microtime(true);
    try {
        $s = db()->prepare($sql);
        foreach (array_values($params) as $i => $v) {
            $s->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : (is_null($v) ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $s->execute();
    } catch (PDOException $e) {
        if (empty($GLOBALS['NOSQLLOG'])) logEvent('error', 'sql', $e->getMessage(), ['sql' => $sql, 'params' => array_map(fn($v) => is_string($v) ? 'string(' . strlen($v) . ')' : gettype($v), array_values($params)), 'errorInfo' => $e->errorInfo ?? null, 'trace' => traceLines($e->getTrace(), 8)]);
        throw $e;
    }
    $ms = (int)((microtime(true) - $t) * 1000);
    if ($ms > 200) logEvent('warn', 'slow_query', "Query took {$ms}ms", ['sql' => $sql, 'ms' => $ms]);
    return $s;
}
function throttle(string $k, int $max, int $win, bool $hit = true, string $msg = 'Too Many Requests.'): void {
    if (random_int(1, 50) === 1) run('DELETE FROM _throttle WHERE t<?', [time() - 86400]);
    $n = (int)run('SELECT COUNT(*) FROM _throttle WHERE k=? AND t>?', [$k, time() - $win])->fetchColumn();
    if ($n >= $max) { logEvent('warn', 'security', 'Rate limit hit', ['key' => $k, 'limit' => $max, 'window_s' => $win]); fail(429, $msg); }
    if ($hit) run('INSERT INTO _throttle(k,t) VALUES(?,?)', [$k, time()]);
}

/* ================= tokens ================= */
function secret(): string {
    db();
    $f = DATA . '/.secret';
    if (!is_file($f)) { file_put_contents($f, bin2hex(random_bytes(32))); @chmod($f, 0600); }
    return trim(file_get_contents($f));
}
function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function jwt(array $p, int $ttl = 1209600): string {
    $p['exp'] = time() + $ttl;
    $h = b64('{"alg":"HS256","typ":"JWT"}');
    $b = b64(json_encode($p));
    return "$h.$b." . b64(hash_hmac('sha256', "$h.$b", secret(), true));
}
function jwtVerify(string $t): ?array {
    $x = explode('.', $t);
    if (count($x) !== 3) return null;
    if (!hash_equals(b64(hash_hmac('sha256', "$x[0].$x[1]", secret(), true)), $x[2])) return null;
    $p = json_decode((string)base64_decode(strtr($x[1], '-_', '+/')), true);
    return (is_array($p) && ($p['exp'] ?? 0) > time()) ? $p : null;
}
function authToken(string $col, array $rec, int $ttl = 1209600): string {
    return jwt(['type' => 'auth', 'id' => $rec['id'], 'col' => $col, 'k' => $rec['tokenKey'] ?? ''], $ttl);
}
function authFromToken(string $t, string $type = 'auth'): ?array {
    $p = $t !== '' ? jwtVerify($t) : null;
    if (!$p || ($p['type'] ?? '') !== $type) return null;
    if ($p['col'] === '_superusers') {
        $r = run('SELECT id,email,tokenKey,mustChange FROM _superusers WHERE id=?', [$p['id']])->fetch();
        if (!$r || !hash_equals((string)$r['tokenKey'], (string)($p['k'] ?? ''))) return null;
        unset($r['tokenKey']);
        return ['su' => true, 'col' => '_superusers', 'rec' => $r];
    }
    $col = getCol((string)$p['col']);
    if (!$col) return null;
    $r = run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?', [$p['id']])->fetch();
    if (!$r || !hash_equals((string)$r['tokenKey'], (string)($p['k'] ?? ''))) return null;
    unset($r['passwordHash'], $r['tokenKey']);
    return ['su' => false, 'col' => $col['name'], 'rec' => $r, 'folder' => $col['folder'] ?? null];
}
function authCtx(): ?array {
    if (array_key_exists('AUTH_OVR', $GLOBALS)) return $GLOBALS['AUTH_OVR'];
    static $c = false;
    if ($c === false) {
        $c = authFromToken(bearer());
        if ($c && $c['su'] && !empty($c['rec']['mustChange']) && empty($GLOBALS['PWCHG'])) $c = null;   // default password must be changed first
    }
    return $c;
}
function actx(): array { return authCtx()['rec'] ?? []; }
function needSu(): void {
    $a = authCtx();
    if (!$a) fail(401, E_NOAUTH);
    if (!$a['su']) fail(403, E_MODEL);
}

/* ================= collections ================= */
function getCol(string $k): ?array {
    $fs = $GLOBALS['FOLDER'] ?? null;   // set by the /f/{slug}/api/... URL prefix
    if ($fs !== null && !preg_match('/^c[0-9a-f]{15}$/', $k) && !str_contains($k, '__')) $k = $fs . '__' . $k;
    $r = run('SELECT * FROM _collections WHERE id=? OR name=?', [$k, $k])->fetch();
    if (!$r) return null;
    $r['fields'] = json_decode($r['fields'], true) ?: [];
    $r['displayName'] = dispName($r);
    $r['options'] = json_decode((string)($r['options'] ?? ''), true) ?: [];
    return $r;
}
function colFields(array $c): array {
    return array_merge(['id', 'created', 'updated'], $c['type'] === 'auth' ? ['email', 'emailVisibility', 'verified'] : [], array_column($c['fields'], 'name'));
}
function syncTable(array $c, ?string $oldName = null): void {
    $pdo = db();
    if ($oldName && $oldName !== $c['name']) $pdo->exec('ALTER TABLE ' . q($oldName) . ' RENAME TO ' . q($c['name']));
    $t = q($c['name']);
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($c['name']))->fetch()) {
        $cols = 'id TEXT PRIMARY KEY, created TEXT, updated TEXT';
        if ($c['type'] === 'auth') $cols .= ', email TEXT UNIQUE, passwordHash TEXT, verified INTEGER DEFAULT 0, emailVisibility INTEGER DEFAULT 0, tokenKey TEXT';
        $pdo->exec("CREATE TABLE $t ($cols)");
    }
    $have = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
    foreach ($c['fields'] as $f) {
        if (in_array($f['name'], $have, true)) continue;
        $pdo->exec("ALTER TABLE $t ADD COLUMN " . q($f['name']) . ' ' . ($f['type'] === 'number' ? 'REAL' : ($f['type'] === 'bool' ? 'INTEGER' : 'TEXT')));
    }
    foreach ($c['fields'] as $f) {   // enforce uniqueness in the database itself (the SELECT check alone is racy)
        if (empty($f['unique'])) continue;
        try { $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ' . q('ux_' . $c['name'] . '_' . $f['name']) . " ON $t (" . q($f['name']) . ') WHERE ' . q($f['name']) . ' IS NOT NULL AND ' . q($f['name']) . " != ''"); } catch (Throwable $e) {}
    }
}
function saveCollection(array $b, ?array $old): array {
    $err = [];
    $folder = $old ? ($old['folder'] ?? null) : ((string)($b['folder'] ?? '') !== '' ? (string)$b['folder'] : null);
    if ($folder !== null && !run('SELECT 1 FROM _folders WHERE slug=?', [$folder])->fetch()) $err += verr('folder', 'invalid', 'The folder does not exist.');
    $disp = (string)($b['name'] ?? ($old ? dispName($old) : ''));
    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,62}$/', $disp) || str_contains($disp, '__')) $err += verr('name', 'invalid', 'Must start with a letter and contain only letters, digits and single underscores.');
    $name = $folder !== null ? $folder . '__' . $disp : $disp;
    if (!isset($err['name']) && ($x = run('SELECT id FROM _collections WHERE name=?', [$name])->fetch()) && (!$old || $x['id'] !== $old['id'])) $err += verr('name', 'collection_name_exists', 'The collection name must be unique inside its folder (case insensitive).');
    $type = $old['type'] ?? ($b['type'] ?? 'base');
    if (!in_array($type, ['base', 'auth'], true)) $err += verr('type', 'invalid', 'Invalid collection type.');
    $fields = []; $seen = [];
    foreach (($b['fields'] ?? ($old['fields'] ?? [])) as $i => $f) {
        $n = (string)($f['name'] ?? ''); $ft = (string)($f['type'] ?? 'text');
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,62}$/', $n) || in_array($n, RESERVED, true) || isset($seen[$n])) { $err += verr('fields', 'invalid_field', "Invalid, reserved or duplicate field name at index $i."); continue; }
        if (!in_array($ft, FTYPES, true)) { $err += verr('fields', 'invalid_type', "Invalid type for field \"$n\"."); continue; }
        $seen[$n] = 1;
        $o = ['name' => $n, 'type' => $ft, 'required' => !empty($f['required']), 'unique' => !empty($f['unique'])];
        if ($type === 'auth' && $n === 'phone') $o['unique'] = true;   // phone identifies the user for OTP: it must be unique
        if (in_array($ft, ['select', 'relation', 'file'], true)) $o['maxSelect'] = max(1, (int)($f['maxSelect'] ?? 1));
        if ($ft === 'select') $o['values'] = array_values(array_map('strval', (array)($f['values'] ?? [])));
        if ($ft === 'relation') {
            $o['collection'] = (string)($f['collection'] ?? ''); $o['cascadeDelete'] = !empty($f['cascadeDelete']);
            if ($o['collection'] !== '' && ($tc = run('SELECT folder FROM _collections WHERE name=?', [$o['collection']])->fetch()) && ($tc['folder'] ?? null) !== $folder) { $err += verr('fields', 'invalid_relation_scope', "Relation \"$n\" must target a collection in the same folder."); continue; }
        }
        if ($ft === 'file') { $o['maxSize'] = max(1, (int)($f['maxSize'] ?? 5242880)); $o['mimeTypes'] = array_values(array_map('strval', (array)($f['mimeTypes'] ?? []))); $o['protected'] = !empty($f['protected']); }
        if ($ft === 'text') { foreach (['min', 'max'] as $k) if (isset($f[$k]) && $f[$k] !== '') $o[$k] = (int)$f[$k]; if (!empty($f['pattern'])) $o['pattern'] = (string)$f['pattern']; }
        if ($ft === 'number') { foreach (['min', 'max'] as $k) if (isset($f[$k]) && $f[$k] !== '') $o[$k] = $f[$k] + 0; if (!empty($f['onlyInt'])) $o['onlyInt'] = true; }
        if ($ft === 'phone') $o['mobileOnly'] = !empty($f['mobileOnly']);
        $fields[] = $o;
    }
    $tmp = ['type' => $type, 'fields' => $fields]; $rules = [];
    foreach (RULES as $op) {
        $k = $op . 'Rule';
        $v = array_key_exists($k, $b) ? $b[$k] : ($old[$k] ?? null);
        if ($v !== null && !is_string($v)) { $err += verr($k, 'invalid', 'Must be null or a string.'); continue; }
        if ($v !== null && trim($v) !== '') {
            try { compile($v, $tmp, ['auth' => [], 'body' => [], 'method' => 'GET']); } catch (ApiError $e) { $err += verr($k, 'invalid_rule', 'Invalid rule. Raw error: ' . $e->getMessage()); }
        }
        $rules[$k] = $v;
    }
    if ($err) fail(400, $old ? 'Failed to update collection.' : 'Failed to create collection.', $err);
    $opts = array_key_exists('options', $b) ? (array)$b['options'] : ($old['options'] ?? []);
    $opts = ['otpSignup' => $type === 'auth' && filter_var($opts['otpSignup'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    if ($opts['otpSignup']) { foreach ($fields as &$ff) { if ($ff['type'] === 'phone') $ff['unique'] = true; } unset($ff); }   // the phone identifies the account: must be unique
    $row = ['name' => $name, 'type' => $type, 'fields' => json_encode($fields), 'folder' => $folder, 'options' => json_encode($opts)] + $rules;
    if ($old) {
        run('UPDATE _collections SET ' . implode(',', array_map(fn($k) => q($k) . '=?', array_keys($row))) . ' WHERE id=?', array_merge(array_values($row), [$old['id']]));
        $id = $old['id'];
    } else {
        $id = 'c' . rid();
        $row = ['id' => $id, 'created' => now()] + $row;
        run('INSERT INTO _collections (' . implode(',', array_map('q', array_keys($row))) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
    }
    syncTable(['name' => $name, 'type' => $type, 'fields' => $fields], $old['name'] ?? null);
    return getCol($id);
}

/* ================= filter / rule compiler ================= */
function relPath(array $col, array $parts, string $base): string {
    $cur = $col; $expr = $base;
    for ($i = 0; $i < count($parts) - 1; $i++) {
        $f = null;
        foreach ($cur['fields'] as $x) if ($x['name'] === $parts[$i]) $f = $x;
        $rc = ($f && $f['type'] === 'relation' && !isMulti($f)) ? getCol($f['collection'] ?? '') : null;
        if (!$rc || !in_array($parts[$i + 1], colFields($rc), true)) fail(400, E_FILTER);
        $expr = '(SELECT ' . q($parts[$i + 1]) . ' FROM ' . q($rc['name']) . ' WHERE id=' . $expr . ')';
        $cur = $rc;
    }
    return $expr;
}
function compile(string $expr, array $col, array $ctx, bool $vals = false): array {
    $re = '/\s*("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|-?\d+(?:\.\d+)?|[@A-Za-z_][\w.]*(?::[a-z]+)?|\?!=|\?!~|\?>=|\?<=|\?=|\?>|\?<|\?~|&&|\|\||!=|!~|>=|<=|=|>|<|~|\(|\))\s*/A';
    $expr = trim((string)preg_replace_callback('~("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')|//[^\n]*~', fn($m) => $m[1] ?? '', $expr));
    $t = []; $o = 0;
    while ($o < strlen($expr)) {
        if (!preg_match($re, $expr, $m, 0, $o) || $m[0] === '') fail(400, E_FILTER);
        $t[] = $m[1]; $o += strlen($m[0]);
    }
    if (!$t || count(array_keys($t, '(')) !== count(array_keys($t, ')'))) fail(400, E_FILTER);
    $names = colFields($col);
    $byName = []; foreach ($col['fields'] as $f) $byName[$f['name']] = $f;
    $sql = ''; $P = []; $like = false; $close = ''; $opStart = 0; $lm = null; $each = null; $phoneCtx = false;
    $add = function (string $s, array $ps, $lit = null) use (&$sql, &$P, &$like, &$close) {
        if ($like) { if (!(is_string($lit) && str_contains($lit, '%'))) $s = "('%'||$s||'%')"; $like = false; }
        $sql .= $s; array_push($P, ...$ps);
        if ($close !== '') { $sql .= $close; $close = ''; }
    };
    $norm = fn($v) => is_bool($v) ? (int)$v : (is_array($v) ? json_encode($v) : $v);
    $dt = function (string $k): ?string {
        $d = gmdate('Y-m-d');
        return match ($k) {
            '@now' => now(), '@todayStart' => "$d 00:00:00.000Z", '@todayEnd' => "$d 23:59:59.999Z",
            '@monthStart' => gmdate('Y-m-01') . ' 00:00:00.000Z', '@monthEnd' => gmdate('Y-m-t') . ' 23:59:59.999Z',
            '@yearStart' => gmdate('Y-01-01') . ' 00:00:00.000Z', '@yearEnd' => gmdate('Y-12-31') . ' 23:59:59.999Z',
            default => null,
        };
    };
    $eachOpen = function () use (&$sql, &$close, &$each, &$opStart) {
        if ($each !== null) { $sql = substr($sql, 0, $opStart) . 'NOT EXISTS(SELECT 1 FROM json_each(' . q($each) . ') WHERE NOT (value '; $close = '))'; $each = null; }
    };
    for ($i = 0; $i < count($t); $i++) {
        $k = $t[$i];
        if ($k === '&&') { $sql .= ' AND '; $phoneCtx = false; }
        elseif ($k === '||') { $sql .= ' OR '; $phoneCtx = false; }
        elseif ($k === '(' || $k === ')') $sql .= $k;
        elseif ($k === '~' || $k === '!~') { $eachOpen(); $sql .= $k === '~' ? ' LIKE ' : ' NOT LIKE '; $like = true; }
        elseif ($k[0] === '?') {
            $op = substr($k, 1); $sop = ['~' => 'LIKE', '!~' => 'NOT LIKE'][$op] ?? $op;
            if ($lm !== null) {
                $sql = substr($sql, 0, $opStart) . 'EXISTS(SELECT 1 FROM json_each(' . q($lm) . ') WHERE value ' . $sop . ' '; $close = ')'; $lm = null;
            } else $sql .= " $sop ";
            if (str_contains($op, '~')) $like = true;
        }
        elseif (in_array($k, ['=', '!=', '>', '>=', '<', '<='], true)) {
            $eachOpen();
            if (($t[$i + 1] ?? '') === 'null' && ($k === '=' || $k === '!=')) { $sql .= $k === '=' ? ' IS NULL' : ' IS NOT NULL'; $i++; } else $sql .= " $k ";
        }
        else {
            $opStart = strlen($sql); $lm = null; $mod = '';
            if ($k[0] !== '"' && $k[0] !== "'" && preg_match('/^(.+):(isset|length|lower|each)$/', $k, $mm)) { $k = $mm[1]; $mod = $mm[2]; }
            if ($mod === 'isset' && str_starts_with($k, '@request.')) {
                $pp = explode('.', substr($k, 9));
                $src = match ($pp[0]) { 'body' => $ctx['body'] ?? [], 'query' => $_GET, 'auth' => $ctx['auth'] ?? [], default => [] };
                $add(array_key_exists($pp[1] ?? '', $src) ? '1' : '0', []);
                continue;
            }
            if ($k[0] === '"' || $k[0] === "'") { $v = stripcslashes(substr($k, 1, -1)); if ($phoneCtx && !$like && ($pn = normIranPhone($v)) !== null) $v = $pn; $add('?', [$v], $v); }
            elseif (is_numeric($k)) $add('?', [$k + 0]);
            elseif ($k === 'true' || $k === 'false') $add($k === 'true' ? '1' : '0', []);
            elseif ($k === 'null') $add('NULL', []);
            elseif (str_starts_with($k, '@request.')) {
                $p = explode('.', substr($k, 9));
                if ($p[0] === 'auth' && count($p) === 2) $v = $ctx['auth'][$p[1]] ?? '';
                elseif ($p[0] === 'body' && count($p) === 2) $v = $ctx['body'][$p[1]] ?? '';
                elseif ($p[0] === 'query' && count($p) === 2) $v = $_GET[$p[1]] ?? '';
                elseif ($p[0] === 'headers' && count($p) === 2) $v = $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $p[1]))] ?? '';
                elseif ($p[0] === 'method' && count($p) === 1) $v = $ctx['method'] ?? 'GET';
                elseif ($p[0] === 'context' && count($p) === 1) $v = 'default';
                else fail(400, E_FILTER);
                $add('?', [$norm($v)]);
            }
            elseif ($k[0] === '@') {
                if (str_starts_with($k, '@collection.')) fail(403, "Only superusers can filter by '@collection.*'");
                $v = $dt($k); if ($v === null) fail(400, E_FILTER);
                $add('?', [$v]);
            }
            elseif (in_array($k, $names, true)) {
                if ($vals) $add('?', [$norm($ctx['body'][$k] ?? '')]);
                else { $add(q($k), []); if (isMulti($byName[$k] ?? [])) $lm = $k; $phoneCtx = ($byName[$k]['type'] ?? '') === 'phone'; }
            }
            elseif (preg_match('/^[A-Za-z_]\w*\./', $k)) {
                $parts = explode('.', $k);
                if (!in_array($parts[0], $names, true)) fail(400, E_FILTER);
                $add(relPath($col, $parts, $vals ? '?' : q($parts[0])), $vals ? [$norm($ctx['body'][$parts[0]] ?? '')] : []);
            }
            else fail(400, E_FILTER);
            if ($mod === 'lower') { $tail = substr($sql, $opStart); $sql = substr($sql, 0, $opStart) . 'LOWER(' . $tail . ')'; }
            elseif ($mod === 'length') { $tail = substr($sql, $opStart); $sql = substr($sql, 0, $opStart) . ($lm !== null ? 'json_array_length(' : 'LENGTH(') . $tail . ')'; $lm = null; }
            elseif ($mod === 'each' && $lm !== null) { $each = $lm; $lm = null; }
        }
    }
    return ['(' . $sql . ')', $P];
}
function rule(array $col, string $op, array $body = [], bool $vals = false): array {
    $a = authCtx();
    if ($a && $a['su']) return ['', []];
    $r = $col[$op . 'Rule'];
    if ($r === null) fail(403, E_SU);
    if (trim($r) === '') return ['', []];
    return compile($r, $col, ['auth' => scopedAuth($col), 'body' => $body, 'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET'], $vals);
}
function recAllowed(array $col, array $rec, string $op): bool {
    try { [$rs, $rp] = rule($col, $op); } catch (ApiError $e) { return false; }
    if ($rs === '') return true;
    $sel = []; $ps = [];
    foreach (colFields($col) as $n) { $sel[] = '? AS ' . q($n); $ps[] = $rec[$n] ?? null; }
    return (bool)run('SELECT 1 FROM (SELECT ' . implode(',', $sel) . ') WHERE ' . $rs, array_merge($ps, $rp))->fetch();
}

/* ================= request body (JSON / urlencoded / multipart) ================= */
function parseMultipart(string $raw, string $bd): array {
    $f = []; $files = [];
    foreach (explode('--' . $bd, $raw) as $part) {
        if ($part === '' || str_starts_with($part, '--')) continue;
        $part = substr($part, 2);
        $pos = strpos($part, "\r\n\r\n");
        if ($pos === false) continue;
        $h = substr($part, 0, $pos); $body = substr($part, $pos + 4);
        if (str_ends_with($body, "\r\n")) $body = substr($body, 0, -2);
        if (!preg_match('/name="([^"]*)"/i', $h, $m)) continue;
        $n = $m[1]; $forceArr = str_ends_with($n, '[]'); if ($forceArr) $n = substr($n, 0, -2);
        if (preg_match('/filename="([^"]*)"/i', $h, $fm)) {
            if ($fm[1] === '') continue;
            $tmp = (string)tempnam(sys_get_temp_dir(), 'lb'); file_put_contents($tmp, $body); $GLOBALS['TMPFILES'][] = $tmp;
            $ty = preg_match('/Content-Type:\s*([^\r\n]+)/i', $h, $tm) ? trim($tm[1]) : 'application/octet-stream';
            $files[$n][] = ['name' => $fm[1], 'type' => $ty, 'tmp' => $tmp, 'size' => strlen($body), 'err' => 0];
        } elseif (isset($f[$n]) || $forceArr) $f[$n] = array_merge((array)($f[$n] ?? []), [$body]);
        else $f[$n] = $body;
    }
    return [$f, $files];
}
function reqBody(): array {
    $cts = (string)($_SERVER['CONTENT_TYPE'] ?? ''); $ct = strtolower($cts);
    $max = iniBytes('post_max_size');
    if ($max > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $max) fail(413, 'Request entity too large.');
    $raw = (string)file_get_contents('php://input');
    if (str_starts_with($ct, 'multipart/form-data')) {
        if ($raw !== '' && preg_match('/boundary="?([^";]+)"?/i', $cts, $m)) return parseMultipart($raw, $m[1]);
        $files = [];
        foreach ($_FILES as $k => $f) foreach ((array)$f['name'] as $i => $nm) {
            if ($nm === '') continue;
            $g = fn($x) => is_array($f[$x]) ? $f[$x][$i] : $f[$x];
            $files[$k][] = ['name' => $nm, 'type' => $g('type'), 'tmp' => $g('tmp_name'), 'size' => (int)$g('size'), 'err' => (int)$g('error')];
        }
        return [$_POST, $files];
    }
    if (str_contains($ct, 'x-www-form-urlencoded')) { parse_str($raw, $b); return [$b, []]; }
    $b = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($b)) { $GLOBALS['REQBODY'] = '[invalid JSON] ' . substr($raw, 0, 500); fail(400, E_BAD); }
    return [$b, []];
}

/* ================= records ================= */
function getRecord(array $col, string $id, string $op, array $body = []): ?array {
    [$rs, $rp] = rule($col, $op, $body);
    return run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?' . ($rs ? " AND $rs" : ''), array_merge([$id], $rp))->fetch() ?: null;
}
function parseExpand(string $s): array {
    $t = [];
    foreach (explode(',', $s) as $p) {
        $p = trim($p);
        if ($p === '') continue;
        $n = &$t;
        foreach (array_slice(explode('.', $p), 0, 6) as $seg) { if (!isset($n[$seg])) $n[$seg] = []; $n = &$n[$seg]; }
        unset($n);
    }
    return $t;
}
function fmt(array $col, array $r, ?array $tree = null): array {
    $top = $tree === null;
    if ($top) $tree = parseExpand((string)($_GET['expand'] ?? ''));
    unset($r['passwordHash'], $r['tokenKey']);
    foreach ($col['fields'] as $f) {
        $n = $f['name'];
        if (!array_key_exists($n, $r)) continue;
        $v = $r[$n]; $t = $f['type'];
        if (isMulti($f)) $r[$n] = listOf($v);
        elseif ($t === 'number') $r[$n] = $v === null ? 0 : $v + 0;
        elseif ($t === 'bool') $r[$n] = (bool)$v;
        elseif ($t === 'json') $r[$n] = $v === null ? null : json_decode($v, true);
        elseif ($v === null) $r[$n] = '';
    }
    if ($col['type'] === 'auth') {
        $a = authCtx(); $su = $a && $a['su']; $own = $a && !$a['su'] && ($a['rec']['id'] ?? '') === $r['id'];
        $vis = !empty($r['emailVisibility']);
        if (!$su && !$own && !$vis) $r['email'] = '';
        $r['emailVisibility'] = $vis; $r['verified'] = (bool)($r['verified'] ?? 0); $r['email'] = (string)($r['email'] ?? '');
    }
    $r = ['collectionId' => $col['id'], 'collectionName' => dispName($col)] + $r;
    foreach ($tree as $fn => $sub) {
        foreach ($col['fields'] as $f) {
            if ($f['name'] !== $fn || $f['type'] !== 'relation' || empty($r[$fn])) continue;
            $rc = getCol($f['collection'] ?? '');
            if (!$rc) continue;
            $items = [];
            foreach (listOf($r[$fn]) as $rid) {
                try { $x = getRecord($rc, (string)$rid, 'view'); } catch (ApiError $e) { $x = null; }
                if ($x) $items[] = fmt($rc, $x, $sub);
            }
            if ($items) $r['expand'][$fn] = isMulti($f) ? $items : $items[0];
        }
    }
    if ($top && !empty($_GET['fields'])) $r = applyFields($r, (string)$_GET['fields']);
    return $r;
}
function fileField(array $f, array $in, array $files, $existing, bool $partial): array {
    $n = $f['name']; $max = (int)($f['maxSelect'] ?? 1);
    $cur = listOf($existing);
    $up = $files[$n] ?? []; $add = $files[$n . '+'] ?? []; $rm = array_map('strval', (array)($in[$n . '-'] ?? []));
    $touched = $up || $add || $rm || array_key_exists($n, $in);
    if (!$touched) return ['set' => false, 'err' => (!$partial && !empty($f['required'])) ? ['required', MISSING] : null, 'save' => [], 'del' => []];
    $replace = $up || (array_key_exists($n, $in) && !$add);
    $new = $replace ? $up : $add;
    $list = $replace ? [] : array_values(array_diff($cur, $rm));
    $del = $replace ? $cur : array_values(array_intersect($cur, $rm));
    $save = []; $err = null;
    foreach ($new as $fl) {
        if ($fl['err'] !== 0 || $fl['size'] > (int)($f['maxSize'] ?? 5242880)) { $err = ['file_size_limit', 'Failed to upload ' . $fl['name'] . ' - the maximum allowed file size is ' . (int)($f['maxSize'] ?? 5242880) . ' bytes.']; break; }
        $mime = function_exists('mime_content_type') && is_file($fl['tmp']) ? (string)mime_content_type($fl['tmp']) : (string)$fl['type'];
        if (!empty($f['mimeTypes']) && !in_array($mime, $f['mimeTypes'], true)) { $err = ['invalid_mime_type', '"' . $fl['name'] . '" mime type must be one of: ' . implode(', ', $f['mimeTypes']) . '.']; break; }
        $pi = pathinfo($fl['name']);
        $ext = strtolower((string)preg_replace('/[^A-Za-z0-9]/', '', (string)($pi['extension'] ?? '')));
        if (preg_match('/^(ph(p|t|ar)|[ps]?html?|cgi|pl|py|sh|jsp|aspx?|htaccess|htpasswd|ini|exe|dll|bat|cmd)/', $ext)) $ext = 'txt';   // never store executable / server-parsed extensions
        $stored = substr((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', $pi['filename']), 0, 100) . '_' . substr(bin2hex(random_bytes(5)), 0, 10) . ($ext !== '' ? '.' . $ext : '');
        $list[] = $stored; $save[] = [$fl['tmp'], $stored];
    }
    if (!$err && count($list) > $max) $err = ['length_too_long', "Cannot have more than $max file(s)."];
    if (!$err && !$list && !empty($f['required'])) $err = ['required', MISSING];
    return ['set' => true, 'err' => $err, 'val' => $max > 1 ? json_encode($list) : ($list[0] ?? null), 'save' => $save, 'del' => $del];
}
function validate(array $col, array $in, bool $partial, ?string $selfId = null, array $files = [], ?array $existing = null, bool $su = false): array {
    $out = []; $err = []; $ops = ['save' => [], 'del' => []]; $tbl = q($col['name']);
    $uniq = fn($f, $v) => (bool)run("SELECT 1 FROM $tbl WHERE " . q($f) . '=?' . ($selfId ? ' AND id!=?' : '') . ' LIMIT 1', $selfId ? [$v, $selfId] : [$v])->fetch();
    if ($col['type'] === 'auth') {
        if (array_key_exists('email', $in) || !$partial) {
            $e = trim((string)($in['email'] ?? ''));
            if ($e === '') $err += verr('email', 'required', MISSING);
            elseif (!filter_var($e, FILTER_VALIDATE_EMAIL)) $err += verr('email', 'is_email', 'Must be a valid email address.');
            elseif ($uniq('email', $e)) $err += verr('email', 'not_unique', 'The email is invalid or already in use.');
            else $out['email'] = $e;
        }
        if (array_key_exists('emailVisibility', $in)) $out['emailVisibility'] = filter_var($in['emailVisibility'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        if ($su && array_key_exists('verified', $in)) $out['verified'] = filter_var($in['verified'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        if (array_key_exists('password', $in) || !$partial) {
            $pw = (string)($in['password'] ?? '');
            if ($pw === '') $err += verr('password', 'required', MISSING);
            elseif (strlen($pw) < 8 || strlen($pw) > 72) $err += verr('password', 'length_out_of_range', 'The length must be between 8 and 72.');
            elseif (($in['passwordConfirm'] ?? '') !== $pw) $err += verr('passwordConfirm', 'values_mismatch', "Values don't match.");
            else { $out['passwordHash'] = password_hash($pw, PASSWORD_DEFAULT); if (!$partial || !empty($existing['passwordHash'])) $out['tokenKey'] = bin2hex(random_bytes(16)); }   // a FIRST password keeps the session
        }
    }
    foreach ($col['fields'] as $f) {
        $n = $f['name']; $t = $f['type'];
        if ($t === 'file') {
            $r = fileField($f, $in, $files, $existing[$n] ?? null, $partial);
            if ($r['err']) $err += verr($n, $r['err'][0], $r['err'][1]);
            elseif ($r['set']) { $out[$n] = $r['val']; $ops['save'] = array_merge($ops['save'], $r['save']); $ops['del'] = array_merge($ops['del'], $r['del']); }
            continue;
        }
        if (!array_key_exists($n, $in)) { if (!$partial && !empty($f['required']) && $t !== 'bool') $err += verr($n, 'required', MISSING); continue; }
        $v = $in[$n];
        if ($t === 'bool') { $out[$n] = filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 1 : 0; continue; }
        if ($t === 'select' || $t === 'relation') {
            $multi = isMulti($f); $max = (int)($f['maxSelect'] ?? 1);
            if (is_array($v)) $arr = $v;
            elseif ($v === null || $v === '') $arr = [];
            elseif ($multi && is_string($v)) { $d = json_decode($v, true); $arr = is_array($d) ? $d : explode(',', $v); }
            else $arr = [$v];
            $arr = array_values(array_filter(array_map('strval', $arr), fn($x) => $x !== ''));
            if (!$arr) { if (!empty($f['required'])) $err += verr($n, 'required', MISSING); else $out[$n] = $multi ? '[]' : null; continue; }
            if (count($arr) > $max) { $err += verr($n, 'length_too_long', "Cannot select more than $max item(s)."); continue; }
            $bad = null;
            foreach ($arr as $x) {
                if ($t === 'select' && !in_array($x, $f['values'] ?? [], true)) $bad = "Invalid value \"$x\".";
                if ($t === 'relation') { $rc = getCol($f['collection'] ?? ''); if (!$rc || !run('SELECT 1 FROM ' . q($rc['name']) . ' WHERE id=?', [$x])->fetch()) $bad = "Invalid relation record \"$x\"."; }
            }
            if ($bad) $err += verr($n, 'invalid_value', $bad); else $out[$n] = $multi ? json_encode($arr) : $arr[0];
            continue;
        }
        if ($v === null || $v === '') { if (!empty($f['required'])) $err += verr($n, 'required', MISSING); else $out[$n] = null; continue; }
        $e = null; $o = null; $code = 'invalid_value'; $params = null;
        switch ($t) {
            case 'text':
                if (!is_scalar($v)) { $e = 'Must be text.'; break; }
                $o = (string)$v; $len = mb_strlen($o);
                if ($n === 'phone' && $col['type'] === 'auth' && ($pn = normPhone($o))) $o = $pn;
                if (isset($f['min']) && $len < $f['min']) { $e = "Must be at least {$f['min']} character(s)."; $code = 'min_text_constraint'; $params = ['min' => $f['min']]; }
                elseif (isset($f['max']) && $len > $f['max']) { $e = "Must be less than {$f['max']} character(s)."; $code = 'max_text_constraint'; $params = ['max' => $f['max']]; }
                elseif (!empty($f['pattern']) && !@preg_match('/' . str_replace('/', '\/', $f['pattern']) . '/u', $o)) { $e = 'Invalid value format.'; $code = 'invalid_format'; }
                break;
            case 'number':
                if (!is_numeric($v)) { $e = 'Must be a valid number.'; $code = 'is_number'; break; }
                $o = $v + 0;
                if (!empty($f['onlyInt']) && floor((float)$o) != $o) { $e = 'Decimal numbers are not allowed.'; $code = 'no_decimal_constraint'; }
                elseif (isset($f['min']) && $o < $f['min']) { $e = "Must be no less than {$f['min']}."; $code = 'min_greater_equal_than_required'; $params = ['threshold' => $f['min']]; }
                elseif (isset($f['max']) && $o > $f['max']) { $e = "Must be no greater than {$f['max']}."; $code = 'max_less_equal_than_required'; $params = ['threshold' => $f['max']]; }
                break;
            case 'email':
                if (filter_var($v, FILTER_VALIDATE_EMAIL)) $o = (string)$v; else { $e = 'Must be a valid email address.'; $code = 'is_email'; }
                break;
            case 'url':
                if (filter_var($v, FILTER_VALIDATE_URL)) $o = (string)$v; else { $e = 'Must be a valid URL.'; $code = 'is_url'; }
                break;
            case 'date':
                $ts = is_string($v) ? strtotime($v) : false;
                if ($ts !== false) $o = gmdate('Y-m-d H:i:s', $ts) . '.000Z'; else { $e = 'Must be a valid date.'; $code = 'invalid_date'; }
                break;
            case 'phone':
                $o = is_scalar($v) ? normIranPhone((string)$v, !empty($f['mobileOnly'])) : null;
                if ($o === null) { $e = 'Must be a valid phone number (e.g. +989171234567).'; $code = 'invalid_phone'; }
                break;
            case 'json': $o = json_encode($v); break;
        }
        if ($e === null && !empty($f['unique']) && $uniq($n, $o)) { $e = 'Value must be unique.'; $code = 'not_unique'; }
        if ($e !== null) $err += verr($n, $code, $e, $params); else $out[$n] = $o;
    }
    return [$out, $err, $ops];
}
function saveFiles(array $col, string $id, array $ops): void {
    $d = DATA . '/storage/' . $col['id'] . '/' . $id;
    foreach ($ops['del'] as $n) @unlink("$d/" . basename((string)$n));
    if (!$ops['save']) return;
    if (!is_dir($d)) mkdir($d, 0750, true);
    foreach ($ops['save'] as [$tmp, $name]) { if (!@rename($tmp, "$d/$name")) { @copy($tmp, "$d/$name"); @unlink($tmp); } }
}
function emitEvent(array $col, array $row, string $action): void {
    unset($row['passwordHash'], $row['tokenKey']);
    run('INSERT INTO _events(t,col,rid,action,rec) VALUES(?,?,?,?,?)', [time(), $col['name'], $row['id'], $action, json_encode($row)]);
}
function listRecords(array $col, bool $raw = false) {
    $w = []; $P = [];
    if (!$raw) { [$rs, $rp] = rule($col, 'list'); if ($rs !== '') { $w[] = $rs; $P = $rp; } }
    if (($f = trim((string)($_GET['filter'] ?? ''))) !== '') {
        [$s, $p] = compile($f, $col, ['auth' => scopedAuth($col), 'body' => [], 'method' => 'GET']);
        $w[] = $s; array_push($P, ...$p);
        $a9 = authCtx();
        if ($col['type'] === 'auth' && !($a9 && $a9['su']) && preg_match('/\bemail\b/i', $f)) { $w[] = '(emailVisibility=1 OR id=?)'; $P[] = (string)($a9['rec']['id'] ?? ''); }
    }
    $W = $w ? ' WHERE ' . implode(' AND ', $w) : '';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $pp = min(!empty($_GET['expand']) ? 200 : 1000, max(1, (int)($_GET['perPage'] ?? 30)));
    $T = q($col['name']);
    $skip = filter_var($_GET['skipTotal'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $tot = $skip ? -1 : (int)run("SELECT COUNT(*) FROM $T$W", $P)->fetchColumn();
    $ob = [];
    foreach (explode(',', (string)($_GET['sort'] ?? '')) as $s) {
        $s = trim($s);
        if ($s === '') continue;
        $d = $s[0] === '-' ? 'DESC' : 'ASC'; $n = ltrim($s, '-+');
        if ($n === '@random') $ob[] = 'RANDOM()';
        elseif ($n === '@rowid') $ob[] = "rowid $d";
        elseif ($n === 'email' && $col['type'] === 'auth' && !(authCtx()['su'] ?? false)) fail(400, E_BAD . ' Invalid sort field "email".');
        elseif (in_array($n, colFields($col), true)) $ob[] = q($n) . " $d";
        else fail(400, E_BAD . " Invalid sort field \"$n\".");
    }
    $ob = $ob ?: ['rowid DESC'];
    $rows = run("SELECT * FROM $T$W ORDER BY " . implode(',', $ob) . " LIMIT $pp OFFSET " . (($page - 1) * $pp), $P)->fetchAll();
    out(['page' => $page, 'perPage' => $pp, 'totalItems' => $tot, 'totalPages' => $tot < 0 ? -1 : (int)ceil($tot / $pp), 'items' => $raw ? $rows : array_map(fn($r) => fmt($col, $r), $rows)]);
}
function createRecord(array $col, array $b, array $files) {
    $a = authCtx(); $su = $a && $a['su'];
    [$rs, $rp] = rule($col, 'create', $b, true);
    if ($rs !== '' && !run("SELECT 1 WHERE $rs", $rp)->fetch()) fail(400, 'Failed to create record.');
    if ($col['type'] === 'auth' && !$su && !empty($col['options']['otpSignup'])) {
        [$pf0] = phoneFieldOf($col);
        if ($pf0 && isset($b[$pf0]) && $b[$pf0] !== '') fail(400, 'Failed to create record.', verr($pf0, 'locked', 'The phone number can only be set through OTP verification.'));
    }
    [$clean, $err, $ops] = validate($col, $b, false, null, $files, null, $su);
    $id = rid();
    if (isset($b['id'])) {
        if (!preg_match('/^[a-zA-Z0-9]{15}$/', (string)$b['id'])) $err += verr('id', 'length_out_of_range', 'The length must be exactly 15.');
        elseif (run('SELECT 1 FROM ' . q($col['name']) . ' WHERE id=?', [$b['id']])->fetch()) $err += verr('id', 'not_unique', 'The id is already in use.');
        else $id = (string)$b['id'];
    }
    if ($err) fail(400, 'Failed to create record.', $err);
    $row = ['id' => $id, 'created' => now(), 'updated' => now()] + $clean;
    run('INSERT INTO ' . q($col['name']) . ' (' . implode(',', array_map('q', array_keys($row))) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
    saveFiles($col, $id, $ops);
    $rec = run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?', [$id])->fetch();
    emitEvent($col, $rec, 'create');
    out(fmt($col, $rec));
}
function updateRecord(array $col, string $id, array $b, array $files) {
    $a = authCtx(); $su = $a && $a['su'];
    $ex = getRecord($col, $id, 'update', $b) ?: notFound();
    if ($col['type'] === 'auth' && !$su) {
        unset($b['email']);
        if (isset($b['password']) && !empty($ex['passwordHash']) && !password_verify((string)($b['oldPassword'] ?? ''), (string)$ex['passwordHash'])) {   // the FIRST password of an OTP-created account needs no old password
            fail(400, 'Failed to update record.', verr('oldPassword', 'invalid_old_password', 'Missing or invalid old password.'));
        }
    }
    if ($col['type'] === 'auth' && !$su && !empty($col['options']['otpSignup'])) {   // phone numbers in OTP-signup collections only enter through OTP verification
        [$pf0, $pt0] = phoneFieldOf($col);
        if ($pf0 && array_key_exists($pf0, $b)) {
            $nv = (string)$b[$pf0]; $ov = (string)($ex[$pf0] ?? '');
            if (!($nv === $ov || ($nv !== '' && ($pt0 ? normIranPhone($nv) : normPhone($nv)) === $ov))) fail(400, 'Failed to update record.', verr($pf0, 'locked', 'The phone number can only be changed through OTP verification.'));
        }
    }
    [$clean, $err, $ops] = validate($col, $b, true, $id, $files, $ex, $su);
    if ($err) fail(400, 'Failed to update record.', $err);
    if ($clean) {
        $clean['updated'] = now();
        run('UPDATE ' . q($col['name']) . ' SET ' . implode(',', array_map(fn($k) => q($k) . '=?', array_keys($clean))) . ' WHERE id=?', array_merge(array_values($clean), [$id]));
    }
    saveFiles($col, $id, $ops);
    $rec = run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?', [$id])->fetch();
    emitEvent($col, $rec, 'update');
    out(fmt($col, $rec));
}
function deleteRec(array $col, string $id, int $depth = 0): void {
    if ($depth > 10) fail(400, 'Failed to delete record. Make sure that the record is not part of a required relation reference.');
    $blocked = 'Failed to delete record. Make sure that the record is not part of a required relation reference.';
    foreach (run('SELECT * FROM _collections')->fetchAll() as $c) {
        $c['fields'] = json_decode($c['fields'], true) ?: [];
        foreach ($c['fields'] as $f) {
            if ($f['type'] !== 'relation' || ($f['collection'] ?? '') !== $col['name']) continue;
            $multi = isMulti($f); $T = q($c['name']); $F = q($f['name']);
            $rows = $multi ? run("SELECT * FROM $T WHERE EXISTS(SELECT 1 FROM json_each($F) WHERE value=?)", [$id]) : run("SELECT * FROM $T WHERE $F=?", [$id]);
            foreach ($rows->fetchAll() as $r) {
                if ($c['name'] === $col['name'] && $r['id'] === $id) continue;
                if (!empty($f['cascadeDelete'])) { deleteRec($c, $r['id'], $depth + 1); continue; }
                $left = $multi ? array_values(array_diff(listOf($r[$f['name']]), [$id])) : [];
                if (!empty($f['required']) && !$left) fail(400, $blocked);
                run("UPDATE $T SET $F=? WHERE id=?", [$multi ? json_encode($left) : null, $r['id']]);
            }
        }
    }
    $row = run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?', [$id])->fetch();
    if (!$row) return;
    run('DELETE FROM ' . q($col['name']) . ' WHERE id=?', [$id]);
    rrmdir(DATA . '/storage/' . $col['id'] . '/' . $id);
    emitEvent($col, $row, 'delete');
}

/* ================= files ================= */
function serveFile(string $cn, string $rid, string $fname) {
    $col = getCol($cn) ?: notFound();
    $name = basename($fname);
    $path = DATA . '/storage/' . $col['id'] . '/' . $rid . '/' . $name;
    $row = run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?', [$rid])->fetch();
    if (!$row || !is_file($path)) notFound();
    $field = null;
    foreach ($col['fields'] as $f) if ($f['type'] === 'file' && in_array($name, listOf($row[$f['name']] ?? null), true)) { $field = $f; break; }
    if (!$field) notFound();
    if (!empty($field['protected'])) {
        $GLOBALS['AUTH_OVR'] = authFromToken((string)($_GET['token'] ?? ''), 'file') ?? authCtx();
        try { $ok = (bool)getRecord($col, $rid, 'view'); } catch (ApiError $e) { $ok = false; }
        unset($GLOBALS['AUTH_OVR']);
        if (!$ok) notFound();
    }
    $mime = function_exists('mime_content_type') ? (string)mime_content_type($path) : 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: max-age=2592000, stale-while-revalidate=86400');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
    $dl = filter_var($_GET['download'] ?? false, FILTER_VALIDATE_BOOLEAN) || preg_match('~^(text/html|application/xhtml|text/xml|application/xml|text/javascript|application/javascript)~i', $mime);   // active content is never rendered inline
    header('Content-Disposition: ' . ($dl ? 'attachment' : 'inline') . '; filename="' . str_replace('"', '', $name) . '"');
    readfile($path);
    exit;
}

/* ================= auth endpoints ================= */
function authCol(string $cn): array { $c = getCol($cn); if (!$c || $c['type'] !== 'auth') notFound(); return $c; }
function appUrl(): string {   // never derived from the (spoofable) Host header; set by the admin or captured at the first admin login
    $u = settings()['meta']['appURL'];
    return $u !== '' ? rtrim($u, '/') : '';
}
function captureAppUrl(): void {
    $s = settings();
    if ($s['meta']['appURL'] !== '') return;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $s['meta']['appURL'] = ($https ? 'https' : 'http') . '://' . $host . (defined('BASE') ? BASE : '');
    run("INSERT INTO _settings(k,v) VALUES('app',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v", [json_encode($s)]);
    settings(true);
}
function authResponse(?array $col, array $r, string $cname, ?array $meta = null) {
    $token = authToken($cname, $r, $cname === '_superusers' ? 86400 : 1209600);   // admin sessions last 24h
    unset($r['passwordHash'], $r['tokenKey']);
    out(['token' => $token, 'record' => $col ? fmt($col, $r) : $r] + ($meta !== null ? ['meta' => $meta] : []));
}
function authPassword(string $cn, array $b) {
    $identity = trim((string)($b['identity'] ?? '')); $pw = (string)($b['password'] ?? ''); $e = [];
    if ($identity === '') $e += verr('identity', 'required', MISSING);
    if ($pw === '') $e += verr('password', 'required', MISSING);
    if ($e) fail(400, E_FORM, $e);
    throttle('login:' . ip() . ':' . strtolower($identity), 10, 900, false);
    throttle('loginip:' . ip(), 40, 900, false);   // password spraying across many identities
    $col = null;
    if ($cn === '_superusers') $r = run('SELECT * FROM _superusers WHERE email=?', [$identity])->fetch();
    else {
        $col = authCol($cn);
        $allowed = array_merge(['email'], array_column(array_filter($col['fields'], fn($f) => !empty($f['unique']) && in_array($f['type'], ['text', 'email', 'phone'], true)), 'name'));
        $ff = (string)($b['identityField'] ?? 'email');
        $ft0 = null; foreach ($col['fields'] as $x) if ($x['name'] === $ff) $ft0 = $x['type'];
        if ($ft0 === 'phone' && ($pn = normIranPhone($identity)) !== null) $identity = $pn;   // 0917…, 917…, +98917… all find the same user
        elseif ($ff === 'phone' && ($pn = normPhone($identity))) $identity = $pn;
        if (!in_array($ff, $allowed, true)) fail(400, E_FORM, verr('identityField', 'invalid_value', 'Invalid value.'));
        $r = run('SELECT * FROM ' . q($col['name']) . ' WHERE ' . q($ff) . '=?', [$identity])->fetch();
    }
    $okPw = password_verify($pw, $r['passwordHash'] ?? DUMMY_HASH);   // always do the expensive hash check (no user-enumeration timing)
    if (!$r || !$okPw) { throttle('loginip:' . ip(), 40, 900); logEvent('warn', 'auth', 'Login failed', ['collection' => $cn, 'identity' => $identity, 'reason' => $r ? 'wrong_password' : 'user_not_found']); throttle('login:' . ip() . ':' . strtolower($identity), 10, 900); fail(400, 'Failed to authenticate.'); }
    logEvent('info', 'auth', 'Login ok', ['collection' => $cn, 'user' => $r['id']]);
    if ($cn === '_superusers') captureAppUrl();
    authResponse($col, $r, $col ? $col['name'] : '_superusers');
}
function emailRequest(array $col, array $b, string $kind) {
    $e = trim((string)($b['email'] ?? ''));
    if ($e === '') fail(400, E_VALIDATE, verr('email', 'required', MISSING));
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) fail(400, E_VALIDATE, verr('email', 'is_email', 'Must be a valid email address.'));
    throttle("mail:$kind:" . ip(), 10, 3600);
    throttle("mailt:$kind:" . strtolower($e), 5, 3600);
    $r = run('SELECT * FROM ' . q($col['name']) . ' WHERE email=?', [$e])->fetch();
    if ($r && !($kind === 'verify' && $r['verified'])) {
        $tok = jwt(['type' => $kind, 'col' => $col['name'], 'id' => $r['id'], 'k' => $r['tokenKey'], 'email' => $r['email']], $kind === 'verify' ? 259200 : 1800);
        $path = $kind === 'verify' ? 'confirm-verification' : 'confirm-password-reset';
        $base = appUrl(); $link = $base . '/#/auth/' . $path . '/' . $tok;
        sendMail($e, $kind === 'verify' ? 'Verify your email' : 'Reset your password', '<p>Hello,</p>' . ($base !== '' ? '<p><a href="' . htmlspecialchars($link) . '">Click here to continue</a></p>' : '') . '<p>Token: ' . $tok . '</p>');
    }
    out(null, 204);
}
function tokenRecord(array $col, string $token, string $kind): array {
    $p = jwtVerify($token);
    $bad = fn() => fail(400, E_VALIDATE, verr('token', 'invalid_token', 'Invalid or expired token.'));
    if ($token === '') fail(400, E_VALIDATE, verr('token', 'required', MISSING));
    if (!$p || ($p['type'] ?? '') !== $kind || ($p['col'] ?? '') !== $col['name']) $bad();
    $r = run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?', [$p['id']])->fetch();
    if (!$r || !hash_equals((string)$r['tokenKey'], (string)($p['k'] ?? ''))) $bad();
    return [$r, $p];
}
function pwCheck(array $b): array {
    $e = []; $pw = (string)($b['password'] ?? '');
    if ($pw === '') $e += verr('password', 'required', MISSING);
    elseif (strlen($pw) < 8 || strlen($pw) > 72) $e += verr('password', 'length_out_of_range', 'The length must be between 8 and 72.');
    if (($b['passwordConfirm'] ?? '') === '') $e += verr('passwordConfirm', 'required', MISSING);
    elseif (($b['passwordConfirm'] ?? '') !== $pw) $e += verr('passwordConfirm', 'values_mismatch', "Values don't match.");
    return $e;
}
function emailChangeRequest(array $col, array $b) {
    $a = authCtx();
    if (!$a) fail(401, E_NOAUTH);
    if ($a['su'] || $a['col'] !== $col['name']) fail(403, E_MODEL);
    $n = trim((string)($b['newEmail'] ?? ''));
    if ($n === '') fail(400, E_VALIDATE, verr('newEmail', 'required', MISSING));
    if (!filter_var($n, FILTER_VALIDATE_EMAIL)) fail(400, E_VALIDATE, verr('newEmail', 'is_email', 'Must be a valid email address.'));
    if (run('SELECT 1 FROM ' . q($col['name']) . ' WHERE email=?', [$n])->fetch()) fail(400, E_VALIDATE, verr('newEmail', 'not_unique', 'Email already exists.'));
    throttle('mail:change:' . ip(), 10, 3600);
    $r = run('SELECT tokenKey FROM ' . q($col['name']) . ' WHERE id=?', [$a['rec']['id']])->fetch();
    $tok = jwt(['type' => 'emailchange', 'col' => $col['name'], 'id' => $a['rec']['id'], 'k' => $r['tokenKey'], 'newEmail' => $n], 1800);
    sendMail($n, 'Confirm your new email', (appUrl() !== '' ? '<p><a href="' . htmlspecialchars(appUrl() . '/#/auth/confirm-email-change/' . $tok) . '">Confirm email change</a></p>' : '') . '<p>Token: ' . $tok . '</p>');
    out(null, 204);
}
function authConfirm(array $col, string $action, array $b) {
    $T = q($col['name']);
    if ($action === 'confirm-verification') {
        [$r] = tokenRecord($col, (string)($b['token'] ?? ''), 'verify');
        run("UPDATE $T SET verified=1 WHERE id=?", [$r['id']]);
    } elseif ($action === 'confirm-password-reset') {
        $e = pwCheck($b);
        if (($b['token'] ?? '') === '') $e = verr('token', 'required', MISSING) + $e;
        if ($e) fail(400, E_VALIDATE, $e);
        [$r] = tokenRecord($col, (string)$b['token'], 'reset');
        run("UPDATE $T SET passwordHash=?,tokenKey=?,verified=1,updated=? WHERE id=?", [password_hash((string)$b['password'], PASSWORD_DEFAULT), bin2hex(random_bytes(16)), now(), $r['id']]);
    } else {
        [$r, $p] = tokenRecord($col, (string)($b['token'] ?? ''), 'emailchange');
        if (!empty($r['passwordHash'])) {   // an account without a password proves the new e-mail with the token alone
            if (($b['password'] ?? '') === '') fail(400, E_VALIDATE, verr('password', 'required', MISSING));
            if (!password_verify((string)$b['password'], (string)$r['passwordHash'])) fail(400, E_VALIDATE, verr('password', 'invalid_password', 'Invalid password.'));
        }
        if (run("SELECT 1 FROM $T WHERE email=?", [$p['newEmail']])->fetch()) fail(400, E_VALIDATE, verr('token', 'invalid_token', 'Invalid or expired token.'));
        run("UPDATE $T SET email=?,tokenKey=?,verified=1,updated=? WHERE id=?", [$p['newEmail'], empty($r['passwordHash']) ? $r['tokenKey'] : bin2hex(random_bytes(16)), now(), $r['id']]);
    }
    out(null, 204);
}

/* ================= superusers ================= */
function superRoute(string $M, ?string $id, array $b) {
    needSu();
    $f = fn($r) => ['collectionId' => '_superusers', 'collectionName' => '_superusers', 'id' => $r['id'], 'created' => $r['created'], 'updated' => $r['created'], 'email' => $r['email'], 'emailVisibility' => true, 'verified' => true];
    if ($M === 'GET' && $id === null) {
        $page = max(1, (int)($_GET['page'] ?? 1)); $pp = min(1000, max(1, (int)($_GET['perPage'] ?? 30)));
        $tot = (int)run('SELECT COUNT(*) FROM _superusers')->fetchColumn();
        $rows = run("SELECT * FROM _superusers ORDER BY rowid DESC LIMIT $pp OFFSET " . (($page - 1) * $pp))->fetchAll();
        out(['page' => $page, 'perPage' => $pp, 'totalItems' => $tot, 'totalPages' => (int)ceil($tot / $pp), 'items' => array_map($f, $rows)]);
    }
    if ($M === 'POST' && $id === null) {
        fail(403, 'Creating superusers is disabled.');
        $e = pwCheck($b); $em = trim((string)($b['email'] ?? ''));
        if ($em === '') $e += verr('email', 'required', MISSING);
        elseif (!filter_var($em, FILTER_VALIDATE_EMAIL)) $e += verr('email', 'is_email', 'Must be a valid email address.');
        elseif (run('SELECT 1 FROM _superusers WHERE email=?', [$em])->fetch()) $e += verr('email', 'not_unique', 'The email is invalid or already in use.');
        if ($e) fail(400, 'Failed to create record.', $e);
        $nid = rid();
        run('INSERT INTO _superusers(id,email,passwordHash,created,tokenKey) VALUES(?,?,?,?,?)', [$nid, $em, password_hash((string)$b['password'], PASSWORD_DEFAULT), now(), bin2hex(random_bytes(16))]);
        out($f(run('SELECT * FROM _superusers WHERE id=?', [$nid])->fetch()));
    }
    $r = $id ? run('SELECT * FROM _superusers WHERE id=?', [$id])->fetch() : null;
    if (!$r) notFound();
    if ($M === 'GET') out($f($r));
    if ($M === 'PATCH') {
        $a0 = authCtx(); if (!empty($a0['rec']['mustChange']) && $id !== $a0['rec']['id']) fail(403, E_MODEL);
        $set = []; $ps = []; $e = [];
        if (isset($b['email'])) {
            if (!filter_var($b['email'], FILTER_VALIDATE_EMAIL)) $e += verr('email', 'is_email', 'Must be a valid email address.');
            elseif (run('SELECT 1 FROM _superusers WHERE email=? AND id!=?', [$b['email'], $id])->fetch()) $e += verr('email', 'not_unique', 'The email is invalid or already in use.');
            else { $set[] = 'email=?'; $ps[] = $b['email']; }
        }
        if (isset($b['password'])) {
            $e += pwCheck($b);
            $pw1 = (string)$b['password'];
            if (!$e && (strlen($pw1) < 10 || !preg_match('/[A-Za-z]/', $pw1) || !preg_match('/\d/', $pw1))) $e += verr('password', 'weak', 'Use at least 10 characters including letters and digits.');
            if (empty($a0['rec']['mustChange']) && !password_verify((string)($b['oldPassword'] ?? ''), (string)run('SELECT passwordHash FROM _superusers WHERE id=?', [$id])->fetchColumn())) $e += verr('oldPassword', 'invalid_old_password', 'Missing or invalid old password.');
            if (!$e) { $set[] = 'passwordHash=?'; $ps[] = password_hash((string)$b['password'], PASSWORD_DEFAULT); $set[] = 'tokenKey=?'; $ps[] = bin2hex(random_bytes(16)); $set[] = 'mustChange=?'; $ps[] = 0; }
        }
        if ($e) fail(400, 'Failed to update record.', $e);
        if ($set) run('UPDATE _superusers SET ' . implode(',', $set) . ' WHERE id=?', array_merge($ps, [$id]));
        if (isset($b['password'])) @unlink(DATA . '/INITIAL_ADMIN.txt');
        out($f(run('SELECT * FROM _superusers WHERE id=?', [$id])->fetch()));
    }
    if ($M === 'DELETE') {
        if ((int)run('SELECT COUNT(*) FROM _superusers')->fetchColumn() <= 1) fail(400, 'You are not allowed to delete the only superuser.');
        run('DELETE FROM _superusers WHERE id=?', [$id]);
        out(null, 204);
    }
    fail(405, 'Method Not Allowed.');
}

/* ================= realtime (SSE) ================= */
function rtConnect() {
    throttle('rt:' . ip(), 30, 60);
    ignore_user_abort(false); @set_time_limit(45);
    while (ob_get_level()) @ob_end_clean();
    header('Content-Type: text/event-stream'); header('Cache-Control: no-cache'); header('X-Accel-Buffering: no'); header('Connection: keep-alive');
    run('DELETE FROM _events WHERE t<?', [time() - 120]); run('DELETE FROM _clients WHERE t<?', [time() - 180]);
    $cid = rid();
    $last = (int)run('SELECT COALESCE(MAX(seq),0) FROM _events')->fetchColumn();
    run('INSERT INTO _clients(id,t,authId,token,subs) VALUES(?,?,?,?,?)', [$cid, time(), null, '', '[]']);
    echo "id: $cid\nevent: PB_CONNECT\ndata: " . json_encode(['clientId' => $cid]) . "\n\n"; @flush();
    $end = time() + 25; $ping = time();
    while (time() < $end && !connection_aborted()) {
        $cl = run('SELECT * FROM _clients WHERE id=?', [$cid])->fetch();
        if (!$cl) break;
        $evs = run('SELECT * FROM _events WHERE seq>? ORDER BY seq', [$last])->fetchAll();
        if ($evs) {
            $last = (int)end($evs)['seq'];
            $subs = json_decode((string)$cl['subs'], true) ?: [];
            if ($subs) {
                $GLOBALS['AUTH_OVR'] = authFromToken((string)$cl['token']);
                foreach ($evs as $e) rtDeliver($e, $subs, $cid);
                unset($GLOBALS['AUTH_OVR']);
            }
        }
        if (time() - $ping >= 10) { echo ": ping\n\n"; $ping = time(); }
        @flush(); sleep(1);
    }
    run('DELETE FROM _clients WHERE id=?', [$cid]);
    exit;
}
function rtDeliver(array $e, array $subs, string $cid): void {
    $col = getCol($e['col']);
    if (!$col) return;
    $rec = json_decode($e['rec'], true) ?: [];
    foreach ($subs as $s) {
        [$cn, $t] = array_pad(explode('/', (string)preg_replace('/\?.*$/', '', $s), 2), 2, '*');
        if (($cn !== $col['name'] && $cn !== $col['id'] && !($cn === dispName($col) && ($GLOBALS['FOLDER'] ?? null) === ($col['folder'] ?? null))) || ($t !== '*' && $t !== $e['rid'])) continue;
        if (!recAllowed($col, $rec, $t === '*' ? 'list' : 'view')) continue;
        echo "id: $cid\nevent: $s\ndata: " . json_encode(['action' => $e['action'], 'record' => fmt($col, $rec)], JSON_UNESCAPED_UNICODE) . "\n\n";
    }
}
function rtSubscribe(array $b) {
    $cid = (string)($b['clientId'] ?? '');
    if ($cid === '') fail(400, E_BAD, verr('clientId', 'required', MISSING));
    $cl = run('SELECT * FROM _clients WHERE id=?', [$cid])->fetch();
    if (!$cl) fail(404, 'Missing or invalid client id.');
    $a = authCtx(); $aid = $a ? $a['col'] . ':' . $a['rec']['id'] : '';
    if ($cl['authId'] !== null && $cl['authId'] !== $aid) fail(403, "The current and the previous request authorization don't match.");
    $subs = array_slice(array_values(array_filter(array_map(fn($s) => substr((string)$s, 0, 2500), (array)($b['subscriptions'] ?? [])))), 0, 1000);
    run('UPDATE _clients SET authId=?,token=?,subs=?,t=? WHERE id=?', [$aid, bearer(), json_encode($subs), time(), $cid]);
    out(null, 204);
}

/* ================= settings ================= */
function settingsDefaults(): array {
    return [
        'meta' => ['appName' => 'LiteBase', 'appURL' => '', 'senderName' => 'Support', 'senderAddress' => ''],
        'smtp' => ['enabled' => false, 'host' => 'smtp.gmail.com', 'port' => 587, 'username' => '', 'password' => '', 'tls' => false],
        'bale' => ['enabled' => false, 'apiAccessKey' => '', 'botId' => 0],
        'sms' => ['enabled' => false, 'providers' => []],
        'otp' => ['enabled' => true, 'length' => 6, 'duration' => 180, 'maxAttempts' => 5, 'signupMaxPerHour' => 100],
        'batch' => ['enabled' => false, 'maxRequests' => 50],
    ];
}
function settings(bool $reload = false): array {
    static $s = null;
    if ($s === null || $reload) {
        $r = run("SELECT v FROM _settings WHERE k='app'")->fetch();
        $s = array_replace_recursive(settingsDefaults(), $r ? (json_decode($r['v'], true) ?: []) : []);
        if (!empty($s['sms']['url'])) {   // migrate the old single-provider config
            if (empty($s['sms']['providers'])) $s['sms']['providers'] = [smsProv(['name' => 'Provider 1', 'enabled' => true] + $s['sms'])];
            foreach (['url', 'method', 'headers', 'body', 'message', 'successContains'] as $lk) unset($s['sms'][$lk]);
        }
    }
    return $s;
}
function maskedSettings(): array {
    $s = settings();
    $s['smtp']['password'] = ''; $s['bale']['apiAccessKey'] = '';
    return $s;
}
function saveSettings(array $b): array {
    $cur = settings(); $err = [];
    foreach (settingsDefaults() as $sec => $keys) {
        if (!isset($b[$sec]) || !is_array($b[$sec])) continue;
        foreach ($keys as $k => $def) {
            if (!array_key_exists($k, $b[$sec])) continue;
            $v = $b[$sec][$k];
            if ($sec === 'sms' && $k === 'providers') { $cur[$sec][$k] = array_slice(array_map('smsProv', array_values(array_filter((array)$v, 'is_array'))), 0, 10); continue; }
            if (in_array($k, ['password', 'apiAccessKey'], true) && $v === '') continue;   // keep existing secret
            if ($sec === 'smtp' && $k === 'password') $v = preg_replace('/\s+/', '', (string)$v);   // Google shows app passwords with spaces
            $cur[$sec][$k] = is_bool($def) ? filter_var($v, FILTER_VALIDATE_BOOLEAN) : (is_int($def) ? (int)$v : trim((string)$v));
        }
    }
    $bad = function (string $sec, string $k, string $code, string $msg) use (&$err) { $err[$sec][$k] = ['code' => "validation_$code", 'message' => $msg]; };
    if ($cur['meta']['senderAddress'] !== '' && !filter_var($cur['meta']['senderAddress'], FILTER_VALIDATE_EMAIL)) $bad('meta', 'senderAddress', 'is_email', 'Must be a valid email address.');
    if ($cur['meta']['appURL'] !== '' && !filter_var($cur['meta']['appURL'], FILTER_VALIDATE_URL)) $bad('meta', 'appURL', 'is_url', 'Must be a valid URL.');
    if ($cur['smtp']['enabled'] && $cur['smtp']['host'] === '') $bad('smtp', 'host', 'required', MISSING);
    if ($cur['smtp']['enabled'] && ($cur['smtp']['port'] < 1 || $cur['smtp']['port'] > 65535)) $bad('smtp', 'port', 'invalid_value', 'Must be a valid port.');
    if ($cur['bale']['enabled'] && $cur['bale']['apiAccessKey'] === '') $bad('bale', 'apiAccessKey', 'required', MISSING);
    if ($cur['bale']['enabled'] && $cur['bale']['botId'] <= 0) $bad('bale', 'botId', 'required', MISSING);
    foreach ($cur['sms']['providers'] as $i => $pv) {
        if ($pv['url'] === '') $bad('sms', "providers.$i.url", 'required', MISSING);
        elseif (!preg_match('~^https?://~i', $pv['url'])) $bad('sms', "providers.$i.url", 'is_url', 'Must be a valid URL (http/https).');
        if (!in_array($pv['method'], ['GET', 'POST', 'PUT', 'PATCH'], true)) $bad('sms', "providers.$i.method", 'invalid_value', 'Must be GET, POST, PUT or PATCH.');
    }
    if ($cur['sms']['enabled'] && !array_filter($cur['sms']['providers'], fn($p) => $p['enabled'])) $bad('sms', 'providers', 'required', 'Enable at least one SMS provider.');
    if ($cur['otp']['length'] < 4 || $cur['otp']['length'] > 10) $bad('otp', 'length', 'invalid_value', 'Must be between 4 and 10.');
    if ($cur['otp']['duration'] < 30 || $cur['otp']['duration'] > 3600) $bad('otp', 'duration', 'invalid_value', 'Must be between 30 and 3600.');
    if ($cur['otp']['maxAttempts'] < 1 || $cur['otp']['maxAttempts'] > 20) $bad('otp', 'maxAttempts', 'invalid_value', 'Must be between 1 and 20.');
    if ($cur['otp']['signupMaxPerHour'] < 1 || $cur['otp']['signupMaxPerHour'] > 100000) $bad('otp', 'signupMaxPerHour', 'invalid_value', 'Must be between 1 and 100000.');
    if ($cur['batch']['maxRequests'] < 1 || $cur['batch']['maxRequests'] > 1000) $bad('batch', 'maxRequests', 'invalid_value', 'Must be between 1 and 1000.');
    if ($err) fail(400, 'Failed to update settings.', $err);
    run("INSERT INTO _settings(k,v) VALUES('app',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v", [json_encode($cur)]);
    settings(true);
    logEvent('info', 'settings', 'Settings updated', ['sections' => array_keys(array_filter($b, 'is_array'))]);
    return maskedSettings();
}
function settingsRoute(string $M, ?string $r2, ?string $r3, array $b) {
    needSu();
    if ($r2 === null) {
        if ($M === 'GET') out(maskedSettings());
        if ($M === 'PATCH') out(saveSettings($b));
        fail(405, 'Method Not Allowed.');
    }
    if ($r2 === 'log' && $M === 'GET') {
        [$items] = logScan(logFiles(gmdate('Y-m-d'), 3), ['level' => [], 'type' => ['mail', 'bale', 'sms', 'otp'], 'rid' => '', 'method' => '', 'status' => '', 'q' => ''], 0, 40);
        out(['lines' => array_map(fn($r) => ($r['t'] ?? '') . ' [' . ($r['level'] ?? '') . '] ' . ($r['type'] ?? '') . ': ' . ($r['msg'] ?? '') . ' ' . json_encode(array_diff_key($r, array_flip(['t', 'rid', 'level', 'type', 'msg'])), JSON_UNESCAPED_UNICODE), $items)]);
    }
    if ($r2 === 'test' && $M === 'POST') {
        if ($r3 === 'email') {
            $to = trim((string)($b['email'] ?? ''));
            if ($to === '') fail(400, 'Failed to send the test email.', verr('email', 'required', MISSING));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) fail(400, 'Failed to send the test email.', verr('email', 'is_email', 'Must be a valid email address.'));
            try { sendMail($to, 'LiteBase test email', '<p>Your email settings work.</p>', true); }
            catch (Throwable $e) { fail(400, 'Failed to send the test email.', ['email' => ['code' => 'validation_send_failed', 'message' => $e->getMessage()]]); }
            out(null, 204);
        }
        if ($r3 === 'sms') {
            $ph = normPhone((string)($b['phone'] ?? ''));
            if (!$ph) fail(400, 'Failed to send the test SMS.', verr('phone', 'invalid_phone', 'Must be a valid phone number (e.g. 98912XXXXXXX).'));
            $only = isset($b['provider']) && is_array($b['provider']) ? smsProv($b['provider']) : null;   // test an unsaved provider exactly as typed
            if ($only !== null && $only['url'] === '') fail(400, 'Failed to send the test SMS.', verr('url', 'required', MISSING));
            if ($only === null && !smsReady()) fail(400, 'Failed to send the test SMS.', ['sms' => ['code' => 'validation_not_configured', 'message' => 'No SMS provider is enabled/configured.']]);
            [$ok, $c, $d] = smsSend($ph, (string)random_int(100000, 999999), $only);
            if (!$ok) fail(400, 'Failed to send the test SMS.', ['sms' => ['code' => 'validation_send_failed', 'message' => "HTTP $c: $d"]]);
            out(null, 204);
        }
        if ($r3 === 'bale') {
            $ph = normPhone((string)($b['phone'] ?? ''));
            if (!$ph) fail(400, 'Failed to send the test Bale message.', verr('phone', 'invalid_phone', 'Must be a valid phone number (e.g. 98912XXXXXXX).'));
            if (!baleReady()) fail(400, 'Failed to send the test Bale message.', ['bale' => ['code' => 'validation_not_configured', 'message' => 'Bale messaging is not enabled/configured.']]);
            [$ok, $c, $d] = baleSend($ph, (string)random_int(100000, 999999));
            if (!$ok) fail(400, 'Failed to send the test Bale message.', ['phone' => ['code' => 'validation_send_failed', 'message' => "[$c] $d"]]);
            out(null, 204);
        }
    }
    notFound();
}

/* ================= email (SMTP / Gmail) ================= */
function smtpSend(array $c, string $from, string $fromName, string $to, string $subject, string $html): void {
    $fp = @stream_socket_client(($c['tls'] ? 'ssl://' : 'tcp://') . $c['host'] . ':' . (int)$c['port'], $en, $es, 15);
    if (!$fp) throw new RuntimeException("SMTP connect failed: $es (errno $en)");
    stream_set_timeout($fp, 15);
    $cmd = function (string $s, string $ok) use ($fp): string {
        if ($s !== '') fwrite($fp, $s . "\r\n");
        $r = '';
        while (($l = fgets($fp, 515)) !== false) { $r .= $l; if (isset($l[3]) && $l[3] === ' ') break; }
        $GLOBALS['SMTP_TRACE'][] = substr(trim(str_replace(["\r", "\n"], ' ', $r)), 0, 200);
        if (!str_starts_with($r, $ok)) throw new RuntimeException('SMTP error after "' . (preg_match('/^(EHLO|STARTTLS|DATA|MAIL FROM|RCPT TO|AUTH LOGIN|QUIT)/', $s, $mm) ? $mm[1] : ($s === '' ? 'server reply' : '(credentials)')) . '": ' . trim($r));
        return $r;
    };
    $cmd('', '220'); $cmd('EHLO litebase', '250');
    if (!$c['tls']) {
        $cmd('STARTTLS', '220');
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('SMTP STARTTLS failed');
        $cmd('EHLO litebase', '250');
    }
    if ($c['username'] !== '') { $cmd('AUTH LOGIN', '334'); $cmd(base64_encode($c['username']), '334'); $cmd(base64_encode($c['password']), '235'); }
    $cmd("MAIL FROM:<$from>", '250'); $cmd("RCPT TO:<$to>", '25'); $cmd('DATA', '354');
    $msg = 'From: =?UTF-8?B?' . base64_encode($fromName) . "?= <$from>\r\nTo: <$to>\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nDate: " . gmdate('r')
        . "\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@litebase>\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html));
    fwrite($fp, $msg . "\r\n.\r\n");
    $cmd('', '250');
    fwrite($fp, "QUIT\r\n"); fclose($fp);
}
function sendMail(string $to, string $subject, string $html, bool $throw = false): bool {
    $GLOBALS['SMTP_TRACE'] = [];
    $S = settings(); $sm = $S['smtp']; $via = $sm['enabled'] ? 'smtp:' . $sm['host'] . ':' . $sm['port'] : 'php mail()'; $t = microtime(true); $from = '';
    try {
        $host = preg_replace('/^www\./', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $from = $S['meta']['senderAddress'] ?: ($sm['username'] ?: (MAIL_FROM ?: "noreply@$host"));
        $name = $S['meta']['senderName'];
        if ($sm['enabled']) smtpSend($sm, $from, $name, $to, $subject, $html);
        else {
            $hdr = 'From: =?UTF-8?B?' . base64_encode($name) . "?= <$from>\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8";
            if (!@mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $html, $hdr)) throw new RuntimeException('mail() returned false (server mail not configured?)');
        }
        logEvent('info', 'mail', 'Email sent', ['to' => $to, 'subject' => $subject, 'via' => $via, 'from' => $from, 'smtp_replies' => $GLOBALS['SMTP_TRACE'] ?? [], 'ms' => (int)((microtime(true) - $t) * 1000)]);
        return true;
    } catch (Throwable $e) {
        logEvent('error', 'mail', 'Email send FAILED: ' . $e->getMessage(), ['to' => $to, 'subject' => $subject, 'via' => $via, 'from' => $from, 'exception' => get_class($e), 'file' => basename($e->getFile()), 'line' => $e->getLine(), 'smtp_replies' => $GLOBALS['SMTP_TRACE'] ?? [], 'ms' => (int)((microtime(true) - $t) * 1000)]);
        if ($throw) throw $e;
        return false;
    }
}

/* ================= Bale (Safir) ================= */
function normIranPhone(string $raw, bool $mobileOnly = false): ?string {   // any accepted format → "+98" + 10 digits, or null
    $raw = trim(strtr(str_replace("\xC2\xA0", ' ', $raw), ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']));
    if (preg_match('/[^\d\s\-().+]/', $raw)) return null;
    $plus = str_starts_with($raw, '+');
    $pc = substr_count($raw, '+');
    if ($pc > 1 || ($pc === 1 && !$plus)) return null;
    $d = (string)preg_replace('/\D+/', '', $raw);
    $n = strlen($d);
    if ($plus) { if ($n !== 12 || !str_starts_with($d, '98')) return null; $nsn = substr($d, 2); }
    elseif ($n === 10) $nsn = $d;
    elseif ($n === 11 && $d[0] === '0') $nsn = substr($d, 1);
    elseif ($n === 12 && str_starts_with($d, '98')) $nsn = substr($d, 2);
    elseif ($n === 14 && str_starts_with($d, '0098')) $nsn = substr($d, 4);
    else return null;
    if (!preg_match($mobileOnly ? '/^9\d{9}$/' : '/^[1-9]\d{9}$/', $nsn)) return null;
    return '+98' . $nsn;
}
function normPhone(string $p): ?string {   // Iranian MOBILE number as "98912…" (the format Bale / SMS providers want)
    $e = normIranPhone($p, true);
    return $e === null ? null : substr($e, 1);
}
function phoneFieldOf(array $col): array {   // [field name, is a "phone"-type field?] used by OTP and identity login
    foreach ($col['fields'] as $f) if ($f['type'] === 'phone' && $f['name'] === 'phone') return ['phone', true];
    foreach ($col['fields'] as $f) if ($f['type'] === 'phone') return [$f['name'], true];
    foreach ($col['fields'] as $f) if ($f['name'] === 'phone') return ['phone', false];   // legacy text field named phone
    return [null, false];
}
function baleReady(): bool {
    $b = settings()['bale'];
    return $b['enabled'] && $b['apiAccessKey'] !== '' && (int)$b['botId'] > 0;
}
function baleSendRaw(string $phone, string $otp): array {   // returns [ok, errorCode, description]
    $b = settings()['bale'];
    $payload = json_encode(['request_id' => bin2hex(random_bytes(10)), 'bot_id' => (int)$b['botId'], 'phone_number' => $phone, 'message_data' => ['otp_message' => ['otp' => $otp]]]);
    $url = 'https://safir.bale.ai/api/v3/send_message';
    $hdr = ['api-access-key: ' . $b['apiAccessKey'], 'Content-Type: application/json'];
    $http = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 15]);
        $res = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $hdr), 'content' => $payload, 'timeout' => 15, 'ignore_errors' => true]]);
        $res = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/ (\d{3})/', $http_response_header[0], $m)) $http = (int)$m[1];
    }
    $j = json_decode((string)$res, true);
    if (!is_array($j)) return [false, 0, "No valid response from Bale (HTTP $http) body=" . substr(trim((string)$res), 0, 300)];
    if (!empty($j['error_data'])) { $e = $j['error_data'][0] ?? []; return [false, (int)($e['code'] ?? 0), (string)($e['description'] ?? 'unknown error')]; }
    if (!empty($j['message_id'])) return [true, 0, 'message_id=' . $j['message_id']];
    return [false, 0, "Unexpected response from Bale (HTTP $http)"];
}

/* ================= SMS (custom HTTP provider) ================= */
function smsProv(array $p): array {
    return ['name' => substr(trim((string)($p['name'] ?? '')), 0, 60), 'enabled' => filter_var($p['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN), 'url' => trim((string)($p['url'] ?? '')),
        'method' => strtoupper(trim((string)($p['method'] ?? 'POST'))), 'headers' => trim((string)($p['headers'] ?? '')), 'body' => trim((string)($p['body'] ?? '')),
        'message' => trim((string)($p['message'] ?? '')) ?: 'Your code: {{code}}', 'successContains' => trim((string)($p['successContains'] ?? ''))];
}
function smsProviders(): array {
    $c = settings()['sms'];
    return empty($c['enabled']) ? [] : array_values(array_filter($c['providers'] ?? [], fn($p) => !empty($p['enabled']) && ($p['url'] ?? '') !== ''));
}
function smsReady(): bool { return count(smsProviders()) > 0; }
function maskUrl(string $u): string {
    $x = parse_url($u) ?: [];
    $path = implode('/', array_map(fn($seg) => strlen($seg) >= 10 ? substr($seg, 0, 3) . '***' : $seg, explode('/', (string)($x['path'] ?? ''))));
    return ($x['scheme'] ?? '') . '://' . ($x['host'] ?? '') . $path;
}
function smsRender(string $tpl, array $vars, string $mode): string {
    return (string)preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', function ($m) use ($vars, $mode) {
        $v = (string)($vars[$m[1]] ?? '');
        return $mode === 'json' ? substr((string)json_encode($v, JSON_UNESCAPED_UNICODE), 1, -1) : (($mode === 'url' || $mode === 'form') ? rawurlencode($v) : $v);
    }, $tpl);
}
function smsSendOne(array $c, string $phone, string $code): array {   // returns [ok, httpStatus, responseSnippet]
    $S = settings();
    $base = ['code' => $code, 'otp' => $code, 'appName' => $S['meta']['appName']];
    $vars = $base + ['phone' => $phone, 'phone0' => '0' . substr($phone, 2), 'phone_plus' => '+' . $phone, 'message' => smsRender($c['message'], $base, 'raw')];
    $hdrs = []; $json = false; $form = false;
    foreach (preg_split('/\r?\n/', (string)$c['headers']) as $l) {
        $l = trim($l);
        if ($l === '' || !str_contains($l, ':')) continue;
        [$k, $v] = array_map('trim', explode(':', $l, 2));
        if (strtolower($k) === 'content-type') { $json = str_contains(strtolower($v), 'json'); $form = str_contains(strtolower($v), 'x-www-form-urlencoded'); }
        $hdrs[] = $k . ': ' . smsRender($v, $vars, 'raw');
    }
    $body = trim((string)$c['body']);
    if ($body !== '' && !$json && !$form && ($body[0] === '{' || $body[0] === '[')) { $json = true; $hdrs[] = 'Content-Type: application/json'; }
    $url = smsRender((string)$c['url'], $vars, 'url');
    $body = smsRender($body, $vars, $json ? 'json' : ($form ? 'form' : 'raw'));
    $method = strtoupper((string)$c['method']); $http = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $o = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdrs, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => 0];
        if ($body !== '' && $method !== 'GET') $o[CURLOPT_POSTFIELDS] = $body;
        curl_setopt_array($ch, $o);
        $res = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($res === false) $res = 'curl: ' . curl_error($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $hdrs), 'content' => $method === 'GET' ? '' : $body, 'timeout' => 15, 'ignore_errors' => true]]);
        $res = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/ (\d{3})/', $http_response_header[0], $m)) $http = (int)$m[1];
    }
    $ok = $http >= 200 && $http < 300 && ($c['successContains'] === '' || str_contains((string)$res, (string)$c['successContains']));
    return [$ok, $http, substr(trim((string)$res), 0, 1000)];
}

/* ================= OTP (email / Bale / SMS) ================= */
function otpRequest(array $col, array $b) {
    $S = settings();
    if (!$S['otp']['enabled']) fail(400, 'The collection is not configured to allow OTP authentication.');
    $email = trim((string)($b['email'] ?? '')); $phoneRaw = trim((string)($b['phone'] ?? '')); $channel = (string)($b['channel'] ?? '');
    if ($channel === '') $channel = ($phoneRaw !== '' && $email === '') ? (baleReady() ? 'bale' : 'sms') : 'email';
    if (!in_array($channel, ['email', 'bale', 'sms'], true)) fail(400, E_VALIDATE, verr('channel', 'invalid_value', 'Invalid value.'));
    $ph = null;
    if ($channel === 'email') {
        if ($email === '') fail(400, E_VALIDATE, verr('email', 'required', MISSING));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail(400, E_VALIDATE, verr('email', 'is_email', 'Must be a valid email address.'));
        $key = strtolower($email);
    } else {
        if ($phoneRaw === '') fail(400, E_VALIDATE, verr('phone', 'required', MISSING));
        $ph = normPhone($phoneRaw);
        if (!$ph) fail(400, E_VALIDATE, verr('phone', 'invalid_phone', 'Must be a valid phone number (e.g. 98912XXXXXXX).'));
        if ($channel === 'bale' ? !baleReady() : !smsReady()) fail(400, 'Failed to send the OTP message. The ' . $channel . ' channel is not configured.');
        $key = $ph;
    }
    throttle('otp:' . ip() . ':' . $key, 5, 900, true, "You've send too many OTP requests, please try again later.");
    throttle('otpt:' . $key, 10, 3600, true, "You've send too many OTP requests, please try again later.");   // per target, any IP (SMS/e-mail bombing)
    $T = q($col['name']);
    [$pf, $ptyped] = phoneFieldOf($col);
    $r = $channel === 'email' ? run("SELECT * FROM $T WHERE email=? COLLATE NOCASE", [$email])->fetch() : ($pf ? run("SELECT * FROM $T WHERE " . q($pf) . '=?', [$ptyped ? '+' . $ph : $ph])->fetch() : false);
    $signup = !$r && !empty($col['options']['otpSignup']) && ($channel === 'email' || $pf);   // unknown target + sign-up enabled → a real code is sent and the account is created at verification
    if ($signup) {   // protect the SMS/e-mail budget: new-account codes are capped per IP/day and globally per hour
        try {
            throttle('otpnew:' . ip(), 20, 86400);
            throttle('otpnew:all', (int)$S['otp']['signupMaxPerHour'], 3600);
        } catch (ApiError $x) {   // over budget: answer exactly like before (no 429 → no way to tell new from known numbers) but send nothing
            $signup = false;
            logEvent('warn', 'security', 'OTP sign-up budget exceeded: code NOT sent', ['target' => $key, 'ip' => ip()]);
        }
    }
    $len = (int)$S['otp']['length']; $code = '';
    for ($i = 0; $i < $len; $i++) $code .= (string)random_int(0, 9);
    $id = rid();
    run('DELETE FROM _otps WHERE created<?', [time() - (int)$S['otp']['duration'] - 60]);
    run('INSERT INTO _otps(id,col,rid,hash,channel,sentTo,created,attempts,signup) VALUES(?,?,?,?,?,?,?,0,?)', [$id, $col['name'], $r ? $r['id'] : null, hash_hmac('sha256', $id . $code, secret()), $channel, $key, time(), $signup ? 1 : 0]);
    logEvent('info', 'otp', 'OTP requested', ['collection' => $col['name'], 'channel' => $channel, 'target' => $key, 'user_found' => (bool)$r, 'signup' => $signup, 'otpId' => $id, 'expires_in_s' => (int)$S['otp']['duration']]);
    if ($r || $signup) {   // unknown targets get an otpId too (enumeration protection)
        $to = $r ? (string)($r['email'] ?? '') : $email;
        if ($channel === 'email' && $to !== '') {
            $mins = (int)ceil($S['otp']['duration'] / 60);
            sendMail($to, 'Your verification code', "<div dir=\"rtl\" style=\"font-family:Tahoma,Arial\"><p>کد یک‌بارمصرف شما: <b style=\"font-size:20px\">$code</b></p><p>این کد تا $mins دقیقه معتبر است.</p></div><p>Your one-time code: <b>$code</b> (valid for $mins min)</p>");
        } elseif ($channel === 'bale') {
            [$ok, $c, $d] = baleSend((string)$ph, $code);
        } elseif ($channel === 'sms') {
            [$ok, $c, $d] = smsSend((string)$ph, $code);
        }
    }
    out(['otpId' => $id]);
}
function otpCreateUser(array $col, string $channel, string $key): ?array {
    $T = q($col['name']); [$pf, $pt] = phoneFieldOf($col); $id = rid(); $n = now();
    $row = ['id' => $id, 'created' => $n, 'updated' => $n, 'verified' => $channel === 'email' ? 1 : 0, 'emailVisibility' => 0, 'tokenKey' => bin2hex(random_bytes(16))];
    if ($channel === 'email') $row['email'] = $key;
    elseif ($pf) $row[$pf] = $pt ? '+' . $key : $key;
    else return null;
    try {
        run("INSERT INTO $T (" . implode(',', array_map('q', array_keys($row))) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
    } catch (PDOException $e) { return null; }   // lost a race on the UNIQUE index → the caller looks the user up again
    $rec = run("SELECT * FROM $T WHERE id=?", [$id])->fetch();
    if (!$rec) return null;
    emitEvent($col, $rec, 'create');
    logEvent('info', 'otp', 'Account created via OTP', ['collection' => $col['name'], 'channel' => $channel, 'user' => $id]);
    return $rec;
}
function otpAuth(array $col, array $b) {
    $e = []; $oid = (string)($b['otpId'] ?? ''); $pw = (string)($b['password'] ?? '');
    if ($oid === '') $e += verr('otpId', 'required', MISSING);
    if ($pw === '') $e += verr('password', 'required', MISSING);
    if ($e) fail(400, 'Failed to authenticate.', $e);
    $S = settings()['otp'];
    if (!$S['enabled']) fail(400, 'The collection is not configured to allow OTP authentication.');
    throttle('otpv:' . ip(), 20, 900, false);
    $bad = function (string $why = 'invalid') use ($oid, $col) { logEvent('warn', 'otp', 'OTP verification failed', ['otpId' => $oid, 'collection' => $col['name'], 'reason' => $why]); throttle('otpv:' . ip(), 20, 900); fail(400, 'Failed to authenticate.'); };
    $o = run('SELECT * FROM _otps WHERE id=? AND col=?', [$oid, $col['name']])->fetch();
    if (!$o || time() - (int)$o['created'] > (int)$S['duration']) { if ($o) run('DELETE FROM _otps WHERE id=?', [$oid]); $bad(!$o ? 'otp_not_found' : 'expired'); }
    if (!$o['rid'] && empty($o['signup'])) { run('DELETE FROM _otps WHERE id=?', [$oid]); $bad('unknown_user'); }
    if ((int)$o['attempts'] >= (int)$S['maxAttempts']) { run('DELETE FROM _otps WHERE id=?', [$oid]); $bad('too_many_attempts'); }
    if (!hash_equals((string)$o['hash'], hash_hmac('sha256', $oid . $pw, secret()))) { run('UPDATE _otps SET attempts=attempts+1 WHERE id=?', [$oid]); $bad('wrong_code'); }
    run('DELETE FROM _otps WHERE id=?', [$oid]);
    $T = q($col['name']);
    $r = $o['rid'] ? run("SELECT * FROM $T WHERE id=?", [$o['rid']])->fetch() : false;
    $isNew = false;
    if (!$r && !empty($o['signup'])) {   // OTP sign-up: the code proves ownership of the phone / e-mail → create the account now (no e-mail / password needed)
        [$pf, $pt] = phoneFieldOf($col);
        $find = fn() => $o['channel'] === 'email' ? run("SELECT * FROM $T WHERE email=? COLLATE NOCASE", [$o['sentTo']])->fetch() : ($pf ? run("SELECT * FROM $T WHERE " . q($pf) . '=?', [$pt ? '+' . $o['sentTo'] : $o['sentTo']])->fetch() : false);
        $r = $find();   // someone may have registered in the meantime → simply log in
        if (!$r) { $r = otpCreateUser($col, (string)$o['channel'], (string)$o['sentTo']); $isNew = (bool)$r; if (!$r) $r = $find(); }
    }
    if (!$r) $bad('user_missing');
    if ($o['channel'] === 'email' && !$r['verified']) { run("UPDATE $T SET verified=1 WHERE id=?", [$r['id']]); $r['verified'] = 1; }
    logEvent('info', 'otp', 'OTP verified', ['otpId' => $oid, 'collection' => $col['name'], 'channel' => $o['channel'], 'user' => $r['id'], 'is_new' => $isNew]);
    authResponse($col, $r, $col['name'], ['isNew' => $isNew]);
}

/* ================= `fields` query param (nested paths + :excerpt) ================= */
function isList(array $a): bool { return $a === [] || array_keys($a) === range(0, count($a) - 1); }
function excerptText(string $s, int $n, bool $ell): string {
    $t = trim((string)preg_replace('/\s+/', ' ', strip_tags($s)));
    if (mb_strlen($t) > $n) { $t = rtrim(mb_substr($t, 0, $n)); if ($ell) $t .= '...'; }
    return $t;
}
function pickFields($v, array $sels, int $d = 0) {
    if (!is_array($v)) return $v;
    if ($v && isList($v) && is_array($v[0] ?? null)) return array_map(fn($x) => pickFields($x, $sels, $d), $v);
    $star = false; $sub = [];
    foreach ($sels as [$segs, $mod]) {
        $h = $segs[$d] ?? null;
        if ($h === null) continue;
        if ($h === '*') { $star = true; continue; }
        $sub[$h][] = [$segs, $mod];
    }
    $out = [];
    foreach ($v as $k => $val) {
        if (!isset($sub[$k]) && !$star) continue;
        $leaf = null; $deeper = [];
        foreach ($sub[$k] ?? [] as [$segs, $mod]) { if (count($segs) === $d + 1) $leaf = $mod ?? true; else $deeper[] = [$segs, $mod]; }
        if ($deeper) $val = pickFields($val, $deeper, $d + 1);
        elseif (is_array($leaf) && is_string($val)) $val = excerptText($val, $leaf[0], $leaf[1]);
        $out[$k] = $val;
    }
    return $out;
}
function applyFields(array $r, string $spec): array {
    $sels = [];
    foreach (explode(',', $spec) as $s) {
        $s = trim($s);
        if ($s === '') continue;
        $mod = null;
        if (preg_match('/^(.*):excerpt\((\d+)(?:\s*,\s*(true|false))?\)$/', $s, $m)) { $s = $m[1]; $mod = [(int)$m[2], ($m[3] ?? '') === 'true']; }
        $sels[] = [explode('.', $s), $mod];
    }
    return $sels ? pickFields($r, $sels) : $r;
}

/* ================= batch ================= */
function batch(array $body) {
    $S = settings()['batch'];
    if (!$S['enabled']) fail(403, 'Batch requests are not allowed.');
    if (isset($body['@jsonPayload'])) $body = json_decode((string)$body['@jsonPayload'], true) ?: [];
    $reqs = $body['requests'] ?? null;
    if (!is_array($reqs) || !$reqs) fail(400, 'Batch transaction failed.', ['requests' => ['code' => 'validation_required', 'message' => MISSING]]);
    if (count($reqs) > (int)$S['maxRequests']) fail(400, 'Batch transaction failed.', ['requests' => ['code' => 'validation_length_too_long', 'message' => 'The number of requests must be less or equal to ' . (int)$S['maxRequests'] . '.']]);
    $pdo = db(); $pdo->beginTransaction();
    $GLOBALS['CAPTURE'] = true; $getBak = $_GET; $methodBak = $_SERVER['REQUEST_METHOD'];
    $res = [];
    $restore = function () use ($getBak, $methodBak) { $GLOBALS['CAPTURE'] = false; $_GET = $getBak; $_SERVER['REQUEST_METHOD'] = $methodBak; };
    try {
        foreach ($reqs as $i => $rq) {
            $method = strtoupper((string)($rq['method'] ?? ''));
            $u = parse_url((string)($rq['url'] ?? '')) ?: [];
            $_GET = []; if (!empty($u['query'])) parse_str($u['query'], $_GET);
            $seg = array_pad(array_map('rawurldecode', explode('/', trim((string)($u['path'] ?? ''), '/'))), 6, null);
            $_SERVER['REQUEST_METHOD'] = $method;
            $okRoute = $seg[0] === 'api' && $seg[1] === 'collections' && $seg[3] === 'records' && in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true);
            if (!$okRoute) { $r = ['status' => 400, 'body' => ['status' => 400, 'message' => E_BAD, 'data' => new stdClass]]; }
            else {
                try { route($method, $seg, is_array($rq['body'] ?? null) ? $rq['body'] : [], []); $r = ['status' => 200, 'body' => null]; }
                catch (Captured $c) { $r = ['status' => $c->status, 'body' => $c->payload]; }
                catch (ApiError $e) { $r = ['status' => $e->status, 'body' => ['status' => $e->status, 'message' => $e->getMessage(), 'data' => (object)$e->data]]; }
            }
            if ($r['status'] >= 400) throw new BatchFail($i, $r);
            $res[] = $r;
        }
        $pdo->commit();
    } catch (BatchFail $f) {
        $pdo->rollBack(); $restore();
        fail(400, 'Batch transaction failed.', ['requests' => [(string)$f->idx => ['code' => 'batch_request_failed', 'message' => 'Batch request failed.', 'response' => $f->res['body']]]]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $restore(); throw $e;
    }
    $restore();
    out($res);
}

/* ================= diagnostics (only while default admin password is unchanged, or DB broken) ================= */
function debugAllowed(): bool {
    $GLOBALS['NOSQLLOG'] = true;
    try { return (int)run('SELECT COUNT(*) FROM _superusers WHERE mustChange=1')->fetchColumn() > 0; } catch (Throwable $x) { return true; } finally { unset($GLOBALS['NOSQLLOG']); }
}
function diagChecks(): array {
    $c = ['litebase' => VERSION, 'php' => PHP_VERSION, 'pdo_sqlite' => extension_loaded('pdo_sqlite'), 'mbstring' => extension_loaded('mbstring'), 'openssl' => extension_loaded('openssl'),
          'curl' => function_exists('curl_init'), 'fileinfo' => function_exists('mime_content_type'),
          'data_dir_writable' => is_dir(DATA) ? is_writable(DATA) : is_writable(__DIR__), 'script_dir' => basename(__DIR__)];
    try { $c['sqlite'] = db()->query('select sqlite_version()')->fetchColumn(); db()->query("SELECT json_array_length('[1]')"); $c['json1'] = true; }
    catch (Throwable $e) { $c['db_error'] = get_class($e) . ': ' . $e->getMessage(); }
    [$items] = logScan(logFiles(gmdate('Y-m-d'), 2), ['level' => ['error', 'warn'], 'type' => [], 'rid' => '', 'method' => '', 'status' => '', 'q' => ''], 0, 15);
    $c['recent_events'] = array_map(fn($r) => ($r['t'] ?? '') . ' [' . ($r['level'] ?? '') . '] ' . ($r['type'] ?? '') . ': ' . ($r['msg'] ?? '') . (isset($r['file']) ? ' @ ' . $r['file'] . ':' . ($r['line'] ?? '') : ''), $items);
    return $c;
}

/* ================= log console API ================= */
function logFiles(string $from, int $days): array {
    $out = []; $t = strtotime($from . ' 00:00:00 UTC') ?: time();
    for ($i = 0; $i < $days; $i++) { $f = DATA . '/logs/app-' . gmdate('Y-m-d', $t - $i * 86400) . '.log'; if (is_file($f)) $out[] = $f; }
    return $out;
}
function logMatch(array $r, array $f): bool {
    if ($f['level'] && !in_array($r['level'] ?? '', $f['level'], true)) return false;
    if ($f['type'] && !in_array($r['type'] ?? '', $f['type'], true)) return false;
    if ($f['rid'] !== '' && ($r['rid'] ?? '') !== $f['rid']) return false;
    if ($f['method'] !== '' && strtoupper((string)($r['method'] ?? '')) !== $f['method']) return false;
    if ($f['status'] !== '') {
        $s = (int)($r['status'] ?? 0);
        if (preg_match('/^(\d)xx$/', $f['status'], $m)) { if (intdiv($s, 100) !== (int)$m[1]) return false; }
        elseif ($s !== (int)$f['status']) return false;
    }
    return true;
}
function logScan(array $files, array $flt, int $skip, int $take, ?array &$stats = null): array {
    $items = []; $total = 0;
    $stats = ['error' => 0, 'warn' => 0, 'info' => 0, 'debug' => 0, '2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0];
    foreach ($files as $f) {
        $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $ln = $lines[$i];
            if (preg_match('/"level":"(\w+)"/', $ln, $m) && isset($stats[$m[1]])) $stats[$m[1]]++;
            if (str_contains($ln, '"type":"request"') && preg_match('/"status":(\d)\d\d/', $ln, $m) && isset($stats[$m[1] . 'xx'])) $stats[$m[1] . 'xx']++;
            if ($flt['q'] !== '' && stripos($ln, $flt['q']) === false) continue;
            $r = json_decode($ln, true);
            if (!is_array($r) || !logMatch($r, $flt)) continue;
            if ($total >= $skip && count($items) < $take) $items[] = $r;
            $total++;
        }
    }
    return [$items, $total];
}
function logsRoute(string $M, ?string $r2) {
    needSu();
    if ($M === 'DELETE' && $r2 === null) {
        foreach (glob(DATA . '/logs/app-*.log') ?: [] as $f) @unlink($f);
        logEvent('warn', 'logs', 'All logs cleared by superuser');
        out(null, 204);
    }
    if ($M !== 'GET') fail(405, 'Method Not Allowed.');
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : gmdate('Y-m-d');
    $days = max(1, min(14, (int)($_GET['days'] ?? 1)));
    $files = logFiles($date, $days);
    if ($r2 === 'download') {
        header('Content-Type: application/x-ndjson'); header('Content-Disposition: attachment; filename="litebase-logs-' . $date . '.ndjson"');
        foreach (array_reverse($files) as $f) readfile($f);
        exit;
    }
    $csv = fn($k) => array_values(array_filter(array_map('trim', explode(',', (string)($_GET[$k] ?? '')))));
    $flt = ['level' => $csv('level'), 'type' => $csv('type'), 'rid' => trim((string)($_GET['rid'] ?? '')), 'method' => strtoupper(trim((string)($_GET['method'] ?? ''))), 'status' => trim((string)($_GET['status'] ?? '')), 'q' => trim((string)($_GET['q'] ?? ''))];
    $page = max(1, (int)($_GET['page'] ?? 1)); $pp = min(200, max(1, (int)($_GET['perPage'] ?? 50)));
    [$items, $total] = logScan($files, $flt, ($page - 1) * $pp, $pp, $stats);
    $dates = array_map(fn($f) => substr(basename($f), 4, 10), glob(DATA . '/logs/app-*.log') ?: []);
    rsort($dates);
    out(['page' => $page, 'perPage' => $pp, 'totalItems' => $total, 'totalPages' => (int)ceil($total / $pp), 'items' => $items, 'stats' => $stats, 'dates' => $dates, 'date' => $date, 'days' => $days]);
}

/* ================= delivery wrappers (log every Bale / SMS attempt) ================= */
function baleSend(string $phone, string $otp): array {
    $t = microtime(true); $r = baleSendRaw($phone, $otp);
    $names = [2 => 'InternalServerError', 3 => 'RateLimitExceeded', 4 => 'InvalidInput', 8 => 'InvalidPhone', 17 => 'NotBaleUser', 20 => 'PaymentRequired', 21 => 'MaximumContactLimitReached'];
    logEvent($r[0] ? 'info' : 'error', 'bale', $r[0] ? 'Bale message sent' : 'Bale send FAILED', ['phone' => substr($phone, 0, 5) . '***' . substr($phone, -3), 'error_code' => $r[1], 'error_name' => $names[$r[1]] ?? null, 'detail' => $r[2], 'ms' => (int)((microtime(true) - $t) * 1000)]);
    return $r;
}
function smsAttempt(array $c, int $pos, int $total, string $phone, string $code): array {
    $t = microtime(true); $r = smsSendOne($c, $phone, $code);
    $hn = [];
    foreach (preg_split('/\r?\n/', (string)$c['headers']) as $l) if (str_contains($l, ':')) $hn[] = trim(explode(':', $l, 2)[0]);
    parse_str((string)(parse_url((string)$c['url'], PHP_URL_QUERY) ?? ''), $qp);
    logEvent($r[0] ? 'info' : 'warn', 'sms', ($r[0] ? 'SMS provider accepted the request' : 'SMS provider FAILED') . ' — #' . $pos . ' ' . ($c['name'] ?: 'unnamed'),
        ['provider' => $c['name'], 'position' => "$pos/$total", 'will_fallback' => !$r[0] && $pos < $total, 'phone' => substr($phone, 0, 5) . '***' . substr($phone, -3), 'method' => $c['method'],
         'url' => maskUrl((string)$c['url']), 'query_params' => array_keys($qp), 'header_names' => $hn, 'body_length' => strlen((string)$c['body']),
         'http' => $r[1], 'response' => $r[2], 'success_contains' => $c['successContains'] ?: null, 'ms' => (int)((microtime(true) - $t) * 1000)]);
    return $r;
}
function smsSend(string $phone, string $code, ?array $only = null): array {   // tries providers in priority order until one succeeds
    $provs = $only !== null ? [$only] : smsProviders();
    if (!$provs) return [false, 0, 'No SMS provider is enabled'];
    $last = [false, 0, ''];
    foreach ($provs as $i => $p) {
        $last = smsAttempt($p, $i + 1, count($provs), $phone, $code);
        if ($last[0]) return [true, $last[1], 'provider #' . ($i + 1) . ' (' . ($p['name'] ?: 'unnamed') . '): ' . $last[2]];
    }
    logEvent('error', 'sms', 'All SMS providers failed', ['attempts' => count($provs), 'last_http' => $last[1], 'last_response' => $last[2]]);
    return $last;
}

/* ================= folders (apps): isolated collections + users ================= */
function dispName(array $c): string {
    $f = $c['folder'] ?? null;
    return ($f !== null && $f !== '' && str_starts_with((string)$c['name'], $f . '__')) ? substr((string)$c['name'], strlen($f) + 2) : (string)$c['name'];
}
function scopedAuth(array $col): array {   // a folder's users are guests everywhere outside their own folder
    $a = authCtx();
    if (!$a) return [];
    if ($a['su']) return $a['rec'];
    return (($a['folder'] ?? null) === ($col['folder'] ?? null)) ? $a['rec'] : [];
}
function foldersRoute(string $M, ?string $slug, array $b) {
    needSu();
    if ($slug === null) {
        if ($M === 'GET') out(['items' => run('SELECT f.*, (SELECT COUNT(*) FROM _collections c WHERE c.folder=f.slug) AS collections FROM _folders f ORDER BY f.created')->fetchAll()]);
        if ($M === 'POST') {
            $title = trim((string)($b['title'] ?? '')); $s = strtolower(trim((string)($b['slug'] ?? ''))); $e = [];
            if ($title === '') $e += verr('title', 'required', MISSING);
            if ($s === '') $e += verr('slug', 'required', MISSING);
            elseif (!preg_match('/^[a-z][a-z0-9_]{0,30}$/', $s) || str_contains($s, '__') || str_ends_with($s, '_')) $e += verr('slug', 'invalid', 'Use latin lowercase letters, digits and single underscores (start with a letter).');
            elseif (run('SELECT 1 FROM _folders WHERE slug=?', [$s])->fetch()) $e += verr('slug', 'not_unique', 'Value must be unique.');
            if ($e) fail(400, 'Failed to create folder.', $e);
            run('INSERT INTO _folders(slug,title,created) VALUES(?,?,?)', [$s, $title, now()]);
            out(['slug' => $s, 'title' => $title, 'collections' => 0]);
        }
        fail(405, 'Method Not Allowed.');
    }
    $f = run('SELECT * FROM _folders WHERE slug=?', [$slug])->fetch() ?: notFound();
    if ($M === 'GET') out($f);
    if ($M === 'PATCH') {
        $title = trim((string)($b['title'] ?? ''));
        if ($title === '') fail(400, 'Failed to update folder.', verr('title', 'required', MISSING));
        run('UPDATE _folders SET title=? WHERE slug=?', [$title, $slug]);
        out(['title' => $title] + $f);
    }
    if ($M === 'DELETE') {
        if ((int)run('SELECT COUNT(*) FROM _collections WHERE folder=?', [$slug])->fetchColumn() > 0) fail(400, 'Failed to delete folder. Make sure that the folder has no collections.');
        run('DELETE FROM _folders WHERE slug=?', [$slug]);
        out(null, 204);
    }
    fail(405, 'Method Not Allowed.');
}

/* ================= router ================= */
header('Access-Control-Allow-Origin: ' . CORS_ORIGIN);
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Expose-Headers: X-Request-Id');
header('X-Request-Id: ' . reqId());
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') header('Strict-Transport-Security: max-age=15552000');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') out(null, 204);

$uri = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
define('BASE', $base);
$path = trim(substr($uri, strlen($base)), '/');
$seg = array_pad(array_map('rawurldecode', explode('/', $path)), 6, null);
if (($seg[0] ?? '') === 'f' && !empty($seg[1]) && ($seg[2] ?? '') === 'api') {   // per-folder (per-app) base URL: /f/{slug}/api/...
    $GLOBALS['FOLDER'] = (string)$seg[1];
    $seg = array_pad(array_slice($seg, 2), 6, null);
}
if ($seg[0] !== 'api') {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'");
    header('X-Frame-Options: DENY'); header('Cache-Control: no-store');
    readfile(__DIR__ . '/admin.html');
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$T0 = microtime(true); $LOGERR = '';
installLogging($T0, $seg);

function route(string $M, array $seg, array $body, array $files) {
    [, $r1, $r2, $r3, $r4] = $seg;
    if ($r1 === 'collections' && $r2 === '_superusers' && $r3 === 'records' && $M === 'PATCH') $GLOBALS['PWCHG'] = true;
    if (!empty($GLOBALS['FOLDER']) && !run('SELECT 1 FROM _folders WHERE slug=?', [$GLOBALS['FOLDER']])->fetch()) notFound();
    if ($r1 === 'folders') foldersRoute($M, $r2, $body);
    if (in_array($M, ['POST', 'PATCH', 'PUT', 'DELETE'], true) && !authCtx()) throttle('gw:' . ip(), 120, 60);   // anonymous write flood

    if ($r1 === 'health' && $M === 'GET') out(['status' => 200, 'message' => 'API is healthy.', 'data' => isset($_GET['diag']) && debugAllowed() ? diagChecks() : ['canBackup' => false, 'version' => VERSION]]);
    if ($r1 === 'batch') { if ($M !== 'POST') fail(405, 'Method Not Allowed.'); batch($body); }
    if ($r1 === 'settings') settingsRoute($M, $r2, $r3, $body);
    if ($r1 === 'realtime') { if ($M === 'GET') rtConnect(); if ($M === 'POST') rtSubscribe($body); fail(405, 'Method Not Allowed.'); }
    if ($r1 === 'files') {
        if ($r2 === 'token' && $M === 'POST') {
            $a = authCtx(); if (!$a) fail(401, E_NOAUTH);
            $rr = $a['su'] ? run('SELECT tokenKey FROM _superusers WHERE id=?', [$a['rec']['id']])->fetch() : run('SELECT tokenKey FROM ' . q($a['col']) . ' WHERE id=?', [$a['rec']['id']])->fetch();
            out(['token' => jwt(['type' => 'file', 'id' => $a['rec']['id'], 'col' => $a['col'], 'k' => $rr['tokenKey']], 120)]);
        }
        if ($M === 'GET' && $r4 !== null) serveFile((string)$r2, (string)$r3, (string)$r4);
        notFound();
    }
    if ($r1 === 'logs') logsRoute($M, $r2);
    if ($r1 !== 'collections') notFound();

    if ($r2 === null) {
        needSu();
        if ($M === 'GET') {
            $items = array_map(fn($c) => ['fields' => json_decode($c['fields'], true), 'displayName' => dispName($c), 'options' => json_decode((string)($c['options'] ?? ''), true) ?: new stdClass] + $c, run('SELECT * FROM _collections ORDER BY created')->fetchAll());
            out(['page' => 1, 'perPage' => 500, 'totalItems' => count($items), 'totalPages' => 1, 'items' => $items]);
        }
        if ($M === 'POST') out(saveCollection($body, null));
        fail(405, 'Method Not Allowed.');
    }
    if ($r2 === '_superusers') {
        if ($r3 === 'auth-with-password' && $M === 'POST') authPassword('_superusers', $body);
        if ($r3 === 'auth-refresh' && $M === 'POST') {
            $a = authCtx(); if (!$a) fail(401, E_NOAUTH); if (!$a['su']) fail(403, E_MODEL);
            $rr = run('SELECT * FROM _superusers WHERE id=?', [$a['rec']['id']])->fetch();
            authResponse(null, $rr, '_superusers');
        }
        if ($r3 === 'records') superRoute($M, $r4, $body);
        notFound();
    }
    if ($r3 === null) {
        needSu();
        $c = getCol($r2) ?: notFound();
        if ($M === 'GET') out(['options' => $c['options'] ?: new stdClass] + $c);
        if ($M === 'PATCH') out(saveCollection($body, $c));
        if ($M === 'DELETE') {
            foreach (run('SELECT * FROM _collections')->fetchAll() as $o) foreach (json_decode($o['fields'], true) ?: [] as $f)
                if ($o['id'] !== $c['id'] && $f['type'] === 'relation' && ($f['collection'] ?? '') === $c['name']) fail(400, 'Failed to delete collection. Make sure that the collection is not referenced by other collections.');
            db()->exec('DROP TABLE IF EXISTS ' . q($c['name']));
            run('DELETE FROM _collections WHERE id=?', [$c['id']]);
            rrmdir(DATA . '/storage/' . $c['id']);
            out(null, 204);
        }
        fail(405, 'Method Not Allowed.');
    }
    if ($r3 === 'auth-methods' && $M === 'GET') {
        $ac = authCol($r2); $S = settings(); $ch = ['email'];
        if (baleReady()) $ch[] = 'bale';
        if (smsReady()) $ch[] = 'sms';
        out(['password' => ['enabled' => true, 'identityFields' => ['email']], 'oauth2' => ['enabled' => false, 'providers' => []], 'mfa' => ['enabled' => false, 'duration' => 0],
             'otp' => ['enabled' => (bool)$S['otp']['enabled'], 'duration' => (int)$S['otp']['duration'], 'length' => (int)$S['otp']['length'], 'channels' => $ch, 'signup' => !empty($ac['options']['otpSignup'])]]);
    }
    if ($r3 === 'auth-with-password' && $M === 'POST') authPassword($r2, $body);
    if ($r3 === 'auth-refresh' && $M === 'POST') {
        $col = authCol($r2); $a = authCtx();
        if (!$a) fail(401, E_NOAUTH);
        if ($a['su'] || $a['col'] !== $col['name']) fail(403, E_MODEL);
        authResponse($col, run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?', [$a['rec']['id']])->fetch(), $col['name']);
    }
    if ($r3 === 'request-otp' && $M === 'POST') otpRequest(authCol($r2), $body);
    if ($r3 === 'auth-with-otp' && $M === 'POST') otpAuth(authCol($r2), $body);
    if ($r3 === 'request-verification' && $M === 'POST') emailRequest(authCol($r2), $body, 'verify');
    if ($r3 === 'request-password-reset' && $M === 'POST') emailRequest(authCol($r2), $body, 'reset');
    if ($r3 === 'request-email-change' && $M === 'POST') emailChangeRequest(authCol($r2), $body);
    if (in_array($r3, ['confirm-verification', 'confirm-password-reset', 'confirm-email-change'], true) && $M === 'POST') authConfirm(authCol($r2), $r3, $body);
    if ($r3 === 'impersonate' && $M === 'POST' && $r4 !== null) {
        needSu(); $col = authCol($r2);
        $rr = run('SELECT * FROM ' . q($col['name']) . ' WHERE id=?', [$r4])->fetch() ?: notFound();
        $dur = (int)($body['duration'] ?? 0);
        if ($dur < 0) fail(400, E_BAD, verr('duration', 'min_greater_equal_than_required', 'Must be no less than 0.'));
        $tok = authToken($col['name'], $rr, $dur > 0 ? $dur : 1209600); unset($rr['passwordHash'], $rr['tokenKey']);
        out(['token' => $tok, 'record' => fmt($col, $rr)]);
    }
    if ($r3 === 'records') {
        $col = getCol($r2) ?: fail(404, "The requested resource wasn't found. Missing collection context.");
        if ($r4 === null) {
            if ($M === 'GET') listRecords($col);
            if ($M === 'POST') createRecord($col, $body, $files);
            if ($M === 'PUT') {
                $uid = (string)($body['id'] ?? '');
                if ($uid !== '' && run('SELECT 1 FROM ' . q($col['name']) . ' WHERE id=?', [$uid])->fetch()) updateRecord($col, $uid, $body, $files);
                createRecord($col, $body, $files);
            }
            fail(405, 'Method Not Allowed.');
        }
        if ($M === 'GET') out(fmt($col, getRecord($col, $r4, 'view') ?: notFound()));
        if ($M === 'PATCH') updateRecord($col, $r4, $body, $files);
        if ($M === 'DELETE') {
            if (!getRecord($col, $r4, 'delete')) notFound();
            $own = !db()->inTransaction();
            if ($own) db()->beginTransaction();
            try { deleteRec($col, $r4); if ($own) db()->commit(); } catch (Throwable $e) { if ($own && db()->inTransaction()) db()->rollBack(); throw $e; }
            out(null, 204);
        }
        fail(405, 'Method Not Allowed.');
    }
    notFound();
}

try {
    $M = $_SERVER['REQUEST_METHOD'];
    [$body, $files] = in_array($M, ['POST', 'PATCH', 'PUT'], true) ? reqBody() : [[], []];
    $GLOBALS['REQBODY'] = $body;
    $GLOBALS['REQFILES'] = array_map(fn($l) => array_map(fn($f) => ['name' => $f['name'], 'size' => $f['size'], 'type' => $f['type']], $l), $files);
    route($M, $seg, $body, $files);
} catch (ApiError $e) {
    $GLOBALS['LOGERR'] = $e->getMessage();
    $tr = $e->getTrace();
    $GLOBALS['ERRCTX'] = ['class' => 'ApiError', 'message' => $e->getMessage(), 'data' => $e->data, 'thrown_at' => basename((string)($tr[0]['file'] ?? '?')) . ':' . ($tr[0]['line'] ?? 0), 'trace' => traceLines($tr, 8)];
    out(['status' => $e->status, 'message' => $e->getMessage(), 'data' => (object)$e->data], $e->status);
} catch (Throwable $e) {
    $GLOBALS['LOGERR'] = substr($e->getMessage(), 0, 300);
    $ex = ['file' => basename($e->getFile()), 'line' => $e->getLine(), 'trace' => traceLines($e->getTrace(), 14)];
    if ($e instanceof PDOException && !empty($e->errorInfo)) $ex['errorInfo'] = $e->errorInfo;
    if ($e->getPrevious()) $ex['previous'] = get_class($e->getPrevious()) . ': ' . $e->getPrevious()->getMessage();
    logEvent('error', 'exception', get_class($e) . ': ' . $e->getMessage(), $ex);
    $GLOBALS['ERRCTX'] = ['class' => get_class($e), 'message' => $e->getMessage(), 'thrown_at' => $ex['file'] . ':' . $ex['line']];
    out(['status' => 500, 'message' => 'Something went wrong while processing your request.', 'data' => debugAllowed() ? ['debug' => get_class($e) . ': ' . $e->getMessage() . ' @ ' . $ex['file'] . ':' . $ex['line'], 'requestId' => reqId()] : new stdClass], 500);
}
