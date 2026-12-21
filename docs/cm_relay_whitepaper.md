# CM Relay - Technical Whitepaper

## What this is

CM Relay is a connectivity hub that lets a small, independent accommodation provider - running its own system, not a SaaS platform - reach real OTA distribution (Booking.com, Airbnb, and others via Channex) without losing ownership of its own calendar, prices, or guest data.

It grew out of a real incident, not an abstract principle: a double booking caused by Booking.com's own error, made worse by their unresponsiveness in actually fixing it. The guests involved - from Malta - were understandably upset at first. But in the course of working through it, offering an alternative stay, it became clear they weren't attached to "some accommodation" - they were attached to that specific place. They ended up cancelling and resolving it themselves, booking a pricier alternative, with far more grace than the situation demanded of them. That's the moment CM Free (and everything built since) actually started: a system that treats a host's own calendar as the one source of truth, so a platform's own sync failure doesn't get to decide who else's trip gets ruined.

CM Relay extends that same principle to OTA connectivity itself: operate under a single vetted, reviewed Channex reseller agreement, and share the real cost of that agreement - fixed platform fee plus a genuinely degressive per-unit rate - across every participant who joins, CM-software user or not. One contract review done once, shared honestly, rather than every small host separately absorbing a channel manager's full minimum fee alone.

Everything described below is real, deployed code - not a roadmap.

## Two separate things: the code, and the hosted connection

CM Relay is AGPLv3, on GitHub, in full - registry, provider adapter, webhook/idempotency handling, everything this document describes. Reading it, running it yourself, forking it, or sending a PR costs nothing and needs nobody's permission. None of that makes you a customer of anything.

