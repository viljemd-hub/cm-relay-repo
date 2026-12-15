<?php
/**
 * CM Relay — Channex provider adapter (Faza D)
 * File: src/providers/ChannexAdapter.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * First real CmConnectivityProviderAdapter implementation, built and verified
 * against the free Channex staging/sandbox environment (https://staging.channex.io),
 * demo property "Apartma Matevž Demo" (2026-09-16).
 *
 * 2026-10-13: PMS certification passed, subscribed to the paid Whitelabel
 * plan, switched to the real production API (https://app.channex.io) -
 * staging is no longer the live target, see secrets/channex_production.json.
 *
 * Verified live against the sandbox:
 *   - GET  /api/v1/properties, /api/v1/room_types, /api/v1/rate_plans
 *   - GET/POST /api/v1/restrictions (rate + min_stay_arrival/through, keyed by rate_plan_id)
 *   - GET/POST /api/v1/availability (availability, keyed by room_type_id - see below)
 *
 * NOT yet verified against a live channel/OTA connection (sandbox has none configured):
 *   requestFullSync(), normalizeIncomingEvent(), connectionStatus(). Implemented from
 *   documented shape only - treat as unverified until exercised against a real channel.
 *
 * Two real Channex quirks worth remembering:
 *  - availability sent in a push is silently clamped down to the room type's
 *    count_of_rooms - never assume the value you sent is the value that stuck;
 *    a caller that needs certainty must re-GET after pushing.
 *  - availability is NOT part of /restrictions and is NOT keyed by rate_plan_id,
 *    despite /restrictions accepting an `availability` field without complaint -
 *    it silently no-ops there instead of erroring. Confirmed by Channex support
 *    (Andrew, 2026-09-17) after a push-then-revert bug looked like a platform
 *    flake for a while: the correct endpoint is /api/v1/availability, keyed by
 *    room_type_id. Use pushAvailability()/pushAvailabilityBatch() below, never
 *    the `availability` key inside pushRestrictions()/pushBatch().
 *
 * Google Vacation Rentals eligibility (confirmed 2026-11-20 via Channex docs
 * + Google's own Hotel Center help page, NOT yet implemented here): activating
 * the Google channel needs >=8 property photos (addPhoto() below already
 * handles this part, proven live) PLUS phone, website URL, latitude/
 * longitude, timezone, a hotel policy, a cancellation policy, and >=1
 * facility on the property. public/signup.php collects these fields
 * (property.google.*) but they are deliberately NOT wired into any create
 * call here - the real Channex API shape for creating a hotel_policy/
 * cancellation_policy/facility object was never verified against the live
 * API (only the requirement's existence was confirmed via docs/search).
 * Before writing createHotelPolicy()/createCancellationPolicy()/
 * createFacility() methods, verify the actual request/response shape
 * empirically against the real production key first, same as every other
 * quirk documented in this block - don't assume a shape from docs alone.
 */

declare(strict_types=1);

require_once __DIR__ . '/CmConnectivityProviderAdapter.php';
require_once __DIR__ . '/ProviderResult.php';
require_once __DIR__ . '/ProviderStatus.php';
require_once __DIR__ . '/../db/registry.php';

final class ChannexAdapter implements CmConnectivityProviderAdapter
{
    private const PRODUCTION_BASE_URL = 'https://app.channex.io/api/v1';

    private readonly string $baseUrl;

    /**
     * $baseUrl was a hardcoded constant until 2026-12-15 - a real bug found
     * building the staging environment: every call silently went to
     * production (app.channex.io) regardless of which API key was
     * configured, so a staging instance's channex_production.json holding a
     * staging.channex.io key just got "Unauthorized" from production
     * instead of ever reaching staging at all. Now reads
     * RELAY_CHANNEX_BASE_URL from the environment (set per-vhost, same
     * SetEnv convention already used for RELAY_PRIVATE_ROOT) and falls back
     * to production so every existing deployment keeps working unchanged.
     */
    public function __construct(private readonly string $apiKey)
    {
        $this->baseUrl = rtrim((string)(getenv('RELAY_CHANNEX_BASE_URL') ?: self::PRODUCTION_BASE_URL), '/');
    }

    /**
     * Back-compat: attaches an already-existing Channex property if
     * provider_property_id is given, otherwise creates a new one. New
     * callers provisioning a fresh property should call createProperty()
     * directly - this wrapper exists only because the original stub shape
     * (attach-only) may still have callers expecting it.
     */
    public function createOrAttachProperty(array $property): ProviderResult
    {
        if (!empty($property['provider_property_id'])) {
            $result = $this->request('GET', '/properties/' . urlencode($property['provider_property_id']));
            if (!$result->ok) {
                return $result;
            }

            return new ProviderResult(true, null, ['property_id' => $result->data['data']['id'] ?? null]);
        }

        return $this->createProperty($property);
    }

