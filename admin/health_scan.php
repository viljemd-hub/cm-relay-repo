<?php
/**
 * CM Relay
 * File: admin/health_scan.php
 *
 * GET, header X-Operator-Secret: <secrets/relay_operator_secret.json "secret">
 * Scans every active installation's queue for commands stuck in "pending"
 * past a reasonable drain window (the worker cron runs every minute, so
 * anything older than 20 min means something is actually wrong, not just
 * mid-flight). Plain-text output, one "STUCK ..." line per offending
 * command, consumed by relay-health-watch/check_relay_health.sh on GN7.
 *
 * Also lists every sync_error/sync_warning/rate_error event ever recorded
 * (one "SYNCISSUE ..." line each, oldest first) - these are Channex's own
 * signal that it could not fully deliver/process something downstream to
 * an OTA (see inbound_worker.php's docblock: "informational, queued as-is
 * for local CM to log/alert on" - this endpoint is that alerting). Always
 * returns the full list rather than just "new" ones - novelty detection
 * (comparing against the previous call's line count) is check_relay_health.sh's
 * job, same as it already does for the error log, so this endpoint stays
 * a plain stateless read.
 *
 * Also lists every pending admin/review_queue.php request (one
 * "PENDINGREVIEW ..." line each, oldest first) - added 2026-12-18 after a
 * real gap: a new external participant's provisioning request could sit
 * unreviewed indefinitely with no signal besides someone manually opening
 * the review queue. Same "full list, let the shell script diff for
 * novelty" pattern as the sync-issue section above.
 *
 * Same secret as admin/review_queue.php (secrets/relay_operator_secret.json)
 * - this is read-only diagnostics, not an action endpoint, so no CSRF/page
 * token needed, just the shared secret to keep it from being public.
 */
declare(strict_types=1);

require_once __DIR__ . '/../src/db/registry.php';
require_once __DIR__ . '/../src/db/installation_queue.php';

function relay_operator_secret_health(): ?string
{
    return (json_decode((string)@file_get_contents(relay_secrets_root() . '/relay_operator_secret.json'), true))['secret'] ?? null;
}

$configured = relay_operator_secret_health();
$provided = $_SERVER['HTTP_X_OPERATOR_SECRET'] ?? '';
if ($configured === null || !hash_equals($configured, (string)$provided)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "forbidden\n";
    exit;
}

header('Content-Type: text/plain; charset=utf-8');

$staleAfterSeconds = 20 * 60;
$now = time();

$installations = relay_registry_db()->query('SELECT id, installation_uuid, contact_email FROM installations WHERE status = "active"')
    ->fetchAll(PDO::FETCH_ASSOC);

$found = 0;
$unmappedSkipped = 0;
$unitMappingCache = [];
foreach ($installations as $installation) {
    $queue = relay_installation_queue_db($installation['id']);
    $stuck = $queue->query("SELECT id, unit, reason, created_at, delivery_attempts, last_error FROM commands WHERE status = 'pending' ORDER BY created_at ASC")
        ->fetchAll(PDO::FETCH_ASSOC);

    foreach ($stuck as $row) {
        $age = $now - strtotime((string)$row['created_at']);
        if ($age < $staleAfterSeconds) {
            continue;
        }

        // A unit with no Channex mapping at all has never been activated on
        // any channel - outbox_worker.php deliberately skips it forever
        // (relay_lookup_unit_mappings() empty -> continue, see its own
        // docblock), so these commands are not "stuck", they are simply
        // waiting for someone to connect the unit. Alerting on them every
        // cycle just trains the operator to ignore the alert (found
        // 2026-12-28: RUSTIKA installation's RETRO/LIPA units had sat
        // "pending" since 2026-12-20, re-alerting on every run). Only
        // units that DO have a mapping and are still stuck are a real
        // problem worth paging about.
        $cacheKey = $installation['id'] . ':' . $row['unit'];
        if (!array_key_exists($cacheKey, $unitMappingCache)) {
            $unitMappingCache[$cacheKey] = relay_lookup_unit_mappings($installation['id'], (string)$row['unit']);
        }
        if (empty($unitMappingCache[$cacheKey])) {
            $unmappedSkipped++;
            continue;
        }

        $found++;
        echo sprintf(
            "STUCK installation=%s contact=%s unit=%s reason=%s age_min=%d attempts=%s last_error=%s\n",
            $installation['installation_uuid'],
            $installation['contact_email'] !== '' ? $installation['contact_email'] : '(ni e-maila)',
            $row['unit'],
            $row['reason'],
            intdiv($age, 60),
            $row['delivery_attempts'],
            $row['last_error'] ?? ''
        );
    }
}

$syncIssueTypes = ['sync_error', 'sync_warning', 'rate_error'];
$placeholders = implode(',', array_fill(0, count($syncIssueTypes), '?'));
$syncIssues = 0;
foreach ($installations as $installation) {
    $queue = relay_installation_queue_db($installation['id']);
    $stmt = $queue->prepare("SELECT id, type, occurred_at, payload FROM events WHERE type IN ($placeholders) ORDER BY occurred_at ASC");
    $stmt->execute($syncIssueTypes);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $syncIssues++;
        $payload = json_decode((string)$row['payload'], true);
        $detail = is_array($payload) ? ($payload['payload'] ?? $payload) : $row['payload'];
        echo sprintf(
            "SYNCISSUE installation=%s event_id=%s type=%s occurred_at=%s detail=%s\n",
            $installation['installation_uuid'],
            $row['id'],
            $row['type'],
            $row['occurred_at'],
            substr((string)json_encode($detail), 0, 300)
        );
    }
}

$pendingReviews = relay_registry_db()
    ->query('SELECT id, kind, installation_id, cm_property_id, created_at FROM channex_requests WHERE status = "pending" ORDER BY created_at ASC')
    ->fetchAll(PDO::FETCH_ASSOC);
foreach ($pendingReviews as $row) {
    echo sprintf(
        "PENDINGREVIEW id=%s kind=%s installation_id=%s cm_property_id=%s created_at=%s\n",
        $row['id'],
        $row['kind'],
        $row['installation_id'] ?? '',
        $row['cm_property_id'] ?? '',
        $row['created_at']
    );
}

echo "scanned_installations=" . count($installations) . " stuck_commands=$found unmapped_skipped=$unmappedSkipped sync_issues=$syncIssues pending_reviews=" . count($pendingReviews) . "\n";
