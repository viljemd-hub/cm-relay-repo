<?php
/**
 * CM Relay
 * File: src/signup/signup_lib.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Shared logic for the external (non-CM) signup flow, used by
 * admin/review_queue.php, api/v1/signup/request.php, api/v1/signup/approve.php
 * and public/confirmation.php - no duplicated queries/business logic
 * between the admin UI and the API surface.
 *
 * Three-stage flow, invitation-first (owner's explicit correction
 * 2026-11-18 - access is never self-serve/open, same principle Channex
 * itself applied before granting the reseller agreement):
 *   1. Operator issues a signup_invites row (relay_create_signup_invite)
 *      and sends the resulting invite_code to a candidate by hand. Only a
 *      valid, unconsumed code lets public/signup.php's form render/submit.
 *   2. Candidate submits the form -> a 'pending_review' installation +
 *      external_consents row + pending_signup payload file (unchanged from
 *      before) + the invite is marked 'submitted', linked to that
 *      installation (relay_consume_signup_invite).
 *   3. Operator reviews (admin/review_queue.php) and approves
 *      (relay_approve_external_signup) - this provisions Channex and
 *      records the business terms, but does NOT issue the final bearer
 *      token yet. It creates a signup_confirmations row instead and the
 *      operator sends ITS link to the candidate. Only when the candidate
 *      opens that link (public/confirmation.php) is the real bearer token
 *      finally generated, hashed+stored, and the installation flipped to
 *      'active' - deferred to the moment of actual need, same "shown once"
 *      principle api/v1/installations/register.php already uses for
 *      CM-software installations.
 */

declare(strict_types=1);

require_once __DIR__ . '/../db/registry.php';
require_once __DIR__ . '/../db/mapping_writer.php';
require_once __DIR__ . '/../providers/ChannexAdapter.php';
require_once __DIR__ . '/../../api/v1/_lib/auth.php'; // relay_generate_token()
require_once __DIR__ . '/signup_photo_upload.php';

/**
 * Notifies a participant by email once an operator approves their request -
 * added 2026-12-18 after a real gap: nothing told either an external
 * signup or a CM-software installation that their request had been
 * reviewed, besides the external confirmation link the operator sent by
 * hand each time, or a CM installation manually clicking "Check status"
 * in its own admin panel. Piped directly to msmtp (same transport as
 * relay-health-watch/check_relay_health.sh) rather than PHP's mail(),
 * since that's the transport actually configured and proven working on
 * this host - never fails the caller's own request if sending fails,
 * this is a courtesy notification, not something anything else depends on.
 */
function relay_send_approval_email(string $toEmail, string $subject, string $body): bool
{
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $message = "To: {$toEmail}\r\n"
        . "From: CM Relay <matevz56c@gmail.com>\r\n"
        . "Subject: {$subject}\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "\r\n"
        . $body;

    $proc = @popen('/usr/bin/msmtp ' . escapeshellarg($toEmail), 'w');
    if ($proc === false) {
        return false;
    }
    fwrite($proc, $message);
    $exitCode = pclose($proc);

    return $exitCode === 0;
}

function relay_generate_opaque_code(): string
{
    return bin2hex(random_bytes(16));
}

/**
 * Stage 1: operator issues an invite. $candidateName/$candidateEmail are
 * free-text notes for the operator's own tracking - never validated against
 * what the candidate later actually submits (the submitted liability
 * signer_name/signer_email is its own independent record).
 */
