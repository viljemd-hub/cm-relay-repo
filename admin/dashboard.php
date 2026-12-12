<?php
/**
 * CM Relay
 * File: admin/dashboard.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Read-only visual overview of the whole Relay flow (Channex <-> workers
 * <-> installations <-> review queue) - built 2026-12-12 at the owner's
 * request for a single glance at liveness + money, not a control surface.
 * Deliberately has NO action forms at all; review_queue.php stays the only
 * place that approves/denies/forgets anything. Same session/operator_secret
 * auth as review_queue.php (copy of that exact pattern, not a shared
 * include, since it's only ~20 lines and keeping each admin page
 * self-contained means neither can break the other).
 */

declare(strict_types=1);

session_start();

require_once __DIR__ . '/../src/signup/signup_lib.php';
require_once __DIR__ . '/../src/dashboard/dashboard_lib.php';

function relay_operator_secret(): ?string
{
    return (json_decode((string)@file_get_contents(relay_secrets_root() . '/relay_operator_secret.json'), true))['secret'] ?? null;
}

$configuredSecret = relay_operator_secret();
$loginError = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['operator_secret'])) {
    if ($configuredSecret !== null && hash_equals($configuredSecret, (string)$_POST['operator_secret'])) {
        $_SESSION['relay_operator_authed'] = true;
    } else {
        $loginError = 'Wrong secret.';
    }
}

$authed = !empty($_SESSION['relay_operator_authed']);

function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

