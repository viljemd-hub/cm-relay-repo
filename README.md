# CM Relay

The connectivity hub for [CM Free / CM Plus](https://github.com/viljemd-hub/channel-manager) installations — the piece that lets a small, self-hosted channel manager talk to the big OTA world (Airbnb, Vrbo, Booking.com, and beyond) without giving up ownership of its own calendar, prices, or guest data.

> Own your calendar, own your data — and still show up everywhere a guest might look.

## Why this exists

CM Free/Plus is built around the idea that a small accommodation provider shouldn't need a SaaS subscription just to keep their own calendar straight. But OTA distribution is a different problem: Airbnb, Vrbo and Booking.com don't talk ICS-only self-hosted apps directly — they talk to certified channel managers through providers like Channex.

CM Relay is that bridge. It's a thin, provider-agnostic hub that sits between any number of self-hosted CM installations and whichever OTA connectivity provider is behind it today. Local CM stays the source of truth for reservations, prices and availability — Relay only ever carries what needs to go out, and what comes back.

## What's real today

This isn't a skeleton — it's running production traffic:

- **Channex PMS certification passed**, subscribed to their production platform. Not a sandbox exercise — real properties, real OTA accounts.
- **Live two-way sync** proven end-to-end: a price change in a local CM calendar reaches the OTA's own listing within the same minute; availability (including admin-side manual blocks) stays consistent in both directions.
- **Per-channel price correction** — one CM price, independently adjusted per OTA (e.g. to absorb a platform's commission) without ever touching CM's own stored price.
- **Channel-presence confirmation gate** — before a direct-booking confirmation code goes out to a guest, Relay independently verifies the block is actually visible on every connected channel first. Closes the exact race condition that makes direct bookings risky without a channel manager.
- **Per-installation bearer tokens**, no global master secret. Every installation can be revoked or rotated independently.
- **Every onboarding path is human-reviewed before it ever touches the OTA connectivity provider** — no action against the channel provider is automatic, whether the request comes from an already-connected CM installation or a brand-new participant. External (non-CM-software) participants go through an invitation-first signup; see [`docs/cm_relay_whitepaper.md`](docs/cm_relay_whitepaper.md) for the full flow.
- **Opt-in autopilot for routine follow-ups** — once a participant's first property has been manually reviewed, the operator can flip a per-installation switch so its *later* requests (another room, a photo) auto-approve instead of queuing. The very first request is never automatic, flag or not — that one review is what establishes trust in the first place.
- **Email on approval** — both external signups and CM-software installations get notified automatically the moment their request is approved, instead of relying on the operator to message them by hand or the participant polling a status endpoint.
- **Operator dashboard** — worker liveness, command queue health (including a dead-letter count so a structurally broken installation doesn't just silently stop being retried), and pending-review counts in one place.
- **Warm-standby mirror with remote failover** — a second, geographically separate deployment that stays a true no-op until explicitly activated, so a full outage at the primary location (including the primary going fully unreachable) doesn't have to mean a CM Relay outage. See the esp-powerguard link below for how activation itself survives a primary-side power/network failure.
- **Configurable upstream endpoint** (`RELAY_CHANNEX_BASE_URL`) — the same codebase runs against Channex's own staging environment per-deployment, so a prospective participant can test a real integration without touching production data.

Provider support today: **Channex**, with four channels live - **Airbnb**, **Booking.com**, a direct/own-site channel (the price source Google Vacation Rentals itself reads from), and **Vrbo** (tested specifically for running two connectivity systems in parallel against the same property - Vrbo's username-based API login makes that scenario straightforward, unlike channels that tie a single OAuth connection to one app). The provider interface (`src/providers/CmConnectivityProviderAdapter.php`) is deliberately adapter-based, so a second provider (Beds24, WuBook, or a direct OTA integration) is an additional implementation, not a rewrite.

## Architecture

```text
                         CM ECOSYSTEM
                              │
                              ▼
                           CM Relay
                              │
        ┌─────────────────────┼──────────────────────┐
        │                     │                      │
        ▼                     ▼                      ▼
 OTA Connectivity        CM Community          Shared Services
        │                     │                      │
 Airbnb (live)            Public discovery       AI query layer
 Booking.com (live)       Availability share     Referrals
 Direct/own site (live)   Community search       Future services
 Vrbo (live)
```

OTA Connectivity is live. CM Community and Shared Services are the roadmap this hub is deliberately built to support, not yet built out — see `docs/cm_relay/` for the design notes.

Two rules that hold regardless of what gets built on top:

> **ICS fallback is a permanent core capability of every CM edition, and no future API integration may remove it or make it depend on this Relay.** The ICS engine always lives in local CM, never here — a paid Relay outage or a provider going down must never take down a local installation's basic calendar.

> **Joining any CM Ecosystem service (Connectivity, Community, Sharing, AI discovery) is always an explicit, explained, modular opt-in.** No service turns itself on, and none is bundled with another.

## Data model

- **Registry** (`installations`, `property_mappings`, `unit_mappings`, `channex_requests`, `external_consents`, `audit_log`) — one shared SQLite database. Grows slowly (one row per installation), never the bottleneck at the realistic scale this serves. `channex_requests` is the pending→reviewed→approved queue behind every onboarding/property-change action described above.
- **Events/commands** — a separate SQLite file per installation, not one shared table. Matches CM's own existing per-unit/per-year JSON convention, just carried over to the Relay. See `docs/data_model.md`.

Secrets (`secrets/`) and runtime data (`data/`) are gitignored and were never part of this repository's history — provider API keys, installation tokens and webhook secrets live only on the deployment, never in source.

## Getting involved

This is still a young, fast-moving project — the Relay exists to make a specific thing (small self-hosted CM installations reaching real OTA distribution) work, not to be a general-purpose integration platform. That said:

- **Read [`docs/cm_relay_whitepaper.md`](docs/cm_relay_whitepaper.md) first** — the current reference for anyone integrating against the live API, including non-CM-software participants (your own in-house system connecting through Relay's shared Channex access).
- `docs/relay_api_contract.md` and `docs/data_model.md` are older conceptual notes, kept for history — the whitepaper above reflects what's actually deployed today.
- `docs/cm_relay/` has the in-progress design notes for what's being built next (ICS fallback modes, the channel-presence confirmation gate, community/shared-services groundwork).
- Issues and PRs are welcome — especially a second provider adapter, or sharper eyes on the webhook/idempotency path.
- Prefer not to self-host? A hosted instance is available — see the [CM Relay page](https://apartmamatevz.si/cm-relay/) for details.

## Hard rules (don't break these)

- Relay never becomes a second PMS or a permanent reservation store — CM stays the source of truth.
- No global master secret; every CM installation has its own token (revocable/rotatable independently).
- Provider credentials (Channex/Beds24/WuBook/...) live only here, never in the public CM Free source.
- Webhook retries must never create a duplicate reservation on the CM side — idempotency keys are non-negotiable from day one.
- Guest PII never belongs in Relay. That's CM Guestbook's job, kept deliberately separate.
- AI Discovery (when built) is never a source of truth and never invents availability/prices/conditions — unknown stays `unknown`, never guessed.
- Community membership is never conditioned on OTA API entitlement, or vice versa.

## Related projects

- [channel-manager](https://github.com/viljemd-hub/channel-manager) — CM Free, the self-hosted reservation manager this Relay exists to support.
- [esp-powerguard](https://github.com/viljemd-hub/esp-powerguard) — the self-hosted, no-cloud watchdog hardware/firmware actually protecting a real CM Relay deployment's uptime (power-cycles a frozen server, and can trigger a DNS failover to a standby mirror at a separate location).

## License

AGPLv3 — see `LICENSE`. Same license as CM Free: if you run a modified version of this as a network service, you share your changes too.
