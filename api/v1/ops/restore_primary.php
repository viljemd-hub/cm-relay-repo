<?php
/**
 * CM Relay
 * File: api/v1/ops/restore_primary.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Curl-able counterpart to bin/restore_gn7_primary.sh - restores GN7 as
 * the active instance after a mirror failover, for when the operator
 * isn't at a terminal with SSH access.
 *
 * USAGE:
 *   curl -X POST https://relay.cmrelay.eu/api/v1/ops/restore_primary.php \
 *     -d "secret=<value from secrets/mirror_toggle_secret.json>"
 *
 * WHAT THIS DOES (two of the three steps bin/restore_gn7_primary.sh does -
 * see that script's own header for the full picture and for WHEN to run
 * this):
 *   1. Creates GN7's own mirror_active.flag (local file, no network call
 *      needed - this is the step that was missing from 2026-12-12 to
 *      2026-12-19, see memory).
 *   2. Deactivates the mirror on 57 via its own mirror_toggle.php (plain
 *      HTTPS call, works fine from this web process).
 *
 * WHAT THIS DELIBERATELY DOES NOT DO: switch t630's reverse-proxy back to
 * GN7 (bin/restore_gn7_primary.sh's step 3). That needs an SSH session as
 * a real user on t630 (sudo cm_relay_failover.sh deactivate) - this
 * endpoint runs as www-data, which has no SSH identity and shouldn't be
 * given one just for this. If t630's proxy was actually pointed at the
 * mirror, you still need to run bin/restore_gn7_primary.sh (or its step 3
 * manually) from a real terminal to finish the job - this endpoint's
 * response says so explicitly rather than silently leaving it undone.
 *
 * Reuses mirror_toggle_secret.json rather than a new dedicated secret -
 * same trust tier as that endpoint (both are "control which instance is
 * live" operations), no benefit to separating them further.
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

// Step 1: GN7's own "I am active" marker.
if (!is_dir(relay_data_root())) {
    mkdir(relay_data_root(), 0770, true);
}
touch(relay_data_root() . '/mirror_active.flag');
$gn7FlagOk = relay_mirror_active();

// Step 2: deactivate 57 over HTTPS (same endpoint the PowerGuard ESP uses).
$mirrorResponse = null;
$ch = curl_init('https://mirror.cmrelay.eu/api/v1/ops/mirror_toggle.php');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query(['action' => 'deactivate', 'secret' => $providedSecret]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
]);
$raw = curl_exec($ch);
$curlError = curl_error($ch);
curl_close($ch);
if ($raw !== false) {
    $mirrorResponse = json_decode($raw, true);
}

echo json_encode([
    'ok' => true,
    'gn7_flag_active' => $gn7FlagOk,
    'mirror_57_deactivate' => $mirrorResponse ?? ['ok' => false, 'error' => $curlError ?: 'no response'],
    'reminder' => 'If t630\'s reverse-proxy was pointed at the mirror, you still need to run '
        . '"sudo /usr/local/bin/cm_relay_failover.sh deactivate" on t630 (or bin/restore_gn7_primary.sh '
        . 'from a terminal) - this endpoint cannot do that step.',
]);
