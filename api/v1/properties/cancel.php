<?php
/**
 * CM Relay
 * File: api/v1/properties/cancel.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * POST /api/v1/properties/cancel.php
 * Auth: Authorization: Bearer <installation token>
 * Body: {cm_property_id, request_id}
 *
 * Self-service withdrawal of a request the installation itself submitted
 * via properties/request.php, as long as it's still 'pending' - never
 * touches Channex (nothing has been provisioned there yet at this stage),
 * just removes the row from admin/review_queue.php's pending list
 * (relay_list_pending_channex_requests() only selects status='pending').
 * The row itself is kept, not deleted, for audit - same philosophy as
 * every other channex_requests transition.
 *
 * Deliberately separate from an installation's own "Disconnect" action
 * (common/lib/cm_connector.php's disconnect, pro-dev-repo) - that tears
 * down an already-connected, already-approved installation; this pulls
 * back a request a human hasn't reviewed yet. Conflating the two was
 * flagged and rejected 2026-11-30 (see pro-jansa Whiteboard) - a real
 * paid-connection cancellation needs its own, more deliberate design
 * (Janša's point about financial symmetry with the approval step), not
 * this lightweight pre-approval withdrawal.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../_lib/auth.php';
require_once __DIR__ . '/../../../src/signup/signup_lib.php';

$installation = relay_require_auth();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    $body = [];
}

$cmPropertyId = trim((string)($body['cm_property_id'] ?? ''));
$requestId = trim((string)($body['request_id'] ?? ''));

if ($cmPropertyId === '' || $requestId === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'cm_property_id and request_id required']);
    exit;
}

$result = relay_withdraw_channex_request($installation['id'], $cmPropertyId, $requestId);
if (!$result['ok']) {
    http_response_code(409);
    echo json_encode($result);
    exit;
}

echo json_encode(['ok' => true, 'status' => 'withdrawn']);
