<?php
/**
 * CM Relay
 * File: api/v1/ops/mirror_toggle.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Enables/disables the mirror's outbox/inbound workers (see
 * relay_mirror_active() in src/db/registry.php) by creating/removing a flag
 * file - deliberately NOT touching crontab/root config, so this endpoint can
 * run under the normal web user and needs no sudo. Built for the PowerGuard
 * ESP at Istok's (see power-watchdog project) to call directly when it
 * detects a sustained home-unreachable condition and has already repointed
 * relay.cmrelay.eu's DNS at the mirror - this is the second half of that
 * failover (actually letting the mirror process traffic). A dedicated
 * secret (mirror_toggle_secret.json) is used instead of reusing
 * relay_operator_secret.json, to keep blast radius separate: this token
 * only ever needs to live on a single microcontroller's flash, not in an
 * admin dashboard session.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../src/db/registry.php';

$secretPath = relay_secrets_root() . '/mirror_toggle_secret.json';
$expectedSecret = (json_decode((string)@file_get_contents($secretPath), true))['secret'] ?? null;
$providedSecret = $_GET['secret'] ?? $_POST['secret'] ?? '';

if ($expectedSecret === null || !hash_equals((string)$expectedSecret, (string)$providedSecret)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$flagPath = relay_data_root() . '/mirror_active.flag';

if ($action === 'activate') {
    if (!is_dir(relay_data_root())) {
        mkdir(relay_data_root(), 0770, true);
    }
    touch($flagPath);
} elseif ($action === 'deactivate') {
    if (is_file($flagPath)) {
        unlink($flagPath);
    }
} elseif ($action !== 'status') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'action must be activate, deactivate or status']);
    exit;
}

echo json_encode(['ok' => true, 'mirror_active' => relay_mirror_active()]);
