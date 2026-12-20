# Channel activation protocol (Booking.com / Airbnb)

This is the exact, verified sequence for taking an already-approved CM Relay
installation from "provisioning approved" to "channel live on Channex" for
Booking.com and Airbnb. Worked end-to-end for Grega/RUSTIKA on 2026-12-20.

Prerequisite: the installation's `channex_requests` row for `provision` is
already approved in `admin/review_queue.php`, and the property + rooms exist
on Channex (`cm_connector_activate_with_relay()` / `povezovanje.php` step 8
shows "Odobreno - poveži kanale").

### Why Booking.com needed this at all in the Rustika case

This wasn't a first-time setup. Grega had disconnected Booking.com himself
earlier (afraid of a free/test reservation slipping through while he wasn't
watching it closely), authorized it again on the Extranet once that concern
was addressed, and that's what landed us back at a Channex channel sitting
in `Disabled` needing the same manual Create Channel + mapping + Activate
sequence as a brand-new connection. A client disabling and later
re-enabling Booking.com on their own side looks identical, operator-side, to
onboarding it for the first time - Channex doesn't remember or auto-restore
the old channel, so expect to redo this whole sequence each time, not just
on initial setup.

## What the property owner does themselves

### Booking.com
1. In their own Booking.com Extranet: **Account -> Connectivity provider**,
   search for "Channex", confirm/authorize it. This only grants Booking's
   permission for Channex to connect - it does **not** create anything on
   the Channex side by itself.
2. They send the operator their Booking.com **Hotel ID** (the numeric
   property ID from the Extranet). Nothing else is needed from them.

### Airbnb
1. The operator generates a per-client Airbnb OAuth link in Channex (see
   below) and sends it to the owner.
2. The owner opens the link, logs into **their own** Airbnb account, and
   authorizes access. Channex then shows their real listing(s) under the
   draft channel - this is automatic once they finish the OAuth flow.

## What the operator does in Channex (app.channex.io)

### Airbnb
1. Channels -> Create -> Channel: `Airbnb`, Group: `CM Developer`, Title:
   free text (e.g. `AirBnB_API - <Name>`), Affected Properties: only the
   target property (uncheck any other property the form defaults to).
2. Scroll to **Connection Settings -> Create Token -> "copy link to share
   with client"**. Click Copy.
   - **Known limitation**: this button writes to the OS clipboard via
     `navigator.clipboard.writeText()`. Under remote/automated browser
     control this silently does nothing (empty clipboard) - a real,
     manual click by a human is required to actually get the link. Network
     tab shows the call as `POST /api/v1/meta/airbnb/connection_link`
     (200 OK) either way, but only a human click populates the clipboard.
   - The link looks like:
     `https://www.airbnb.com/oauth2/auth?scope=property_management,messages_read,messages_write&state=<uuid>&client_id=<id>&redirect_uri=https://app.channex.io/api/v1/meta/airbnb/auth_redirect`
   - Send this link to the owner. Do **not** open it yourself - it must be
     the actual Airbnb account owner who authenticates.
3. Do **not** click "Connect with Airbnb" yourself on a multi-property
   account - that button is for connecting your *own* Airbnb account as
   the channel's host, which is wrong when the listing belongs to a
   different owner (e.g. an existing channel tied to one owner's Airbnb
   account cannot simply have another property checked into its "Affected
   Properties" list - each real Airbnb account needs its own channel).
4. After the owner completes the OAuth flow, refresh the channel's
   **Mapping** tab. Their real listing appears automatically (e.g.
   `Apartma Rustika (1417508801810472505)`), initially "Not mapped".
5. Click "Not mapped" -> choose the matching Property / Room / Rate Plan in
   the Channel Manager (Rooms & Rates) side -> Save.
6. Click **Save** on the channel. If the property is missing a required
   field (commonly **Timezone**), Channex's "Readiness Check" tab names it
   exactly (e.g. `Property "X": missing required field - Timezone`) -
   click the link, fill the Channex **Properties -> Edit -> Location ->
   Timezone** field (e.g. `Europe/Ljubljana` for Slovenia), save, then
   retry.
7. Channex prompts "Activate Channel" automatically once mappings exist -
   choose **Save & Activate**. Status goes `Disabled` -> `Active`.

### Booking.com
1. Channels -> Create -> Channel: `Booking.com`, Group: `CM Developer`,
   Property: the target property (single-select, not a checklist - a
   Booking.com channel is 1:1 with one property), Title: free text.
2. Enter the owner's **Hotel ID** in Connection Settings, click **Test
   Connection**. "Successful Connection" confirms the ID is correct and
   that Booking.com's side already has Channex authorized (from the
   Extranet step above) - if this fails, the owner hasn't finished their
   Extranet step yet, or gave the wrong ID.
3. Click Next -> Mapping tab. Booking.com's real room types and rate plans
   are pulled in automatically (e.g. `Two-Bedroom Apartment` with a nested
   rate plan like `Fiksno 14 dni`). Map **both** the room row and the
   nested rate-plan row to the matching Channel Manager room/rate.
4. Save -> "Activate Channel?" prompt -> **OK**. Status goes `Disabled` ->
   `Active`.

## Known limitation: CM PRO "connected channels" undercounts

Verified 2026-12-20 on Rustika after both Airbnb and Booking.com channels
were Active in Channex: CM PRO's own Povezovanje → step 9 page still showed
only **1 kanal** (Airbnb) after clicking both "Osveži" and "Osveži stanje"
("Ni sprememb").

Root cause (confirmed by reading `api/v1/channel_status.php`): for each
`unit_mappings` row (CM unit -> Channex rate plan), the endpoint looks up
Channex channels filtered by property, then returns the **first** channel
whose `rate_plans` includes that `provider_rate_plan_id` (`break 2` on first
match). When two channels (Airbnb, Booking.com) are both mapped to the same
internal Channex rate plan - the normal case, since both sell the same
room/rate - only the first one created is ever reported back to CM PRO.
The second channel is genuinely Active and syncing prices/availability
fine; it's purely a display gap in this one status check.

Not fixed (would need `channel_status.php` to return a list of matching
channels per mapping instead of a single one, and the CM PRO UI to render
all of them) - noted here so it isn't mistaken for a broken sync next time
a second channel is added to an already-connected unit.

## Open follow-up (not yet built)

The owner asked (2026-12-20) for CM PRO itself to let them activate or
deactivate their own channel connection directly from its interface,
instead of the operator doing every step above manually in Channex each
time. Not designed or built yet - noted here so it isn't lost.
