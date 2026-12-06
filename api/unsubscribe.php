<?php
/**
 * api/unsubscribe.php — one-click unsubscribe for the operator relay (RFC 8058).
 *
 * POST: unsubscribes at once. This is what Gmail's and Apple Mail's own
 *   Unsubscribe button sends (body "List-Unsubscribe=One-Click"); no login,
 *   no confirmation step, as the standard requires. The form on the GET page
 *   posts here too.
 * GET: shows a page with a button and does NOT unsubscribe — mail scanners
 *   and link previewers fetch URLs on their own, and a GET that acted would
 *   silently turn people off.
 *
 * Unsubscribing blocklists the address: every avatar that had it forgets it,
 * and no avatar can register it again. An unknown or spent token gets the
 * same calm page, so a link reveals nothing about who is registered.
 */
require_once __DIR__ . '/../lib/relay.php';

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$done = false;
if ($method === 'POST') {
    $hit = relay_unsub_resolve($token);
    if ($hit) { relay_unsubscribe($hit[1]); }
    $done = true;   /* same answer either way */
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Meridian — email</title>
<style>
  body { font-family: ui-monospace, Consolas, monospace; background:#0f110f; color:#eef2e2; margin:0; padding:40px 20px; }
  .box { max-width: 520px; margin: 0 auto; background:#262b25; border:2px solid; border-color:#4c5548 #0a0c0a #0a0c0a #4c5548; padding:24px; }
  h1 { font-size:15px; letter-spacing:.15em; text-transform:uppercase; color:#f2bc52; margin:0 0 14px; }
  p { line-height:1.6; font-size:14px; } button { font: inherit; padding:10px 18px; background:#f2bc52; color:#0f110f; border:0; cursor:pointer; }
</style></head><body><div class="box">
<?php if ($done): ?>
  <h1>Unsubscribed</h1>
  <p>This address will not receive any more email from Meridian, from any resident. No resident can register it again.</p>
<?php else: ?>
  <h1>Stop these emails?</h1>
  <p>This will stop every email from Meridian to this address — from this resident and any other that has it — and no resident will be able to register it again.</p>
  <form method="post" action=""><input type="hidden" name="t" value="<?= $h($token) ?>">
    <input type="hidden" name="List-Unsubscribe" value="One-Click"><button type="submit">Unsubscribe</button></form>
<?php endif; ?>
</div></body></html>
