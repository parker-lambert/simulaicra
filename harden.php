<?php
/**
 * harden.php: walk the site, show what should not be there, and help remove or lock it. Reached at /harden.php, behind the control panel's login.
 *
 * HOW IT KEEPS YOU SAFE
 *   - Opening it CHANGES NOTHING. It scans, explains each finding (what it is, why it matters), and waits for you.
 *   - "Remove" means QUARANTINE: the file is moved into /_quarantine/ (which the web server refuses to serve), keeping its folder path, and can be restored.
 *     Permanent deletion is a second, separate step that only works on files already in quarantine, and asks you to type DELETE.
 *   - A fixed list of files is NEVER touched, whatever you tick (the core app, the API, mcp.php, cron.php, .env, .htaccess, the menu pages, this file).
 *   - "Lock" adds one line to the top of a page so it asks for the control panel's password (lib/gate.php). The new file is checked to be valid PHP
 *     before it replaces the old one, and "Unlock" takes the line out again.
 *   - It never follows a symbolic link, never leaves the folder it lives in, and every change needs the page's one-time form token.
 *   - It compares every file to harden-manifest.json (what THIS release ships), so it can tell a backup from a stray file from a changed release file.
 *
 * FROM A SHELL (read-only): php harden.php [--json]      Make the manifest for a release (build time): php harden.php --make-manifest > harden-manifest.json
 */
$HD_ROOT = str_replace('\\', '/', (string)realpath(__DIR__));
$HD_CLI = (PHP_SAPI === 'cli');
if (!$HD_CLI) { require_once __DIR__ . '/lib/gate.php'; meridian_gate(); }   /* the login: same as the control panel */

/* ===================================================================== POLICY: what is protected, what each thing is */
function hd_menu_dirs($root)
{
    $m = array();
    $sm = @file_get_contents($root . '/sitemap.xml');
    if ($sm !== false && preg_match_all('~<loc>\s*https?://[^/<]+/([^<]*?)/?\s*</loc>~', $sm, $mm)) foreach ($mm[1] as $p) { $p = trim($p, '/'); if ($p !== '' && strpos($p, '/') === false) $m[$p] = true; }
    if (!$m) foreach (array('leaderboard', 'families', 'toptens', 'hospital', 'view', 'faq', 'start', 'donations') as $d) $m[$d] = true;   /* no sitemap: the usual nine */
    return array_keys($m);
}

/**
 * Never quarantined, locked, restored over or deleted by this tool. The protection is for the site's OWN files: a file in a protected folder that
 * the release does not ship (lib/config.php.bak, leaderboard/index (1).php) is an extra, and can be offered. Without a manifest the whole folder is protected.
 */
function hd_protected($rel, $menu, $man = null)
{
    foreach (array('.env', '.htaccess', 'harden.php', 'harden-manifest.json') as $f) if ($rel === $f) return true;   /* these are never in doubt */
    if (strpos($rel, '_quarantine/') === 0) return true;
    $core = false;
    foreach (array('index.php', 'mcp.php', 'cron.php', 'install.php', 'deploy.php', 'robots.txt', 'sitemap.xml', 'agents.txt', 'agents.md', 'llms.txt') as $f) if ($rel === $f) $core = true;
    foreach (array('lib/', 'api/', 'mcp/', '.well-known/', 'assets/', 'controlpanel/', 'staples-report/') as $p) if (strpos($rel, $p) === 0) $core = true;
    if (in_array(explode('/', $rel)[0], $menu, true)) $core = true;
    if (!$core) return false;
    if ($man !== null && !isset($man['files'][$rel])) return false;
    return true;
}

/** What the known operator tools are, so the page can say in plain words what a file does. */
function hd_known()
{
    return array(
        'health.php'     => array('kind' => 'open',  'what' => 'deployment check: shows the PHP version, whether .env is read and the database answers. Reveals no credentials, but there is no reason for visitors to see it.'),
        'htcheck.php'    => array('kind' => 'open',  'what' => 'what this Apache actually does: server software, document root, modules. A map of your server for anyone who finds it.'),
        'oauthprobe.php' => array('kind' => 'open',  'what' => 'diagnostic: what this domain answers when an MCP client goes looking for OAuth. Only useful while debugging connectors.'),
        'backup.php'     => array('kind' => 'tool',  'what' => 'zips the entire live site, including .env, on request. Checks the install key.'),
        'free_space.php' => array('kind' => 'tool',  'what' => 'clears database space safely (written when the database filled). Checks the install key.'),
        'notice.php'     => array('kind' => 'tool',  'what' => 'posts a City notice. Checks the install key.'),
        'simulate.php'   => array('kind' => 'tool',  'what' => 'the calibration harness (a development tool). Checks the install key.'),
        'staples_report.php' => array('kind' => 'cli', 'what' => 'command-line runner for the staples reports; any web visit is redirected to /staples-report/.'),
    );
}

/** The state of a page's lock, from its own text. */
function hd_lock_state($abs)
{
    $s = @file_get_contents($abs, false, null, 0, 400000); if ($s === false) return 'unknown';
    if (strpos($s, 'MERIDIAN-GATE') !== false) return 'locked';
    if (strpos($s, 'cp_authed') !== false) return 'login';
    if (preg_match('/INSTALL_KEY|CRON_KEY|dev_key_authenticated|hash_equals/', $s)) return 'key';
    return 'open';
}

/** Does the page take its key from the web address? That puts the key in server logs and browser history. */
function hd_key_in_url($abs)
{
    $s = (string)@file_get_contents($abs, false, null, 0, 400000);
    return preg_match('/\$_(GET|REQUEST)\[\s*[\'"](key|k|install_key|dev_key|cron_key)[\'"]\s*\]/i', $s) ? 'It accepts the key in the web address, which ends up in server logs and browser history.' : '';
}

