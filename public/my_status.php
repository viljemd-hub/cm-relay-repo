<?php
/**
 * CM Relay
 * File: public/my_status.php
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 * Copyright (c) 2026 Viljem Dvojmoč. All rights reserved.
 *
 * Read-only, self-service "what does Channex actually see for me" view for
 * external (API-only, kind='external_direct') participants - built
 * 2026-12-15 after a real staging tester (RoTel/Hotel Blox) pointed out
 * they have no way to compare their own integration against Channex's real
 * state without being handed the shared staging.channex.io login (which
 * would expose every other tenant's data on that account too).
 *
 * Auth: the SAME bearer token already used for API calls, pasted into a
 * plain form here instead of an Authorization header - no new credential,
 * no session, nothing written. Scoped strictly to the authenticated
 * installation's own property_mappings/unit_mappings; never shows another
 * installation's data. Every Channex call here is read-only (GET).
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/db/registry.php';
require_once __DIR__ . '/../src/db/installation_queue.php';
require_once __DIR__ . '/../src/providers/ChannexAdapter.php';

function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function relay_authenticate_pasted_token(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $tokenHash = hash('sha256', $token);
    $stmt = relay_registry_db()->prepare('SELECT * FROM installations WHERE token_hash = ? AND status = "active"');
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

$token = trim((string)($_POST['token'] ?? ''));
$installation = $token !== '' ? relay_authenticate_pasted_token($token) : null;
$error = ($token !== '' && $installation === null) ? 'Invalid or inactive token.' : null;

$properties = [];
$recentEvents = [];

if ($installation !== null) {
    $db = relay_registry_db();

    $apiKey = (json_decode((string)@file_get_contents(relay_secrets_root() . '/channex_production.json'), true))['api_key'] ?? null;
    $adapter = $apiKey ? new ChannexAdapter($apiKey) : null;

    $propRows = $db->prepare('SELECT id, cm_property_id, provider_property_id FROM property_mappings WHERE installation_id = ? AND provider = "channex"');
    $propRows->execute([$installation['id']]);

    foreach ($propRows->fetchAll(PDO::FETCH_ASSOC) as $propMapping) {
        $propertyEntry = [
            'cm_property_id' => $propMapping['cm_property_id'],
            'provider_property_id' => $propMapping['provider_property_id'],
            'title' => null,
            'channels' => [],
            'units' => [],
        ];

        if ($adapter !== null) {
            $propertyResult = $adapter->getProperty($propMapping['provider_property_id']);
            if ($propertyResult->ok) {
                $propertyEntry['title'] = $propertyResult->data['data']['attributes']['title'] ?? null;
            }

            $channelsResult = $adapter->listChannels($propMapping['provider_property_id']);
            if ($channelsResult->ok) {
                foreach (($channelsResult->data['data'] ?? []) as $channel) {
                    $propertyEntry['channels'][] = [
                        'channel' => $channel['attributes']['channel'] ?? '?',
                        'is_active' => $channel['attributes']['is_active'] ?? false,
                        'status' => $channel['attributes']['status'] ?? '?',
                    ];
                }
            }
        }

        $unitRows = $db->prepare('SELECT DISTINCT cm_unit_id, provider_room_type_id FROM unit_mappings WHERE property_mapping_id = ?');
        $unitRows->execute([$propMapping['id']]);
        foreach ($unitRows->fetchAll(PDO::FETCH_ASSOC) as $unitRow) {
            $unitEntry = [
                'cm_unit_id' => $unitRow['cm_unit_id'],
                'provider_room_type_id' => $unitRow['provider_room_type_id'],
                'title' => null,
                'count_of_rooms' => null,
                'rate_plan_count' => null,
            ];
            if ($adapter !== null) {
                $roomTypeResult = $adapter->getRoomType($unitRow['provider_room_type_id']);
                if ($roomTypeResult->ok) {
                    $attrs = $roomTypeResult->data['data']['attributes'] ?? [];
                    $unitEntry['title'] = $attrs['title'] ?? null;
                    $unitEntry['count_of_rooms'] = $attrs['count_of_rooms'] ?? null;
                }
                $ratePlansResult = $adapter->listRatePlanIds($unitRow['provider_room_type_id']);
                if ($ratePlansResult->ok) {
                    $unitEntry['rate_plan_count'] = count($ratePlansResult->data['ids'] ?? []);
                }
            }
            $propertyEntry['units'][] = $unitEntry;
        }

        $properties[] = $propertyEntry;
    }

    $queue = relay_installation_queue_db($installation['id']);
    $recentEvents = $queue->query('SELECT type, channel, occurred_at, created_at FROM events WHERE status = "queued" ORDER BY created_at DESC LIMIT 10')
        ->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>CM Relay — My Status</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  :root { color-scheme: dark; }
  body { font-family: system-ui, -apple-system, sans-serif; background: #0f1115; color: #e6e8eb; margin: 0; padding: 24px; }
  .wrap { max-width: 820px; margin: 0 auto; }
  h1 { font-size: 1.3rem; }
  .sub { color: #9aa1ab; margin-bottom: 20px; font-size: .92rem; line-height: 1.4; }
  input[type=password], input[type=text] { width: 100%; box-sizing: border-box; background: #171a21; border: 1px solid #2a2f3a; border-radius: 6px; color: #e6e8eb; padding: 10px; font-size: .92rem; }
  .btn { background: #2f6fed; color: #fff; border: none; border-radius: 8px; padding: 10px 18px; font-size: .92rem; cursor: pointer; margin-top: 10px; }
  .btn:hover { background: #2a63d4; }
  .warn { background: #2e1a1a; border: 1px solid #5c2c2c; color: #e6b7b7; padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; }
  .card { background: #171a21; border: 1px solid #2a2f3a; border-radius: 10px; padding: 16px 18px; margin-bottom: 16px; }
  .card h2 { font-size: 1rem; margin: 0 0 10px; }
  table { width: 100%; border-collapse: collapse; font-size: .88rem; }
  th, td { padding: 6px 8px; text-align: left; border-bottom: 1px solid #2a2f3a; }
  th { color: #9aa1ab; font-weight: 600; font-size: .78rem; text-transform: uppercase; }
  .ok { color: #7ee08a; }
  .bad { color: #e6b7b7; }
  .mono { font-family: ui-monospace, monospace; font-size: .82rem; color: #9aa1ab; }
</style>
</head>
<body>
<div class="wrap">
  <h1>CM Relay — My Status</h1>
  <p class="sub">Read-only view of what Channex actually has for your own installation - no changes are ever made from this page. Paste the same bearer token your integration already uses for API calls.</p>

  <?php if ($error): ?><div class="warn"><?= h($error) ?></div><?php endif; ?>

  <form method="post">
    <input type="password" name="token" placeholder="Your installation token" value="">
    <button class="btn" type="submit">View status</button>
  </form>

  <?php if ($installation !== null): ?>
    <div class="card" style="margin-top:20px">
      <h2>Installation</h2>
      <table>
        <tr><th>UUID</th><td class="mono"><?= h($installation['installation_uuid']) ?></td></tr>
        <tr><th>Status</th><td><?= h($installation['status']) ?></td></tr>
        <tr><th>Last seen</th><td><?= h((string)($installation['last_seen_at'] ?? 'never')) ?></td></tr>
      </table>
    </div>

    <?php if (empty($properties)): ?>
      <div class="card">No Channex mappings found yet for this installation.</div>
    <?php endif; ?>

    <?php foreach ($properties as $property): ?>
      <div class="card">
        <h2><?= h($property['title'] ?? $property['cm_property_id']) ?></h2>
        <p class="mono">Channex property id: <?= h($property['provider_property_id']) ?></p>

        <h2 style="margin-top:16px">Channels</h2>
        <table>
          <tr><th>Channel</th><th>Active</th><th>Status</th></tr>
          <?php foreach ($property['channels'] as $channel): ?>
            <tr>
              <td><?= h($channel['channel']) ?></td>
              <td class="<?= !empty($channel['is_active']) ? 'ok' : 'bad' ?>"><?= !empty($channel['is_active']) ? 'yes' : 'no' ?></td>
              <td><?= h($channel['status']) ?></td>
            </tr>
          <?php endforeach; ?>
        </table>

        <h2 style="margin-top:16px">Room types</h2>
        <table>
          <tr><th>Your unit id</th><th>Channex title</th><th>count_of_rooms</th><th>Rate plans</th></tr>
          <?php foreach ($property['units'] as $unit): ?>
            <tr>
              <td class="mono"><?= h($unit['cm_unit_id']) ?></td>
              <td><?= h((string)($unit['title'] ?? '?')) ?></td>
              <td><?= h((string)($unit['count_of_rooms'] ?? '?')) ?></td>
              <td><?= h((string)($unit['rate_plan_count'] ?? '?')) ?></td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endforeach; ?>

    <div class="card">
      <h2>Recent reservation events waiting for you to pull (<?= count($recentEvents) ?>)</h2>
      <table>
        <tr><th>Type</th><th>Channel</th><th>Occurred</th><th>Received</th></tr>
        <?php foreach ($recentEvents as $ev): ?>
          <tr>
            <td><?= h((string)$ev['type']) ?></td>
            <td><?= h((string)($ev['channel'] ?? '-')) ?></td>
            <td><?= h((string)($ev['occurred_at'] ?? '-')) ?></td>
            <td><?= h((string)$ev['created_at']) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
    </div>
  <?php endif; ?>
</div>
</body>
</html>
