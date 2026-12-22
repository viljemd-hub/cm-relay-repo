<?php
/**
 * CM Relay
 * File: src/db/registry.php
 *
 * Shared SQLite registry (one file, per README "Jezik / framework / hosting"
 * 2026-09-17 decision): installations, mappings, entitlements, audit. Grows
 * slowly - one row per installation, not per event - so a single shared
 * SQLite file is the right scale here, unlike events/commands (see
 * installation_queue.php), which are partitioned per installation.
 */

declare(strict_types=1);

/**
 * Defaults to <repo>/data for local/dev use. A real deployment sets
 * RELAY_PRIVATE_ROOT (e.g. via Apache SetEnv) to a directory OUTSIDE the
 * DocumentRoot entirely - not just Apache-deny-protected inside it - so
 * SQLite files/secrets can never be served regardless of any future vhost
 * misconfiguration. See secrets/README or the deployment notes for
 * cmrelay.duckdns.org (data lives in /var/www/html/relay-private/data).
 */
/**
 * mod_php doesn't reliably surface Apache's SetEnv through getenv() -
 * $_SERVER is the documented, reliable way to read it under mod_php,
 * while getenv() is what CLI usage (cron, bin/*.php) actually needs.
 * Check both rather than guessing which SAPI is running.
 */
function relay_private_root_override(): ?string
{
    $value = $_SERVER['RELAY_PRIVATE_ROOT'] ?? getenv('RELAY_PRIVATE_ROOT');
    return ($value !== false && $value !== null && $value !== '') ? $value : null;
}

function relay_data_root(): string
{
    $override = relay_private_root_override();
    if ($override !== null) {
        return rtrim($override, '/') . '/data';
    }

    return dirname(__DIR__, 2) . '/data';
}

function relay_secrets_root(): string
{
    $override = relay_private_root_override();
    if ($override !== null) {
        return rtrim($override, '/') . '/secrets';
    }

    return dirname(__DIR__, 2) . '/secrets';
}

function relay_registry_path(): string
{
    return relay_data_root() . '/registry.sqlite';
}

/**
 * Mirror installations (e.g. 57 at Istok's, see cm_relay_mirror_failover
 * memory) keep their outbox/inbound cron entries permanently present in
 * /etc/cron.d but gated by this flag, so enabling/disabling the mirror
 * never requires root/crontab access - just creating or removing one file.
 * Absent (normal/warm-standby) = workers no-op immediately. On the primary
 * (GN7) this flag is simply never created, so it's always a no-op there too.
 */
function relay_mirror_active(): bool
{
    return is_file(relay_data_root() . '/mirror_active.flag');
}

/**
 * WAL mode keeps a -wal/-shm sidecar next to every SQLite file. If one of
 * those ever gets created by a different OS user than the one normally
 * serving requests (e.g. an ad-hoc `php -r` run directly as a human login
 * instead of www-data - happened for real 2026-12-18, see auth.php's
 * last_seen_at UPDATE failing account-wide with "attempt to write a
 * readonly database"), the sidecar's own permissions can end up not
 * writable by the real server process, even though the real process can
 * still fully manage the surrounding directory (setgid/owned dirs, same
 * pattern used for installations/ and the registry root). Deleting a
 * non-writable sidecar is always safe - a writer with no sidecar access
 * couldn't have a transaction in flight anyway - and SQLite recreates it
 * fresh, owned by whoever opens the connection next.
 */
function relay_heal_wal_sidecars(string $dbPath): void
{
    foreach (['-wal', '-shm'] as $suffix) {
        $sidecar = $dbPath . $suffix;
        if (is_file($sidecar) && !is_writable($sidecar)) {
            @unlink($sidecar);
        }
    }
}

function relay_registry_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    if (!is_dir(relay_data_root())) {
        mkdir(relay_data_root(), 0770, true);
    }

    relay_heal_wal_sidecars(relay_registry_path());

    $pdo = new PDO('sqlite:' . relay_registry_path());
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    // Without this, a write that collides with another in-flight writer
    // (e.g. a health-check cron hitting this at the same moment as the
    // outbox worker) throws "database is locked" immediately instead of
    // waiting briefly for the other transaction to finish, as WAL mode
    // itself is meant to tolerate.
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA foreign_keys = ON');

    relay_registry_migrate($pdo);

    return $pdo;
}

