<?php
/**
 * backup.php — zips the entire live site, as it actually stands today, and
 * offers it as a direct download. Also keeps a copy under _backups/, which
 * .htaccess already refuses to serve — nothing else here had to change to
 * make that path safe.
 *
 * WHY THIS EXISTS. A bundle zip Claude ships is deliberately incomplete: it
 * skips install.php (run once), the static utility pages, start/ (unchanged
 * in a long time), and — the one that actually matters — every glTF model
 * under view/models/, which the designer uploads straight to the live host
 * via deploy.php and which has never once been captured in a bundle Claude
 * built locally. This is the tool that answers "what does the live site
 * actually contain right now", rather than "what did the last bundle say".
 *
 * Protected by INSTALL_KEY in .env — the same key install.php already uses,
 * rather than a second secret to keep track of.
 */

require_once __DIR__ . '/lib/config.php';

ini_set('display_errors', '0');
@set_time_limit(120);
error_reporting(E_ALL & ~E_DEPRECATED);

$ROOT = __DIR__;

$key      = env('INSTALL_KEY');
$given    = isset($_REQUEST['key']) ? (string)$_REQUEST['key'] : '';
$unlocked = ($key !== null && $key !== '' && hash_equals($key, $given));

/* Nothing under these ever goes in the zip, however the file list is built.
   An allowlist would need updating every time a new directory is added; a
   short denylist of the things that are actually dangerous does not. */
function backup_excluded(string $relPath): bool
{
    $skip = array(
        '.env', '.env.local', '.env.production',
        '_deploy_attempts.json',
    );
    $base = basename($relPath);
    if (in_array($base, $skip, true)) return true;
    if (strpos($relPath, '_backups/') === 0) return true;   /* never zip its own output */
    if (strpos($relPath, '.git/') === 0) return true;
    return false;
}

/** Every real file under $root, as paths relative to it, in a stable order. */
function backup_file_list(string $root): array
{
    $out = array();
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $file) {
        if (!$file->isFile()) continue;
        $rel = ltrim(str_replace($root, '', $file->getPathname()), '/\\');
        $rel = str_replace('\\', '/', $rel);
        if (backup_excluded($rel)) continue;
        $out[] = $rel;
    }
    sort($out);
    return $out;
}

function backup_human_bytes(int $b): string
{
    if ($b < 1024) return $b . ' B';
    if ($b < 1024 * 1024) return round($b / 1024, 1) . ' KB';
    return round($b / (1024 * 1024), 1) . ' MB';
}

$existing = array();
if (is_dir($ROOT . '/_backups')) {
    foreach (glob($ROOT . '/_backups/meridian-backup-*.zip') as $f) {
        $existing[] = array('name' => basename($f), 'size' => filesize($f),
                            'time' => filemtime($f));
    }
    usort($existing, function ($a, $b) { return $b['time'] - $a['time']; });
}

$didBuild = false; $builtName = null; $builtCount = 0; $builtBytes = 0;
$doDownload = isset($_GET['download']) ? (string)$_GET['download'] : null;
$doPrune = isset($_POST['prune']);
$pruneMsg = null;

if ($unlocked && $doPrune) {
    /* Keep the ten most recent; a shared-hosting quota is not unlimited and
       nothing here needs a backup from six months ago once there are newer
       ones. */
    $keep = 10;
    $sorted = $existing;
    $removed = 0;
    for ($i = $keep; $i < count($sorted); $i++) {
        @unlink($ROOT . '/_backups/' . $sorted[$i]['name']);
        $removed++;
    }
    $pruneMsg = $removed > 0
        ? "Removed $removed old backup" . ($removed === 1 ? '' : 's') . ', kept the ' . $keep . ' most recent.'
        : 'Nothing to prune — already at or under ' . $keep . '.';
    $existing = array_slice($sorted, 0, $keep);
}

$noZip = !class_exists('ZipArchive');

if ($unlocked && isset($_POST['build']) && $noZip) {
    /* Shared hosting doesn't always ship every PHP extension. Say so plainly
       rather than let a fatal error stand in for an explanation — this page
       exists specifically so a missing capability is legible, not a 500. */
    $didBuild = false;
}

if ($unlocked && isset($_POST['build']) && !$noZip) {
    if (!is_dir($ROOT . '/_backups')) @mkdir($ROOT . '/_backups', 0755, true);

    $files = backup_file_list($ROOT);
    $stamp = date('Y-m-d-His');
    $name  = 'meridian-backup-' . $stamp . '.zip';
    $path  = $ROOT . '/_backups/' . $name;

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        foreach ($files as $rel) {
            $zip->addFile($ROOT . '/' . $rel, $rel);
        }
        /* A short manifest inside the zip itself — what was deliberately
           left out, and when this was taken, without needing this page's
           own output to still be around to explain it later. */
        $manifest = "MERIDIAN — FULL SITE BACKUP\n"
                  . "Taken: " . date('Y-m-d H:i:s T') . "\n"
                  . "Files: " . count($files) . "\n\n"
                  . "DELIBERATELY EXCLUDED: .env and variants (secrets), "
                  . "_deploy_attempts.json, this tool's own _backups/ directory, "
                  . "any .git directory.\n\n"
                  . "Everything else on the live site is here, including whatever "
                  . "glTF models under view/models/ were uploaded directly via "
                  . "deploy.php and never shipped in any bundle zip.\n";
        $zip->addFromString('BACKUP-MANIFEST.txt', $manifest);
        $zip->close();

        $didBuild = true; $builtName = $name; $builtCount = count($files);
        $builtBytes = filesize($path);
        array_unshift($existing, array('name' => $name, 'size' => $builtBytes, 'time' => time()));
    }
}

