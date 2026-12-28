<?php
/**
 * CM Relay
 * File: src/lib/outbox_full_sync.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Processing logic for a single pending 'full_sync' command - extracted
 * 2026-11-30 from bin/outbox_worker.php's inline loop so the exact same
 * code can run from two places: the regular cron (outbox_worker.php,
 * unchanged behavior) AND api/v1/commands.php's new best-effort immediate
 * attempt for a brand-new connection (see that file's own doc comment -
 * the gap between "approved" and the first real price reaching a channel
 * is otherwise a full cron cycle, during which only the placeholder/
 * fallback starting rate is visible).
 *
 * Channex PMS Certification Tests §1/§8: the full 500-day picture (rates +
 * restrictions + availability) pushed in exactly 2 API calls per mapping,
 * when a mapping first goes live - NOT a timer (that would violate §13).
 */

declare(strict_types=1);

/**
 * @return array{ok:bool, error?:string}
 */
function relay_process_full_sync_command(ChannexAdapter $adapter, string $installationId, array $command): array
{
    $mappings = relay_lookup_unit_mappings($installationId, (string)$command['unit']);
    if (empty($mappings)) {
        return ['ok' => false, 'error' => 'no_mapping'];
    }

    $payload = json_decode((string)$command['payload'], true) ?? [];
    $prices = is_array($payload['prices'] ?? null) ? $payload['prices'] : [];
    $segments = is_array($payload['occupancy_merged'] ?? null) ? $payload['occupancy_merged'] : [];
    $minNights = (int)($payload['min_nights'] ?? 1);
    $maxNights = isset($payload['max_nights']) ? (int)$payload['max_nights'] : null;
    $includeSoftBlocks = !array_key_exists('include_blocked_days', $payload) || (bool)$payload['include_blocked_days'];
    // 2026-12-28: full_sync used to omit these (unlike the regular availability/
    // min_stay drain path), so CM PRO always had to follow up with an extra
    // min_stay command right after every full_sync to patch in what this call
    // should have pushed the first time. Passing them here removes the need
    // for that patch command.
    $minNightsOverrides = is_array($payload['min_nights_overrides'] ?? null) ? $payload['min_nights_overrides'] : [];
    $closedToArrivalDates = is_array($payload['closed_to_arrival_dates'] ?? null) ? $payload['closed_to_arrival_dates'] : [];
    $closedToDepartureDates = is_array($payload['closed_to_departure_dates'] ?? null) ? $payload['closed_to_departure_dates'] : [];

    // Availability (room_type_id-keyed) is shared across every mapping for
    // this unit - built/pushed once, from the first mapping. Each mapping
    // still gets its own combined rate+restrictions push below, since §1
    // wants rate_plan_id-scoped rate+restrictions together and each
    // channel's rate plan needs its own corrector-adjusted price.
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

    if (!relay_rate_limit_ok('channex', 20)) {
        return ['ok' => false, 'error' => 'rate_limited'];
    }
    relay_rate_limit_record_call('channex');
    $availResult = $adapter->pushAvailabilityBatch($built['availability']);

    if (!$availResult->ok) {
        return ['ok' => false, 'error' => $availResult->error];
    }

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

        // Merge the real CM price into each restriction entry - §1 wants
        // rate + restrictions together in one call, not split in two. Each
        // mapping applies its OWN corrector here.
        foreach ($restrictions as &$entry) {
            if (isset($prices[$entry['date']])) {
                $entry['rate'] = (int)round((float)$prices[$entry['date']] * $correctorMultiplier * 100);
            }
        }
        unset($entry);
        // Only push dates CM actually has a price for - a restriction entry
        // with no real rate isn't what §1 is asking for.
        $restrictionEntries = array_values(array_filter($restrictions, static fn($e) => isset($e['rate'])));

        if (empty($restrictionEntries)) {
            return ['ok' => false, 'error' => 'no_price_data_in_window'];
        }

        if (!relay_rate_limit_ok('channex', 20)) {
            return ['ok' => false, 'error' => 'rate_limited_between_calls'];
        }
        relay_rate_limit_record_call('channex');
        $restrResult = $adapter->pushBatch($restrictionEntries);

        if (!$restrResult->ok) {
            return ['ok' => false, 'error' => $restrResult->error];
        }
    }

    return ['ok' => true];
}