function relay_create_signup_invite(string $candidateName, string $candidateEmail): array
{
    $db = relay_registry_db();
    $id = relay_uuid_v4();
    $code = relay_generate_opaque_code();

    $db->prepare('
        INSERT INTO signup_invites (id, invite_code, candidate_name, candidate_email, status, created_at)
        VALUES (?, ?, ?, ?, "issued", ?)
    ')->execute([$id, $code, $candidateName, $candidateEmail, gmdate('c')]);

    relay_audit('signup_invite.create', 'signup_invite', $id);

    return ['id' => $id, 'invite_code' => $code];
}

/**
 * @return array<string,mixed>|null the invite row if $inviteCode exists and
 *   is still 'issued' (not yet submitted/expired), else null.
 */
function relay_validate_signup_invite(string $inviteCode): ?array
{
    if ($inviteCode === '') {
        return null;
    }
    $stmt = relay_registry_db()->prepare('SELECT * FROM signup_invites WHERE invite_code = ? AND status = "issued"');
    $stmt->execute([$inviteCode]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function relay_consume_signup_invite(string $inviteCode, string $installationId): void
{
    $db = relay_registry_db();
    $db->prepare('UPDATE signup_invites SET status = "submitted", installation_id = ?, consumed_at = ? WHERE invite_code = ?')
        ->execute([$installationId, gmdate('c'), $inviteCode]);
    relay_audit('signup_invite.consume', 'installation', $installationId);
}

/**
 * Every invite not yet submitted - what admin/review_queue.php shows as
 * "outstanding invites" (sent but no response yet).
 */
function relay_list_outstanding_invites(): array
{
    return relay_registry_db()
        ->query('SELECT * FROM signup_invites WHERE status = "issued" ORDER BY created_at DESC')
        ->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Stage 2 read side: every pending (submitted, not yet approved) external
 * signup, with its consent record and raw submitted payload - what an
 * operator needs to decide whether to approve. Shared by admin/review_queue.php
 * and api/v1/signup/approve.php's GET - same query, one place.
 */
function relay_list_pending_signups(): array
{
    $rows = relay_registry_db()->query("
        SELECT i.id, i.unit_count, i.locale, i.created_at,
               ec.signer_name, ec.signer_email, ec.liability_accepted_at, ec.ip_address
        FROM installations i
        LEFT JOIN external_consents ec ON ec.installation_id = i.id
        WHERE i.kind = 'external_direct' AND i.status = 'pending_review'
        ORDER BY i.created_at
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $payload = json_decode((string)@file_get_contents(relay_pending_signup_path($row['id'])), true);
        $row['payload'] = is_array($payload) ? $payload : null;
    }
    unset($row);

    return $rows;
}

/**
 * Stage 3: provisions Channex for a reviewed, pending external signup and
 * records the agreed business terms - deliberately does NOT issue the
 * final bearer token (see this file's top doc comment). Leaves
 * installations.status at 'approved_pending_confirmation' and creates the
 * signup_confirmations row/token the operator sends next.
 *
 * @return array{ok:bool, error?:string, confirmation_token?:string, property_id?:string}
 */
function relay_approve_external_signup(string $installationId): array
{
    $db = relay_registry_db();

    $stmt = $db->prepare("SELECT * FROM installations WHERE id = ? AND kind = 'external_direct' AND status = 'pending_review'");
    $stmt->execute([$installationId]);
    if ($stmt->fetch(PDO::FETCH_ASSOC) === false) {
        return ['ok' => false, 'error' => 'no pending external installation with that id'];
    }

    $payload = json_decode((string)@file_get_contents(relay_pending_signup_path($installationId)), true);
    if (!is_array($payload)) {
        return ['ok' => false, 'error' => 'pending signup payload missing or unreadable'];
    }

    $apiKey = (json_decode((string)@file_get_contents(relay_secrets_root() . '/channex_production.json'), true))['api_key'] ?? null;
    if (!$apiKey) {
        return ['ok' => false, 'error' => 'relay misconfigured - no channex api key'];
    }

    $property = $payload['property'];
    // cm_unit_id must be stable and unique per unit within this property -
    // the signup form has no local CM unit concept to borrow, so
    // index-based ids (unit_0, unit_1, ...) are assigned here, in
    // submission order.
    $units = array_values($payload['units']);
    foreach ($units as $i => &$unit) {
        $unit['cm_unit_id'] = 'unit_' . $i;
        $unit['currency'] = $unit['currency'] ?? ($property['currency'] ?? null);
    }
    unset($unit);

    $adapter = new ChannexAdapter($apiKey);
    $result = $adapter->provisionProperty($property, $units);
    if (!$result->ok) {
        return ['ok' => false, 'error' => $result->error];
    }

    $propertyId = $result->data['property_id'];
    foreach ($result->data['units'] as $createdUnit) {
        relay_write_mapping($db, $installationId, [
            'cm_property_id' => $installationId, // one external signup = one property, same convention as cm_connector_provision_property()
            'provider' => 'channex',
            'provider_property_id' => $propertyId,
            'cm_unit_id' => $createdUnit['cm_unit_id'],
            'provider_room_type_id' => $createdUnit['room_type_id'],
            'provider_rate_plan_id' => $createdUnit['rate_plan_id'],
        ]);
    }

    // Photos (§"Photos - ship now" in the 2026-11-20 plan) - attached to the
    // first created unit's room_type. External signups are typically small
    // (1-3 units) and the form collects one shared photo set, not a
    // per-unit gallery, so this simplification covers the common case
    // without complicating the signup form. A failed photo add is logged
    // but never fails the whole approval - the property/units are already
    // real by this point, losing one photo isn't worth rolling that back.
    if (!empty($payload['photos']) && !empty($result->data['units'][0]['room_type_id'])) {
        $firstRoomTypeId = $result->data['units'][0]['room_type_id'];
        foreach ($payload['photos'] as $photo) {
            $photoUrl = (string)($photo['url'] ?? '');
            if ($photoUrl === '') {
                continue;
            }
            $photoResult = $adapter->addPhoto($propertyId, $firstRoomTypeId, $photoUrl, (int)($photo['position'] ?? 0));
            if (!$photoResult->ok) {
                relay_audit('property.photo.add_failed', 'installation', $installationId);
            } else {
                // No-op for any non-Relay-hosted URL (e.g. a manually-pasted
                // already-public link) - only deletes our own temp upload.
                relay_signup_photo_cleanup_url($photoUrl);
            }
        }
    }

    $agreement = is_array($payload['agreement'] ?? null) ? $payload['agreement'] : [];

    // Pricing is policy-fixed (§5.2), never taken from the payload as-is -
    // recomputed here from the actual provisioned unit count, same function
    // request.php already used for the live preview. This first property
    // uses $installationId as its own cm_property_id (see relay_write_
    // mapping() call above) - relay_record_property_entitlement() scopes
    // the degressive tier to that property alone, so any LATER property
    // this same installation onboards (properties/request.php, a real
    // multi-property PMS integrator) restarts its own tier from scratch
    // instead of inheriting a cumulative installation-wide count.
    $entitlement = relay_record_property_entitlement($db, $installationId, $installationId, count($units), $agreement);
    $pricing = $entitlement['pricing'];

    $db->prepare("UPDATE installations SET status = 'approved_pending_confirmation' WHERE id = ?")->execute([$installationId]);

    $confirmation = relay_create_signup_confirmation($installationId);

    relay_audit('installation.signup.approve', 'installation', $installationId);

    $consentStmt = $db->prepare('SELECT signer_email FROM external_consents WHERE installation_id = ?');
    $consentStmt->execute([$installationId]);
    $signerEmail = (string)($consentStmt->fetchColumn() ?: '');
    if ($signerEmail !== '') {
        $confirmationUrl = 'https://relay.cmrelay.eu/public/confirmation.php?token=' . urlencode($confirmation['confirmation_token']);
        relay_send_approval_email(
            $signerEmail,
            'Your CM Relay connection has been approved',
            "Good news - your CM Relay request has been reviewed and approved.\n\n"
            . "Open this link to get your access token (works once, so save it somewhere safe):\n"
            . $confirmationUrl . "\n\n"
            . "If you didn't expect this, you can ignore this email."
        );
    }

    return ['ok' => true, 'property_id' => $propertyId, 'confirmation_token' => $confirmation['confirmation_token']];
}

function relay_create_signup_confirmation(string $installationId): array
{
    $db = relay_registry_db();
    $id = relay_uuid_v4();
    $token = relay_generate_opaque_code();

    $db->prepare('
        INSERT INTO signup_confirmations (id, installation_id, confirmation_token, created_at)
        VALUES (?, ?, ?, ?)
    ')->execute([$id, $installationId, $token, gmdate('c')]);

    return ['id' => $id, 'confirmation_token' => $token];
}

/**
 * Read-only check for public/confirmation.php's GET (page load) - whether
 * $confirmationToken is real and not yet revealed. Deliberately separate
 * from relay_confirm_signup() below (the actual token-issuing mutation),
 * so a page load/link preview/crawler bot can never burn a one-time reveal
 * by itself - only a deliberate POST (the page's "Reveal my token" button)
 * does that.
 *
 * @return array<string,mixed>|null
 */
function relay_lookup_signup_confirmation(string $confirmationToken): ?array
{
    $stmt = relay_registry_db()->prepare('SELECT * FROM signup_confirmations WHERE confirmation_token = ?');
    $stmt->execute([$confirmationToken]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Stage 3 finish - the actual mutation, called only from public/
 * confirmation.php's POST handler (never on a bare page load, see
 * relay_lookup_signup_confirmation() above). Generates the REAL bearer
 * token for the first and only time, hashes+stores it, flips the
 * installation to 'active'. Refuses a second call for an
 * already-'viewed_at' confirmation - exactly-once, not "latest reload
 * wins" - if the candidate lost the token after viewing it, that is a
 * genuinely new case for the operator to handle (e.g. rotate/reissue),
 * not something this function silently does again.
 *
 * @return array{ok:bool, error?:string, token?:string, installation_id?:string}
 */
function relay_confirm_signup(string $confirmationToken): array
{
    $db = relay_registry_db();
    $confirmation = relay_lookup_signup_confirmation($confirmationToken);
    if ($confirmation === null) {
        return ['ok' => false, 'error' => 'invalid confirmation link'];
    }
    if ($confirmation['viewed_at'] !== null) {
        return ['ok' => false, 'error' => 'this confirmation link was already used - contact the operator if the token was lost'];
    }

    $installationId = $confirmation['installation_id'];
    $instStmt = $db->prepare("SELECT status FROM installations WHERE id = ? AND kind = 'external_direct'");
    $instStmt->execute([$installationId]);
    $installation = $instStmt->fetch(PDO::FETCH_ASSOC);
    if ($installation === false) {
        return ['ok' => false, 'error' => 'installation not found'];
    }
    if ($installation['status'] !== 'approved_pending_confirmation') {
        return ['ok' => false, 'error' => 'installation not in an approved state'];
    }

    $token = relay_generate_token();
    $db->prepare("UPDATE installations SET token_hash = ?, status = 'active', last_seen_at = ? WHERE id = ?")
        ->execute([hash('sha256', $token), gmdate('c'), $installationId]);
    $db->prepare('UPDATE signup_confirmations SET viewed_at = ? WHERE id = ?')
        ->execute([gmdate('c'), $confirmation['id']]);

    relay_audit('installation.signup.confirm', 'installation', $installationId);

    return ['ok' => true, 'token' => $token, 'installation_id' => $installationId];
}

/**
 * Pricing policy decided 2026-11-19 (CM_Connectivity_Community_Contract_v0.2.md
 * §5.2) - the SAME degressive monthly per-unit table applies to every
 * participant, CM-software or external (fairness to every participant was
 * the owner's own explicit reason). External signups additionally pay a
 * ONE-TIME connection fee, Channex-style (flat + linear per unit, but
 * one-time, not monthly) - this reflects the real admin time spent
 * reviewing/approving each external signup, which CM-software customers
 * don't incur the same way (their consent already happened locally via
 * cm_connector.php).
 *
 * Deliberately a pure function of $unitCount, no DB/side effects - called
 * both for a live client-side preview (public/signup.php, mirrored in JS -
 * never trust that copy, always recompute here server-side) and for the
 * authoritative figure stored at submission/approval time.
 *
 * @return array{unit_count:int, one_time_eur:float, monthly_eur:float}
 */
function relay_calculate_connection_pricing(int $unitCount): array
{
    $unitCount = max(0, $unitCount);

    // €30 covers the property + first unit, +€3 per unit after that.
    $oneTime = $unitCount > 0 ? 30.0 + max(0, $unitCount - 1) * 3.0 : 0.0;

    // Cumulative degressive tiers from §5.1: 1-3 @ €3.00, 4-6 @ €2.55,
    // 7-10 @ €2.10, 11+ @ €1.65 - each tier only applies to the units that
    // actually fall within it, not retroactively to all units.
    $tiers = [[3, 3.00], [3, 2.55], [4, 2.10], [PHP_INT_MAX, 1.65]];
    $remaining = $unitCount;
    $monthly = 0.0;
    foreach ($tiers as [$tierSize, $tierRate]) {
        if ($remaining <= 0) {
            break;
        }
        $take = min($remaining, $tierSize);
        $monthly += $take * $tierRate;
        $remaining -= $take;
    }

    return [
        'unit_count' => $unitCount,
        'one_time_eur' => round($oneTime, 2),
        'monthly_eur' => round($monthly, 2),
    ];
}

/**
 * Records (inserts or updates) ONE property's own pricing entitlement,
 * independent of every other property under the same installation - each
 * `cm_property_id` gets its own fresh degressive tier starting from its own
 * unit 1, never a cumulative installation-wide count. Built 2026-12-12 for
 * multi-property API-only integrators (a PMS like RoTel managing several
 * distinct hotels through one bearer token) - CM-software installations
 * (kind != 'external_direct') are explicitly NOT touched here, since their
 * billing is tracked manually via the local "business agreement" fields in
 * cm_connector.php, not this table at all.
 *
 * Idempotent per (installation_id, cm_property_id): re-running this for a
 * property that already has a row (e.g. units added later) UPDATES that
 * same row with the property's current total unit count's tier, rather
 * than inserting a second, stale entitlement for the same property.
 */
function relay_record_property_entitlement(PDO $db, string $installationId, string $cmPropertyId, int $unitCount, array $agreement = []): array
{
    $pricing = relay_calculate_connection_pricing($unitCount);

    $existing = $db->prepare('SELECT id FROM service_entitlements WHERE installation_id = ? AND cm_property_id = ?');
    $existing->execute([$installationId, $cmPropertyId]);
    $existingId = $existing->fetchColumn();

    if ($existingId !== false) {
        $db->prepare('
            UPDATE service_entitlements
            SET unit_count = ?, price_eur_month = ?
            WHERE id = ?
        ')->execute([$unitCount, (string)$pricing['monthly_eur'], $existingId]);
        $entitlementId = $existingId;
    } else {
        $entitlementId = relay_uuid_v4();
        $notes = '[One-time connection fee at approval: EUR ' . number_format($pricing['one_time_eur'], 2) . '] '
            . (string)($agreement['notes'] ?? '');
        $db->prepare('
            INSERT INTO service_entitlements
                (id, installation_id, cm_property_id, unit_count, service, plan, status, active_from, price_eur_month, contract_ref, relay_account_email, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $entitlementId,
            $installationId,
            $cmPropertyId,
            $unitCount,
            'ota_connectivity',
            (string)($agreement['plan'] ?? ''),
            'active',
            gmdate('c'),
            (string)$pricing['monthly_eur'],
            (string)($agreement['contract_ref'] ?? ''),
            (string)($agreement['relay_account_email'] ?? ''),
            $notes,
        ]);
    }

    relay_audit('service_entitlement.record', 'service_entitlement', $entitlementId, $installationId);

    return ['entitlement_id' => $entitlementId, 'pricing' => $pricing];
}

/**
 * Owner correction 2026-11-20: NO Channex-affecting action should be
 * automatic, not even for an already-connected CM-software installation
 * (previously api/v1/properties/provision.php / photos.php called Channex
 * directly, the instant an authenticated installation asked). These
 * functions move that into the same request -> human review -> approve
 * shape external signups already use, minus the invite-gate (already
 * authenticated, no anonymous-access problem) and minus a mailed
 * confirmation link (no new secret to disclose - the installation already
 * holds a valid bearer token, so it picks up the result by polling its own
 * already-authenticated endpoint, see relay_get_channex_request_status()).
 */

/**
 * Creates a pending channex_requests row - never touches Channex. Refuses
 * a second concurrent pending request for the same installation+property
 * (one in flight at a time; approve or reject the existing one first).
 *
 * @param array $payload for kind='provision': {property, units}. For
 *   kind='photo': {cm_unit_id, url, position?, description?}.
 * @return array{ok:bool, error?:string, request_id?:string, tracking_token?:string}
 */
function relay_create_channex_request(string $installationId, string $cmPropertyId, string $kind, array $payload): array
{
    $db = relay_registry_db();

    $existing = $db->prepare("SELECT 1 FROM channex_requests WHERE installation_id = ? AND cm_property_id = ? AND status = 'pending'");
    $existing->execute([$installationId, $cmPropertyId]);
    if ($existing->fetch() !== false) {
        return ['ok' => false, 'error' => 'a request for this property is already pending review'];
    }

    $id = relay_uuid_v4();
    $token = relay_generate_opaque_code();

    $db->prepare('
        INSERT INTO channex_requests (id, installation_id, cm_property_id, kind, payload_json, status, tracking_token, created_at)
        VALUES (?, ?, ?, ?, ?, "pending", ?, ?)
    ')->execute([$id, $installationId, $cmPropertyId, $kind, json_encode($payload), $token, gmdate('c')]);

    relay_audit('channex_request.create', 'channex_request', $id, $installationId);

    if (relay_channex_request_autopilot_eligible($db, $installationId, $kind)) {
        $approval = relay_approve_channex_request($id);
        if ($approval['ok']) {
            relay_audit('channex_request.autopilot_approve', 'channex_request', $id, $installationId);
            return ['ok' => true, 'request_id' => $id, 'tracking_token' => $token, 'status' => 'approved'];
        }
        // Autopilot attempt itself failed (e.g. a real Channex error) -
        // leave the row 'pending' exactly as a manual flow would, so the
        // operator still sees and can retry it in review_queue.php. Not a
        // failure of relay_create_channex_request() itself - the request
        // was still recorded fine, only its auto-approval didn't land.
    }

    return ['ok' => true, 'request_id' => $id, 'tracking_token' => $token, 'status' => 'pending'];
}

/**
 * Autopilot only ever applies to an installation the operator has
 * explicitly opted in (installations.autopilot_enabled), for routine
 * follow-up requests - never the installation's very first property,
 * regardless of the flag, since that first review is the one point an
 * operator actually judges whether this participant should be trusted at
 * all. "First property" is checked by real mapped history existing, not
 * installation age - a brand new installation can't have autopilot
 * meaningfully enabled before it even has one approved property anyway.
 */
function relay_channex_request_autopilot_eligible(PDO $db, string $installationId, string $kind): bool
{
    if (!in_array($kind, ['provision', 'photo'], true)) {
        return false;
    }

    $enabled = $db->prepare('SELECT autopilot_enabled FROM installations WHERE id = ?');
    $enabled->execute([$installationId]);
    if (!(bool)$enabled->fetchColumn()) {
        return false;
    }

    $hasExistingProperty = $db->prepare('SELECT 1 FROM property_mappings WHERE installation_id = ? LIMIT 1');
    $hasExistingProperty->execute([$installationId]);

    return $hasExistingProperty->fetch() !== false;
}

/**
 * Every pending channex_requests row, for admin/review_queue.php - shaped
 * to merge cleanly alongside relay_list_pending_signups()'s rows (caller
 * tags each with its own 'type').
 */
function relay_list_pending_channex_requests(): array
{
    return relay_registry_db()->query("
        SELECT cr.id, cr.installation_id, cr.cm_property_id, cr.kind, cr.payload_json, cr.created_at,
               i.edition, i.cm_version, i.locale
        FROM channex_requests cr
        JOIN installations i ON i.id = cr.installation_id
        WHERE cr.status = 'pending'
        ORDER BY cr.created_at
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The actual Channex-calling logic, run only once a human approves in
 * admin/review_queue.php. 'provision' kind is the per-unit-idempotent
 * create-property-and-units logic (lifted from the old provision.php,
 * same reuse of relay_write_mapping()); 'photo' kind is a single
 * addPhoto() call (lifted from the old photos.php). On a Channex-side
 * failure the row is left 'pending' (not auto-rejected) so the operator
 * can see the error and retry approval rather than losing the request.
 *
 * @return array{ok:bool, error?:string, result?:array}
 */
function relay_approve_channex_request(string $requestId): array
{
    $db = relay_registry_db();
    $stmt = $db->prepare("SELECT * FROM channex_requests WHERE id = ? AND status = 'pending'");
    $stmt->execute([$requestId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return ['ok' => false, 'error' => 'no pending request with that id'];
    }

    $payload = json_decode($row['payload_json'], true);
    if (!is_array($payload)) {
        return ['ok' => false, 'error' => 'request payload missing or unreadable'];
    }

    $apiKey = (json_decode((string)@file_get_contents(relay_secrets_root() . '/channex_production.json'), true))['api_key'] ?? null;
    if (!$apiKey) {
        return ['ok' => false, 'error' => 'relay misconfigured - no channex api key'];
    }
    $adapter = new ChannexAdapter($apiKey);

    if ($row['kind'] === 'photo') {
        $result = relay_approve_photo_request($db, $adapter, $row['installation_id'], $row['cm_property_id'], $payload);
    } else {
        $result = relay_approve_provision_request($db, $adapter, $row['installation_id'], $row['cm_property_id'], $payload);
    }

    if (!$result['ok']) {
        return $result;
    }

    $db->prepare("UPDATE channex_requests SET status = 'approved', reviewed_at = ?, result_json = ? WHERE id = ?")
        ->execute([gmdate('c'), json_encode($result['result']), $requestId]);
    relay_audit('channex_request.approve', 'channex_request', $requestId, $row['installation_id']);

    $contactStmt = $db->prepare('SELECT contact_email FROM installations WHERE id = ?');
    $contactStmt->execute([$row['installation_id']]);
    $contactEmail = (string)($contactStmt->fetchColumn() ?: '');
    if ($contactEmail !== '') {
        relay_send_approval_email(
            $contactEmail,
            'Your CM Relay request has been approved',
            "Your " . ($row['kind'] === 'photo' ? 'photo' : 'property/room') . " request (property "
            . $row['cm_property_id'] . ") has just been reviewed and approved.\n\n"
            . "No action needed on your side - your installation will pick it up on its next sync. "
            . "You can also check the status any time from your own admin panel's Relay server section."
        );
    }

    return $result;
}

/**
 * Same idempotent-per-unit logic api/v1/properties/provision.php used to
 * run directly on an unauthenticated-review basis - unchanged behavior,
 * just moved behind the approval gate.
 */
function relay_approve_provision_request(PDO $db, ChannexAdapter $adapter, string $installationId, string $cmPropertyId, array $payload): array
{
    $property = is_array($payload['property'] ?? null) ? $payload['property'] : [];
    $units = is_array($payload['units'] ?? null) ? $payload['units'] : [];
    if (empty($property) || empty($units)) {
        return ['ok' => false, 'error' => 'property and units required in request payload'];
    }

    $existingPropStmt = $db->prepare('SELECT id, provider_property_id FROM property_mappings WHERE installation_id = ? AND cm_property_id = ?');
    $existingPropStmt->execute([$installationId, $cmPropertyId]);
    $existingProp = $existingPropStmt->fetch(PDO::FETCH_ASSOC);

    $existingUnitIds = [];
    if ($existingProp !== false) {
        $existingUnitsStmt = $db->prepare('SELECT cm_unit_id FROM unit_mappings WHERE property_mapping_id = ?');
        $existingUnitsStmt->execute([$existingProp['id']]);
        $existingUnitIds = array_column($existingUnitsStmt->fetchAll(PDO::FETCH_ASSOC), 'cm_unit_id');
    }

    $newUnits = array_values(array_filter($units, static fn($u) => !in_array($u['cm_unit_id'] ?? null, $existingUnitIds, true)));

    if ($existingProp !== false && empty($newUnits)) {
        $existingUnits = $db->prepare('SELECT cm_unit_id, provider_room_type_id AS room_type_id, provider_rate_plan_id AS rate_plan_id FROM unit_mappings WHERE property_mapping_id = ?');
        $existingUnits->execute([$existingProp['id']]);
        return ['ok' => true, 'result' => [
            'already_provisioned' => true,
            'property_mapping_id' => $existingProp['id'],
            'property_id' => $existingProp['provider_property_id'],
            'units' => $existingUnits->fetchAll(PDO::FETCH_ASSOC),
        ]];
    }

    if ($existingProp !== false) {
        $propertyResult = $adapter->createOrAttachProperty(['provider_property_id' => $existingProp['provider_property_id']]);
    } else {
        $propertyResult = $adapter->createProperty($property);
    }
    if (!$propertyResult->ok) {
        return ['ok' => false, 'error' => $propertyResult->error];
    }
    $propertyId = $propertyResult->data['property_id'];

    $mappedUnits = [];
    foreach ($newUnits as $unit) {
        $unit['currency'] = $unit['currency'] ?? ($property['currency'] ?? null);
        $unitResult = $adapter->createRoomTypeWithRatePlan($propertyId, $unit);
        if (!$unitResult->ok) {
            return ['ok' => false, 'error' => $unitResult->error, 'result' => [
                'property_id' => $propertyId,
                'created_before_failure' => $mappedUnits,
            ]];
        }
        relay_audit('channex.unit.create', 'provider_room_type', $unitResult->data['room_type_id']);

        $written = relay_write_mapping($db, $installationId, [
            'cm_property_id' => $cmPropertyId,
            'provider' => 'channex',
            'provider_property_id' => $propertyId,
            'cm_unit_id' => $unitResult->data['cm_unit_id'],
            'provider_room_type_id' => $unitResult->data['room_type_id'],
            'provider_rate_plan_id' => $unitResult->data['rate_plan_id'],
        ]);

        // Optional photos bundled into the SAME provisioning request
        // (2026-12-09) - submitted alongside property/unit data from CM's
        // own provisioning form, instead of requiring a second, separate
        // kind='photo' request+approval round-trip once the unit exists.
        // Only possible here, after createRoomTypeWithRatePlan() above has
        // actually returned a real room_type_id - Channex's Photos API
        // takes property_id+room_type_id, so a photo genuinely cannot be
        // attached before the room exists; this just means both Channex
        // calls now happen back-to-back inside ONE human approval instead
        // of needing a second one. A photo failure does not fail the whole
        // provisioning (the property/unit itself already succeeded) -
        // collected into photo_errors for the operator to see in
        // review_queue.php and retry individually via the existing
        // kind='photo' flow if needed.
        $photoErrors = [];
        foreach ((is_array($unit['photos'] ?? null) ? $unit['photos'] : []) as $photo) {
            $photoUrl = trim((string)($photo['url'] ?? ''));
            if ($photoUrl === '') {
                continue;
            }
            $photoResult = $adapter->addPhoto(
                $propertyId,
                $unitResult->data['room_type_id'],
                $photoUrl,
                (int)($photo['position'] ?? 0),
                isset($photo['description']) ? (string)$photo['description'] : null
            );
            if ($photoResult->ok) {
                relay_audit('property.photo.add', 'unit_mapping', $unitResult->data['cm_unit_id'], $installationId);
                relay_signup_photo_cleanup_url($photoUrl);
            } else {
                $photoErrors[] = ['url' => $photoUrl, 'error' => $photoResult->error];
            }
        }

        $mappedUnits[] = $written + [
            'cm_unit_id' => $unitResult->data['cm_unit_id'],
            'room_type_id' => $unitResult->data['room_type_id'],
            'rate_plan_id' => $unitResult->data['rate_plan_id'],
            'photo_errors' => $photoErrors,
        ];
    }

    // Property-scoped pricing (2026-12-12) - only for API-only ('external_
    // direct') integrators, e.g. a PMS like RoTel onboarding one of its
    // several real hotel clients via this exact endpoint. CM-software
    // installations (kind != 'external_direct', e.g. a CM PRO/Plus customer
    // adding a room to their own single property) are deliberately NOT
    // touched here - their billing stays tracked manually via the local
    // "business agreement" fields in cm_connector.php, never this table.
    // Total unit count = whatever already existed for this cm_property_id
    // plus the newly-created ones, so adding units later correctly moves
    // this SAME property up its own tier rather than resetting it.
    //
    // NOT YET BUILT (2026-12-17): this always runs in "independent
    // per-property" mode - every new cm_property_id under one installation
    // gets its OWN fresh one-time fee + its own fresh degressive tier,
    // correct for a PMS VENDOR whose own downstream customers each have an
    // independent commercial relationship (e.g. a chain-style integrator
    // onboarding separately-paying hotel clients). It is NOT correct for a
    // local AGGREGATOR/MANAGER installation (one customer managing several
    // neighbours' physically separate properties under ONE contract) -
    // that case should bill CUMULATIVELY across all of that installation's
    // properties (one one-time fee ever, on the first property only; the
    // degressive table continues across properties instead of resetting
    // per property), the same policy already applied when the SAME owner
    // adds more units to their SAME existing property.
    // Distinguishing the two needs a flag (e.g. an installations.billing_mode
    // column: 'per_property' vs 'cumulative') and a second code path here -
    // not built yet, this comment exists so the distinction isn't lost.
    //
    // Working name for this cumulative mode: "Pilot Package" - aimed at a
    // local aggregator/manager starting small, not yet knowing how many
    // neighbouring properties will actually join, billed as one growing
    // portfolio rather than per-property, revisited once real scale is
    // proven.
    //
    // This isn't just a sales concession - it tracks our own real upstream
    // cost structure. Our own Channex contract bills vacation-rental-type
    // inventory per UNIT, independent of how many separate property records
    // those units are split across - so for an aggregator whose properties
    // are all vacation-rental units (not hotels), our real cost scales with
    // total unit count regardless of the property split, making cumulative
    // per-unit billing the economically accurate model, not a discount.
    // Hotels are the opposite case: our upstream cost there is per-PROPERTY
    // (not per room category), which is exactly why the RoTel-style
    // independent-per-property mode above is the economically correct one
    // for that case instead. Don't reuse real supplier cost figures in this
    // comment or anywhere public - see internal pricing-confidentiality
    // notes if you need the actual numbers behind this reasoning.
    $kindStmt = $db->prepare("SELECT kind FROM installations WHERE id = ?");
    $kindStmt->execute([$installationId]);
    if ($kindStmt->fetchColumn() === 'external_direct') {
        $totalUnitCount = count($existingUnitIds) + count($newUnits);
        relay_record_property_entitlement($db, $installationId, $cmPropertyId, $totalUnitCount);
    }

    return ['ok' => true, 'result' => [
        'already_provisioned' => false,
        'property_id' => $propertyId,
        'property_mapping_id' => $mappedUnits[0]['property_mapping_id'] ?? ($existingProp['id'] ?? null),
        'units' => $mappedUnits,
    ]];
}

/**
 * Same lookup+addPhoto() logic api/v1/properties/photos.php used to run
 * directly - unchanged, just moved behind the approval gate.
 */
function relay_approve_photo_request(PDO $db, ChannexAdapter $adapter, string $installationId, string $cmPropertyId, array $payload): array
{
    $cmUnitId = trim((string)($payload['cm_unit_id'] ?? ''));
    $url = trim((string)($payload['url'] ?? ''));
    if ($cmUnitId === '' || $url === '') {
        return ['ok' => false, 'error' => 'cm_unit_id and url required in request payload'];
    }

    $stmt = $db->prepare('
        SELECT pm.provider_property_id, um.provider_room_type_id
        FROM property_mappings pm
        JOIN unit_mappings um ON um.property_mapping_id = pm.id
        WHERE pm.installation_id = ? AND pm.cm_property_id = ? AND um.cm_unit_id = ? AND pm.provider = "channex"
        LIMIT 1
    ');
    $stmt->execute([$installationId, $cmPropertyId, $cmUnitId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return ['ok' => false, 'error' => 'no mounted unit for this cm_property_id/cm_unit_id'];
    }

    $result = $adapter->addPhoto(
        $row['provider_property_id'],
        $row['provider_room_type_id'],
        $url,
        (int)($payload['position'] ?? 0),
        isset($payload['description']) ? (string)$payload['description'] : null
    );
    if (!$result->ok) {
        return ['ok' => false, 'error' => $result->error];
    }

    relay_audit('property.photo.add', 'unit_mapping', $cmUnitId, $installationId);
    relay_signup_photo_cleanup_url($url);

    return ['ok' => true, 'result' => ['photo_added' => true, 'cm_unit_id' => $cmUnitId]];
}

function relay_reject_channex_request(string $requestId, string $reason = ''): array
{
    $db = relay_registry_db();
    $stmt = $db->prepare("UPDATE channex_requests SET status = 'rejected', reviewed_at = ?, reviewed_by = ? WHERE id = ? AND status = 'pending'");
    $stmt->execute([gmdate('c'), $reason, $requestId]);
    if ($stmt->rowCount() === 0) {
        return ['ok' => false, 'error' => 'no pending request with that id'];
    }
    relay_audit('channex_request.reject', 'channex_request', $requestId);
    return ['ok' => true];
}

/**
 * Self-service withdrawal of a still-pending request, called by the
 * installation itself (api/v1/properties/cancel.php) - owner correction
 * 2026-11-30: this is NOT a contract/financial cancellation (nothing has
 * been provisioned or charged yet at 'pending'), just pulling a submission
 * back out of the review queue before a human looks at it. Scoped to both
 * installation_id (from the bearer token) and cm_property_id so one
 * installation can never withdraw another's request. Deliberately
 * installation-scoped, not request-id-only, even though request_id alone
 * is already unique - defence in depth against a stale/guessed id.
 *
 * Error strings are matched verbatim by pro-dev-repo's cmx_withdraw()
 * (common/lib/cm_connectivity.php) - "no pending"/"not pending" must stay
 * in both messages below if this function is ever edited.
 */
function relay_withdraw_channex_request(string $installationId, string $cmPropertyId, string $requestId): array
{
    $db = relay_registry_db();
    $stmt = $db->prepare('SELECT status FROM channex_requests WHERE id = ? AND installation_id = ? AND cm_property_id = ?');
    $stmt->execute([$requestId, $installationId, $cmPropertyId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return ['ok' => false, 'error' => 'no pending request with that id for this property'];
    }
    if ($row['status'] !== 'pending') {
        return ['ok' => false, 'error' => 'request is not pending any more (status: ' . $row['status'] . ')'];
    }

    $db->prepare("UPDATE channex_requests SET status = 'withdrawn', reviewed_at = ?, reviewed_by = 'self_withdrawn' WHERE id = ?")
        ->execute([gmdate('c'), $requestId]);
    relay_audit('channex_request.withdraw', 'channex_request', $requestId, $installationId);

    return ['ok' => true, 'status' => 'withdrawn'];
}

/**
 * Polling endpoint for the installation's own admin page - no secret is
 * ever returned here (the caller already authenticated with its own
 * bearer token), just status + (once approved) the resulting mapping.
 */
function relay_get_channex_request_status(string $installationId, string $cmPropertyId): ?array
{
    $stmt = relay_registry_db()->prepare('
        SELECT id, kind, status, created_at, reviewed_at, result_json
        FROM channex_requests
        WHERE installation_id = ? AND cm_property_id = ?
        ORDER BY created_at DESC LIMIT 1
    ');
    $stmt->execute([$installationId, $cmPropertyId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $result = $row['result_json'] !== null ? json_decode($row['result_json'], true) : null;
    return [
        'request_id' => $row['id'],
        'kind' => $row['kind'],
        'status' => $row['status'],
        'created_at' => $row['created_at'],
        'reviewed_at' => $row['reviewed_at'],
        'result' => $result,
    ];
}
