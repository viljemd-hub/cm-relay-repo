<?php
/**
 * CM Relay
 * File: api/v1/installations/register.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * POST /api/v1/installations/register
 * Body: {installation_uuid, edition, cm_version, connector_version, unit_count, locale}
 *
 * If installation_uuid is new: creates a registry row + issues a fresh
 * bearer token (shown once, only token_hash is stored - same convention as
 * every other secret in this project). If installation_uuid already exists
 * and is still 'active', returns its existing installation_id without
 * reissuing a token. If an operator flipped its status away from 'active'
 * (relay_mark_installation_for_token_reissue() in admin/review_queue.php -
 * e.g. the installation lost its local token after a reset/backup restore),
 * reissues a fresh token for the same installation_id instead.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../src/db/registry.php';
require_once __DIR__ . '/../_lib/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    $body = [];
}

$installationUuid = trim((string)($body['installation_uuid'] ?? ''));
if ($installationUuid === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'installation_uuid required']);
    exit;
}

$db = relay_registry_db();

$existing = $db->prepare('SELECT id, status FROM installations WHERE installation_uuid = ?');
$existing->execute([$installationUuid]);
$row = $existing->fetch(PDO::FETCH_ASSOC);

if ($row !== false) {
    if (($row['status'] ?? 'active') === 'active') {
        relay_audit('installation.register.repeat', 'installation', $row['id']);
        echo json_encode(['ok' => true, 'installation_id' => $row['id'], 'already_registered' => true]);
        exit;
    }

    // Status was flipped away from 'active' by an operator action
    // (relay_mark_installation_for_token_reissue() in admin/review_queue.php)
    // - e.g. the installation lost its local token (reset, backup restore,
    // disconnect). Reissue a fresh one now, exactly like a first-ever
    // registration, same installation_id and history kept.
    $newToken = relay_generate_token();
    $db->prepare('UPDATE installations SET token_hash = ?, status = ?, last_seen_at = ? WHERE id = ?')
        ->execute([hash('sha256', $newToken), 'active', gmdate('c'), $row['id']]);
    relay_audit('installation.register.reissue', 'installation', $row['id']);
    echo json_encode(['ok' => true, 'installation_id' => $row['id'], 'token' => $newToken]);
    exit;
}

$id = relay_uuid_v4();
$token = relay_generate_token();

$db->prepare('
    INSERT INTO installations
        (id, installation_uuid, token_hash, edition, cm_version, connector_version, unit_count, locale, created_at, last_seen_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
')->execute([
    $id,
    $installationUuid,
    hash('sha256', $token),
    (string)($body['edition'] ?? ''),
    (string)($body['cm_version'] ?? ''),
    (string)($body['connector_version'] ?? ''),
    (int)($body['unit_count'] ?? 0),
    (string)($body['locale'] ?? ''),
    gmdate('c'),
    gmdate('c'),
]);

relay_audit('installation.register.new', 'installation', $id);

echo json_encode([
    'ok' => true,
    'installation_id' => $id,
    'token' => $token, // shown once - caller must store it
]);