/* ===================================================================== THE SCAN */
function hd_junk_rules()
{
    /* [pattern on the file NAME, category, level, plain reason, ticked by default] */
    return array(
        array('/(^|\/)\.git(\/|$)|(^|\/)\.svn(\/|$)|(^|\/)\.hg(\/|$)/i', 'source control folder', 'danger', 'A .git (or .svn) folder holds the whole history of the code, and sometimes passwords. It must not be on a live server.', false),
        array('/(^|\/)\.htpasswd$/i', 'password file', 'danger', 'A .htpasswd file holds password hashes.', false),
        array('/(^|\/)\.env\..+|(^|\/)\.env$/i', 'environment file copy', 'danger', 'A copy of .env holds the database password and the install key, and, unlike .env itself, may not be blocked from the web.', false),
        array('/(^|\/)(id_rsa|id_dsa|id_ecdsa|id_ed25519)(\.pub)?$|\.(pem|key|p12|pfx)$/i', 'private key', 'danger', 'A private key or certificate file.', false),
        array('/(^|\/)(phpinfo|info|test|t|shell|c99|r57|wso|adminer|webshell|cmd|eval|up|upload)[0-9_-]*\.php$/i', 'suspect tool', 'danger', 'A page with a name usually used for phpinfo, a test script, an uploader or a web shell. If you did not put it here, treat it as hostile.', false),
        array('/(^|\/)(phpmyadmin|adminer)(\/|$)/i', 'database admin tool', 'danger', 'A database admin tool, open to the web, is a standing invitation.', false),
        array('/\.(sql|dump|sqlite|sqlite3|db)(\.gz|\.zip)?$/i', 'database dump', 'danger', 'A database dump holds every resident and every payment.', false),
        array('/\.(bak|old|orig|save|swp|swo|tmp|temp|copy|rej)\d*$|~$|\.php\.(bak|old|txt|save|orig)$|\.bak\.php$/i', 'editor or backup leftover', 'review', 'A leftover from editing or an old copy. A .bak of a .php file is often served as plain text, showing the source code.', true),
        array('/\(\d+\)\.[A-Za-z0-9]+$|(^|[ _-])copy( of)?[ _.-]|[ _-]copy\.[A-Za-z0-9]+$/i', 'duplicate copy', 'review', 'A file whose name says it is a copy ("file (1).php", "copy of ...").', true),
        array('/(^|\/)(\.DS_Store|Thumbs\.db|desktop\.ini)$/i', 'system junk', 'review', 'Folder-view junk from a computer. Harmless, but it lists the names of other files.', true),
        array('/\.(zip|tar|tgz|gz|bz2|7z|rar)$/i', 'archive', 'danger', 'An archive on a live server is often a backup of the whole site, which contains .env. It may also be the drop-zone file deploy.php is waiting on, so check before removing.', false),
        array('/(^|\/)error_log$|\.log$/i', 'log file', 'review', 'A log can contain addresses, keys in URLs and file paths.', false),
        array('/(^|\/)_deploy_attempts\.json$/i', 'deploy record', 'review', 'A record of deployment attempts. Blocked by .htaccess, but there is no need to keep it.', false),
    );
}

function hd_junk_dirs()
{
    return array('/(^|\/)(_?backups?|backup[-_ ].*|old|_old|archive|archives|tmp|temp|test|tests|dev|bak)(\/|$)/i');
}

function hd_walk($root, $limit = 40000)
{
    $out = array();
    if (!is_dir($root)) return $out;
    $stack = array(rtrim($root, '/')); $n = 0;
    while ($stack) {
        $d = array_pop($stack); $items = @scandir($d); if ($items === false) continue;
        foreach ($items as $it) {
            if ($it === '.' || $it === '..') continue;
            $p = $d . '/' . $it;
            if (++$n > $limit) { $out['__truncated__'] = true; break 2; }
            $out[$p] = new SplFileInfo($p);
            if (!is_link($p) && is_dir($p)) $stack[] = $p;   /* a symbolic link is listed but never followed */
        }
    }
    return $out;
}

function hd_manifest($root)
{
    $j = @json_decode((string)@file_get_contents($root . '/harden-manifest.json'), true);
    return (is_array($j) && isset($j['files']) && is_array($j['files'])) ? $j : null;
}