The rest of this document - invitations, pricing, the shared Channex reseller agreement - describes one *optional* service built on top of that code: the owner's own vetted, reviewed Channex contract, made available to anyone who'd rather not negotiate and maintain that relationship themselves. You can self-host CM Relay against your own Channex account (or another provider's, via the same adapter interface) and never touch any of that.

So there are three independent ways to be involved, and only the third one is commercial:

1. **Use or improve the code itself** - no relationship with the owner required at all.
2. **Connect your own system through its API** - against your own provider account, fully self-hosted.
3. **Join the shared Channex connection** described below - the paid option, for anyone who'd rather not run their own provider relationship.

## How participation works

There's no public self-serve signup - every property is personally reviewed before it touches a live OTA account, the same discipline Channex itself applied before granting CM Relay reseller access in the first place.

**Already running CM Plus or CM PRO?** You don't need an invite at all - your own installation's admin panel has a built-in "Relay server" section that requests the connection directly, since your installation is already a known, trusted party. The one-time connection fee below is included in the CM Free → Plus upgrade price, not charged again separately - upgrading to Plus and connecting your first property to Booking.com/Airbnb/Google is one combined step, not two.

Everyone else (your own system, not CM software) goes through an invitation-first signup instead. Once invited:

```
POST /api/v1/signup/request
Body: {
  invite_code: "<from your invite link>",
  property: { title, currency, country, city, property_type? },
  units: [ { title, rate, occ_adults?, occ_children? }, ... ],
  photos?: [ { url, position? } ],
  liability: { accepted: true, signer_name, signer_email }
}
```

This only ever queues a submission for human review - it never touches Channex directly. A confirmation link, sent only after approval, is the one and only way a real bearer token gets issued (never returned directly from an API response, so a leaked review-queue entry can't leak a usable credential).

No website or hosting of your own to put photo URLs on? The signup form itself accepts direct file uploads (JPG/PNG/WEBP) - CM Relay hosts them temporarily under an unguessable address purely to hand them to the channel provider, then deletes its own copy once the channel provider has fetched and stored its own, confirmed directly against its own API documentation ("the image is fetched and copied into storage"). Nothing about the connection depends on that temporary address staying reachable afterward.

### Google Hotel Ads (optional, requested at signup)

The signup form has an optional Google Vacation Rentals section - beyond the extra property details Google itself requires (phone, website, location, timezone, a cancellation policy, at least one facility, 8+ photos), it also asks whether you want Google to send shoppers straight to your own booking page instead of completing the booking inside Channex/Google ("Free Booking Links" mode). If requested, an operator sets this up for you with your own booking-page URL template (Channex's own placeholder tokens - checkin/checkout dates, nights, adults, currency - get filled in automatically on each click). Like every other Google field here, this is reviewed and applied by a human, not auto-provisioned from the form submission.

This isn't theoretical - a real CM-connected property has had its own direct rate showing live on Google Hotel Search / google.com/travel, click-through to its own booking page verified working, continuously since late 2026. Two things worth knowing in advance, since they're the actual difference between it working and sitting invisible for no obvious reason: your Google Business Profile's name needs to match your property's name exactly (Google matches listings by name + address + phone, nothing else - a mismatched suffix is the single most common reason an otherwise-correct listing never appears), and if you also sell through Booking.com/Airbnb, make sure Google is shown a genuinely separate direct-price rate plan rather than an OTA-marked-up one - that's the price you actually want advertised. Google's own re-crawl is roughly weekly, so expect days, not minutes, before a fresh listing shows up.

### Pricing

Computed from real unit count, not negotiated case by case - the same table applies to every participant:

| Units | Price/unit/month |
|---|---|
| 1st-3rd | €3.00 |
| 4th-6th | €2.55 |
| 7th-10th | €2.10 |
| 11th+ | €1.65 |

Plus a one-time connection fee: €30 (property + first unit) + €3/additional unit.

Example: a 20-unit property works out to 3×€3.00 + 3×€2.55 + 4×€2.10 + 10×€1.65 = **€41.55/month**, plus a one-time €87 connection fee.

### Multiple properties under one participant

The table above is per property. How a second (and third, ...) property is billed depends on what kind of participant you are - the two real shapes seen so far:

- **Independent PMS vendor, separately-paying clients** (also referred to as the **Business Plan** - e.g. a hotel-PMS vendor whose own hotel customers each pay their own bill): every property gets its own independent degressive tier starting back at the 1st unit, and its own one-time connection fee. Each property is, commercially, a separate relationship - CM Relay just happens to see them through the same API participant.
- **Local aggregator/manager, one commercial relationship** (e.g. a local manager onboarding several neighbouring owners' properties under their own single contract with CM Relay, each owner's unit staying its own Channex property for address/listing accuracy): **Pilot Package** - one one-time connection fee ever (not per property), and the degressive per-unit table continues cumulatively across the whole portfolio as one growing total, rather than restarting at tier 1 for every new property. Available up to **5 properties** under Pilot terms; beyond that, get in touch to agree revised terms as the portfolio grows.

Which mode applies is agreed at signup, not inferred automatically - say which shape describes you when you reach out.

## Authentication

Every endpoint below (except signup) requires:

```
Authorization: Bearer <installation token>
```

One token per installation - no shared/global secret, no cross-tenant access. Revocable and rotatable independently of any other participant.

## Mapping rooms to OTA rate plans

```
POST /api/v1/mappings
Body: {
  cm_property_id, provider: "channex", provider_property_id,
  cm_unit_id, provider_room_type_id, provider_rate_plan_id,
  price_corrector_pct?
}
```

A single room type can have multiple mappings - this is how independently-priced rate plans (e.g. refundable vs. non-refundable) work: two mappings for the same room, each pointing at its own channel rate plan, each with its own `price_corrector_pct`. The underlying stored price is pushed to both, adjusted independently on the way out, never modified at the source.

- `GET /api/v1/mappings` lists current mappings and correctors.
- `DELETE /api/v1/mappings?unit_mapping_id=<id>` removes a stale one, scoped strictly to the authenticated installation.

## Pushing availability, prices, and restrictions

```
POST /api/v1/commands
Body: {
  type, unit: "<cm_unit_id>", reason: "price" | "availability" | "min_stay" | "full_sync",
  idempotency_key, payload
}
```

A background worker drains this queue and pushes to the channel provider, respecting its account-wide rate limit (shared across all participants, not per-installation). Concretely:

- `reason: "price"` - a date→price map, pushed per mapping with its own corrector applied.
- `reason: "availability"` / `"min_stay"` - real occupancy segments plus min/max nights; multiple pending pushes for the same room collapse into one (each payload is already a full fresh snapshot, not a diff, so only the newest matters).
- `reason: "full_sync"` - the first push when a mapping goes live: a full forward window of rates + availability + restrictions in exactly two API calls, matching the channel provider's own certification requirement for a batched sync rather than a slow drip.

Availability is keyed by room type (shared across every rate plan on that room); price and restrictions are keyed per rate plan, so independently-priced plans genuinely differ.

**For a room type with more than one physical room** (`count_of_rooms` > 1 on the mapping - a hotel's "Standard Double" category pooling, say, 10 interchangeable rooms), `payload.availability` for `reason: "availability"` is not open/closed - it's **how many of those rooms are still free on that date**, passed straight through to the channel provider's own ARI endpoint. CM Relay never sees or assigns individual physical rooms; it only relays whatever count your own system computes. Deciding *which* specific room a given guest ends up in is entirely your side's job - the same way a single vacation-rental listing handles an extra guest joining an existing booking (same reservation, same price, no separate "room" to track) purely through its own guest registry and tourist-tax bookkeeping, never through the channel-manager layer at all.

This is what the [CM Relay Hotel Upgrade](https://apartmamatevz.si/journal/posts/2026-12-17-hotel-cm-relay.html) announcement refers to - a small hotel or boutique property (typically up to ~50 rooms across 3-4 categories) runs the same CM Relay connection a single-unit vacation rental does, just with `count_of_rooms` > 1 on its room-type mappings.

### Occupancy-based pricing (different price per guest count)

For a rate plan that needs a different price for 1 guest vs. 2 guests on the same room and date, `reason: "price"` accepts `payload.prices_by_occupancy` as an alternative to the flat `payload.prices`:

```json
{
  "prices_by_occupancy": {
    "2026-12-24": { "1": 70.00, "2": 80.00 }
  }
}
```

Each occupancy tier gets the same per-mapping corrector applied as flat prices, and is pushed using the channel provider's native occupancy-pricing mechanism (confirmed, not assumed - verified directly against a real rate plan on production) rather than averaged into a single number.

One real constraint worth knowing up front: an occupancy-priced rate plan has to be created that way from the start - the channel provider does not allow converting an existing flat-rate plan to occupancy pricing later. If this matters for a specific property, raise it before the initial mapping is created, not after.

## Getting reservations back - polling with acknowledgement, not raw webhook delivery

```
GET /api/v1/events
```

Returns queued events (`reservation.created` / `.modified` / `.cancelled`, plus a few operational ones), each already normalized - never the raw, unverified webhook body from the channel provider. Events stay queued until explicitly acknowledged:

```
POST /api/v1/events_ack
Body: { event_id }
```

Nothing is deleted on acknowledgement, only marked - so a reservation that arrives while a participant's own system is briefly offline is still there, unmissed, on the next poll.

## Checking whether a channel is actually live

```
GET /api/v1/channel_status?cm_unit_id=<id>
```

A mapping existing doesn't guarantee the channel itself is active (e.g. approved but not yet switched on). This checks live against the provider directly and reports real status per mapping.

## Adding a property or room after connecting

```
POST /api/v1/properties/request
Body (kind="provision"): { cm_property_id, property: {...}, units: [...] }
```

Same human-review discipline as initial signup - queues a request, never acts on the channel provider directly. Poll:

```
GET /api/v1/properties/request_status?cm_property_id=<id>
```

### Adding or replacing a photo later

```
POST /api/v1/properties/request
Body (kind="photo"): { cm_property_id, cm_unit_id, url, position?, description? }
```

Same reviewed pipeline, not a direct write. For anyone without an API client handy, a plain browser page covers the same thing: authenticate with your own installation token, pick a unit, upload a file - no technical setup required.

## What's intentionally not promised yet

- **A ready-made sandbox/test environment** - not something generally available today; worth a direct conversation for any specific onboarding.
- **A standing, signed DPA template** - infrastructure runs on EU-hosted servers, but the actual data-processing agreement paperwork is handled per relationship, not auto-generated.
- **Occupancy-based pricing has not yet carried real traffic** - the mechanism (see above) is built and verified against the channel provider's real API shape, but no property has actually pushed occupancy-tiered prices through it yet. First real use will be the first real test, not a formality.

Everything else above is live, running code - happy to walk through any part of it in more depth or arrange a live look at how it actually behaves.