function relay_registry_migrate(PDO $pdo): void
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS installations (
            id TEXT PRIMARY KEY,
            installation_uuid TEXT UNIQUE NOT NULL,
            token_hash TEXT NOT NULL,
            edition TEXT,
            cm_version TEXT,
            connector_version TEXT,
            unit_count INTEGER,
            locale TEXT,
            status TEXT NOT NULL DEFAULT "active",
            created_at TEXT NOT NULL,
            last_seen_at TEXT
        )
    ');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS service_entitlements (
            id TEXT PRIMARY KEY,
            installation_id TEXT NOT NULL REFERENCES installations(id),
            service TEXT NOT NULL,
            plan TEXT,
            status TEXT NOT NULL DEFAULT "requested",
            active_from TEXT,
            active_to TEXT
        )
    ');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS provider_accounts (
            id TEXT PRIMARY KEY,
            provider TEXT NOT NULL,
            account_ref TEXT,
            created_at TEXT NOT NULL
        )
    ');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS property_mappings (
            id TEXT PRIMARY KEY,
            installation_id TEXT NOT NULL REFERENCES installations(id),
            cm_property_id TEXT NOT NULL,
            provider TEXT NOT NULL,
            provider_property_id TEXT NOT NULL,
            UNIQUE(installation_id, cm_property_id)
        )
    ');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS unit_mappings (
            id TEXT PRIMARY KEY,
            property_mapping_id TEXT NOT NULL REFERENCES property_mappings(id),
            cm_unit_id TEXT NOT NULL,
            provider_room_type_id TEXT NOT NULL,
            provider_rate_plan_id TEXT NOT NULL,
            price_corrector_pct REAL NOT NULL DEFAULT 0,
            UNIQUE(property_mapping_id, cm_unit_id)
        )
    ');

    // price_corrector_pct: added 2026-09-19, after unit_mappings already
    // shipped without it - SQLite's CREATE TABLE IF NOT EXISTS above is a
    // no-op on an existing file, so older registries need an explicit
    // ALTER. Per-mapping (not per-unit, not global) since the whole point
    // is different platforms/rate plans needing different corrections for
    // their own commission structure - a unit sold on two channels can
    // need two different correctors.
    $existingCols = array_column($pdo->query('PRAGMA table_info(unit_mappings)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('price_corrector_pct', $existingCols, true)) {
        $pdo->exec('ALTER TABLE unit_mappings ADD COLUMN price_corrector_pct REAL NOT NULL DEFAULT 0');
    }

    // UNIQUE(property_mapping_id, cm_unit_id) originally allowed only ONE
    // rate plan per unit - blocked the exact "different platforms need
    // different correctors" case the price_corrector_pct comment above
    // already described (2026-10-25: Booking.com needs its own rate plan/
    // corrector, separate from Airbnb's, for the same A1 unit). SQLite
    // can't ALTER a table-level UNIQUE constraint in place, so this rebuilds
    // the table with UNIQUE(property_mapping_id, cm_unit_id,
    // provider_rate_plan_id) instead - one row per unit PER RATE PLAN, so a
    // unit can have N mappings (N channels/rate plans) rather than just one.
    // Dry-run tested against a copy of the live registry 2026-10-25 before
    // landing here - preserves all existing rows, allows a second A1 row.
    // Idempotent: only runs if the old 2-column constraint is still present.
    $uniqueCols = [];
    foreach ($pdo->query('PRAGMA index_list(unit_mappings)')->fetchAll(PDO::FETCH_ASSOC) as $idx) {
        if ((int)$idx['unique'] !== 1) {
            continue;
        }
        $cols = array_column($pdo->query('PRAGMA index_info(' . $idx['name'] . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
        $uniqueCols[] = $cols;
    }
    $hasOldTwoColConstraint = in_array(['property_mapping_id', 'cm_unit_id'], $uniqueCols, true);
    $hasNewThreeColConstraint = in_array(['property_mapping_id', 'cm_unit_id', 'provider_rate_plan_id'], $uniqueCols, true);

    if ($hasOldTwoColConstraint && !$hasNewThreeColConstraint) {
        $pdo->exec('BEGIN TRANSACTION');
        try {
            $pdo->exec('
                CREATE TABLE unit_mappings_new (
                    id TEXT PRIMARY KEY,
                    property_mapping_id TEXT NOT NULL REFERENCES property_mappings(id),
                    cm_unit_id TEXT NOT NULL,
                    provider_room_type_id TEXT NOT NULL,
                    provider_rate_plan_id TEXT NOT NULL,
                    price_corrector_pct REAL NOT NULL DEFAULT 0,
                    UNIQUE(property_mapping_id, cm_unit_id, provider_rate_plan_id)
                )
            ');
            $pdo->exec('
                INSERT INTO unit_mappings_new (id, property_mapping_id, cm_unit_id, provider_room_type_id, provider_rate_plan_id, price_corrector_pct)
                SELECT id, property_mapping_id, cm_unit_id, provider_room_type_id, provider_rate_plan_id, price_corrector_pct FROM unit_mappings
            ');
            $pdo->exec('DROP TABLE unit_mappings');
            $pdo->exec('ALTER TABLE unit_mappings_new RENAME TO unit_mappings');
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS audit_log (
            id TEXT PRIMARY KEY,
            actor TEXT,
            action TEXT NOT NULL,
            target_type TEXT,
            target_id TEXT,
            created_at TEXT NOT NULL
        )
    ');

    // Global rate limiter state - Channex's 20 ARI-calls/minute limit is per
    // ACCOUNT, i.e. shared across every connected installation once the
    // relay/reseller model is live, not per installation. Lives in the
    // shared registry DB (not per-installation) precisely because it must
    // be checked across all of them together.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS provider_call_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            provider TEXT NOT NULL,
            called_at TEXT NOT NULL
        )
    ');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_provider_call_log ON provider_call_log(provider, called_at)');

    // channel_label on unit_mappings - already present on the live registry
    // (added directly, not through this function, before this ALTER-if-
    // missing guard existed) but codified here now so a from-scratch
    // registry.sqlite (a fresh dev/test environment) ends up with the same
    // schema as production. Distinguishes which channel/rate-plan row is
    // the 'direct' one for outbox_worker.php's Booking CRS push.
    $unitMappingCols = array_column($pdo->query('PRAGMA table_info(unit_mappings)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('channel_label', $unitMappingCols, true)) {
        $pdo->exec('ALTER TABLE unit_mappings ADD COLUMN channel_label TEXT');
    }

    // 'kind' distinguishes installations that came from a real CM-software
    // install (register.php, called by cm_connector_activate_with_relay())
    // from ones created directly by a non-CM external signup (no
    // installation_uuid from any CM install exists for those - see
    // api/v1/signup/*.php). Same ALTER-if-missing idiom as price_corrector_pct
    // above, since CREATE TABLE IF NOT EXISTS is a no-op on an existing file.
    $installationCols = array_column($pdo->query('PRAGMA table_info(installations)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('kind', $installationCols, true)) {
        $pdo->exec("ALTER TABLE installations ADD COLUMN kind TEXT NOT NULL DEFAULT 'cm_software'");
    }

    // contact_email (2026-12-18): a CM-software installation (kind=
    // 'cm_software') has no email of its own anywhere in this registry -
    // only external signups do, via external_consents.signer_email. Every
    // operator approval left the CM-software side with no way to learn it
    // happened besides manually clicking "Check status" in their own admin
    // panel (see properties/request_status.php) - a real gap once CM Relay
    // has enough participants that the operator can't remember to tell
    // each one by hand. properties/request.php now accepts an optional
    // contact_email in its payload (sourced from CM's own owner_email
    // setting) and persists it here once, reused for every future request
    // from the same installation without needing to resend it.
    if (!in_array('contact_email', $installationCols, true)) {
        $pdo->exec('ALTER TABLE installations ADD COLUMN contact_email TEXT');
    }

    // autopilot_enabled (2026-12-18): opt-in, per-installation, operator-
    // toggled exception to "no Channex-touching action is ever automatic"
    // (admin/review_queue.php's own stated hard rule) - for an installation
    // the operator has already manually vetted at least once and trusts to
    // keep submitting routine follow-up requests (another room, a photo)
    // without re-reviewing each one. Still OFF by default for every
    // installation, including brand new ones - only the operator flipping
    // this in review_queue.php turns it on, and relay_create_channex_
    // request() additionally refuses to auto-approve an installation's
    // very first property regardless of this flag (see relay_channex_
    // request_autopilot_eligible()) - that first review is never skipped.
    if (!in_array('autopilot_enabled', $installationCols, true)) {
        $pdo->exec('ALTER TABLE installations ADD COLUMN autopilot_enabled INTEGER NOT NULL DEFAULT 0');
    }

    // Legal/compliance record for the external (non-CM) signup's liability
    // consent step - its own table rather than audit_log, since this needs
    // to be queried back out directly (e.g. "who accepted liability text
    // v1") and audit_log's generic actor/action/target shape isn't a good
    // fit for that.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS external_consents (
            id TEXT PRIMARY KEY,
            installation_id TEXT NOT NULL REFERENCES installations(id),
            liability_accepted_at TEXT NOT NULL,
            liability_text_version TEXT NOT NULL,
            signer_name TEXT,
            signer_email TEXT,
            ip_address TEXT,
            created_at TEXT NOT NULL
        )
    ');

    // IP-based throttle for the public, unauthenticated signup/request.php
    // endpoint - same called_at-trailing-window shape as provider_call_log
    // above, keyed by IP instead of provider, since this gate is about
    // abuse of a public form, not Channex's own API limit.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS signup_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ip_address TEXT NOT NULL,
            created_at TEXT NOT NULL
        )
    ');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_signup_attempts ON signup_attempts(ip_address, created_at)');

    // Free-text manual business-agreement fields on service_entitlements -
    // same fields/spirit as the CM-customer "business agreement" template in
    // admin/cm_connector.php (plan/price/contract_ref/email/notes), so the
    // external signup's agreement step writes to one conceptual place.
    $entitlementCols = array_column($pdo->query('PRAGMA table_info(service_entitlements)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach (['price_eur_month' => 'TEXT', 'contract_ref' => 'TEXT', 'relay_account_email' => 'TEXT', 'notes' => 'TEXT',
        // cm_property_id (2026-12-12): pricing was originally "one installation
        // = one property" (external signup's own first-and-only property) -
        // real gap found via a genuine multi-property PMS prospect (RoTel/
        // Hotel Blox): a single API-only installation/bearer-token can
        // legitimately onboard MULTIPLE separate real-world properties over
        // time (each its own cm_property_id via properties/request.php), and
        // each one must restart the degressive per-unit tier from scratch -
        // lumping all of a PMS's clients' units into one installation-wide
        // count would hand a multi-property integrator a steep, unintended
        // discount. One entitlement ROW per (installation_id, cm_property_id)
        // from now on, see relay_record_property_entitlement().
        'cm_property_id' => 'TEXT', 'unit_count' => 'INTEGER',
    ] as $col => $type) {
        if (!in_array($col, $entitlementCols, true)) {
            $pdo->exec("ALTER TABLE service_entitlements ADD COLUMN $col $type");
        }
    }

    // Owner correction 2026-11-18: the external signup flow is invitation-
    // FIRST, not open-first. CM Relay's own operator issues an invite_code
    // (via admin/review_queue.php) and sends it to a candidate by hand; only a
    // valid, unconsumed invite_code lets public/signup.php's form render or
    // submit at all - signup_attempts' IP throttle above stays as a cheap
    // extra layer, but the real admission gate is this table, not that one.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS signup_invites (
            id TEXT PRIMARY KEY,
            invite_code TEXT UNIQUE NOT NULL,
            candidate_name TEXT,
            candidate_email TEXT,
            status TEXT NOT NULL DEFAULT "issued",
            installation_id TEXT REFERENCES installations(id),
            created_at TEXT NOT NULL,
            consumed_at TEXT
        )
    ');

    // The SECOND tokenized link - issued only after the operator approves
    // the submitted (pending) data in admin/review_queue.php. Deliberately a
    // separate table/token from signup_invites above: the invite grants
    // access to the FORM, this confirmation grants access to the actual
    // issued bearer token/connection instructions, and the two must never
    // be collapsed into one token or a leaked invite link would also leak
    // live API access once approved.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS signup_confirmations (
            id TEXT PRIMARY KEY,
            installation_id TEXT NOT NULL REFERENCES installations(id),
            confirmation_token TEXT UNIQUE NOT NULL,
            created_at TEXT NOT NULL,
            viewed_at TEXT
        )
    ');

    // Owner correction 2026-11-20: NO Channex-affecting action should ever
    // be automatic, not even for an already-connected, already-authenticated
    // CM-software installation - "Create on Channex" used to call Channex
    // immediately (api/v1/properties/provision.php). Now it only creates a
    // row here; a human operator reviews it in admin/review_queue.php
    // before anything real happens. Deliberately NOT a reuse of
    // signup_confirmations (that table's whole point is a one-time SECRET
    // reveal to an unauthenticated party - an already-authenticated
    // installation has no new secret that needs revealing) or
    // external_consents (a liability signature for a legally distinct
    // unknown party - a CM installation already consented locally via
    // cm_connector_save_consent()). tracking_token is a pure audit handle
    // (owner's own ask, "zaradi sledenja bolje, da je tudi ta prijava
    // žetonirana") - returned in API responses, never gated behind a
    // reveal page.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS channex_requests (
            id TEXT PRIMARY KEY,
            installation_id TEXT NOT NULL REFERENCES installations(id),
            cm_property_id TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT "provision",
            payload_json TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "pending",
            tracking_token TEXT UNIQUE NOT NULL,
            created_at TEXT NOT NULL,
            reviewed_at TEXT,
            reviewed_by TEXT,
            result_json TEXT
        )
    ');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_channex_requests_pending ON channex_requests(installation_id, cm_property_id, status)');

    // Custom ceniki (2026-12-03) - CM-side admin/custom_rate_plans.php lets
    // an operator declare that a channel-derived rate plan (Booking's own
    // Non-refundable/Weekly/Monthly etc., see incident_2026_12_02_relay_min_
    // stay_and_wal_outage) should have its own min_stay instead of blindly
    // inheriting the unit's main one. This table only RECORDS that desire
    // (written by outbox_worker.php's reason='custom_rate_plan' handling,
    // no Channex call) - same "never automatic" principle as channex_requests
    // above: nothing here touches Channex until a human runs
    // bin/provision_custom_rate_plan.php deliberately. A shared target
    // rate_plan_id (e.g. Channex's own auto-detected "known_mapping") can't
    // carry two different min_stay values for two different Booking codes,
    // so each (channel, code) that wants its own value needs its OWN,
    // dedicated Channex rate_plan_id - custom_rate_plan_mappings below is
    // the ledger of which ones have actually been provisioned that way.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS custom_rate_plan_requests (
            id TEXT PRIMARY KEY,
            installation_id TEXT NOT NULL REFERENCES installations(id),
            cm_unit_id TEXT NOT NULL,
            channel_label TEXT NOT NULL,
            provider_rate_plan_code TEXT NOT NULL,
            label TEXT,
            min_stay INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE(installation_id, cm_unit_id, channel_label, provider_rate_plan_code)
        )
    ');

    // price_adjustment_pct (2026-12-08): a signed percentage applied to the
    // CM base price FIRST, before the channel's own price_corrector_pct
    // (see unit_mappings) - the two are deliberately separate steps: this
    // one is "what discount/markup does THIS specific cenik itself carry"
    // (e.g. -15% for a weekly-discount rate), the channel one is "what does
    // this channel's commission structure need added on top of that",
    // applied in outbox_worker.php's custom-rate-plan price-push block.
    $existingCrpCols = array_column($pdo->query('PRAGMA table_info(custom_rate_plan_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('price_adjustment_pct', $existingCrpCols, true)) {
        $pdo->exec('ALTER TABLE custom_rate_plan_requests ADD COLUMN price_adjustment_pct REAL NOT NULL DEFAULT 0');
    }

    // Filled only by bin/provision_custom_rate_plan.php (human-triggered) -
    // records which (channel, provider code) actually got its own dedicated
    // Channex rate_plan_id, so outbox_worker.php's restriction push can tell
    // "this one needs its CM-defined override" apart from "this one just
    // inherits the unit's main min_stay like every other undeclared rate plan".
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS custom_rate_plan_mappings (
            id TEXT PRIMARY KEY,
            installation_id TEXT NOT NULL REFERENCES installations(id),
            cm_unit_id TEXT NOT NULL,
            channel_label TEXT NOT NULL,
            provider_rate_plan_code TEXT NOT NULL,
            channex_channel_id TEXT NOT NULL,
            channex_rate_plan_id TEXT NOT NULL,
            created_at TEXT NOT NULL,
            UNIQUE(installation_id, cm_unit_id, channel_label, provider_rate_plan_code)
        )
    ');
}