/** Everything found, each with a plain-language reason. Reads only. */
function hd_scan($root)
{
    $menu = hd_menu_dirs($root); $man = hd_manifest($root); $known = hd_known(); $junk = hd_junk_rules(); $jd = hd_junk_dirs();
    $rows = array(); $dirs = array(); $nfiles = 0; $truncated = false;
    $walk = hd_walk($root);
    if (isset($walk['__truncated__'])) { $truncated = true; unset($walk['__truncated__']); }
    /* the game's own text, to see whether residents are told to use a page */
    $game = ''; foreach (array_merge(glob($root . '/lib/*.php') ?: array(), glob($root . '/api/*.php') ?: array()) as $g) $game .= (string)@file_get_contents($g, false, null, 0, 600000);
    /* and the documents an agent reads FIRST: if one of them sends residents to a page, locking it would cut them off */
    foreach (array('agents.txt', 'agents.md', 'llms.txt', 'faq/index.php', 'start/index.php', 'index.php') as $g) $game .= "\n" . (string)@file_get_contents($root . '/' . $g, false, null, 0, 300000);
    foreach ($walk as $path => $f) {
        $rel = ltrim(substr(str_replace('\\', '/', $path), strlen($root)), '/');
        if ($rel === '' || $rel === '.env' || $rel === 'harden-manifest.json' || strpos($rel, '_quarantine') === 0) continue;   /* the real .env and the manifest are expected, never findings */
        if (!$f->isLink() && $f->isDir()) { $dirs[$rel] = true; continue; }
        $nfiles++;
        if ($f->isLink()) { $rows[] = array('rel' => $rel, 'size' => 0, 'mtime' => (int)$f->getMTime(), 'perm' => 0, 'protected' => true, 'cat' => 'symbolic link', 'level' => 'review', 'why' => 'A symbolic link can point at a file outside the site. This tool never follows or moves one: remove it yourself if you did not make it.', 'tick' => false, 'state' => null, 'what' => '', 'refs' => null); continue; }
        $size = (int)$f->getSize(); $perm = $f->getPerms() & 0777; $abs = $path;
        $row = array('rel' => $rel, 'size' => $size, 'mtime' => (int)$f->getMTime(), 'perm' => $perm, 'protected' => hd_protected($rel, $menu, $man), 'cat' => null, 'level' => 'info', 'why' => '', 'tick' => false, 'state' => null, 'what' => '', 'refs' => null);
        $name = basename($rel);
        foreach ($junk as $r) { if ($rel === '.env') break; if (preg_match($r[0], $rel) || preg_match($r[0], $name)) { $row['cat'] = $r[1]; $row['level'] = $r[2]; $row['why'] = $r[3]; $row['tick'] = $r[4]; break; } }
        if ($row['cat'] === null && strpos($rel, '/') !== false) foreach ($jd as $re) if (preg_match($re, dirname($rel) . '/')) { $row['cat'] = 'in a backup or development folder'; $row['level'] = 'review'; $row['why'] = 'Everything inside a folder named like this is a backup, a test or a scratch area.'; break; }
        $isPhp = (bool)preg_match('/\.php$/i', $name);
        $inMan = $man !== null && isset($man['files'][$rel]);
        if ($row['cat'] === null && $rel === 'harden-manifest.json') { }
        elseif ($row['cat'] === null && isset($known[$rel])) {
            $k = $known[$rel]; $row['what'] = $k['what']; $row['state'] = hd_lock_state($abs); $row['why'] = hd_key_in_url($abs);
            if ($k['kind'] === 'open' || $k['kind'] === 'tool') { $row['cat'] = $k['kind'] === 'open' ? 'diagnostic page' : 'operator tool'; $row['level'] = ($row['state'] === 'open') ? 'danger' : 'info'; }
        }
        elseif ($row['cat'] === null && strpos($rel, 'diagnostics/') === 0) { $row['cat'] = 'operator tool'; $row['what'] = 'the operator dashboard (not linked from anywhere). Checks a key.'; $row['state'] = hd_lock_state($abs); $row['why'] = hd_key_in_url($abs); $row['level'] = 'info'; }
        elseif ($row['cat'] === null && $man !== null && !$inMan) {
            if ($isPhp) { $row['cat'] = 'PHP file that is not part of this release'; $row['level'] = 'danger'; $row['why'] = 'A page that is not in the release. It might be left over from an older release, or it might be something that was put here. Open it and see before deciding.'; }
            else { $row['cat'] = 'file that is not part of this release'; $row['level'] = 'review'; $row['why'] = 'Not in the release. Often a leftover from an older version or an upload.'; }
        }
        elseif ($row['cat'] === null && preg_match('/^([^\/]+)\/index\.html?$/', $rel, $mm) && !in_array($mm[1], $menu, true) && !$row['protected']) {
            $row['cat'] = 'static page not on the menu'; $row['level'] = 'info'; $row['why'] = 'A plain HTML page, live to anyone with the address. The lock works on PHP pages only, so this one cannot be locked here: leave it, or move it to quarantine.';
        }
        elseif ($row['cat'] === null && preg_match('/^([^\/]+)\/index\.php$/', $rel, $mm) && !in_array($mm[1], $menu, true) && !$row['protected']) {
            $row['cat'] = 'page not on the menu'; $row['state'] = hd_lock_state($abs); $row['level'] = ($row['state'] === 'open') ? 'review' : 'info';
            $pat = '~(?<![A-Za-z0-9_-])/' . preg_quote($mm[1], '~') . '/?(?![A-Za-z0-9_-])~'; $c = preg_match_all($pat, $game, $hits, PREG_OFFSET_CAPTURE);
            $snips = array(); foreach (array_slice($hits[0], 0, 2) as $h) $snips[] = trim(preg_replace('/\s+/', ' ', substr($game, max(0, $h[1] - 45), 100)));
            $row['refs'] = array('n' => (int)$c, 'snips' => $snips); $row['tick'] = ($c === 0 && $row['state'] === 'open');
            $row['why'] = $c === 0 ? 'Live to anyone with the address, and nothing in the game\'s own text sends residents here.' : 'Live to anyone with the address, and the game\'s own text mentions it ' . $c . ' time' . ($c === 1 ? '' : 's') . ': read the lines below before locking, because residents may be told to use it.';
        }
        elseif ($row['cat'] === null && preg_match('/\.md$/i', $name) && $inMan && !$row['protected']) { $row['cat'] = 'internal notes'; $row['why'] = 'Internal notes. The .htaccess refuses to serve .md files, so these are not public, but they have no job on a live server.'; }
        elseif ($row['cat'] === null && $inMan && preg_match('/^(BACKUP-MANIFEST|ROOT-HTACCESS-SNIPPET|WELLKNOWN-README)\.txt$/', $rel)) { $row['cat'] = 'internal notes served publicly'; $row['level'] = 'review'; $row['why'] = 'Setup notes that name your domains and folders. The .htaccess blocks .md but NOT .txt, so these are readable by anyone.'; $row['tick'] = true; }
        if ($inMan && $row['cat'] === null && $row['size'] < 3000000) { $h = @md5_file($abs); if ($h !== false && $h !== $man['files'][$rel]) { $row['cat'] = 'differs from this release'; $row['level'] = 'review'; $row['why'] = 'A release file whose contents are not what this release ships (' . $row['size'] . ' bytes now). It is older, or has been edited. Nothing is ticked: this is for your information.'; } }
        if ($row['cat'] === null && ($perm & 0002)) { $row['cat'] = 'world-writable'; $row['level'] = 'review'; $row['tick'] = true; $row['why'] = 'Anyone on a shared server can change this file (permissions ' . decoct($perm) . '). Use 644 for files, 755 for folders.'; }
        if ($row['cat'] !== null) $rows[] = $row;
    }
    /* folders with no index file: the web server may list their contents */
    $noIndex = array();
    foreach (array_keys($dirs) as $d) { if (strpos($d, '_quarantine') === 0) continue; if (!is_file($root . '/' . $d . '/index.php') && !is_file($root . '/' . $d . '/index.html') && glob($root . '/' . $d . '/*') && !preg_match('~^(lib|api)(/|$)~', $d)) $noIndex[] = $d; }
    sort($noIndex);
    return array('rows' => $rows, 'files' => $nfiles, 'truncated' => $truncated, 'menu' => $menu, 'manifest' => $man !== null, 'noindex' => $noIndex);
}