/* A direct download, either of what was just built or of any older backup
   already sitting in _backups/ — no FTP client required. */
if ($unlocked && $doDownload !== null) {
    $safe = basename($doDownload);
    $path = $ROOT . '/_backups/' . $safe;
    if (strpos($safe, 'meridian-backup-') === 0 && substr($safe, -4) === '.zip' && is_file($path)) {
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $safe . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
    http_response_code(404);
    exit('Not found.');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Meridian — full site backup</title>
<style>
  body { margin:0; padding:40px 20px; background:#16181a; color:#e2e6cf;
         font-family: ui-monospace,"Cascadia Mono",Consolas,"Courier New",monospace;
         font-size:14px; line-height:1.7; }
  main { max-width:640px; margin:0 auto; }
  h1 { font-size:13px; letter-spacing:.28em; text-transform:uppercase;
       color:#e0a63c; margin:0 0 4px; font-weight:normal; }
  .sub { font-size:11px; letter-spacing:.14em; text-transform:uppercase;
         color:#6e7663; margin:0 0 28px; }
  p { color:#c2cbb4; }
  input[type=password] { background:#0f1113; border:1px solid #2a2f28; color:#e2e6cf;
         font:inherit; padding:8px 10px; width:100%; box-sizing:border-box; }
  button { background:#2a2f28; border:1px solid #3a4038; color:#e0a63c; font:inherit;
           padding:8px 16px; cursor:pointer; margin-top:10px; }
  button:hover { background:#3a4038; }
  table { width:100%; border-collapse:collapse; margin:16px 0; font-size:13px; }
  td { padding:6px 4px; border-bottom:1px solid #2a2f28; }
  a { color:#e0a63c; }
  .rule { height:1px; background:#2a2f28; margin:26px 0; }
  .note { color:#6e7663; font-size:12px; }
</style>
</head>
<body>
<main>
  <h1>Meridian</h1>
  <div class="sub">Full site backup</div>

<?php if (!$unlocked): ?>
  <p>Not the bundle Claude ships you between rounds — this zips whatever the
  live site actually contains right now, including anything uploaded
  directly (glTF models, manual FTP changes) that never went through a
  bundle at all.</p>
  <form method="get">
    <input type="password" name="key" autofocus placeholder="value of INSTALL_KEY in .env">
    <button type="submit">Unlock</button>
  </form>

<?php else: ?>

  <?php if ($noZip): ?>
    <p style="color:#e8836a">PHP's <code>zip</code> extension is not enabled on
    this host, so nothing can be built here. IONOS's control panel can usually
    enable it per-domain under PHP configuration; ask their support if not.</p>
  <?php elseif ($didBuild): ?>
    <p>Built <b><?= htmlspecialchars($builtName) ?></b> —
       <?= $builtCount ?> files, <?= backup_human_bytes($builtBytes) ?>.</p>
    <p><a href="?key=<?= urlencode($given) ?>&download=<?= urlencode($builtName) ?>">Download it now</a>
       — a copy also stays in <code>_backups/</code>, which the public site
       already refuses to serve.</p>
  <?php endif; ?>

  <?php if ($pruneMsg): ?>
    <p><?= htmlspecialchars($pruneMsg) ?></p>
  <?php endif; ?>

  <form method="post">
    <input type="hidden" name="key" value="<?= htmlspecialchars($given) ?>">
    <button type="submit" name="build" value="1">Build a fresh backup now</button>
  </form>

  <div class="rule"></div>

  <?php if ($existing): ?>
    <p class="note">Existing backups, newest first:</p>
    <table>
      <?php foreach ($existing as $b): ?>
      <tr>
        <td><a href="?key=<?= urlencode($given) ?>&download=<?= urlencode($b['name']) ?>"><?= htmlspecialchars($b['name']) ?></a></td>
        <td><?= backup_human_bytes($b['size']) ?></td>
        <td class="note"><?= date('Y-m-d H:i', $b['time']) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php if (count($existing) > 3): ?>
    <form method="post">
      <input type="hidden" name="key" value="<?= htmlspecialchars($given) ?>">
      <button type="submit" name="prune" value="1">Keep only the 10 most recent</button>
    </form>
    <?php endif; ?>
  <?php else: ?>
    <p class="note">No backups yet.</p>
  <?php endif; ?>

  <div class="rule"></div>
  <p class="note">Deliberately excluded from every backup: <code>.env</code> and
  variants, <code>_deploy_attempts.json</code>, this tool's own
  <code>_backups/</code> directory, any <code>.git</code> directory.
  Everything else on the live site is included.</p>

<?php endif; ?>
</main>
</body>
</html>
