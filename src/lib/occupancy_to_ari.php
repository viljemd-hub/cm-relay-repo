<?php
/**
 * CM Relay
 * File: src/lib/occupancy_to_ari.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Converts a CM occupancy_merged.json snapshot (list of start/end/status/
 * lock segments, end-exclusive nights - same convention as cm_regen_merged
 * _for_unit() in the CM repos) into per-date Channex ARI entries.
 */

declare(strict_types=1);

/**
 * By default only 'hard'-locked segments count as unavailable - mirrors
 * CM's own hard-beats-soft precedence rule (see cm_regen_merged_for_unit()
 * GAP-01 fix), so a soft/tentative hold never wrongly blocks a channel sale.
 *
 * $includeSoft (added 2026-10-16, per-unit "API export mode" setting,
 * mirrors the existing ICS "Booked only" vs "Booked + blocked" toggle -
 * see admin/integrations.php): when true, local soft admin-blocks also
 * count as unavailable on the way out to a channel. Intended default for
 * real channel connections (Booking/Airbnb/VRBO etc. need the FULL true
 * picture to avoid double-booking); false is for narrowly testing a new
 * connection without exposing test-only local blocks externally.
 *
 * @param array<int, array<string, mixed>> $segments
 * @return array<string, true> set of blocked dates, keyed 'Y-m-d'
 */
function relay_occupancy_segments_to_blocked_dates(array $segments, bool $includeSoft = true): array
{
    $blocked = [];

    foreach ($segments as $seg) {
        $lock = (string)($seg['lock'] ?? '');
        if ($lock !== 'hard' && !($includeSoft && $lock === 'soft')) {
            continue;
        }
        $start = (string)($seg['start'] ?? '');
        $end = (string)($seg['end'] ?? '');
        if ($start === '' || $end === '') {
            continue;
        }

        try {
            $cursor = new DateTimeImmutable($start);
            $endDate = new DateTimeImmutable($end);
        } catch (Exception $e) {
            continue;
        }

        while ($cursor < $endDate) {
            $blocked[$cursor->format('Y-m-d')] = true;
            $cursor = $cursor->modify('+1 day');
        }
    }

    return $blocked;
}

/**
 * Resolves the applicable min_nights for one specific arrival date, given
 * the unit's own override periods (2026-10-26 - CM PRO per-period min-stay
 * feature: a date range can require a different minimum stay than the
 * unit's own global default, e.g. a high-season or event period). First
 * matching period wins (start inclusive, end exclusive, same convention as
 * CM's own occupancy segments) - falls back to the base min_nights when no
 * period covers this date.
 *
 * @param array<int, array{start: string, end: string, min_nights: int}> $overrides
 */
function relay_resolve_min_nights_for_date(string $date, int $baseMinNights, array $overrides): int
{
    foreach ($overrides as $period) {
        $start = (string)($period['start'] ?? '');
        $end = (string)($period['end'] ?? '');
        if ($start === '' || $end === '') {
            continue;
        }
        if ($date >= $start && $date < $end) {
            return (int)($period['min_nights'] ?? $baseMinNights);
        }
    }
    return $baseMinNights;
}

/**
 * Resolves whether a specific date falls inside one of the unit's
 * "closed to arrival" override periods (2026-11-05, CM PRO - mirrors the
 * min-stay override shape exactly: start inclusive, end exclusive). Unlike
 * min-stay, there's no "base" value to fall back to - a date is either
 * closed to arrival or it isn't, default false.
 *
 * @param array<int, array{start: string, end: string}> $closedToArrivalDates
 */
function relay_is_closed_to_arrival(string $date, array $closedToArrivalDates): bool
{
    foreach ($closedToArrivalDates as $period) {
        $start = (string)($period['start'] ?? '');
        $end = (string)($period['end'] ?? '');
        if ($start === '' || $end === '') {
            continue;
        }
        if ($date >= $start && $date < $end) {
            return true;
        }
    }
    return false;
}

/**
 * Same period-containment check as relay_is_closed_to_arrival(), for the
 * symmetric 'closed_to_departure' restriction (CM PRO v12.47,
 * closed_to_departure_dates in cm_connector_prepare_unit_snapshot()) -
 * identical [{start,end}] shape, just the other Channex ARI flag.
 */