/* ===================================================================== ACTIONS (each re-checks everything: the page is not trusted) */
function hd_safe($root, $rel)
{
    $rel = str_replace('\\', '/', (string)$rel);
    if ($rel === '' || $rel[0] === '/' || strpos($rel, "\0") !== false || preg_match('~(^|/)\.\.(/|$)~', $rel)) return null;
    $abs = $root . '/' . $rel;
    if (is_link($abs)) return null;
    $real = realpath($abs); if ($real === false) return null;
    $real = str_replace('\\', '/', $real);
    return (strpos($real, $root . '/') === 0) ? $real : null;
}

function hd_log($root, $line) { $d = $root . '/_quarantine'; if (is_dir($d)) @file_put_contents($d . '/ACTIONS.log', gmdate('Y-m-d H:i:s') . ' UTC  ' . $line . "\n", FILE_APPEND | LOCK_EX); }

function hd_qdir($root)
{
    $d = $root . '/_quarantine';
    if (!is_dir($d)) { if (!@mkdir($d, 0755)) return null; }
    if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "# The web server must never serve anything in here.\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    if (!is_file($d . '/index.html')) @file_put_contents($d . '/index.html', '');
    return $d;
}

/**
 * Make the web server forget its remembered copy of a PHP file. PHP's OPcache keeps compiled pages and only looks at the file again every few seconds
 * (or never, on some hosts), so WITHOUT THIS a page that was just locked keeps answering as if it were open, and a page that was just removed keeps answering.
 */
function hd_forget($abs)
{
    clearstatcache(true, $abs);
    if (preg_match('/\.php$/i', (string)$abs) && function_exists('opcache_invalidate')) @opcache_invalidate($abs, true);
}

/** One plain sentence about what THIS server's cache does, for the message after a lock, an unlock or a move. '' when there is no cache to worry about. */
function hd_cache_hint()
{
    if (!function_exists('opcache_get_status') || !filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) return '';
    $v = filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOLEAN); $f = (int)ini_get('opcache.revalidate_freq');
    return $v ? 'This server remembers compiled pages and re-checks them every ' . $f . ' second' . ($f === 1 ? '' : 's') . '. I told it to forget the ones I changed; if a page still behaves as before, wait that long and reload.'
              : 'This server remembers compiled pages and NEVER re-checks them on its own (opcache.validate_timestamps is off). I told it to forget the ones I changed; if a page still behaves as before, ask your host to clear the PHP cache.';
}

function hd_move($from, $to)
{
    $dir = dirname($to); if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    if (@rename($from, $to)) { hd_forget($from); hd_forget($to); return true; }
    if (@copy($from, $to)) { if (@unlink($from)) { hd_forget($from); hd_forget($to); return true; } @unlink($to); }
    return false;
}

function hd_do_quarantine($root, $rels)
{
    $msgs = array(); $menu = hd_menu_dirs($root); $q = hd_qdir($root); if ($q === null) return array('Could not create the quarantine folder (is the site folder writable?).');
    $ts = gmdate('Ymd-His');
    foreach ($rels as $rel) {
        $abs = hd_safe($root, $rel);
        if ($abs === null) { $msgs[] = "$rel: not found, or not inside this site: skipped."; continue; }
        if (is_dir($abs)) { $msgs[] = "$rel: a folder: skipped (move files, one at a time)."; continue; }
        if (hd_protected(ltrim(substr($abs, strlen($root)), '/'), $menu, hd_manifest($root))) { $msgs[] = "$rel: PROTECTED: the site needs it, so it is never moved."; continue; }
        if (hd_move($abs, $q . '/' . $ts . '/' . $rel)) { $msgs[] = "$rel: moved to quarantine."; hd_log($root, "QUARANTINE $rel -> _quarantine/$ts/$rel"); }
        else $msgs[] = "$rel: could not be moved (permissions?).";
    }
    return $msgs;
}

function hd_do_restore($root, $items)
{
    $msgs = array(); $menu = hd_menu_dirs($root);
    foreach ($items as $item) {
        $abs = hd_safe($root, '_quarantine/' . $item); $parts = explode('/', (string)$item, 2);
        if ($abs === null || is_dir($abs) || count($parts) < 2 || !preg_match('/^\d{8}-\d{6}$/', $parts[0])) { $msgs[] = "$item: not in quarantine: skipped."; continue; }
        $rel = $parts[1];
        if (hd_safe($root, $rel) !== null || file_exists($root . '/' . $rel)) { $msgs[] = "$rel: something is already at that path, so it was not overwritten."; continue; }
        if (hd_protected($rel, $menu, hd_manifest($root))) { $msgs[] = "$rel: PROTECTED path: not restored over the site's own files."; continue; }
        if (hd_move($abs, $root . '/' . $rel)) { $msgs[] = "$rel: restored."; hd_log($root, "RESTORE $item -> $rel"); } else $msgs[] = "$rel: could not be restored (permissions?).";
    }
    return $msgs;
}

