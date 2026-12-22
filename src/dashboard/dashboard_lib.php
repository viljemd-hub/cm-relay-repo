<?php
/**
 * CM Relay
 * File: src/dashboard/dashboard_lib.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Read-only data aggregation for admin/dashboard.php - deliberately pulls
 * from the SAME real sources every other admin/operator tool already uses
 * (registry.sqlite, each installation's own command queue SQLite, the
 * worker cron log files) rather than inventing a parallel metrics system.
 * Nothing here writes anything - this is a pure status/overview surface.
 */

declare(strict_types=1);

require_once __DIR__ . '/../db/registry.php';
require_once __DIR__ . '/../db/installation_queue.php';

/**
 * Worker "is it actually still running" check - uses the log FILE's own
 * mtime, not its content (the log has no per-line timestamps as of
 * 2026-12-12, see dashboard_worker_recent_events() below for the real
 * per-command timestamps instead). A cron that stopped firing entirely
 * (crashed, removed from /etc/cron.d/, PHP fatal before first write) stops
 * touching the file's mtime, which this catches regardless of whether the
 * run itself had anything to do.
 *
 * $expectedIntervalSeconds: outbox runs every 60s, inbound every 300s
 * (see /etc/cron.d/cm-relay-outbox-worker / cm-relay-inbound-worker) - flag
 * stale once more than 3x that interval has passed, generous enough to
 * absorb a single slow run without false-alarming.
 */
function dashboard_worker_liveness(string $logPath, int $expectedIntervalSeconds): array
{
    if (!is_file($logPath)) {
        return ['known' => false, 'alive' => false, 'last_run_seconds_ago' => null];
    }
    $mtime = filemtime($logPath);
    if ($mtime === false) {
        return ['known' => false, 'alive' => false, 'last_run_seconds_ago' => null];
    }
    $ago = time() - $mtime;
    return [
        'known' => true,
        'alive' => $ago <= ($expectedIntervalSeconds * 3),
        'last_run_seconds_ago' => $ago,
    ];
}

/**
 * Every installation id currently in the registry - small enough list
 * (real participant count, not a high-volume multi-tenant SaaS) that
 * opening each one's own queue SQLite in turn is perfectly fine, no
 * separate cross-installation index needed.
 */
