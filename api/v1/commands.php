<?php
/**
 * CM Relay
 * File: api/v1/commands.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * POST /api/v1/commands
 * Auth: Authorization: Bearer <installation token>
 * Body: {type, unit, reason, idempotency_key, payload}
 *
 * Every command is queued here first, always - bin/outbox_worker.php's
 * cron is what normally reaches Channex, same as any other reason (price,
 * availability, min_stay).
 *
 * Exception, 2026-11-30: reason='full_sync' only ever fires once per unit,
 * right when a channel first goes live (see pro-dev-repo's cmx_refresh()).
 * Until the next cron tick, the channel shows nothing but the placeholder/
 * fallback starting rate - a real-money risk, not a cosmetic one. So for
 * this reason only, make a best-effort attempt to reach Channex directly,
 * right here, in the same request - never blocking the 200 response on it
 * (the command is already safely queued either way) and reusing the exact
 * same rate-limit accounting (relay_rate_limit_ok/record_call) the cron
 * uses, so a burst of new connections can't exceed Channex's real 30/min
 * cap even with both paths running. On any failure (missing mapping, rate
 * limit, Channex error) the row stays 'pending' and the next cron run
 * picks it up normally - this path changes nothing about correctness, only
 * latency for the one case where latency has a real consequence.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/_lib/auth.php';
require_once __DIR__ . '/../../src/db/installation_queue.php';
require_once __DIR__ . '/../../src/db/registry.php';
require_once __DIR__ . '/../../src/providers/ChannexAdapter.php';
require_once __DIR__ . '/../../src/lib/occupancy_to_ari.php';
require_once __DIR__ . '/../../src/lib/outbox_full_sync.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}

$installation = relay_require_auth();

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body) || empty($body['type'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'type required']);
    exit;
}

$idempotencyKey = (string)($body['idempotency_key'] ?? '');
$queue = relay_installation_queue_db($installation['id']);

if ($idempotencyKey !== '') {
    $dupe = $queue->prepare('SELECT id FROM commands WHERE idempotency_key = ? AND status = "pending"');
    $dupe->execute([$idempotencyKey]);
    if ($dupe->fetch()) {
        echo json_encode(['ok' => true, 'already_queued' => true]);
        exit;
    }
}

$id = relay_uuid_v4();
$reason = (string)($body['reason'] ?? '');
$queue->prepare('
    INSERT INTO commands (id, type, unit, reason, idempotency_key, payload, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?)
')->execute([
    $id,
    (string)$body['type'],
    (string)($body['unit'] ?? ''),
    $reason,
    $idempotencyKey,
    json_encode($body['payload'] ?? []),
    gmdate('c'),
]);

if ($reason === 'full_sync') {
    try {
        $apiKey = (json_decode((string)@file_get_contents(relay_secrets_root() . '/channex_production.json'), true))['api_key'] ?? null;
        if ($apiKey && relay_rate_limit_ok('channex', 20)) {
            $adapter = new ChannexAdapter($apiKey);
            $commandStmt = $queue->prepare('SELECT * FROM commands WHERE id = ?');
            $commandStmt->execute([$id]);
            $command = $commandStmt->fetch(PDO::FETCH_ASSOC);
            $result = relay_process_full_sync_command($adapter, $installation['id'], $command);
            if (!empty($result['ok'])) {
                $queue->prepare('UPDATE commands SET status = "sent", completed_at = ? WHERE id = ?')->execute([gmdate('c'), $id]);
            } else {
                error_log('[commands.php] immediate full_sync attempt failed, left pending for the cron: ' . ($result['error'] ?? 'unknown'));
            }
        }
    } catch (Throwable $e) {
        error_log('[commands.php] immediate full_sync attempt threw, left pending for the cron: ' . $e->getMessage());
    }
}

echo json_encode(['ok' => true, 'command_id' => $id]);