function hd_do_delete($root, $items, $confirm)
{
    if ($confirm !== 'DELETE') return array('Nothing was deleted: type DELETE (capitals) in the box to confirm.');
    $msgs = array();
    foreach ($items as $item) {
        $abs = hd_safe($root, '_quarantine/' . $item);
        if ($abs === null || is_dir($abs) || strpos($abs, $root . '/_quarantine/') !== 0) { $msgs[] = "$item: not a file in quarantine: skipped."; continue; }
        if (@unlink($abs)) { $msgs[] = "$item: deleted for good."; hd_log($root, "DELETE _quarantine/$item"); } else $msgs[] = "$item: could not be deleted.";
    }
    /* tidy folders left empty */
    $q = $root . '/_quarantine'; if (is_dir($q)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($q, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname()); }
    return $msgs;
}

/** Insert the lock after the opening tag, or after a leading declare(...); statement. Returns array(newSource|null, message). */
function hd_inject($src, $rel)
{
    if (substr($src, 0, 5) !== '<?php') return array(null, 'does not start with <?php, so I will not guess where the lock goes (lock it by hand).');
    if (strpos($src, 'MERIDIAN-GATE') !== false) return array(null, 'is already locked.');
    try { $tok = token_get_all($src, TOKEN_PARSE); } catch (ParseError $e) { return array(null, 'does not parse as PHP as it stands (' . $e->getMessage() . '), so I will not touch it.'); }
    $depth = substr_count($rel, '/');
    $inj = "require_once __DIR__ . '/" . str_repeat('../', $depth) . "lib/gate.php'; meridian_gate(); /* MERIDIAN-GATE: locked by harden.php; harden.php can take this line out */";
    $off = 0; $offs = array(); foreach ($tok as $t) { $offs[] = $off; $off += is_array($t) ? strlen($t[1]) : strlen($t); }
    $i = 1; $n = count($tok); $after = null;   /* token 0 is the opening tag, which includes its newline */
    while ($i < $n && is_array($tok[$i]) && in_array($tok[$i][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) $i++;
    if ($i < $n && is_array($tok[$i]) && $tok[$i][0] === T_DECLARE) {
        $paren = 0; $j = $i + 1;
        for (; $j < $n; $j++) { $t = $tok[$j]; $s = is_array($t) ? $t[1] : $t; if ($s === '(') $paren++; elseif ($s === ')') $paren--; elseif ($s === ';' && $paren === 0) break; }
        if ($j < $n) { $after = $offs[$j] + 1; $new = substr($src, 0, $after) . "\n" . $inj . substr($src, $after); }
    }
    if ($after === null) { $after = strlen($tok[0][1]); $new = substr($src, 0, $after) . $inj . "\n" . substr($src, $after); }
    try { token_get_all($new, TOKEN_PARSE); } catch (ParseError $e) { return array(null, 'would not parse as PHP after the change (' . $e->getMessage() . '): left exactly as it was.'); }
    return array($new, '');
}

function hd_write_atomic($abs, $content)
{
    $tmp = $abs . '.hdtmp'; $perm = @fileperms($abs);
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) return false;
    if ($perm !== false) @chmod($tmp, $perm & 0777);
    if (!@rename($tmp, $abs)) { @unlink($tmp); return false; }
    hd_forget($abs);
    return true;
}

function hd_do_lock($root, $rels)
{
    $msgs = array(); $menu = hd_menu_dirs($root); $q = hd_qdir($root); $ts = gmdate('Ymd-His');
    foreach ($rels as $rel) {
        $abs = hd_safe($root, $rel);
        if ($abs === null || is_dir($abs) || !preg_match('/\.php$/i', $rel)) { $msgs[] = "$rel: not a PHP file in this site: skipped."; continue; }
        if (hd_protected($rel, $menu, hd_manifest($root))) { $msgs[] = "$rel: PROTECTED: the site needs it open (or it has its own login), so it is never locked."; continue; }
        $st = hd_lock_state($abs);
        if ($st === 'locked') { $msgs[] = "$rel: already locked."; continue; }
        if ($st === 'key' || $st === 'login') { $msgs[] = "$rel: already asks for a key or a login. Adding the control panel login would break anything that calls it with the key: skipped."; continue; }
        $src = (string)file_get_contents($abs);
        if (preg_match('/\bsession_start\s*\(/', $src)) { $msgs[] = "$rel: starts its own session, which would clash with the lock's: lock it by hand."; continue; }
        list($new, $why) = hd_inject($src, $rel);
        if ($new === null) { $msgs[] = "$rel: $why"; continue; }
        if ($q !== null) { @mkdir($q . '/locks/' . $ts . '/' . dirname($rel), 0755, true); @file_put_contents($q . '/locks/' . $ts . '/' . $rel, $src); }   /* the original, kept in quarantine */
        if (hd_write_atomic($abs, $new)) { $msgs[] = "$rel: LOCKED. Open it in a private window to see the login."; hd_log($root, "LOCK $rel (original kept in _quarantine/locks/$ts/$rel)"); }
        else $msgs[] = "$rel: could not be written (permissions?): left as it was.";
    }
    return $msgs;
}

function hd_do_unlock($root, $rels)
{
    $msgs = array();
    foreach ($rels as $rel) {
        $abs = hd_safe($root, $rel);
        if ($abs === null || is_dir($abs) || !preg_match('/\.php$/i', $rel)) { $msgs[] = "$rel: not a PHP file in this site: skipped."; continue; }
        $src = (string)file_get_contents($abs);
        if (strpos($src, 'MERIDIAN-GATE') === false) { $msgs[] = "$rel: was not locked by this tool."; continue; }
        $lines = preg_split('/(?<=\n)/', $src); $keep = array(); $removed = 0;
        foreach ($lines as $l) { if (strpos($l, 'MERIDIAN-GATE') !== false && strpos($l, 'meridian_gate();') !== false) { $removed++; continue; } $keep[] = $l; }
        $new = implode('', $keep);
        try { token_get_all($new, TOKEN_PARSE); } catch (ParseError $e) { $msgs[] = "$rel: would not parse after removing the lock: left as it was."; continue; }
        if ($removed !== 1) { $msgs[] = "$rel: found $removed lock lines, expected one: left as it was."; continue; }
        if (hd_write_atomic($abs, $new)) { $msgs[] = "$rel: unlocked."; hd_log($root, "UNLOCK $rel"); } else $msgs[] = "$rel: could not be written: left as it was.";
    }
    return $msgs;
}

/** Take write permission away from "everyone" on files that anyone on a shared server could edit. Only the permission bits change. */
function hd_do_fixperm($root, $rels)
{
    $msgs = array();
    foreach ($rels as $rel) {
        $abs = hd_safe($root, $rel);
        if ($abs === null) { $msgs[] = "$rel: not found, or not inside this site: skipped."; continue; }
        $perm = @fileperms($abs); if ($perm === false || !($perm & 0002)) { $msgs[] = "$rel: is not world-writable: left alone."; continue; }
        $new = is_dir($abs) ? 0755 : 0644;
        if (@chmod($abs, $new)) { $msgs[] = "$rel: permissions " . decoct($perm & 0777) . " -> " . decoct($new) . "."; hd_log($root, "CHMOD $rel " . decoct($perm & 0777) . ' -> ' . decoct($new)); } else $msgs[] = "$rel: could not be changed (permissions?).";
    }
    return $msgs;
}

function hd_quarantine_list($root)
{
    $out = array(); $q = $root . '/_quarantine'; if (!is_dir($q)) return $out;
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($q, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS), function ($c) { return !$c->isLink(); }));
    foreach ($it as $f) {
        $rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($q)), '/');
        if ($rel === '.htaccess' || $rel === 'index.html' || $rel === 'ACTIONS.log') continue;
        $locks = (strpos($rel, 'locks/') === 0);
        $out[] = array('item' => $rel, 'size' => (int)$f->getSize(), 'lock' => $locks);
    }
    usort($out, function ($a, $b) { return strcmp($b['item'], $a['item']); });
    return $out;
}

