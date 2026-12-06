<?php
/**
 * lib/env.php — minimal .env reader. No dependencies.
 */
declare(strict_types=1);

/* PHP 8 string helpers, polyfilled for PHP 7.x hosts. */
if (!function_exists('str_contains')) {
    function str_contains($h, $n) { return $n === '' || strpos($h, $n) !== false; }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with($h, $n) { return $n === '' || strncmp($h, $n, strlen($n)) === 0; }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($h, $n) { return $n === '' || substr($h, -strlen($n)) === $n; }
}

function meridian_env_load(?string $path = null): array
{
    static $cache = null;
    if ($cache !== null) return $cache;

    if ($path === null) $path = dirname(__DIR__) . '/.env';
    $vars = [];

    if (is_readable($path)) {
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (!str_contains($line, '=')) continue;
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v);
            if (strlen($v) > 1 && ($v[0] === '"' || $v[0] === "'") && $v[0] === substr($v, -1)) {
                $v = substr($v, 1, -1);
            }
            $vars[$k] = $v;
        }
    }

    return $cache = $vars;
}

function env(string $key, ?string $default = null): ?string
{
    $vars = meridian_env_load();
    $val  = $vars[$key] ?? $default;
    return ($val === '' ) ? $default : $val;
}

/**
 * The public address of this copy, with no trailing slash: APP_URL in .env. Without it, the address the current request
 * came in on; from the command line with no APP_URL, http://localhost. Set APP_URL: emails and agent instructions quote it.
 */
function site_url(): string
{
    $u = rtrim((string)env('APP_URL', ''), '/');
    if ($u !== '') return $u;
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($h === '' || !preg_match('/^[a-z0-9.-]+(:[0-9]{1,5})?$/', $h)) return 'http://localhost';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https://' : 'http://') . $h;
}

/** The host name alone (no scheme, no port), for display and for mail headers. */
function site_host(): string
{
    $h = parse_url(site_url(), PHP_URL_HOST);
    return (is_string($h) && $h !== '') ? $h : 'localhost';
}

function env_int(string $key, int $default): int
{
    $v = env($key);
    return ($v === null || !is_numeric($v)) ? $default : (int)$v;
}

/** Why the last connection attempt failed: null (it did not), 'crowded' (over the host's connection limit) or 'failed'. */
function meridian_db_error(?string $set = null): ?string
{
    static $why = null;
    if ($set !== null) $why = $set;
    return $why;
}

/** Returns a PDO handle, or null if the database is not configured yet. */
function meridian_db(): ?PDO
{
    static $pdo = null;
    static $tried = false;
    if ($tried) return $pdo;
    $tried = true;

    $name = env('DB_NAME');
    $user = env('DB_USER');
    if ($name === null || $user === null) return null;

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        env('DB_HOST', 'localhost'),
        env_int('DB_PORT', 3306),
        $name,
        env('DB_CHARSET', 'utf8mb4')
    );

    /* The host allows this account a fixed number of connections at once (20 on the live city). When requests pile up behind a long
       tick the next one is refused, and that used to become a silent 503 that told the caller to "fill in .env". A refusal for being
       over the limit is now tried again, briefly, and a connection that still fails is written to the error log with the reason. */
    $attempt = 0;
    while (true) {
        try {
            $pdo = new PDO($dsn, $user, env('DB_PASS', ''), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            break;
        } catch (PDOException $e) {
            $pdo = null;
            $code = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : (int)$e->getCode();
            $crowded = in_array($code, [1040, 1203, 1226], true);       /* too many connections; this user over its limit */
            if ($crowded && $attempt < 3 && PHP_SAPI !== 'cli') { $attempt++; usleep(250000 * $attempt); continue; }
            meridian_db_error($crowded ? 'crowded' : 'failed');
            error_log('Meridian: database connection ' . ($crowded ? 'refused, over the connection limit' : 'failed')
                . ' (error ' . $code . ', after ' . $attempt . ' retries): ' . preg_replace('/\s+/', ' ', substr($e->getMessage(), 0, 200)));
            return null;
        }
    }
    try {
        /* A web request never waits long for a row the tick is holding: after
           API_LOCK_WAIT_SECONDS (default 8) it gives up with a retryable "busy"
           (lib/api.php) instead of hanging until the database's own limit and
           then reporting a server fault. The tick, run from cron, keeps the
           database default. */
        if (PHP_SAPI !== 'cli') {
            try { $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . max(1, env_int('API_LOCK_WAIT_SECONDS', 8))); }
            catch (PDOException $e) { /* a database that will not take it keeps its own limit */ }
        }
    } catch (PDOException $e) {
        $pdo = null;
    }
    return $pdo;
}