/** Upsert the CM-declared desired min_stay (+ optional price_adjustment_pct) for one (channel, provider code) - called from outbox_worker.php's reason='custom_rate_plan' handling, never touches Channex. */
function relay_custom_rate_plan_request_upsert(string $installationId, string $cmUnitId, string $channelLabel, string $code, string $label, int $minStay, float $priceAdjustmentPct = 0.0): void
{
    $db = relay_registry_db();
    $existing = $db->prepare('SELECT id FROM custom_rate_plan_requests WHERE installation_id = ? AND cm_unit_id = ? AND channel_label = ? AND provider_rate_plan_code = ?');
    $existing->execute([$installationId, $cmUnitId, $channelLabel, $code]);
    $id = $existing->fetchColumn();
    if ($id) {
        $db->prepare('UPDATE custom_rate_plan_requests SET label = ?, min_stay = ?, price_adjustment_pct = ?, updated_at = ? WHERE id = ?')
            ->execute([$label, $minStay, $priceAdjustmentPct, gmdate('c'), $id]);
        return;
    }
    $db->prepare('INSERT INTO custom_rate_plan_requests (id, installation_id, cm_unit_id, channel_label, provider_rate_plan_code, label, min_stay, price_adjustment_pct, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([relay_uuid_v4(), $installationId, $cmUnitId, $channelLabel, $code, $label, $minStay, $priceAdjustmentPct, gmdate('c'), gmdate('c')]);
}

/** Every declared request for an installation, with whether it's already provisioned on Channex - for a future admin review page. */
function relay_custom_rate_plan_requests_list(string $installationId): array
{
    $db = relay_registry_db();
    $stmt = $db->prepare('
        SELECT r.*, m.channex_rate_plan_id, m.channex_channel_id
        FROM custom_rate_plan_requests r
        LEFT JOIN custom_rate_plan_mappings m
            ON m.installation_id = r.installation_id AND m.cm_unit_id = r.cm_unit_id
           AND m.channel_label = r.channel_label AND m.provider_rate_plan_code = r.provider_rate_plan_code
        WHERE r.installation_id = ?
        ORDER BY r.cm_unit_id, r.channel_label, r.provider_rate_plan_code
    ');
    $stmt->execute([$installationId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function relay_custom_rate_plan_mapping_lookup(string $installationId, string $cmUnitId, string $channelLabel, string $code): ?array
{
    $db = relay_registry_db();
    $stmt = $db->prepare('SELECT * FROM custom_rate_plan_mappings WHERE installation_id = ? AND cm_unit_id = ? AND channel_label = ? AND provider_rate_plan_code = ?');
    $stmt->execute([$installationId, $cmUnitId, $channelLabel, $code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Recorded ONLY after bin/provision_custom_rate_plan.php has actually created+linked the dedicated rate plan on Channex - never called speculatively. */
function relay_custom_rate_plan_mapping_save(string $installationId, string $cmUnitId, string $channelLabel, string $code, string $channexChannelId, string $channexRatePlanId): void
{
    $db = relay_registry_db();
    $db->prepare('INSERT OR REPLACE INTO custom_rate_plan_mappings (id, installation_id, cm_unit_id, channel_label, provider_rate_plan_code, channex_channel_id, channex_rate_plan_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([relay_uuid_v4(), $installationId, $cmUnitId, $channelLabel, $code, $channexChannelId, $channexRatePlanId, gmdate('c')]);
}

/** channex_rate_plan_id -> {cm_unit_id, channel_label, provider_rate_plan_code} for ALL of one installation's provisioned custom rate plans - outbox_worker.php uses this to recognize "this extra id has its own CM-declared override" vs "just inherit". */
function relay_custom_rate_plan_mappings_by_channex_id(string $installationId): array
{
    $db = relay_registry_db();
    $stmt = $db->prepare('SELECT * FROM custom_rate_plan_mappings WHERE installation_id = ?');
    $stmt->execute([$installationId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[$row['channex_rate_plan_id']] = $row;
    }
    return $out;
}

/**
 * Where an external signup's raw submitted property+units+agreement payload
 * is held between api/v1/signup/request.php (write) and
 * api/v1/signup/approve.php (read) - a write-once-read-once blob, not worth
 * a SQL table for. Lives under relay_data_root() alongside registry.sqlite,
 * same private-root protection.
 */
function relay_pending_signup_path(string $installationId): string
{
    $dir = relay_data_root() . '/pending_signups';
    if (!is_dir($dir)) {
        mkdir($dir, 0770, true);
    }
    return $dir . '/' . $installationId . '.json';
}

/**
 * True if $ipAddress has made fewer than $limit signup attempts in the
 * trailing 24 hours. Also prunes rows older than 2 days so the table
 * doesn't grow unbounded. Mirrors relay_rate_limit_ok()'s shape but keyed
 * by IP over a day-long window instead of by provider over a minute.
 */
function relay_signup_attempt_ok(string $ipAddress, int $limit = 3): bool
{
    $db = relay_registry_db();
    $db->prepare("DELETE FROM signup_attempts WHERE created_at < ?")
        ->execute([gmdate('c', time() - 172800)]);

    $stmt = $db->prepare("SELECT COUNT(*) FROM signup_attempts WHERE ip_address = ? AND created_at > ?");
    $stmt->execute([$ipAddress, gmdate('c', time() - 86400)]);

    return (int)$stmt->fetchColumn() < $limit;
}

function relay_signup_attempt_record(string $ipAddress): void
{
    relay_registry_db()
        ->prepare('INSERT INTO signup_attempts (ip_address, created_at) VALUES (?, ?)')
        ->execute([$ipAddress, gmdate('c')]);
}

/**
 * True if a call to $provider right now would stay within $limit calls in
 * the trailing 60 seconds. Also prunes log rows older than 2 minutes so the
 * table doesn't grow unbounded (only the last ~minute is ever queried).
 */
function relay_rate_limit_ok(string $provider, int $limit = 20): bool
{
    $db = relay_registry_db();
    $db->prepare('DELETE FROM provider_call_log WHERE called_at < ?')
        ->execute([gmdate('c', time() - 120)]);

    $stmt = $db->prepare('SELECT COUNT(*) FROM provider_call_log WHERE provider = ? AND called_at >= ?');
    $stmt->execute([$provider, gmdate('c', time() - 60)]);

    return (int)$stmt->fetchColumn() < $limit;
}

function relay_rate_limit_record_call(string $provider): void
{
    relay_registry_db()
        ->prepare('INSERT INTO provider_call_log (provider, called_at) VALUES (?, ?)')
        ->execute([$provider, gmdate('c')]);
}

function relay_uuid_v4(): string
{
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

/**
 * @return array{provider: string, provider_property_id: string, provider_room_type_id: string, provider_rate_plan_id: string, price_corrector_pct: float}|null
 */
function relay_lookup_unit_mapping(string $installationId, string $cmUnitId): ?array
{
    $stmt = relay_registry_db()->prepare('
        SELECT pm.provider, pm.provider_property_id, um.provider_room_type_id, um.provider_rate_plan_id, um.price_corrector_pct
        FROM unit_mappings um
        JOIN property_mappings pm ON pm.id = um.property_mapping_id
        WHERE pm.installation_id = ? AND um.cm_unit_id = ?
    ');
    $stmt->execute([$installationId, $cmUnitId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row !== false ? $row : null;
}

/**
 * Plural counterpart to relay_lookup_unit_mapping() - a cm_unit_id can now
 * have more than one row (one per provider_rate_plan_id, e.g. Airbnb and
 * Booking.com each with their own rate plan/corrector for the same A1 unit,
 * added 2026-10-25). outbox_worker.php uses this to push price to every
 * mapped rate plan, each with its own corrector, instead of just one.
 *
 * @return array<int, array{unit_mapping_id: string, provider: string, provider_property_id: string, provider_room_type_id: string, provider_rate_plan_id: string, price_corrector_pct: float, channel_label: ?string}>
 */
function relay_lookup_unit_mappings(string $installationId, string $cmUnitId): array
{
    $stmt = relay_registry_db()->prepare('
        SELECT um.id AS unit_mapping_id, pm.provider, pm.provider_property_id, um.provider_room_type_id, um.provider_rate_plan_id, um.price_corrector_pct, um.channel_label
        FROM unit_mappings um
        JOIN property_mappings pm ON pm.id = um.property_mapping_id
        WHERE pm.installation_id = ? AND um.cm_unit_id = ?
    ');
    $stmt->execute([$installationId, $cmUnitId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Reverse of relay_lookup_unit_mapping() - given a provider's own property_id
 * (what a webhook payload carries), find which CM installation owns it. A
 * webhook has no installation token to authenticate with directly, so this
 * lookup IS the authentication: an unmapped property_id is rejected outright.
 *
 * @return array{installation_id: string, installation_uuid: string, cm_property_id: string}|null
 */
function relay_lookup_installation_by_provider_property(string $provider, string $providerPropertyId): ?array
{
    $stmt = relay_registry_db()->prepare('
        SELECT i.id AS installation_id, i.installation_uuid, pm.cm_property_id
        FROM property_mappings pm
        JOIN installations i ON i.id = pm.installation_id
        WHERE pm.provider = ? AND pm.provider_property_id = ?
    ');
    $stmt->execute([$provider, $providerPropertyId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row !== false ? $row : null;
}

/**
 * Reverse of relay_lookup_unit_mapping() in the OTHER direction - given a
 * provider's own room_type_id, find which cm_unit_id it maps to. Needed
 * when normalizing an inbound booking (Channex only ever speaks in its own
 * room_type_id, never our cm_unit_id) - local CM should never need to know
 * Channex's IDs at all, so this translation happens here, on the Relay
 * side, before an event is ever handed to local CM.
 */
function relay_lookup_cm_unit_by_provider_room_type(string $installationId, string $provider, string $providerRoomTypeId): ?string
{
    $stmt = relay_registry_db()->prepare('
        SELECT um.cm_unit_id
        FROM unit_mappings um
        JOIN property_mappings pm ON pm.id = um.property_mapping_id
        WHERE pm.installation_id = ? AND pm.provider = ? AND um.provider_room_type_id = ?
    ');
    $stmt->execute([$installationId, $provider, $providerRoomTypeId]);
    $row = $stmt->fetchColumn();

    return $row !== false ? (string)$row : null;
}

/**
 * Fallback for when relay_lookup_cm_unit_by_provider_room_type() returns
 * null - some Channex booking revisions carry an empty rooms[] array
 * (observed on a booking_cancellation, 2026-10-29), so there is no
 * room_type_id to look up at all, not just an unmapped one. Resolves IF
 * AND ONLY IF this installation has exactly one distinct cm_unit_id across
 * all its unit mappings for this provider - a single-unit property has no
 * real ambiguity to guess away. Returns null (no fallback, same as today)
 * for any installation with two or more distinct units.
 */
function relay_lookup_cm_unit_single_fallback(string $installationId, string $provider): ?string
{
    $stmt = relay_registry_db()->prepare('
        SELECT DISTINCT um.cm_unit_id
        FROM unit_mappings um
        JOIN property_mappings pm ON pm.id = um.property_mapping_id
        WHERE pm.installation_id = ? AND pm.provider = ?
    ');
    $stmt->execute([$installationId, $provider]);
    $units = $stmt->fetchAll(PDO::FETCH_COLUMN);

    return count($units) === 1 ? (string)$units[0] : null;
}

function relay_audit(string $action, ?string $targetType = null, ?string $targetId = null, ?string $actor = null): void
{
    $stmt = relay_registry_db()->prepare(
        'INSERT INTO audit_log (id, actor, action, target_type, target_id, created_at) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([relay_uuid_v4(), $actor, $action, $targetType, $targetId, gmdate('c')]);
}

/**
 * Operator action (review_queue.php): marks an installation so its NEXT
 * installations/register.php call (the same one the installation's own
 * "Activate" button already makes) reissues a fresh token instead of the
 * usual "already_registered, no token" dead end. Deliberately does NOT
 * generate or return the token here - the plaintext token must only ever
 * exist once, at the moment the installation itself calls register.php,
 * never pass through the operator/WhatsApp/etc. Same installation_id and
 * full history (channex_requests, mappings) are kept untouched.
 */
function relay_mark_installation_for_token_reissue(string $installationId): array
{
    $db = relay_registry_db();
    $stmt = $db->prepare('SELECT id FROM installations WHERE id = ?');
    $stmt->execute([$installationId]);
    if ($stmt->fetch(PDO::FETCH_ASSOC) === false) {
        return ['ok' => false, 'error' => 'no installation with that id'];
    }
    $db->prepare("UPDATE installations SET status = 'token_reset' WHERE id = ?")->execute([$installationId]);
    relay_audit('installation.token_reissue_marked', 'installation', $installationId);
    return ['ok' => true];
}

/**
 * Operator action (review_queue.php): fully forgets an installation - e.g.
 * a test/throwaway registration, or a stuck one the owner would rather
 * restart than reissue a token for. Cascades through every table that
 * references installation_id (channex_requests, unit_mappings via
 * property_mappings, property_mappings, service_entitlements) before the
 * installations row itself, since SQLite foreign_keys=ON would otherwise
 * refuse the delete. The installation's own installation_uuid is freed up
 * - its next register.php call creates a brand-new installation_id and
 * token, exactly like a first-ever registration (no history carried over,
 * unlike relay_mark_installation_for_token_reissue() above).
 */
function relay_forget_installation(string $installationId): array
{
    $db = relay_registry_db();
    $stmt = $db->prepare('SELECT id FROM installations WHERE id = ?');
    $stmt->execute([$installationId]);
    if ($stmt->fetch(PDO::FETCH_ASSOC) === false) {
        return ['ok' => false, 'error' => 'no installation with that id'];
    }

    $db->beginTransaction();
    try {
        $db->prepare('
            DELETE FROM unit_mappings WHERE property_mapping_id IN (
                SELECT id FROM property_mappings WHERE installation_id = ?
            )
        ')->execute([$installationId]);
        $db->prepare('DELETE FROM property_mappings WHERE installation_id = ?')->execute([$installationId]);
        $db->prepare('DELETE FROM service_entitlements WHERE installation_id = ?')->execute([$installationId]);
        $db->prepare('DELETE FROM channex_requests WHERE installation_id = ?')->execute([$installationId]);
        // external_direct-only rows (2026-12-10 fix) - this delete never
        // exercised the FOREIGN KEY against these three tables before,
        // since every "Forget" test case until now was a CM-software
        // installation, which never has them. Found live while forgetting
        // a real external-signup test row - SQLSTATE[23000] FOREIGN KEY
        // constraint failed, silently never caught before.
        $db->prepare('DELETE FROM signup_confirmations WHERE installation_id = ?')->execute([$installationId]);
        $db->prepare('DELETE FROM external_consents WHERE installation_id = ?')->execute([$installationId]);
        $db->prepare('DELETE FROM signup_invites WHERE installation_id = ?')->execute([$installationId]);
        $db->prepare('DELETE FROM installations WHERE id = ?')->execute([$installationId]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        return ['ok' => false, 'error' => 'delete failed: ' . $e->getMessage()];
    }

    relay_audit('installation.forgotten', 'installation', $installationId);
    return ['ok' => true];
}

/** For admin/review_queue.php's installation-management list - most recently active first. */
function relay_list_installations(int $limit = 20): array
{
    $stmt = relay_registry_db()->prepare('SELECT id, installation_uuid, edition, status, created_at, last_seen_at, autopilot_enabled FROM installations ORDER BY last_seen_at DESC LIMIT ?');
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Flips installations.autopilot_enabled - admin/review_queue.php's toggle, nothing else should call this. */
function relay_set_installation_autopilot(string $installationId, bool $enabled): void
{
    relay_registry_db()->prepare('UPDATE installations SET autopilot_enabled = ? WHERE id = ?')
        ->execute([$enabled ? 1 : 0, $installationId]);
    relay_audit($enabled ? 'installation.autopilot.enable' : 'installation.autopilot.disable', 'installation', $installationId);
}

/** Friendly property title for admin/review_queue.php's installation list - from its most recent channex_requests payload, whatever its status. */
function relay_installation_property_title(string $installationId): ?string
{
    $stmt = relay_registry_db()->prepare('SELECT payload_json FROM channex_requests WHERE installation_id = ? ORDER BY created_at DESC LIMIT 1');
    $stmt->execute([$installationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    $payload = json_decode((string)$row['payload_json'], true);
    $title = trim((string)($payload['property']['title'] ?? ''));
    return $title !== '' ? $title : null;
}