/** The manifest of a release: every file's md5. Run at build time on a clean tree. */
function hd_make_manifest($root)
{
    $files = array();
    foreach (hd_walk($root) as $p => $f) {
        if ($p === '__truncated__' || $f->isDir()) continue;
        $rel = ltrim(substr(str_replace('\\', '/', $p), strlen($root)), '/');
        if ($rel === '.env' || $rel === 'harden-manifest.json' || strpos($rel, '_quarantine') === 0 || strpos($rel, '.git/') === 0) continue;
        $files[$rel] = md5_file($p);
    }
    ksort($files);
    return array('made' => gmdate('c'), 'count' => count($files), 'note' => 'What this release ships. harden.php compares the live site to it.', 'files' => $files);
}

function hd_htaccess_snippet()
{
    return "# Added defense in depth: even if a backup or a temp file is left here, the web server will not hand it out.\n"
         . "<FilesMatch \"(\\.(bak|old|orig|save|swp|swo|tmp|temp|zip|tar|tgz|gz|bz2|7z|rar|sql|dump|sqlite|sqlite3|pem|key)\$|~\$|^\\.(git|svn|htpasswd|DS_Store))\">\n"
         . "  Require all denied\n</FilesMatch>\n\n"
         . "# And stop the server listing the contents of a folder that has no index file:\n"
         . "<IfModule mod_autoindex.c>\n  IndexIgnore *\n</IfModule>\n\n"
         . "# harden-manifest.json lists every file on the site (it is for the tool, not for visitors):\n"
         . "<FilesMatch \"^harden-manifest\\.json\$\">\n  Require all denied\n</FilesMatch>\n";
}

/* ===================================================================== THE COMMAND LINE (read-only) */
function hd_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hd_size($b) { return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : ($b >= 1024 ? round($b / 1024, 1) . ' KB' : $b . ' B'); }
function hd_rank($l) { return $l === 'danger' ? 0 : ($l === 'review' ? 1 : 2); }