if (!$authed) {
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>CM Relay — Dashboard</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body{background:#050b18;color:#cfe8ff;font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
.box{background:#0a1630;border:1px solid #1c3a66;border-radius:12px;padding:32px;width:320px;box-shadow:0 0 40px rgba(56,189,248,.15)}
h1{font-size:18px;margin:0 0 16px;color:#7dd3fc}
input{width:100%;box-sizing:border-box;padding:10px;border-radius:8px;border:1px solid #1c3a66;background:#071024;color:#cfe8ff;margin-bottom:12px}
button{width:100%;padding:10px;border-radius:8px;border:none;background:#38bdf8;color:#031022;font-weight:600;cursor:pointer}
.err{color:#fca5a5;font-size:13px;margin-bottom:12px}
</style>
</head>
<body>
<div class="box">
<h1>CM Relay Dashboard</h1>
<?php if ($loginError): ?><div class="err"><?= h($loginError) ?></div><?php endif; ?>
<form method="post">
<input type="password" name="operator_secret" placeholder="Operator secret" autofocus>
<button type="submit">Enter</button>
</form>
</div>
</body>
</html>
<?php
    exit;
}

$registryDb = relay_registry_db();
$privateRoot = getenv('RELAY_PRIVATE_ROOT') ?: '/var/www/relay-private';
$outboxLog = $privateRoot . '/data/outbox_worker.log';
$inboundLog = $privateRoot . '/data/inbound_worker.log';

$outboxLiveness = dashboard_worker_liveness($outboxLog, 60);
$inboundLiveness = dashboard_worker_liveness($inboundLog, 300);
$commandActivity = dashboard_command_activity($registryDb);
$outboxFailures = dashboard_recent_failures($outboxLog);
$inboundFailures = dashboard_recent_failures($inboundLog);
$installSummary = dashboard_installation_summary($registryDb);
$pendingReview = dashboard_pending_review_counts();

function fmt_ago(?int $seconds): string
{
    if ($seconds === null) {
        return 'never';
    }
    if ($seconds < 60) {
        return $seconds . 's ago';
    }
    if ($seconds < 3600) {
        return (int)round($seconds / 60) . 'm ago';
    }
    return (int)round($seconds / 3600) . 'h ago';
}

?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>CM Relay — Dashboard</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="60">
<style>
:root{
  --navy-deep:#030916;
  --navy:#081a3a;
  --navy-card:#0c2149;
  --navy-card-2:#0e2a5c;
  --border:#1d3f73;
  --sky:#38bdf8;
  --sky-bright:#7dd3fc;
  --sky-dim:#60a5fa;
  --text:#dbeeff;
  --text-dim:#8fb3da;
  --ok:#34d399;
  --warn:#fbbf24;
  --bad:#f87171;
}
*{box-sizing:border-box}
body{
  margin:0;
  background:
    radial-gradient(circle at 15% 0%, rgba(56,189,248,.14), transparent 45%),
    radial-gradient(circle at 85% 10%, rgba(96,165,250,.10), transparent 50%),
    var(--navy-deep);
  color:var(--text);
  font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",system-ui,sans-serif;
  min-height:100vh;
  padding:28px 32px 60px;
}
header{display:flex;align-items:center;justify-content:space-between;margin-bottom:28px;flex-wrap:wrap;gap:12px}
.brand{display:flex;align-items:center;gap:12px}
.brand .dot{width:12px;height:12px;border-radius:50%;background:var(--sky);box-shadow:0 0 14px var(--sky), 0 0 28px var(--sky)}
.brand h1{font-size:22px;margin:0;letter-spacing:.3px;font-weight:650;
  background:linear-gradient(90deg,var(--sky-bright),var(--sky-dim));
  -webkit-background-clip:text;background-clip:text;color:transparent}
.brand .sub{color:var(--text-dim);font-size:12px;letter-spacing:.5px;text-transform:uppercase}
.refresh-note{color:var(--text-dim);font-size:12px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:18px;margin-bottom:22px}
.card{
  background:linear-gradient(160deg,var(--navy-card),var(--navy));
  border:1px solid var(--border);
  border-radius:14px;
  padding:20px;
  position:relative;
  overflow:hidden;
  box-shadow:0 8px 24px rgba(0,0,0,.35);
}
.card::before{
  content:"";position:absolute;inset:0;border-radius:14px;padding:1px;
  background:linear-gradient(135deg,rgba(125,211,252,.35),transparent 60%);
  -webkit-mask:linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
  -webkit-mask-composite:xor;mask-composite:exclude;pointer-events:none;
}
.card h2{margin:0 0 14px;font-size:13px;letter-spacing:.6px;text-transform:uppercase;color:var(--sky-bright);font-weight:600}
.stat{font-size:30px;font-weight:700;color:var(--text);line-height:1}
.stat small{display:block;font-size:12px;color:var(--text-dim);font-weight:400;margin-top:4px}
.pill{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600}
.pill.ok{background:rgba(52,211,153,.12);color:var(--ok)}
.pill.bad{background:rgba(248,113,113,.12);color:var(--bad)}
.pill .led{width:8px;height:8px;border-radius:50%}
.pill.ok .led{background:var(--ok);box-shadow:0 0 8px var(--ok)}
.pill.bad .led{background:var(--bad);box-shadow:0 0 8px var(--bad)}
.worker-row{display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid rgba(255,255,255,.06)}
.worker-row:last-child{border-bottom:none}
.worker-row .name{font-weight:600;color:var(--text)}
.worker-row .meta{font-size:12px;color:var(--text-dim)}
table{width:100%;border-collapse:collapse;font-size:13px}
th{text-align:left;color:var(--text-dim);font-weight:600;font-size:11px;text-transform:uppercase;letter-spacing:.4px;padding:6px 8px;border-bottom:1px solid var(--border)}
td{padding:7px 8px;border-bottom:1px solid rgba(255,255,255,.05);color:var(--text)}
tr:last-child td{border-bottom:none}
.scroll{max-height:220px;overflow-y:auto}
.scroll::-webkit-scrollbar{width:6px}
.scroll::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px}
.tag{font-size:11px;padding:2px 7px;border-radius:6px;background:rgba(56,189,248,.12);color:var(--sky-bright)}
.mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;color:var(--text-dim)}
.err-line{font-size:12px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;color:var(--bad);padding:4px 0;border-bottom:1px solid rgba(255,255,255,.05);white-space:normal;word-break:break-all}
.empty{color:var(--text-dim);font-size:13px;padding:8px 0}
.big-row{display:flex;gap:28px;flex-wrap:wrap}
.big-row .metric{flex:1;min-width:140px}
.footer-note{color:var(--text-dim);font-size:11px;text-align:center;margin-top:30px;letter-spacing:.3px}
.kindtag{display:inline-block;margin-right:10px;color:var(--text-dim);font-size:12px}
.kindtag b{color:var(--sky-bright)}
</style>
</head>
<body>

<header>
  <div class="brand">
    <div class="dot"></div>
    <div>
      <h1>CM Relay</h1>
      <div class="sub">Live Operations Dashboard</div>
    </div>
  </div>
  <div class="refresh-note">auto-refreshing every 60s · <?= h(gmdate('Y-m-d H:i:s')) ?> UTC</div>
</header>

<div class="grid">

  <div class="card">
    <h2>Worker Liveness</h2>
    <div class="worker-row">
      <div>
        <div class="name">Outbox worker</div>
        <div class="meta">pushes commands to Channex · every 1 min</div>
      </div>
      <div>
        <span class="pill <?= $outboxLiveness['alive'] ? 'ok' : 'bad' ?>">
          <span class="led"></span><?= $outboxLiveness['alive'] ? 'LIVE' : 'STALE' ?>
        </span>
        <div class="meta" style="text-align:right;margin-top:4px"><?= h(fmt_ago($outboxLiveness['last_run_seconds_ago'])) ?></div>
      </div>
    </div>
    <div class="worker-row">
      <div>
        <div class="name">Inbound worker</div>
        <div class="meta">pulls events from Channex · every 5 min</div>
      </div>
      <div>
        <span class="pill <?= $inboundLiveness['alive'] ? 'ok' : 'bad' ?>">
          <span class="led"></span><?= $inboundLiveness['alive'] ? 'LIVE' : 'STALE' ?>
        </span>
        <div class="meta" style="text-align:right;margin-top:4px"><?= h(fmt_ago($inboundLiveness['last_run_seconds_ago'])) ?></div>
      </div>
    </div>
  </div>

  <div class="card">
    <h2>Command Queue</h2>
    <div class="big-row">
      <div class="metric">
        <div class="stat"><?= (int)$commandActivity['pending_count'] ?><small>pending right now</small></div>
      </div>
      <div class="metric">
        <div class="stat"><?= (int)$commandActivity['today_count'] ?><small>resolved today</small></div>
      </div>
      <?php if ($commandActivity['dead_count'] > 0): ?>
      <div class="metric">
        <div class="stat" style="color:var(--bad)"><?= (int)$commandActivity['dead_count'] ?><small>dead (gave up)</small></div>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <h2>Pending Review</h2>
    <div class="big-row">
      <div class="metric">
        <div class="stat"><?= (int)$pendingReview['external_signups'] ?><small>external signups</small></div>
      </div>
      <div class="metric">
        <div class="stat"><?= (int)$pendingReview['cm_installation_requests'] ?><small>CM install requests</small></div>
      </div>
    </div>
    <?php if ($pendingReview['total'] > 0): ?>
      <div style="margin-top:12px"><a href="review_queue.php" class="tag">→ open review queue</a></div>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Installations &amp; Revenue</h2>
    <div class="big-row">
      <div class="metric">
        <div class="stat"><?= (int)$installSummary['property_count'] ?><small>billed properties</small></div>
      </div>
      <div class="metric">
        <div class="stat"><?= (int)$installSummary['total_units'] ?><small>total units</small></div>
      </div>
      <div class="metric">
        <div class="stat">&euro;<?= h(number_format((float)$installSummary['mrr_eur'], 2)) ?><small>MRR</small></div>
      </div>
    </div>
    <div style="margin-top:14px">
      <?php foreach (($installSummary['active_by_kind'] ?? []) as $kind => $count): ?>
        <span class="kindtag"><b><?= (int)$count ?></b> <?= h((string)$kind) ?></span>
      <?php endforeach; ?>
    </div>
  </div>

</div>

<div class="grid" style="grid-template-columns:1.4fr 1fr">

  <div class="card">
    <h2>Today's Resolved Commands <span class="tag"><?= (int)$commandActivity['today_count'] ?></span></h2>
    <?php if (empty($commandActivity['today_events'])): ?>
      <div class="empty">Nothing resolved yet today.</div>
    <?php else: ?>
      <div class="scroll">
        <table>
          <tr><th>Time (UTC)</th><th>Installation</th><th>Reason</th><th>Unit</th></tr>
          <?php foreach ($commandActivity['today_events'] as $ev): ?>
            <tr>
              <td class="mono"><?= h(substr((string)$ev['completed_at'], 11, 8)) ?></td>
              <td class="mono"><?= h(substr((string)$ev['installation_uuid'], 0, 8)) ?>&hellip;</td>
              <td><?= h((string)$ev['reason']) ?></td>
              <td class="mono"><?= h((string)$ev['unit']) ?></td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>

    <?php if (!empty($commandActivity['older_days'])): ?>
      <h2 style="margin-top:18px">Earlier Days</h2>
      <?php foreach ($commandActivity['older_days'] as $day => $count): ?>
        <span class="kindtag"><b><?= (int)$count ?></b> on <?= h((string)$day) ?></span>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Recent Errors</h2>
    <?php if (empty($outboxFailures) && empty($inboundFailures)): ?>
      <div class="empty">No recent failures in either worker log.</div>
    <?php else: ?>
      <div class="scroll">
        <?php foreach ($outboxFailures as $line): ?><div class="err-line">[outbox] <?= h($line) ?></div><?php endforeach; ?>
        <?php foreach ($inboundFailures as $line): ?><div class="err-line">[inbound] <?= h($line) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

</div>

<div class="footer-note">CM Relay · read-only operational view · no actions are taken from this page</div>

</body>
</html>