function dashboard_all_installation_ids(PDO $db): array
{
    return $db->query('SELECT id, installation_uuid, edition, kind FROM installations')->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Aggregates each installation's own commands table: how many are still
 * `pending` right now (the real "current API call queue" depth), plus every
 * `sent` command with a `completed_at` from today, newest first - the
 * authoritative source for "what actually went out and when", since
 * completed_at is a real column on every row (rows are marked sent, never
 * deleted - see outbox_worker.php).
 *
 * @return array{pending_count: int, dead_count: int, today_events: array, today_count: int, older_days: array<string,int>}
 */
function dashboard_command_activity(PDO $registryDb): array
{
    $pendingCount = 0;
    $deadCount = 0;
    $todayEvents = [];
    $todayCount = 0;
    $olderDays = [];
    $todayPrefix = gmdate('Y-m-d');

    foreach (dashboard_all_installation_ids($registryDb) as $inst) {
        $queuePath = relay_installation_queue_path($inst['id']);
        if (!is_file($queuePath)) {
            continue;
        }
        try {
            $qdb = new PDO('sqlite:' . $queuePath);
            $qdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $qdb->exec('PRAGMA busy_timeout = 5000');
        } catch (Throwable $e) {
            continue;
        }

        $pendingCount += (int)$qdb->query("SELECT COUNT(*) FROM commands WHERE status = 'pending'")->fetchColumn();
        // "dead" = gave up after RELAY_MAX_DELIVERY_ATTEMPTS, see
        // outbox_worker.php's markFailed() - these stopped retrying 2026-12-12
        // onward but are kept (not deleted) for a human to inspect.
        $deadCount += (int)$qdb->query("SELECT COUNT(*) FROM commands WHERE status = 'dead'")->fetchColumn();

        $sentRows = $qdb->query("
            SELECT unit, reason, status, completed_at, last_error
            FROM commands
            WHERE status = 'sent' AND completed_at IS NOT NULL
            ORDER BY completed_at DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($sentRows as $row) {
            $day = substr((string)$row['completed_at'], 0, 10);
            if ($day === $todayPrefix) {
                $row['installation_uuid'] = $inst['installation_uuid'];
                $todayEvents[] = $row;
                $todayCount++;
            } else {
                $olderDays[$day] = ($olderDays[$day] ?? 0) + 1;
            }
        }
    }

    usort($todayEvents, static fn($a, $b) => strcmp((string)$b['completed_at'], (string)$a['completed_at']));
    krsort($olderDays);

    return [
        'pending_count' => $pendingCount,
        'dead_count' => $deadCount,
        'today_events' => $todayEvents,
        'today_count' => $todayCount,
        'older_days' => array_slice($olderDays, 0, 7, true),
    ];
}

/**
 * Last $limit FAIL lines from a worker log, newest first - a lightweight
 * tail-and-filter, not a structured error store (the logs have no
 * per-line timestamps yet, see dashboard_worker_liveness()'s own doc
 * comment - this is "what recently went wrong", not "when exactly").
 * Reads at most the last 200KB of the file to stay fast even once these
 * logs grow into the multi-MB range (confirmed real: outbox_worker.log is
 * already >7MB as of 2026-12-12).
 */
function dashboard_recent_failures(string $logPath, int $limit = 15): array
{
    if (!is_file($logPath)) {
        return [];
    }
    $size = filesize($logPath);
    $chunkSize = 200000;
    $fh = fopen($logPath, 'rb');
    if ($fh === false) {
        return [];
    }
    if ($size > $chunkSize) {
        fseek($fh, -$chunkSize, SEEK_END);
    }
    $chunk = stream_get_contents($fh);
    fclose($fh);

    $lines = array_filter(explode("\n", (string)$chunk), static fn($l) => str_starts_with($l, 'FAIL'));
    $lines = array_values($lines);
    return array_slice(array_reverse($lines), 0, $limit);
}

/**
 * Installation + entitlement overview - active vs pending counts, distinct
 * properties, and total monthly recurring revenue across every property's
 * own entitlement row (see relay_record_property_entitlement(), 2026-12-12 -
 * each property has its own independent row/tier now, so summing
 * price_eur_month here is a genuine MRR figure, not an undercount from the
 * old one-entitlement-per-installation assumption).
 */
function dashboard_installation_summary(PDO $db): array
{
    $byStatus = $db->query("SELECT status, COUNT(*) AS c FROM installations GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    $byKind = $db->query("SELECT kind, COUNT(*) AS c FROM installations WHERE status = 'active' GROUP BY kind")->fetchAll(PDO::FETCH_KEY_PAIR);

    $entitlements = $db->query("
        SELECT cm_property_id, unit_count, price_eur_month
        FROM service_entitlements
        WHERE status = 'active'
    ")->fetchAll(PDO::FETCH_ASSOC);

    $mrr = 0.0;
    $totalUnits = 0;
    foreach ($entitlements as $e) {
        $mrr += (float)($e['price_eur_month'] ?? 0);
        $totalUnits += (int)($e['unit_count'] ?? 0);
    }

    return [
        'by_status' => $byStatus,
        'active_by_kind' => $byKind,
        'property_count' => count($entitlements),
        'total_units' => $totalUnits,
        'mrr_eur' => round($mrr, 2),
    ];
}

/**
 * Pending-review queue depth, reusing the exact same two listing functions
 * admin/review_queue.php itself renders from - this dashboard panel is
 * explicitly a "glance" count, review_queue.php stays the one place that
 * actually acts on any of it.
 */
function dashboard_pending_review_counts(): array
{
    if (!function_exists('relay_list_pending_signups')) {
        require_once __DIR__ . '/../signup/signup_lib.php';
    }
    $signups = relay_list_pending_signups();
    $channexRequests = relay_list_pending_channex_requests();

    return [
        'external_signups' => count($signups),
        'cm_installation_requests' => count($channexRequests),
        'total' => count($signups) + count($channexRequests),
    ];
}