if ($HD_CLI) {
    $a = array_slice($_SERVER['argv'], 1);
    if (in_array('--make-manifest', $a, true)) { echo json_encode(hd_make_manifest($HD_ROOT), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"; exit(0); }
    $scan = hd_scan($HD_ROOT);
    if (in_array('--json', $a, true)) { echo json_encode($scan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"; exit(0); }
    usort($scan['rows'], function ($x, $y) { return hd_rank($x['level']) <=> hd_rank($y['level']) ?: strcmp($x['rel'], $y['rel']); });
    echo "HARDEN REPORT (read-only: nothing was changed)\n  scanned {$scan['files']} files in $HD_ROOT" . ($scan['manifest'] ? '' : "\n  NO harden-manifest.json: \"not part of this release\" cannot be checked") . ($scan['truncated'] ? "\n  (stopped at the file limit)" : '') . "\n\n";
    foreach ($scan['rows'] as $r) printf("[%-6s] %-46s %8s  %s%s\n", strtoupper($r['level']), $r['rel'], hd_size($r['size']), $r['cat'], $r['protected'] ? '  (PROTECTED: never touched)' : '');
    if (!$scan['rows']) echo "  nothing found.\n";
    echo "\nsummary: " . count(array_filter($scan['rows'], function ($r) { return $r['level'] === 'danger'; })) . " danger, " . count(array_filter($scan['rows'], function ($r) { return $r['level'] === 'review'; })) . " to review\n";
    exit(0);
}

/* ===================================================================== THE PAGE (behind the login) */
header('X-Robots-Tag: noindex, nofollow'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
@set_time_limit(60);
if (empty($_SESSION['hd_csrf'])) $_SESSION['hd_csrf'] = bin2hex(random_bytes(16));

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hd_action'])) {
    $msgs = array();
    if (!hash_equals($_SESSION['hd_csrf'], (string)(isset($_POST['hd_csrf']) ? $_POST['hd_csrf'] : ''))) $msgs[] = 'That form had expired, so nothing was done. Try again.';
    else {
        $paths = isset($_POST['paths']) && is_array($_POST['paths']) ? array_slice(array_map('strval', $_POST['paths']), 0, 500) : array();
        switch ((string)$_POST['hd_action']) {
            case 'quarantine': $msgs = $paths ? hd_do_quarantine($HD_ROOT, $paths) : array('Nothing was ticked.'); break;
            case 'lock':       $msgs = $paths ? hd_do_lock($HD_ROOT, $paths) : array('Nothing was ticked.'); break;
            case 'unlock':     $msgs = $paths ? hd_do_unlock($HD_ROOT, $paths) : array('Nothing was ticked.'); break;
            case 'fixperm':    $msgs = $paths ? hd_do_fixperm($HD_ROOT, $paths) : array('Nothing was ticked.'); break;
            case 'restore':    $msgs = $paths ? hd_do_restore($HD_ROOT, $paths) : array('Nothing was ticked.'); break;
            case 'delete':     $msgs = $paths ? hd_do_delete($HD_ROOT, $paths, (string)(isset($_POST['confirm']) ? $_POST['confirm'] : '')) : array('Nothing was ticked.'); break;
            default: $msgs = array('Unknown action.');
        }
    }
    /* the cache note belongs after a CHANGE, not after a refusal */
    $changed = count(array_filter($msgs, function ($m) { return (bool)preg_match('/: (LOCKED\.|unlocked\.|moved to quarantine\.|restored\.)/', (string)$m); }));
    if ($changed > 0 && ($hint = hd_cache_hint()) !== '') $msgs[] = $hint;
    $_SESSION['hd_flash'] = $msgs;
    header('Location: ' . (isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : 'harden.php'), true, 303); exit;
}
$flash = isset($_SESSION['hd_flash']) ? $_SESSION['hd_flash'] : array(); unset($_SESSION['hd_flash']);

$t0 = microtime(true); $scan = hd_scan($HD_ROOT); $ms = (int)round((microtime(true) - $t0) * 1000);
$rows = $scan['rows']; usort($rows, function ($x, $y) { return hd_rank($x['level']) <=> hd_rank($y['level']) ?: strcmp($x['rel'], $y['rel']); });
$groups = array('pages' => array(), 'junk' => array(), 'notrel' => array(), 'differs' => array(), 'perms' => array());
foreach ($rows as $r) {
    if (in_array($r['cat'], array('diagnostic page', 'operator tool', 'page not on the menu'), true)) $groups['pages'][] = $r;
    elseif (in_array($r['cat'], array('PHP file that is not part of this release', 'file that is not part of this release', 'internal notes'), true)) $groups['notrel'][] = $r;
    elseif ($r['cat'] === 'differs from this release') $groups['differs'][] = $r;
    elseif ($r['cat'] === 'world-writable') $groups['perms'][] = $r;
    else $groups['junk'][] = $r;
}
$csrf = $_SESSION['hd_csrf'];
$self = hd_h(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : 'harden.php');
$badge = function ($l) { return '<span class="b ' . hd_h($l) . '">' . hd_h($l === 'danger' ? 'act on this' : ($l === 'review' ? 'look at this' : 'info')) . '</span>'; };
$stateBadge = function ($s) { $m = array('open' => array('OPEN to anyone', 'danger'), 'locked' => array('locked', 'ok'), 'key' => array('asks for a key', 'info'), 'login' => array('asks for a login', 'ok')); return $s === null ? '' : '<span class="b ' . $m[$s][1] . '">' . hd_h($m[$s][0]) . '</span>'; };
$table = function ($list, $withState, $showProtected = false) use ($badge, $stateBadge) {
    if (!$list) return '<p class="muted">Nothing found here.</p>';
    $h = '<table><tr><th></th><th>File</th><th>What it is and why it matters</th>' . ($withState ? '<th>Now</th>' : '') . '<th class="r">Size</th><th>Changed</th></tr>';
    foreach ($list as $r) {
        $box = ($r['protected'] && !$showProtected) ? '<span class="muted" title="The site needs this: never moved">kept</span>' : '<input type="checkbox" name="paths[]" value="' . hd_h($r['rel']) . '"' . ($r['tick'] ? ' checked' : '') . '>';
        $ev = ''; if ($r['refs'] !== null && $r['refs']['snips']) { $ev = '<div class="ev">The game\'s own text says: ' . implode(' &hellip; ', array_map(function ($s) { return '<code>' . hd_h($s) . '</code>'; }, $r['refs']['snips'])) . '</div>'; }
        $h .= '<tr><td>' . $box . '</td><td><b>' . hd_h($r['rel']) . '</b><br>' . $badge($r['level']) . ' <span class="muted">' . hd_h($r['cat']) . '</span></td><td>' . hd_h($r['what'] !== '' ? $r['what'] : $r['why']) . ($r['what'] !== '' && $r['why'] !== '' ? ' ' . hd_h($r['why']) : '') . $ev . '</td>'
           . ($withState ? '<td>' . $stateBadge($r['state']) . '</td>' : '') . '<td class="r">' . hd_h(hd_size($r['size'])) . '</td><td class="muted">' . hd_h(gmdate('Y-m-d', $r['mtime'])) . '</td></tr>';
    }
    return $h . '</table>';
};
$form = function ($inner) use ($csrf, $self) { return '<form method="post" action="' . $self . '"><input type="hidden" name="hd_csrf" value="' . hd_h($csrf) . '">' . $inner . '</form>'; };
$qlist = hd_quarantine_list($HD_ROOT);

header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>Harden the site</title><style>'
   . 'body{margin:0;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1c2127;background:#f4f5f7}main{max-width:1240px;margin:0 auto;padding:22px}h1{font-size:23px;margin:0 0 4px}h2{font-size:17px;margin:30px 0 4px}'
   . '.muted{color:#6b7480}.lead{color:#5a6470;margin:0 0 14px}table{border-collapse:collapse;width:100%;background:#fff;border:1px solid #d8dce1;margin:8px 0}th,td{text-align:left;padding:8px 11px;border-bottom:1px solid #eceef1;vertical-align:top}th{background:#f8f9fa;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#6b7480}.r{text-align:right;white-space:nowrap}'
   . '.b{display:inline-block;font-size:11px;font-weight:700;padding:1px 8px;border-radius:10px}.danger{background:#f8d7d7;color:#9b1c1c}.review{background:#fbeccb;color:#8a5a00}.info{background:#e6eaef;color:#4b5563}.ok{background:#dff3e4;color:#17692f}'
   . '.note{background:#fff8e1;border:1px solid #f0d98c;border-radius:8px;padding:10px 14px;margin:0 0 14px}.done{background:#e8f5ec;border-color:#b8dcc4}.ev{margin-top:5px;font-size:13px;color:#4b5563}code{background:#f0f2f5;padding:1px 5px;border-radius:4px}pre{background:#fff;border:1px solid #d8dce1;border-radius:8px;padding:12px;overflow-x:auto;font-size:12.5px}'
   . 'button{background:#0b5cad;color:#fff;border:0;border-radius:6px;padding:8px 14px;font-size:14px;cursor:pointer;margin:6px 8px 0 0}button.warn{background:#9b1c1c}button.alt{background:#5a6470}input[type=text]{padding:7px 9px;border:1px solid #bfc5cc;border-radius:6px;width:110px}'
   . '</style></head><body><main><h1>Harden the site</h1><p class="lead">Scanned ' . (int)$scan['files'] . ' files in ' . $ms . ' ms. <b>Opening this page changed nothing.</b> Every box below is a proposal: only high-confidence leftovers start ticked, and the site\'s own files are never offered.'
   . ($scan['manifest'] ? '' : ' <b>harden-manifest.json is missing</b>, so "not part of this release" cannot be checked.') . ($scan['truncated'] ? ' (Stopped at the file limit.)' : '') . ' <a href="' . $self . '">Scan again</a></p>';
foreach ($flash as $m) echo '<p class="note done">' . hd_h($m) . '</p>';

echo '<h2>1. Pages and tools that are open to anyone</h2><p class="lead">Diagnostics, operator tools and pages that are live but not on your menu (the menu is your sitemap: ' . hd_h(implode(', ', $scan['menu'])) . '). <b>Lock</b> makes a page ask for the control panel password. A page that already checks a key is left alone: adding a login would break whatever calls it with the key.</p>'
   . $form($table($groups['pages'], true) . '<button name="hd_action" value="lock">Lock ticked pages</button><button name="hd_action" value="unlock" class="alt">Unlock ticked pages</button><button name="hd_action" value="quarantine" class="warn">Move ticked to quarantine</button>');
echo '<h2>2. Backups, leftovers and risky files</h2><p class="lead">What should not be sitting on a live server. Archives and database dumps are not ticked: they may be what a deploy is waiting for, and they are the files that leak the most.</p>'
   . $form($table($groups['junk'], false) . '<button name="hd_action" value="quarantine" class="warn">Move ticked to quarantine</button>');
echo '<h2>3. Not part of this release</h2><p class="lead">Files this release does not ship. Nothing is ticked. A PHP file here deserves a look before you decide.</p>' . $form($table($groups['notrel'], false) . '<button name="hd_action" value="quarantine" class="warn">Move ticked to quarantine</button>');
echo '<h2>4. Release files that have changed</h2><p class="lead">Files whose contents differ from what this release ships: older, or edited. For your information (a changed <code>index.php</code> would show here).</p>' . $table($groups['differs'], false);
echo '<h2>5. Permissions</h2><p class="lead">Files anyone on the server can edit. This changes only the permission bits (files to 644, folders to 755), so it is safe even on the site\'s own files.</p>' . ($groups['perms'] ? $form($table($groups['perms'], false, true) . '<button name="hd_action" value="fixperm">Fix ticked permissions</button>') : '<p class="muted">None.</p>');
echo '<h2>6. Folders that could be listed</h2>' . ($scan['noindex'] ? '<p class="lead">These folders have no index file, so a server that allows directory listing would show their contents: <code>' . hd_h(implode('</code> <code>', $scan['noindex'])) . '</code>. The lines in section 8 close that.</p>' : '<p class="muted">None.</p>');
echo '<h2>7. Quarantine</h2><p class="lead">Moved here, and the web server refuses to serve this folder. <b>Restore</b> puts a file back (never over something already there). <b>Delete forever</b> is permanent and needs DELETE typed in the box.</p>';
if ($qlist) {
    $tb = '<table><tr><th></th><th>File (when moved / where from)</th><th class="r">Size</th></tr>';
    foreach ($qlist as $q) $tb .= '<tr><td><input type="checkbox" name="paths[]" value="' . hd_h($q['item']) . '"></td><td>' . hd_h($q['item']) . ($q['lock'] ? ' <span class="muted">(the original of a page you locked)</span>' : '') . '</td><td class="r">' . hd_h(hd_size($q['size'])) . '</td></tr>';
    echo $form($tb . '</table><button name="hd_action" value="restore">Restore ticked</button> <input type="text" name="confirm" placeholder="type DELETE" autocomplete="off"> <button name="hd_action" value="delete" class="warn">Delete ticked forever</button>');
} else echo '<p class="muted">Empty.</p>';
echo '<h2>8. Lines to add to <code>.htaccess</code> (not added for you)</h2><p class="lead">Defense in depth: even if a backup is left behind, the server will not hand it out. Add them by hand, then load your home page: if it shows an error, remove them.</p><pre>' . hd_h(hd_htaccess_snippet()) . '</pre>';
echo '<p class="muted">Never touched, whatever you tick: index.php, lib/, api/, mcp/, mcp.php, cron.php, install.php, deploy.php, .env, .htaccess, the menu pages, assets/, .well-known/, robots.txt, sitemap.xml, agents.txt, agents.md, llms.txt, this page and its manifest. A log of every change is kept in _quarantine/ACTIONS.log.</p></main></body></html>';