    /**
     * Creates a brand-new Channex property. $property: title, currency,
     * country, city, property_type (defaults to 'apartment', matching the
     * shape already proven live in bin/create_production_property.php).
     * Replaces that one-off script's hardcoded logic as a reusable method -
     * see provisionProperty() for the full property+units orchestration.
     */
    public function createProperty(array $property): ProviderResult
    {
        foreach (['title', 'currency', 'country', 'city'] as $required) {
            if (empty($property[$required])) {
                return new ProviderResult(false, "$required required");
            }
        }

        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $result = $this->request('POST', '/properties', ['property' => [
            'title' => $property['title'],
            'currency' => $property['currency'],
            'country' => $property['country'],
            'city' => $property['city'],
            'property_type' => $property['property_type'] ?? 'apartment',
        ]]);
        relay_rate_limit_record_call('channex');

        if (!$result->ok) {
            return $result;
        }

        return new ProviderResult(true, null, ['property_id' => $result->data['data']['id'] ?? null]);
    }

    /**
     * Creates one room_type + its primary rate_plan on an existing property.
     * $unit: title, count_of_rooms (default 1), occ_adults (default 2),
     * occ_children (default 0), occ_infants (default 0), rate_plan_title
     * (default 'Standard rate'), currency (required - should match the
     * property's own currency), rate (required, MAJOR units e.g. 80.00 for
     * 80 EUR - converted to Channex's minor-unit/cents convention here,
     * same *100 convention already used in outbox_worker.php's price push).
     */
    public function createRoomTypeWithRatePlan(string $propertyId, array $unit): ProviderResult
    {
        foreach (['title', 'currency', 'rate'] as $required) {
            if (empty($unit[$required]) && $unit[$required] !== 0) {
                return new ProviderResult(false, "$required required");
            }
        }

        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $roomType = $this->request('POST', '/room_types', ['room_type' => [
            'property_id' => $propertyId,
            'title' => $unit['title'],
            'count_of_rooms' => (int)($unit['count_of_rooms'] ?? 1),
            'occ_adults' => (int)($unit['occ_adults'] ?? 2),
            'occ_children' => (int)($unit['occ_children'] ?? 0),
            'occ_infants' => (int)($unit['occ_infants'] ?? 0),
        ]]);
        relay_rate_limit_record_call('channex');

        if (!$roomType->ok) {
            return $roomType;
        }
        $roomTypeId = $roomType->data['data']['id'] ?? null;

        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached after room_type create', [
                'room_type_id' => $roomTypeId,
            ]);
        }
        $ratePlan = $this->request('POST', '/rate_plans', ['rate_plan' => [
            'property_id' => $propertyId,
            'room_type_id' => $roomTypeId,
            'title' => $unit['rate_plan_title'] ?? 'Standard rate',
            'currency' => $unit['currency'],
            'options' => [[
                'occupancy' => (int)($unit['occ_adults'] ?? 2),
                'is_primary' => true,
                'rate' => (int)round((float)$unit['rate'] * 100),
            ]],
        ]]);
        relay_rate_limit_record_call('channex');

        if (!$ratePlan->ok) {
            return new ProviderResult(false, $ratePlan->error, ['room_type_id' => $roomTypeId]);
        }

        return new ProviderResult(true, null, [
            'cm_unit_id' => $unit['cm_unit_id'] ?? null,
            'room_type_id' => $roomTypeId,
            'rate_plan_id' => $ratePlan->data['data']['id'] ?? null,
        ]);
    }

    /**
     * Creates a new, STANDALONE rate plan on an EXISTING room_type (unlike
     * createRoomTypeWithRatePlan() above, which creates both together for a
     * brand-new unit). Built 2026-12-03 for "custom ceniki" (channel-derived
     * rate types like Booking's Non-refundable/Weekly/Monthly, see
     * incident_2026_12_02_relay_min_stay_and_wal_outage) - each one that
     * needs its OWN min_stay needs its OWN Channex rate_plan_id, since
     * Channex's known_mappings all collapse multiple provider codes onto
     * ONE shared target by default (confirmed live 2026-12-02 for A1: 5
     * Booking-derived codes all auto-mapped to the same existing rate plan -
     * pushing a restriction there would apply to all 5 identically, which
     * defeats the point of a per-type override).
     */
    public function createRatePlan(string $propertyId, string $roomTypeId, string $title, string $currency, int $occupancy, int $rateCents, int $minStay = 1): ProviderResult
    {
        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $result = $this->request('POST', '/rate_plans', ['rate_plan' => [
            'property_id' => $propertyId,
            'room_type_id' => $roomTypeId,
            'title' => $title,
            'currency' => $currency,
            // min_stay_arrival/through: the per-weekday DEFAULT pattern Channex
            // falls back to for any date that never got an explicit per-date
            // /restrictions push (see outbox_worker.php) - confirmed 2026-12-06
            // this was silently left at Channex's own built-in default (1) for
            // every custom cenik created before this fix, a latent gap even
            // though the real per-date pushes were correct.
            'min_stay_arrival' => array_fill(0, 7, $minStay),
            'min_stay_through' => array_fill(0, 7, $minStay),
            'options' => [[
                'occupancy' => $occupancy,
                'is_primary' => true,
                'rate' => $rateCents,
            ]],
        ]]);
        relay_rate_limit_record_call('channex');

        if (!$result->ok) {
            return $result;
        }

        return new ProviderResult(true, null, ['rate_plan_id' => $result->data['data']['id'] ?? null]);
    }

    /**
     * Links a Channex rate_plan_id to a channel's OWN rate plan code (e.g.
     * Booking.com's numeric "Rate ID" shown on its extranet) by adding one
     * entry to that channel connection's `rate_plans` array. GET-then-PUT,
     * because PUT /channels/{id} replaces the WHOLE object - see
     * channex_channel_rate_plan_put_gotcha memory: every existing entry
     * MUST be resent with `settings:{}` intact or Channex silently wipes
     * the ones you don't explicitly include. $roomTypeCode is the channel's
     * own room/unit code (Channex calls it room_type_code in known_mappings,
     * e.g. Booking's numeric room id) - required alongside the rate code for
     * Channex to accept the entry.
     */
    public function mapChannelRatePlan(string $channelId, string $ratePlanId, string $providerRateCode, string $providerRoomTypeCode, int $occupancy, bool $primaryOcc = false, string $pricingType = 'RLO', bool $replaceExistingCode = false): ProviderResult
    {
        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $current = $this->request('GET', '/channels/' . urlencode($channelId));
        relay_rate_limit_record_call('channex');
        if (!$current->ok) {
            return $current;
        }

        $attrs = $current->data['data']['attributes'] ?? [];
        $ratePlans = is_array($attrs['rate_plans'] ?? null) ? $attrs['rate_plans'] : [];

        foreach ($ratePlans as $existing) {
            if (($existing['rate_plan_id'] ?? '') === $ratePlanId) {
                return new ProviderResult(true, null, ['already_mapped' => true]); // idempotent - nothing to add
            }
        }

        // $replaceExistingCode (2026-12-08): splitting a channel off a
        // shared rate plan onto its own dedicated one means this exact
        // rate_plan_code can only ever point at ONE rate_plan_id at a time
        // on the channel - leaving the old entry in place alongside the new
        // one would make Channex/the OTA see two conflicting mappings for
        // the same code. Only the provision_channel_rate_plan.php "split
        // off this channel" flow asks for this; ordinary additional-code
        // custom rate plans (provision_custom_rate_plan.php) keep appending
        // as before (default false).
        if ($replaceExistingCode) {
            $ratePlans = array_values(array_filter($ratePlans, static function (array $existing) use ($providerRateCode): bool {
                return (string)($existing['settings']['rate_plan_code'] ?? '') !== (string)$providerRateCode;
            }));
        }

        $ratePlans[] = [
            'rate_plan_id' => $ratePlanId,
            'settings' => [
                'readonly' => false,
                // 'pricing_type' + 'occupancy' confirmed required 2026-12-06 -
                // without them, Booking.com accepted price pushes for the
                // mapped rate plan but silently never applied restriction
                // (min_stay) pushes, even though Channex itself held the
                // correct value for days. Found by diffing this mapping's
                // settings against the working Standard rate's own mapping
                // (which Channex/Booking created with both fields present).
                'pricing_type' => $pricingType,
                'occupancy' => $occupancy,
                'rate_plan_code' => (int)$providerRateCode,
                'room_type_code' => (int)$providerRoomTypeCode,
                'primary_occ' => $primaryOcc,
            ],
        ];

        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached before PUT, try again shortly');
        }
        $result = $this->request('PUT', '/channels/' . urlencode($channelId), [
            'channel' => [
                'settings' => $attrs['settings'] ?? [],
                'rate_plans' => $ratePlans,
            ],
        ]);
        relay_rate_limit_record_call('channex');

        return $result;
    }

    /**
     * Switches a Google Hotel Ads (GoogleHotelARI) channel from Channex's
     * own built-in booking engine to "Free Booking Links" mode - Google
     * calls $bookingLinkUrlTemplate with the real dates filled in and sends
     * the shopper there directly, instead of completing the booking inside
     * Channex/Google. $bookingLinkUrlTemplate must use Channex's own
     * parenthesised placeholder tokens (confirmed against Channex's docs,
     * 2026-12-13), e.g.:
     *   https://yoursite.example/offer.php?unit=A1&from=(CHECKIN_DATE)&to=(CHECKOUT_DATE)
     * Supported tokens: (CHECKIN_DATE), (CHECKOUT_DATE) [ISO YYYY-MM-DD],
     * (CHECKIN_DAY)/(CHECKIN_MONTH)/(CHECKIN_YEAR) (add _WL suffix for
     * zero-padding), (LENGTH) [nights], (ADULTS), (CURRENCY).
     *
     * CRITICAL gotcha, found the hard way (2026-12-13): `PUT /channels/{id}`
     * REPLACES `settings` wholesale, same as mapChannelRatePlan()'s
     * `rate_plans` gotcha above but for the whole settings object this
     * time - a naive PUT with only the two fields you care about silently
     * wiped every other real setting (email, bedrooms_count, beds_count,
     * account_type, ...) on a live property the first time this was tried.
     * This method GETs the full current settings first and merges your two
     * new keys in, not the other way round.
     *
     * SECOND gotcha: echoing Channex's own GET response straight back
     * verbatim in the PUT body causes a bare HTTP 500 (not a validation
     * error) - at least `derived_option` and `mappingSettings` (note the
     * unusual camelCase, unlike every other snake_case field here) are
     * server-computed/read-only and must be stripped before resending.
     * This method does that stripping; if Channex adds more such fields
     * later and this starts 500-ing again, that's the first thing to check.
     */
    public function setGoogleBookingLink(string $channelId, string $bookingLinkUrlTemplate): ProviderResult
    {
        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $current = $this->request('GET', '/channels/' . urlencode($channelId));
        relay_rate_limit_record_call('channex');
        if (!$current->ok) {
            return $current;
        }

        $attrs = $current->data['data']['attributes'] ?? [];
        $settings = is_array($attrs['settings'] ?? null) ? $attrs['settings'] : [];
        // Server-computed/read-only fields that 500 if echoed back as-is.
        unset($settings['derived_option'], $settings['mappingSettings']);

        $settings['use_built_in_ibe'] = false;
        $settings['booking_link'] = $bookingLinkUrlTemplate;

        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached before PUT, try again shortly');
        }
        $result = $this->request('PUT', '/channels/' . urlencode($channelId), [
            'channel' => [
                'settings' => $settings,
                'rate_plans' => $attrs['rate_plans'] ?? [],
            ],
        ]);
        relay_rate_limit_record_call('channex');

        return $result;
    }

    /**
     * Deletes one rate_plan on Channex. Returns ok even if Channex reports
     * it already gone (404) - a deprovision that partially succeeded earlier
     * (e.g. rate_plan deleted, room_type delete then failed/rate-limited)
     * must be safely re-runnable without erroring on the already-done half.
     */
    public function deleteRatePlan(string $ratePlanId): ProviderResult
    {
        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $result = $this->request('DELETE', '/rate_plans/' . urlencode($ratePlanId));
        relay_rate_limit_record_call('channex');

        if (!$result->ok && (int)($result->data['http_code'] ?? 0) !== 404) {
            return $result;
        }

        return new ProviderResult(true);
    }

    /**
     * Deletes one room_type on Channex. Same 404-is-fine tolerance as
     * deleteRatePlan() above. Must be called AFTER its rate_plan is deleted -
     * Channex rejects deleting a room_type that still has rate plans attached.
     */
    public function deleteRoomType(string $roomTypeId): ProviderResult
    {
        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $result = $this->request('DELETE', '/room_types/' . urlencode($roomTypeId));
        relay_rate_limit_record_call('channex');

        if (!$result->ok && (int)($result->data['http_code'] ?? 0) !== 404) {
            return $result;
        }

        return new ProviderResult(true);
    }

    /**
     * Deletes a Channex property outright. Same 404-is-fine tolerance as
     * deleteRatePlan()/deleteRoomType() - a retry after a partial earlier
     * failure must not error on a property that's already gone. Property
     * must have no remaining room_types (the caller, api/v1/properties/
     * deprovision.php, only calls this once a unit removal brings a
     * property down to zero units) - owner correction 2026-11-18: an empty
     * property left behind is NOT harmless, it can still carry real
     * financial liability on the Channex account even with zero units, so
     * removal must cascade all the way, not stop at "empty but present."
     */
    public function deleteProperty(string $propertyId): ProviderResult
    {
        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $result = $this->request('DELETE', '/properties/' . urlencode($propertyId));
        relay_rate_limit_record_call('channex');

        if (!$result->ok && (int)($result->data['http_code'] ?? 0) !== 404) {
            return $result;
        }

        return new ProviderResult(true);
    }

    /**
     * Removes one unit's Channex footprint entirely - the "undo" counterpart
     * to createRoomTypeWithRatePlan(). Deletes the rate_plan first, then the
     * room_type (Channex rejects a room_type delete while a rate_plan still
     * references it). Does NOT touch the property itself - whether the
     * property should also be deleted (i.e. this was its last unit) is
     * registry-level knowledge (how many unit_mappings remain) that this
     * provider-only class has no access to; see deprovision.php for the
     * cascade-to-deleteProperty() decision.
     */
    public function deprovisionUnit(string $roomTypeId, string $ratePlanId): ProviderResult
    {
        $rateResult = $this->deleteRatePlan($ratePlanId);
        if (!$rateResult->ok) {
            return $rateResult;
        }

        $roomResult = $this->deleteRoomType($roomTypeId);
        if (!$roomResult->ok) {
            return $roomResult;
        }

        return new ProviderResult(true);
    }

    /**
     * Full onboarding orchestration: one new property + one room_type/rate_plan
     * per unit. Channex has no multi-object transaction, so a failure partway
     * through (e.g. unit 3 of 5) must not lose track of the units that DID
     * get created - each success is audit-logged as it happens so a retry/
     * cleanup pass has something to find, and the partial result (property_id
     * plus whichever units succeeded) is still returned rather than discarded.
     */
    public function provisionProperty(array $property, array $units): ProviderResult
    {
        $propertyResult = $this->createProperty($property);
        if (!$propertyResult->ok) {
            return $propertyResult;
        }
        $propertyId = $propertyResult->data['property_id'];
        relay_audit('channex.property.create', 'provider_property', $propertyId);

        $createdUnits = [];
        foreach ($units as $unit) {
            $unitResult = $this->createRoomTypeWithRatePlan($propertyId, $unit);
            if (!$unitResult->ok) {
                return new ProviderResult(false, $unitResult->error, [
                    'property_id' => $propertyId,
                    'units' => $createdUnits,
                    'failed_unit' => $unit['cm_unit_id'] ?? $unit['title'] ?? null,
                ]);
            }
            relay_audit('channex.unit.create', 'provider_room_type', $unitResult->data['room_type_id']);
            $createdUnits[] = $unitResult->data;
        }

        return new ProviderResult(true, null, ['property_id' => $propertyId, 'units' => $createdUnits]);
    }

    /**
     * Attaches one photo by URL (Channex's Photos API takes a URL, not a
     * file upload - same shape already proven live in
     * bin/upload_a1_photos.php for the real A1 property, and re-confirmed
     * live 2026-11-18: GET /photos?filter[property_id]=X is the real place
     * to see what's attached - the property's own content.photos field
     * stays empty even after a successful photo add, don't rely on it.
     * Several OTA channels (Google Vacation Rental in particular, per that
     * script's own comment) require a minimum photo count before a listing
     * is eligible - this is surfaced as a UI hint, not enforced here.
     */
    public function addPhoto(string $propertyId, string $roomTypeId, string $url, int $position = 0, ?string $description = null): ProviderResult
    {
        if (!relay_rate_limit_ok('channex', 20)) {
            return new ProviderResult(false, 'channex rate limit reached, try again shortly');
        }
        $result = $this->request('POST', '/photos', ['photo' => array_filter([
            'property_id' => $propertyId,
            'room_type_id' => $roomTypeId,
            'url' => $url,
            'position' => $position,
            'description' => $description,
        ], static fn($v) => $v !== null)]);
        relay_rate_limit_record_call('channex');

        return $result;
    }

    public function mapUnit(array $mapping): ProviderResult
    {
        if (empty($mapping['provider_room_type_id']) || empty($mapping['provider_rate_plan_id'])) {
            return new ProviderResult(false, 'provider_room_type_id and provider_rate_plan_id required');
        }

        $roomType = $this->request('GET', '/room_types/' . urlencode($mapping['provider_room_type_id']));
        if (!$roomType->ok) {
            return $roomType;
        }

        return new ProviderResult(true, null, [
            'cm_unit_id' => $mapping['cm_unit_id'] ?? null,
            'provider_room_type_id' => $mapping['provider_room_type_id'],
            'provider_rate_plan_id' => $mapping['provider_rate_plan_id'],
            'count_of_rooms' => $roomType->data['data']['attributes']['count_of_rooms'] ?? null,
        ]);
    }

    /**
     * Availability lives on a SEPARATE endpoint from rate/restrictions, keyed
     * by room_type_id, not rate_plan_id - confirmed by Channex support
     * (Andrew, 2026-09-17) after availability pushes via /restrictions
     * silently reverted. $payload: property_id, provider_room_type_id, date
     * (or date_from/date_to), availability.
     */
    /**
     * Read-back availability for a room_type over a date range - the GET
     * counterpart of pushAvailability(). Used by the channel-presence
     * confirmation gate (docs/cm_relay/direct_booking_channel_confirmation_gate.md)
     * to verify a just-pushed block is actually visible on Channex's side
     * before letting a direct-booking SMS code go out. Returns raw decoded
     * data: {"data": {"<room_type_id>": {"<date>": <int availability>}}}.
     */
    /** Every channel connection (Booking/Airbnb/Google/...) Channex has for this property - used to resolve a channel_label to its Channex channel id before mapping a rate plan to it. */
    public function listChannels(string $propertyId): ProviderResult
    {
        return $this->request('GET', '/channels?' . http_build_query(['filter' => ['property_id' => $propertyId]]));
    }

    /** Raw room_type attributes (title, count_of_rooms, occupancy, ...) - read-only. */
    public function getRoomType(string $roomTypeId): ProviderResult
    {
        return $this->request('GET', '/room_types/' . urlencode($roomTypeId));
    }

    /** Raw property attributes (title, address, ...) - read-only. */
    public function getProperty(string $propertyId): ProviderResult
    {
        return $this->request('GET', '/properties/' . urlencode($propertyId));
    }

    /**
     * Returns every rate_plan_id Channex currently has for this room_type -
     * including channel-auto-created "derived" ones (is_derived=true, empty
     * derived_option) that exist outside our own unit_mappings because a
     * channel (Booking/Airbnb/Google) created its own shadow plan when the
     * connection was set up. Confirmed live 2026-12-02: A1's room_type had 6
     * rate plans on Channex, but unit_mappings only tracked 3 - restrictions
     * (min_stay etc.) pushed only to the mapped 3 never reached the other 3,
     * which is what the live Booking channel was actually reading from.
     */
    public function listRatePlanIds(string $roomTypeId): ProviderResult
    {
        $qs = http_build_query(['filter' => ['room_type_id' => $roomTypeId]]);
        $result = $this->request('GET', '/rate_plans?' . $qs);
        if (!$result->ok) {
            return $result;
        }
        $ids = array_map(static fn($row) => (string)$row['id'], $result->data['data'] ?? []);
        return new ProviderResult(true, null, ['ids' => $ids]);
    }

    public function getAvailability(string $propertyId, string $roomTypeId, string $dateFrom, string $dateTo): ProviderResult
    {
        $qs = http_build_query([
            'filter' => [
                'property_id' => $propertyId,
                'room_type_id' => $roomTypeId,
                'date' => ['gte' => $dateFrom, 'lte' => $dateTo],
            ],
        ]);
        return $this->request('GET', '/availability?' . $qs);
    }

    public function pushAvailability(array $payload): ProviderResult
    {
        $required = ['property_id', 'provider_room_type_id'];
        foreach ($required as $key) {
            if (empty($payload[$key])) {
                return new ProviderResult(false, "$key required");
            }
        }
        if (empty($payload['date']) && (empty($payload['date_from']) || empty($payload['date_to']))) {
            return new ProviderResult(false, 'date, or date_from+date_to, required');
        }

        $entry = [
            'property_id' => $payload['property_id'],
            'room_type_id' => $payload['provider_room_type_id'],
        ];
        $entry += array_intersect_key($payload, array_flip(['date', 'date_from', 'date_to']));
        $entry['availability'] = $payload['availability'];

        return $this->request('POST', '/availability', ['values' => [$entry]]);
    }

    /**
     * Batched availability push - same room_type_id-keyed endpoint as
     * pushAvailability(), multiple dates in one call.
     */
    public function pushAvailabilityBatch(array $entries): ProviderResult
    {
        if (empty($entries)) {
            return new ProviderResult(false, 'entries required');
        }

        foreach ($entries as $entry) {
            if (empty($entry['property_id']) || empty($entry['room_type_id'])) {
                return new ProviderResult(false, 'each entry needs property_id and room_type_id');
            }
            if (empty($entry['date']) && (empty($entry['date_from']) || empty($entry['date_to']))) {
                return new ProviderResult(false, 'each entry needs date, or date_from+date_to');
            }
        }

        return $this->request('POST', '/availability', ['values' => array_values($entries)]);
    }

    public function pushRates(array $payload): ProviderResult
    {
        return $this->pushValues($payload, ['rate']);
    }

    public function pushRestrictions(array $payload): ProviderResult
    {
        return $this->pushValues($payload, [
            'min_stay_arrival', 'min_stay_through', 'min_stay', 'max_stay',
            'closed_to_arrival', 'closed_to_departure', 'stop_sell',
        ]);
    }

    /**
     * $payload: property_id, rate_plan_id, date (or date_from+date_to), plus the
     * relevant value keys for $allowedKeys. Extra keys are dropped, not forwarded.
     */
    private function pushValues(array $payload, array $allowedKeys): ProviderResult
    {
        $required = ['property_id', 'rate_plan_id'];
        foreach ($required as $key) {
            if (empty($payload[$key])) {
                return new ProviderResult(false, "$key required");
            }
        }
        if (empty($payload['date']) && (empty($payload['date_from']) || empty($payload['date_to']))) {
            return new ProviderResult(false, 'date, or date_from+date_to, required');
        }

        $entry = [
            'property_id' => $payload['property_id'],
            'rate_plan_id' => $payload['rate_plan_id'],
        ];
        $entry += array_intersect_key($payload, array_flip(['date', 'date_from', 'date_to']));
        $entry += array_intersect_key($payload, array_flip($allowedKeys));

        return $this->request('POST', '/restrictions', ['values' => [$entry]]);
    }

    /**
     * Sends multiple date/value entries in a SINGLE API call. Required by
     * Channex certification test #3/#4: "Your integration must batch these
     * into 1 API call. If your current code loops per-date, this is a sign
     * you need to refactor before certifying." $entries is an array of
     * associative arrays, each needing at minimum property_id, rate_plan_id,
     * and date (or date_from/date_to) plus whatever value keys apply.
     */
    public function pushBatch(array $entries): ProviderResult
    {
        if (empty($entries)) {
            return new ProviderResult(false, 'entries required');
        }

        foreach ($entries as $entry) {
            if (empty($entry['property_id']) || empty($entry['rate_plan_id'])) {
                return new ProviderResult(false, 'each entry needs property_id and rate_plan_id');
            }
            if (empty($entry['date']) && (empty($entry['date_from']) || empty($entry['date_to']))) {
                return new ProviderResult(false, 'each entry needs date, or date_from+date_to');
            }
        }

        return $this->request('POST', '/restrictions', ['values' => array_values($entries)]);
    }

    public function requestFullSync(string $propertyId): ProviderResult
    {
        return new ProviderResult(false, 'not yet verified against a live channel - no OTA channel configured in sandbox as of 2026-09-16');
    }

    /**
     * Booking CRS API (requires the "Booking CRS" app installed on the
     * property, confirmed live 2026-11-16) - registers a direct/offline
     * reservation (website or admin-entered, never a channel-origin one -
     * those already exist in Channex via their own webhook/booking_new)
     * as a real Channex booking, so Channex's own analytics/booking list
     * includes it, not just an availability closure. $payload['booking']
     * must match Channex's documented shape: property_id,
     * ota_reservation_code (CM's own reservation id - used later to look
     * the booking back up, since Channex's own internal booking id isn't
     * known until this call returns), ota_name="Offline", arrival_date,
     * departure_date, currency, customer{name,surname,mail,phone,...},
     * rooms[]{room_type_id,rate_plan_id,days:{date:price},occupancy,guests}.
     * Create/update are documented as asynchronous - don't immediately
     * GET the result back, a 404 is expected for a short window.
     */
    public function createBooking(array $payload): ProviderResult
    {
        if (empty($payload['property_id']) || empty($payload['ota_reservation_code']) || empty($payload['rooms'])) {
            return new ProviderResult(false, 'property_id, ota_reservation_code and rooms are required');
        }

        return $this->request('POST', '/bookings', ['booking' => $payload]);
    }

    /**
     * Looks a Booking-CRS-created booking back up by the CM reservation id
     * we set as ota_reservation_code at creation time - needed because
     * Channex only tells us its own internal booking id on creation, and
     * CM's own reservation JSON doesn't persist a round-trip write-back
     * from Relay, so cancellation has to re-resolve it by the code instead.
     */
    public function findBookingByReservationCode(string $propertyId, string $reservationCode): ProviderResult
    {
        return $this->request('GET', '/bookings?' . http_build_query([
            'filter' => [
                'property_id' => $propertyId,
                'ota_reservation_code' => $reservationCode,
            ],
        ]));
    }

    /**
     * Marks a previously Booking-CRS-created direct reservation as
     * cancelled on Channex's side, so its own analytics/booking list
     * reflects the real current state. $bookingId is Channex's own
     * internal booking id (see findBookingByReservationCode()), not CM's.
     */
    public function cancelBooking(string $bookingId, array $payload): ProviderResult
    {
        $payload['status'] = 'cancelled';

        return $this->request('PUT', '/bookings/' . urlencode($bookingId), ['booking' => $payload]);
    }

    /**
     * A webhook's own payload is deliberately NOT trusted as authoritative
     * (Channex's own docs: "consider webhooks as triggers to pull current
     * state" - delivery order isn't guaranteed). For booking_* events, this
     * is the real read: GET /booking_revisions/feed, one page (Channex's
     * own default page size).
     *
     * $propertyId left null by default (2026-12-14, per Channex's own
     * security/rate-limit notice, email from Evan, received ~3 weeks before
     * this change): "If you call the booking revisions feed once per
     * property, make one call without filter[property_id] instead." Passing
     * a property_id here still works (kept for callers who genuinely only
     * ever care about one property) but inbound_worker.php now deliberately
     * calls this WITHOUT a property filter once per run and matches pending
     * events against the single unfiltered page locally, instead of one
     * filtered call per property/event like before.
     */
    public function fetchBookingRevisions(?string $propertyId = null): ProviderResult
    {
        $query = $propertyId !== null ? ['filter' => ['property_id' => $propertyId]] : [];
        $path = '/booking_revisions/feed' . ($query !== [] ? '?' . http_build_query($query) : '');
        return $this->request('GET', $path);
    }

    /**
     * Must be called after successfully processing a revision - Channex
     * emails a warning if a revision sits unacknowledged for ~30 minutes,
     * and won't stop re-delivering it via the feed until acked.
     */
    public function acknowledgeBookingRevision(string $revisionId): ProviderResult
    {
        return $this->request('POST', '/booking_revisions/' . urlencode($revisionId) . '/ack');
    }

    public function normalizeIncomingEvent(array $providerPayload): array
    {
        // Documented shape only, not exercised against a real webhook yet.
        return [
            'type' => $providerPayload['event'] ?? 'unknown',
            'occurred_at' => $providerPayload['timestamp'] ?? null,
            'raw' => $providerPayload,
        ];
    }

    public function connectionStatus(string $propertyId): ProviderStatus
    {
        $result = $this->request('GET', '/properties/' . urlencode($propertyId));
        if (!$result->ok) {
            return new ProviderStatus(false, null, $result->error);
        }

        $isActive = (bool) ($result->data['data']['attributes']['is_active'] ?? false);
        return new ProviderStatus($isActive, gmdate('c'), $isActive ? null : 'property inactive');
    }

    private function request(string $method, string $path, ?array $body = null): ProviderResult
    {
        $ch = curl_init($this->baseUrl . $path);
        $headers = ['user-api-key: ' . $this->apiKey, 'Content-Type: application/json'];

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }

        $raw = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return new ProviderResult(false, "curl error: $curlError");
        }

        $decoded = json_decode($raw, true);
        if ($httpCode >= 400) {
            $errorMsg = $decoded['errors']['title'] ?? $decoded['errors']['code'] ?? "HTTP $httpCode";
            // http_code kept as its own data key (not string-matched out of
            // $errorMsg) so callers like deleteRatePlan()/deleteRoomType() can
            // reliably tell "already gone" (404) apart from a real failure,
            // regardless of whatever wording Channex's own error title uses.
            return new ProviderResult(false, is_array($errorMsg) ? json_encode($errorMsg) : $errorMsg, (is_array($decoded) ? $decoded : []) + ['http_code' => $httpCode]);
        }

        return new ProviderResult(true, null, $decoded ?? []);
    }
}