function relay_is_closed_to_departure(string $date, array $closedToDepartureDates): bool
{
    foreach ($closedToDepartureDates as $period) {
        $start = (string)($period['start'] ?? '');
        $end = (string)($period['end'] ?? '');
        if ($start === '' || $end === '') {
            continue;
        }
        if ($date >= $start && $date < $end) {
            return true;
        }
    }
    return false;
}

/**
 * Builds entries for a rolling window starting today, split into the two
 * shapes Channex actually needs (confirmed by Channex support - Andrew,
 * 2026-09-17): availability lives on its own endpoint (/api/v1/availability),
 * keyed by room_type_id, NOT on /restrictions and NOT keyed by rate_plan_id -
 * pushing it the old way silently reverted every "re-open" (availability=1)
 * write while "close" (=0) happened to work, which is what made this look
 * like a flaky bug instead of a wrong endpoint.
 *
 * 500 days matches Channex's own "full sync" window definition (PMS
 * Certification Tests §1) - this isn't a timer-driven full sync (that's
 * explicitly forbidden, §13), it's one event-driven push of the full
 * current picture, which is what their own full-sync spec describes.
 *
 * @param array<int, array<string, mixed>> $occupancySegments
 * @param array<int, array{start: string, end: string, min_nights: int}> $minNightsOverrides
 * @return array{availability: array, restrictions: array}
 */
function relay_build_availability_entries(
    string $propertyId,
    string $roomTypeId,
    string $ratePlanId,
    array $occupancySegments,
    int $minNights,
    ?int $maxNights = null,
    int $windowDays = 500,
    bool $includeSoftBlocks = true,
    array $minNightsOverrides = [],
    array $closedToArrivalDates = [],
    array $closedToDepartureDates = []
): array {
    $blocked = relay_occupancy_segments_to_blocked_dates($occupancySegments, $includeSoftBlocks);

    $availabilityEntries = [];
    $restrictionEntries = [];
    $cursor = new DateTimeImmutable('today');
    for ($i = 0; $i < $windowDays; $i++) {
        $date = $cursor->format('Y-m-d');

        $availabilityEntries[] = [
            'property_id' => $propertyId,
            'room_type_id' => $roomTypeId,
            'date' => $date,
            'availability' => isset($blocked[$date]) ? 0 : 1,
        ];

        $dateMinNights = $minNightsOverrides
            ? relay_resolve_min_nights_for_date($date, $minNights, $minNightsOverrides)
            : $minNights;

        $restriction = [
            'property_id' => $propertyId,
            'rate_plan_id' => $ratePlanId,
            'date' => $date,
            // plain 'min_stay' deliberately omitted - Channex warns
            // "property doesn't support `min_stay`, use `min_stay_through`/
            // `min_stay_arrival`" when it's sent alongside them.
            'min_stay_arrival' => $dateMinNights,
            'min_stay_through' => $dateMinNights,
        ];
        // No CM-side default - omit 'max_stay' entirely rather than
        // inventing a cap when the operator never set one, same "no
        // default" rule as booking.max_nights itself.
        if ($maxNights !== null) {
            $restriction['max_stay'] = $maxNights;
        }
        // "Closed to arrival" (2026-11-05, CM PRO) - standard Channex ARI
        // restriction field, propagates to every connected channel exactly
        // like min_stay/max_stay. Unlike max_stay's "omit = no cap" (a
        // stable absence), this is always sent explicitly true/false -
        // this push is a full current-picture resync (not a diff), and
        // omitting the key on reopen would risk Channex treating a missing
        // field as "leave as-is" rather than "false", silently leaving a
        // previously-closed date stuck closed.
        $restriction['closed_to_arrival'] = relay_is_closed_to_arrival($date, $closedToArrivalDates);
        // Same "always explicit, never omitted" reasoning as closed_to_arrival
        // above - this is a full resync, not a diff.
        $restriction['closed_to_departure'] = relay_is_closed_to_departure($date, $closedToDepartureDates);
        $restrictionEntries[] = $restriction;

        $cursor = $cursor->modify('+1 day');
    }

    return ['availability' => $availabilityEntries, 'restrictions' => $restrictionEntries];
}
