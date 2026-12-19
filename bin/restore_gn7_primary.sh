#!/bin/bash
# CM Relay - restore GN7 as the primary instance after a mirror failover.
#
# USAGE (run this on GN7, as the apartma user - needs apartma's own SSH
# keys to reach 57 and t630):
#
#   CM_RELAY_T630_SSH_TARGET=<user>@<t630 host or IP> bin/restore_gn7_primary.sh
#
# (t630's real address is internal infrastructure, deliberately not
# hardcoded in this public repo - set it once in your own shell profile
# or a local, gitignored wrapper if you don't want to type it every time.)
#
# WHAT IT DOES, in order:
#   1. Creates GN7's own mirror_active.flag (the "I am the active instance"
#      marker - see src/db/registry.php's relay_mirror_active(). Missing
#      here is what caused the 2026-12-12 to 2026-12-19 outage: nothing
#      ever created this file on GN7 in the first place).
#   2. Deactivates the mirror on 57 (calls its mirror_toggle.php over
#      HTTPS, same endpoint the PowerGuard ESP uses) - stops 57's own
#      outbox/inbound workers so GN7 and 57 can never both push to Channex
#      at once.
#   3. Switches t630's reverse-proxy (relay.cmrelay.eu) back to GN7, via
#      cm_relay_failover.sh deactivate (requires sudo on t630 - you'll be
#      prompted if NOPASSWD isn't configured for it).
#
# WHEN TO RUN THIS: after a real failover to the mirror has ended and GN7
# is confirmed healthy again - NOT part of normal operation. Re-running it
# when nothing is actually failed-over is harmless (every step is
# idempotent), but pointless.
#
# WHAT THIS DOES NOT DO: it does not sync 57's data back to GN7 first. If
# the mirror actually served real traffic while active, reconcile 57's
# newer registry/queue data into GN7 BEFORE running this, or you'll lose
# whatever happened on 57 during the failover window.

set -euo pipefail

PRIVATE_ROOT="/var/www/relay-private"

if [ -z "${CM_RELAY_T630_SSH_TARGET:-}" ]; then
    echo "ERROR: set CM_RELAY_T630_SSH_TARGET=<user>@<t630 host or IP> first (see this script's own header)." >&2
    exit 1
fi
T630_HOST="$CM_RELAY_T630_SSH_TARGET"

echo "=== 1. GN7: creating mirror_active.flag (marks GN7 as the active instance) ==="
touch "$PRIVATE_ROOT/data/mirror_active.flag"
chmod 664 "$PRIVATE_ROOT/data/mirror_active.flag" 2>/dev/null || true
echo "OK: $PRIVATE_ROOT/data/mirror_active.flag exists."

echo ""
echo "=== 2. 57: deactivating mirror via mirror_toggle.php ==="
MIRROR_SECRET="$(php -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["secret"] ?? "";' "$PRIVATE_ROOT/secrets/mirror_toggle_secret.json")"
if [ -z "$MIRROR_SECRET" ]; then
    echo "WARN: could not read mirror_toggle_secret.json - skipping step 2, deactivate 57 manually."
else
    # Hits the real public mirror domain directly - works from anywhere,
    # no need to SSH into 57 first just to reach its own local Apache.
    RESPONSE="$(curl -s -X POST 'https://mirror.cmrelay.eu/api/v1/ops/mirror_toggle.php' -d 'action=deactivate' -d "secret=$MIRROR_SECRET" 2>&1 || true)"
    echo "57 response: $RESPONSE"
fi

echo ""
echo "=== 3. t630: switching relay.cmrelay.eu proxy back to GN7 ==="
ssh "$T630_HOST" "sudo /usr/local/bin/cm_relay_failover.sh deactivate"

echo ""
echo "=== Done. Verify: ==="
echo "  - GN7 cron logs resuming: tail -f $PRIVATE_ROOT/data/outbox_worker.log"
echo "  - relay.cmrelay.eu serving from GN7: curl -sI https://relay.cmrelay.eu/ (should respond fast, same as always)"
