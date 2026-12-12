<?php
/**
 * CM Relay
 * File: bin/outbox_worker.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Drains pending commands (price, availability, min_stay, full_sync) across
 * ALL installations and pushes them to Channex, respecting the shared
 * 20-calls/minute account-wide rate limit (see Channex PMS Certification
 * Tests §12 - this is per ACCOUNT, not per installation, since one contract
 * serves many installations). Meant to run periodically (cron), not as a
 * long-lived daemon - not built yet.
 *
 * RESOLVED 2026-09-17 (was reported as an open issue earlier the same day):
 * availability=1 (re-open) never stuck when pushed via /restrictions keyed
 * by rate_plan_id, while availability=0 (close) always worked - looked like
 * a flaky platform bug. Channex support (Andrew) confirmed the real cause:
 * availability is a SEPARATE endpoint (/api/v1/availability), keyed by
 * room_type_id, not part of /restrictions at all. Fixed via
 * ChannexAdapter::pushAvailability()/pushAvailabilityBatch() and
 * relay_build_availability_entries() now returning two entry sets. Verified
 * live: both 0 and 1 stick correctly, single and batched.
 *
 * Run: php bin/outbox_worker.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/db/registry.php';
require_once __DIR__ . '/../src/db/installation_queue.php';
require_once __DIR__ . '/../src/providers/ChannexAdapter.php';
require_once __DIR__ . '/../src/lib/occupancy_to_ari.php';

// Mirror installations (57 @ Istok's): cron entry is always present, but
// stays a no-op until relay_mirror_active() flag is set - see registry.php.
// On the primary this is always false, so behavior there is unchanged.
if (!relay_mirror_active()) {
    exit(0);
}

$apiKey = (json_decode(file_get_contents(relay_secrets_root() . '/channex_production.json'), true))['api_key'] ?? null;
if (!$apiKey) {
    fwrite(STDERR, "No Channex API key in " . relay_secrets_root() . "/channex_production.json\n");
    exit(1);
}
$adapter = new ChannexAdapter($apiKey);

$installations = relay_registry_db()->query('SELECT id, installation_uuid FROM installations WHERE status = "active"')
    ->fetchAll(PDO::FETCH_ASSOC);

$pushed = 0;
$skippedRateLimit = 0;
$skippedNoMapping = 0;

function markSent(PDO $queue, array $ids): void
{
    $stmt = $queue->prepare('UPDATE commands SET status = "sent", completed_at = ? WHERE id = ?');
    foreach ($ids as $id) {
        $stmt->execute([gmdate('c'), $id]);
    }
}

// Found 2026-12-12 via the new Dashboard: a handful of commands had been
// retried every single cron run (every 1 min) for DAYS - delivery_attempts
// in the thousands - because this never capped attempts or moved them out
// of "pending". Past this cap a command stops competing for the shared
// 20-calls/minute account-wide rate limit and is parked as "dead" with its
// last_error kept for a human to look at; nothing here deletes it.
const RELAY_MAX_DELIVERY_ATTEMPTS = 10;

function markFailed(PDO $queue, array $ids, string $error): void
{
    $stmt = $queue->prepare('
        UPDATE commands
        SET delivery_attempts = delivery_attempts + 1,
            last_error = ?,
            status = CASE WHEN delivery_attempts + 1 >= ' . RELAY_MAX_DELIVERY_ATTEMPTS . ' THEN "dead" ELSE status END
        WHERE id = ?
    ');
    foreach ($ids as $id) {
        $stmt->execute([$error, $id]);
    }
}

foreach ($installations as $installation) {
    $queue = relay_installation_queue_db($installation['id']);
    // Custom ceniki (2026-12-03) - channex_rate_plan_id -> {cm_unit_id,
    // channel_label, provider_rate_plan_code} for every dedicated rate plan
    // a human has already provisioned via bin/provision_custom_rate_plan.php
    // (see registry.php docblock) - used below so an "extra" rate plan that
    // has its OWN declared min_stay gets THAT instead of the unit's blanket
    // value. Fetched once per installation, reused for every unit's push.
    // Custom ceniki (2026-12-03) - 'custom_rate_plan' commands only ever
    // RECORD the operator's declared min_stay/price_adjustment_pct in
    // custom_rate_plan_requests, never touch Channex themselves. Processed
    // FIRST, before $customMappings/$customRequestsByKey are snapshotted
    // below, so a 'custom_rate_plan' queued together with a 'full_sync' (CM
    // now always queues both on save, 2026-12-08) sees its own fresh values
    // in the SAME worker run instead of one run late.
    $pendingCustomRatePlans = $queue->query('SELECT * FROM commands WHERE status = "pending" AND reason = "custom_rate_plan" ORDER BY created_at ASC')
        ->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pendingCustomRatePlans as $command) {
        $payload = json_decode((string)$command['payload'], true) ?? [];
        $overrides = is_array($payload['custom_rate_plan_overrides'] ?? null) ? $payload['custom_rate_plan_overrides'] : [];
        foreach ($overrides as $ov) {
            $channel = (string)($ov['channel'] ?? '');
            $code = (string)($ov['provider_rate_plan_code'] ?? '');
            if ($channel === '' || $code === '') {
                continue;
            }
            relay_custom_rate_plan_request_upsert(
                $installation['id'],
                (string)$command['unit'],
                $channel,
                $code,
                (string)($ov['label'] ?? $code),
                (int)($ov['min_stay'] ?? 1),
                (float)($ov['price_adjustment_pct'] ?? 0)
            );
        }
        markSent($queue, [$command['id']]);
        $pushed++;
        echo "OK  installation={$installation['installation_uuid']} unit={$command['unit']} reason=custom_rate_plan declared=" . count($overrides) . "\n";
    }

    // Custom ceniki (2026-12-03) - channex_rate_plan_id -> {cm_unit_id,
    // channel_label, provider_rate_plan_code} for every dedicated rate plan
    // a human has already provisioned via bin/provision_custom_rate_plan.php
    // (see registry.php docblock) - used below so an "extra" rate plan that
    // has its OWN declared min_stay gets THAT instead of the unit's blanket
    // value. Fetched once per installation, reused for every unit's push.
    $customMappings = relay_custom_rate_plan_mappings_by_channex_id($installation['id']);

    // Index by "unit:channel:code" for the price-push loop below, which
    // needs each custom cenik's OWN price_adjustment_pct (2026-12-08) -
    // applied to the CM base price BEFORE the channel's own
    // price_corrector_pct, two deliberately separate adjustments.
    $customRequestsByKey = [];
    foreach (relay_custom_rate_plan_requests_list($installation['id']) as $req) {
        $key = $req['cm_unit_id'] . ':' . $req['channel_label'] . ':' . $req['provider_rate_plan_code'];
        $customRequestsByKey[$key] = $req;
    }

    // --- price commands: each already carries just its own changed dates,
    // pushed as-is, one Channex call per command. ---
    $pendingPrices = $queue->query('SELECT * FROM commands WHERE status = "pending" AND reason = "price" ORDER BY created_at ASC')
        ->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pendingPrices as $command) {
        if (!relay_rate_limit_ok('channex', 20)) {
            $skippedRateLimit++;
            continue;
        }

        $mappings = relay_lookup_unit_mappings($installation['id'], (string)$command['unit']);
        if (empty($mappings)) {
            $skippedNoMapping++;
            continue;
        }

        $payload = json_decode((string)$command['payload'], true) ?? [];
        $prices = is_array($payload['prices'] ?? null) ? $payload['prices'] : [];
        if (empty($prices)) {
            markSent($queue, [$command['id']]); // nothing to push, don't leave it pending forever
            continue;
        }

        // A unit can have more than one mapping now (one per channel's own
        // rate plan - e.g. Airbnb and Booking.com each need their own
        // corrector for their own commission structure, see registry.php's
        // 2026-10-25 migration). Push the same underlying CM prices to EVERY
        // mapped rate plan, each with its own corrector applied on the way
        // out - CM's own stored price is never modified.
        $allOk = true;
        $lastError = null;
        $totalDates = 0;
        foreach ($mappings as $mapping) {
            if (!relay_rate_limit_ok('channex', 20)) {
                $allOk = false;
                $lastError = 'rate_limited_between_mappings';
                break;
            }

            $correctorMultiplier = 1.0 + ((float)($mapping['price_corrector_pct'] ?? 0) / 100.0);

            $entries = [];
            foreach ($prices as $date => $price) {
                $entries[] = [
                    'property_id' => $mapping['provider_property_id'],
                    'rate_plan_id' => $mapping['provider_rate_plan_id'],
                    'date' => $date,
                    'rate' => (int)round((float)$price * $correctorMultiplier * 100),
                ];
            }

            relay_rate_limit_record_call('channex');
            $result = $adapter->pushBatch($entries);
            $totalDates += count($entries);

            if (!$result->ok) {
                $allOk = false;
                $lastError = $result->error;
                break;
            }
        }

        // Custom ceniki (fixed 2026-12-06): a dedicated rate plan created via
        // bin/provision_custom_rate_plan.php only ever gets its OWN min_stay
        // kept current (see the availability/min_stay block below) - nothing
        // has ever pushed it a price update since the placeholder value set
        // at creation time (confirmed live: A1's "Booking.com - Brez
        // vracila" was still showing rate=1 weeks later). Push the same
        // underlying CM price here too, with the price_corrector_pct from
        // the REGULAR mapping on the same channel (custom_rate_plan_mappings
        // itself has no corrector of its own - it rides the channel's
        // existing one, same commission structure applies to both).
        if ($allOk) {
            $customForUnit = array_filter(
                relay_custom_rate_plan_mappings_by_channex_id($installation['id']),
                fn ($m) => $m['cm_unit_id'] === (string)$command['unit']
            );
            foreach ($customForUnit as $custom) {
                if (!relay_rate_limit_ok('channex', 20)) {
                    $allOk = false;
                    $lastError = 'rate_limited_between_mappings';
                    break;
                }

                $parentMapping = null;
                foreach ($mappings as $m) {
                    if ($m['channel_label'] === $custom['channel_label']) {
                        $parentMapping = $m;
                        break;
                    }
                }
                $correctorMultiplier = 1.0 + ((float)($parentMapping['price_corrector_pct'] ?? 0) / 100.0);
                $requestKey = $custom['cm_unit_id'] . ':' . $custom['channel_label'] . ':' . $custom['provider_rate_plan_code'];
                $adjustmentPct = (float)($customRequestsByKey[$requestKey]['price_adjustment_pct'] ?? 0);
                $adjustmentMultiplier = 1.0 + ($adjustmentPct / 100.0);

                $entries = [];
                foreach ($prices as $date => $price) {
                    $entries[] = [
                        'property_id' => ($parentMapping ?? $mappings[0])['provider_property_id'],
                        'rate_plan_id' => $custom['channex_rate_plan_id'],
                        'date' => $date,
                        'rate' => (int)round((float)$price * $adjustmentMultiplier * $correctorMultiplier * 100),
                    ];
                }

                relay_rate_limit_record_call('channex');
                $result = $adapter->pushBatch($entries);
                $totalDates += count($entries);

                if (!$result->ok) {
                    $allOk = false;
                    $lastError = $result->error;
                    break;
                }
            }
        }

        if ($allOk) {
            markSent($queue, [$command['id']]);
            $pushed++;
            echo "OK  installation={$installation['installation_uuid']} unit={$command['unit']} reason=price mappings=" . count($mappings) . " dates=$totalDates\n";
        } else {
            markFailed($queue, [$command['id']], (string)$lastError);
            echo "FAIL installation={$installation['installation_uuid']} unit={$command['unit']} reason=price error=$lastError\n";
        }
    }

    // --- availability/min_stay commands: multiple pending nudges for the
    // SAME unit are collapsed into one push - each payload is a full fresh
    // snapshot already (see cm_connector_prepare_unit_snapshot on the CM
    // side), so only the newest one per unit needs to actually be sent; the
    // older ones are superseded, not separate changes to replay. ---
    $pendingAvailability = $queue->query(
        'SELECT * FROM commands WHERE status = "pending" AND reason IN ("availability", "min_stay") ORDER BY created_at ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $latestByUnit = [];
    foreach ($pendingAvailability as $command) {
        $latestByUnit[$command['unit']][] = $command; // keep insertion order (ASC by created_at)
    }

    foreach ($latestByUnit as $unit => $commands) {
        $newest = end($commands);
        $allIds = array_column($commands, 'id');

        // Two separate Channex calls now (availability endpoint + restrictions
        // endpoint, see occupancy_to_ari.php), so the rate limit is checked/
        // recorded twice - counts as 2 against the 20/min account-wide budget.
        if (!relay_rate_limit_ok('channex', 20)) {
            $skippedRateLimit += count($commands);
            continue;
        }

        $mappings = relay_lookup_unit_mappings($installation['id'], (string)$unit);
        if (empty($mappings)) {
            $skippedNoMapping += count($commands);
            continue;
        }

        $payload = json_decode((string)$newest['payload'], true) ?? [];
        $segments = is_array($payload['occupancy_merged'] ?? null) ? $payload['occupancy_merged'] : [];
        $minNights = (int)($payload['min_nights'] ?? 1);
        $maxNights = isset($payload['max_nights']) ? (int)$payload['max_nights'] : null;
        $minNightsOverrides = is_array($payload['min_nights_overrides'] ?? null) ? $payload['min_nights_overrides'] : [];
        $closedToArrivalDates = is_array($payload['closed_to_arrival_dates'] ?? null) ? $payload['closed_to_arrival_dates'] : [];
        $closedToDepartureDates = is_array($payload['closed_to_departure_dates'] ?? null) ? $payload['closed_to_departure_dates'] : [];
        $includeSoftBlocks = !array_key_exists('include_blocked_days', $payload) || (bool)$payload['include_blocked_days'];
        $customOverrides = is_array($payload['custom_rate_plan_overrides'] ?? null) ? $payload['custom_rate_plan_overrides'] : [];

        // Availability is keyed by room_type_id, which every mapping for
        // this unit shares (same physical room) - push it once, from the
        // first mapping, not once per rate plan. Restrictions (min/max
        // nights) are keyed by rate_plan_id though, and each channel's rate
        // plan needs its own push, even though the values themselves are
        // the same property-wide policy (price is the only thing that
        // actually differs per channel, via price_corrector_pct).
        $first = $mappings[0];
        $built = relay_build_availability_entries(
            $first['provider_property_id'],
            $first['provider_room_type_id'],
            $first['provider_rate_plan_id'],
            $segments,
            $minNights,
            $maxNights,
            500,
            $includeSoftBlocks,
            $minNightsOverrides,
            $closedToArrivalDates,
            $closedToDepartureDates
        );

        relay_rate_limit_record_call('channex');
        $availResult = $adapter->pushAvailabilityBatch($built['availability']);

        $allOk = $availResult->ok;
        $lastError = $availResult->ok ? null : $availResult->error;

        if ($availResult->ok) {
            foreach ($mappings as $i => $mapping) {
                if (!relay_rate_limit_ok('channex', 20)) {
                    $allOk = false;
                    $lastError = 'rate_limited_between_calls';
                    break;
                }

                // First mapping's restrictions were already built above
                // (same call that built availability); the rest need their
                // own restriction entries for their own rate_plan_id.
                $restrictions = $i === 0
                    ? $built['restrictions']
                    : relay_build_availability_entries(
                        $mapping['provider_property_id'],
                        $mapping['provider_room_type_id'],
                        $mapping['provider_rate_plan_id'],
                        $segments,
                        $minNights,
                        $maxNights,
                        500,
                        $includeSoftBlocks,
                        $minNightsOverrides,
                        $closedToArrivalDates,
                        $closedToDepartureDates
                    )['restrictions'];

                relay_rate_limit_record_call('channex');
                $restrResult = $adapter->pushBatch($restrictions);

                if (!$restrResult->ok) {
                    $allOk = false;
                    $lastError = $restrResult->error;
                    break;
                }
            }
        }

        // Derived/channel-created shadow rate plans not tracked in our own
        // unit_mappings (Channex auto-creates one per OTA connection in
        // some cases) still need restriction values pushed directly, or
        // that channel keeps whatever min_stay it last had - see
        // ChannexAdapter::listRatePlanIds() docblock (confirmed live
        // 2026-12-02: A1 had 6 rate plans on Channex, only 3 in unit_mappings).
        // Custom ceniki (2026-12-03): if a human has already provisioned a
        // DEDICATED rate plan for one of these (bin/provision_custom_rate_
        // plan.php), push ITS own declared min_stay instead of the unit's
        // blanket value - everything else still just inherits the blanket.
        if ($allOk) {
            $knownIds = array_column($mappings, 'provider_rate_plan_id');
            $allIdsResult = $adapter->listRatePlanIds($first['provider_room_type_id']);
            if ($allIdsResult->ok) {
                $extraIds = array_diff($allIdsResult->data['ids'] ?? [], $knownIds);
                foreach ($extraIds as $extraId) {
                    if (!relay_rate_limit_ok('channex', 20)) {
                        $allOk = false;
                        $lastError = 'rate_limited_between_calls';
                        break;
                    }
                    $extraMinNights = $minNights;
                    $extraMinNightsOverrides = $minNightsOverrides;
                    $custom = $customMappings[$extraId] ?? null;
                    if ($custom !== null && $custom['cm_unit_id'] === (string)$unit) {
                        foreach ($customOverrides as $ov) {
                            if (($ov['channel'] ?? '') === $custom['channel_label'] && (string)($ov['provider_rate_plan_code'] ?? '') === $custom['provider_rate_plan_code']) {
                                $extraMinNights = (int)$ov['min_stay'];
                                $extraMinNightsOverrides = []; // declared overrides are a flat value, not per-date (yet)
                                break;
                            }
                        }
                    }
                    $extraBuilt = relay_build_availability_entries(
                        $first['provider_property_id'],
                        $first['provider_room_type_id'],
                        $extraId,
                        $segments,
                        $extraMinNights,
                        $maxNights,
                        500,
                        $includeSoftBlocks,
                        $extraMinNightsOverrides,
                        $closedToArrivalDates,
                        $closedToDepartureDates
                    );
                    relay_rate_limit_record_call('channex');
                    $extraResult = $adapter->pushBatch($extraBuilt['restrictions']);
                    if (!$extraResult->ok) {
                        $allOk = false;
                        $lastError = $extraResult->error;
                        break;
                    }
                }
            }
        }

        if ($allOk) {
            markSent($queue, $allIds);
            $pushed++;
            echo "OK  installation={$installation['installation_uuid']} unit=$unit reason=availability window=" . count($built['availability']) . " mappings=" . count($mappings) . " collapsed=" . count($allIds) . "\n";
        } else {
            markFailed($queue, $allIds, (string)$lastError);
            echo "FAIL installation={$installation['installation_uuid']} unit=$unit reason=availability error=$lastError\n";
        }
    }

    // --- full_sync commands: Channex PMS Certification Tests §1/§8 - the
    // full 500-day picture (rates + restrictions + availability) pushed in
    // exactly 2 API calls, when a mapping first goes live. NOT a timer
    // (that would violate §13). CM side already bundled prices + occupancy
    // + min_nights into one snapshot (cm_connector_prepare_unit_snapshot,
    // reason='full_sync') specifically so this stays 2 calls, not 2*N. ---
    $pendingFullSync = $queue->query('SELECT * FROM commands WHERE status = "pending" AND reason = "full_sync" ORDER BY created_at ASC')
        ->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pendingFullSync as $command) {
        if (!relay_rate_limit_ok('channex', 20)) {
            $skippedRateLimit++;
            continue;
        }

        $mappings = relay_lookup_unit_mappings($installation['id'], (string)$command['unit']);
        if (empty($mappings)) {
            $skippedNoMapping++;
            continue;
        }

        $payload = json_decode((string)$command['payload'], true) ?? [];
        $prices = is_array($payload['prices'] ?? null) ? $payload['prices'] : [];
        $segments = is_array($payload['occupancy_merged'] ?? null) ? $payload['occupancy_merged'] : [];
        $minNights = (int)($payload['min_nights'] ?? 1);
        $maxNights = isset($payload['max_nights']) ? (int)$payload['max_nights'] : null;
        $minNightsOverrides = is_array($payload['min_nights_overrides'] ?? null) ? $payload['min_nights_overrides'] : [];
        $closedToArrivalDates = is_array($payload['closed_to_arrival_dates'] ?? null) ? $payload['closed_to_arrival_dates'] : [];
        $closedToDepartureDates = is_array($payload['closed_to_departure_dates'] ?? null) ? $payload['closed_to_departure_dates'] : [];
        $includeSoftBlocks = !array_key_exists('include_blocked_days', $payload) || (bool)$payload['include_blocked_days'];
        $customOverrides = is_array($payload['custom_rate_plan_overrides'] ?? null) ? $payload['custom_rate_plan_overrides'] : [];

        // Availability (room_type_id-keyed) is shared across every mapping
        // for this unit - built/pushed once, from the first mapping. Each
        // mapping still gets its own combined rate+restrictions push below,
        // since §1 wants rate_plan_id-scoped rate+restrictions together and
        // each channel's rate plan needs its own corrector-adjusted price.
        $first = $mappings[0];
        $built = relay_build_availability_entries(
            $first['provider_property_id'],
            $first['provider_room_type_id'],
            $first['provider_rate_plan_id'],
            $segments,
            $minNights,
            $maxNights,
            // windowDays defaults to 500 - matches the certification spec exactly
            500,
            $includeSoftBlocks,
            $minNightsOverrides,
            $closedToArrivalDates,
            $closedToDepartureDates
        );

        relay_rate_limit_record_call('channex');
        $availResult = $adapter->pushAvailabilityBatch($built['availability']);

        $allOk = $availResult->ok;
        $lastError = $availResult->ok ? null : $availResult->error;

        if ($availResult->ok) {
            foreach ($mappings as $i => $mapping) {
                $restrictions = $i === 0
                    ? $built['restrictions']
                    : relay_build_availability_entries(
                        $mapping['provider_property_id'],
                        $mapping['provider_room_type_id'],
                        $mapping['provider_rate_plan_id'],
                        $segments,
                        $minNights,
                        $maxNights,
                        500,
                        $includeSoftBlocks,
                        $minNightsOverrides,
                        $closedToArrivalDates,
                        $closedToDepartureDates
                    )['restrictions'];

                $correctorMultiplier = 1.0 + ((float)($mapping['price_corrector_pct'] ?? 0) / 100.0);

                // Merge the real CM price into each restriction entry - §1
                // wants rate + restrictions together in one call, not split
                // in two. Each mapping applies its OWN corrector here.
                foreach ($restrictions as &$entry) {
                    if (isset($prices[$entry['date']])) {
                        $entry['rate'] = (int)round((float)$prices[$entry['date']] * $correctorMultiplier * 100);
                    }
                }
                unset($entry);
                // Only push dates CM actually has a price for - a restriction
                // entry with no real rate isn't what §1 is asking for.
                $restrictionEntries = array_values(array_filter($restrictions, static fn($e) => isset($e['rate'])));

                if (empty($restrictionEntries)) {
                    $allOk = false;
                    $lastError = 'no_price_data_in_window';
                    break;
                }

                if (!relay_rate_limit_ok('channex', 20)) {
                    $allOk = false;
                    $lastError = 'rate_limited_between_calls';
                    break;
                }

                relay_rate_limit_record_call('channex');
                $restrResult = $adapter->pushBatch($restrictionEntries);

                if (!$restrResult->ok) {
                    $allOk = false;
                    $lastError = $restrResult->error;
                    break;
                }
            }
        }

        // Custom ceniki price push (2026-12-08) - full_sync's own price loop
        // above only ever touched regular unit_mappings, never the ones in
        // custom_rate_plan_mappings, so a dedicated cenik's price stayed
        // frozen at its creation-time placeholder forever unless a plain
        // 'price' command happened to fire too (see that handler's own
        // identical block, added 2026-12-06/08) - full_sync needs the same
        // logic, not just its min_stay catch-up below.
        if ($allOk && !empty($prices)) {
            $customForUnit = array_filter(
                relay_custom_rate_plan_mappings_by_channex_id($installation['id']),
                fn ($m) => $m['cm_unit_id'] === (string)$command['unit']
            );
            foreach ($customForUnit as $custom) {
                if (!relay_rate_limit_ok('channex', 20)) {
                    $allOk = false;
                    $lastError = 'rate_limited_between_mappings';
                    break;
                }

                $parentMapping = null;
                foreach ($mappings as $m) {
                    if ($m['channel_label'] === $custom['channel_label']) {
                        $parentMapping = $m;
                        break;
                    }
                }
                $correctorMultiplier = 1.0 + ((float)($parentMapping['price_corrector_pct'] ?? 0) / 100.0);
                $requestKey = $custom['cm_unit_id'] . ':' . $custom['channel_label'] . ':' . $custom['provider_rate_plan_code'];
                $adjustmentPct = (float)($customRequestsByKey[$requestKey]['price_adjustment_pct'] ?? 0);
                $adjustmentMultiplier = 1.0 + ($adjustmentPct / 100.0);

                $customEntries = [];
                foreach ($prices as $date => $price) {
                    $customEntries[] = [
                        'property_id' => ($parentMapping ?? $first)['provider_property_id'],
                        'rate_plan_id' => $custom['channex_rate_plan_id'],
                        'date' => $date,
                        'rate' => (int)round((float)$price * $adjustmentMultiplier * $correctorMultiplier * 100),
                    ];
                }

                relay_rate_limit_record_call('channex');
                $customResult = $adapter->pushBatch($customEntries);

                if (!$customResult->ok) {
                    $allOk = false;
                    $lastError = $customResult->error;
                    break;
                }
            }
        }

        // Same derived/shadow rate plan catch-up as the availability/min_stay
        // block above - full_sync must not leave Channex-auto-created rate
        // plans on min_stay=1 just because they're not in unit_mappings.
        if ($allOk) {
            $knownIds = array_column($mappings, 'provider_rate_plan_id');
            $allIdsResult = $adapter->listRatePlanIds($first['provider_room_type_id']);
            if ($allIdsResult->ok) {
                $extraIds = array_diff($allIdsResult->data['ids'] ?? [], $knownIds);
                foreach ($extraIds as $extraId) {
                    if (!relay_rate_limit_ok('channex', 20)) {
                        $allOk = false;
                        $lastError = 'rate_limited_between_calls';
                        break;
                    }
                    $extraMinNights = $minNights;
                    $extraMinNightsOverrides = $minNightsOverrides;
                    $custom = $customMappings[$extraId] ?? null;
                    if ($custom !== null && $custom['cm_unit_id'] === (string)$command['unit']) {
                        foreach ($customOverrides as $ov) {
                            if (($ov['channel'] ?? '') === $custom['channel_label'] && (string)($ov['provider_rate_plan_code'] ?? '') === $custom['provider_rate_plan_code']) {
                                $extraMinNights = (int)$ov['min_stay'];
                                $extraMinNightsOverrides = [];
                                break;
                            }
                        }
                    }
                    $extraBuilt = relay_build_availability_entries(
                        $first['provider_property_id'],
                        $first['provider_room_type_id'],
                        $extraId,
                        $segments,
                        $extraMinNights,
                        $maxNights,
                        500,
                        $includeSoftBlocks,
                        $extraMinNightsOverrides,
                        $closedToArrivalDates,
                        $closedToDepartureDates
                    );
                    relay_rate_limit_record_call('channex');
                    $extraResult = $adapter->pushBatch($extraBuilt['restrictions']);
                    if (!$extraResult->ok) {
                        $allOk = false;
                        $lastError = $extraResult->error;
                        break;
                    }
                }
            }
        }

        if ($allOk) {
            markSent($queue, [$command['id']]);
            $pushed++;
            echo "OK  installation={$installation['installation_uuid']} unit={$command['unit']} reason=full_sync availability_days=" . count($built['availability']) . " mappings=" . count($mappings) . "\n";
        } else {
            markFailed($queue, [$command['id']], (string)$lastError);
            echo "FAIL installation={$installation['installation_uuid']} unit={$command['unit']} reason=full_sync error=$lastError\n";
        }
    }

    // --- direct_booking_new / direct_booking_cancel: registers a direct
    // (website/admin) reservation as a real Channex booking via the
    // Booking CRS API, under the unit's "direct" (channel_label='direct')
    // rate plan specifically - never the OTA-corrector plans, those
    // already have their own bookings pushed by Channex itself. Without
    // this, Channex's own analytics/booking list never showed direct
    // reservations at all, only an availability closure (2026-11-16). ---
    $pendingDirectBookings = $queue->query('SELECT * FROM commands WHERE status = "pending" AND reason IN ("direct_booking_new", "direct_booking_cancel") ORDER BY created_at ASC')
        ->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pendingDirectBookings as $command) {
        if (!relay_rate_limit_ok('channex', 20)) {
            $skippedRateLimit++;
            continue;
        }

        $mappings = relay_lookup_unit_mappings($installation['id'], (string)$command['unit']);
        $directMapping = null;
        foreach ($mappings as $m) {
            if (($m['channel_label'] ?? '') === 'direct') {
                $directMapping = $m;
                break;
            }
        }
        if ($directMapping === null) {
            $skippedNoMapping++;
            continue;
        }

        $payload = json_decode((string)$command['payload'], true) ?? [];
        $reservationCode = (string)($payload['reservation_id'] ?? '');
        if ($reservationCode === '') {
            markFailed($queue, [$command['id']], 'missing_reservation_id');
            continue;
        }

        $pricePerNight = is_array($payload['nights_prices'] ?? null) ? $payload['nights_prices'] : [];
        $guest = is_array($payload['guest'] ?? null) ? $payload['guest'] : [];
        $occupancy = is_array($payload['occupancy'] ?? null) ? $payload['occupancy'] : ['adults' => 2, 'children' => 0, 'infants' => 0];

        $bookingPayload = [
            'property_id' => $directMapping['provider_property_id'],
            'ota_reservation_code' => $reservationCode,
            'ota_name' => 'Offline',
            'arrival_date' => (string)($payload['arrival_date'] ?? ''),
            'departure_date' => (string)($payload['departure_date'] ?? ''),
            'currency' => (string)($payload['currency'] ?? 'EUR'),
            'customer' => [
                'name' => (string)($guest['name'] ?? ''),
                'surname' => (string)($guest['surname'] ?? ''),
                'mail' => (string)($guest['email'] ?? ''),
                'phone' => (string)($guest['phone'] ?? ''),
            ],
            'rooms' => [[
                'room_type_id' => $directMapping['provider_room_type_id'],
                'rate_plan_id' => $directMapping['provider_rate_plan_id'],
                'days' => $pricePerNight,
                'occupancy' => $occupancy,
                'guests' => [['name' => (string)($guest['name'] ?? ''), 'surname' => (string)($guest['surname'] ?? '')]],
            ]],
        ];

        relay_rate_limit_record_call('channex');

        if ($command['reason'] === 'direct_booking_new') {
            $result = $adapter->createBooking($bookingPayload);
        } else {
            $lookup = $adapter->findBookingByReservationCode($directMapping['provider_property_id'], $reservationCode);
            $channexBookingId = $lookup->ok ? ($lookup->data['data'][0]['id'] ?? null) : null;
            if ($channexBookingId === null) {
                // Nothing to cancel on Channex's side (never pushed, or
                // the async create hadn't landed yet) - not a failure,
                // just nothing to do.
                markSent($queue, [$command['id']]);
                $pushed++;
                echo "OK  installation={$installation['installation_uuid']} unit={$command['unit']} reason=direct_booking_cancel code=$reservationCode (not_found_on_channex)\n";
                continue;
            }
            $result = $adapter->cancelBooking((string)$channexBookingId, $bookingPayload);
        }

        if ($result->ok) {
            markSent($queue, [$command['id']]);
            $pushed++;
            echo "OK  installation={$installation['installation_uuid']} unit={$command['unit']} reason={$command['reason']} code=$reservationCode\n";
        } else {
            markFailed($queue, [$command['id']], (string)$result->error);
            echo "FAIL installation={$installation['installation_uuid']} unit={$command['unit']} reason={$command['reason']} error={$result->error}\n";
        }
    }
}

echo "\nDone. pushed=$pushed skipped_rate_limit=$skippedRateLimit skipped_no_mapping=$skippedNoMapping\n";
