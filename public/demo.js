/**
 * CM Relay
 * File: public/demo.js
 *
 * Externalized from demo.html's inline <script> + onclick attributes
 * (2026-12-15) - the production vhost's CSP (script-src 'self', no
 * 'unsafe-inline') silently blocks both, same failure mode already fixed
 * for signup.php/review_queue.php. Wired here via addEventListener +
 * data-action attributes instead, which CSP has no opinion about.
 */
let step = 1;
let eventCount = 0;

function setDots() {
  for (let i = 1; i <= 5; i++) {
    const d = document.getElementById('dot-' + i);
    d.classList.remove('active', 'done');
    if (i < step) d.classList.add('done');
    if (i === step) d.classList.add('active');
  }
}

function readUnits() {
  const rows = document.querySelectorAll('#unitsTable tr:not(:first-child)');
  return Array.from(rows).map(r => {
    const inputs = r.querySelectorAll('input');
    return { title: inputs[0].value, rate: inputs[1].value, rooms: inputs[2].value };
  });
}

function goStep(n) {
  document.getElementById('step-' + step).classList.add('hidden');
  step = n;
  document.getElementById('step-' + step).classList.remove('hidden');
  setDots();

  if (n === 3) {
    setTimeout(() => goStep(4), 2200);
  }
  if (n === 5) {
    buildDashboard();
  }
}

function buildDashboard() {
  document.getElementById('dashTitle').textContent = document.getElementById('propTitle').value || 'Your Property';

  const channels = ['Booking.com', 'Airbnb', 'Expedia'];
  const chTable = document.getElementById('channelsTable');
  chTable.innerHTML = '<tr><th>Channel</th><th>Active</th></tr>' +
    channels.map(c => `<tr><td>${c}</td><td><span class="pill ok"><span class="led"></span>live</span></td></tr>`).join('');

  const units = readUnits();
  const unitsTable = document.getElementById('unitsDashTable');
  unitsTable.innerHTML = '<tr><th>Category</th><th>Rate/night</th><th>count_of_rooms</th></tr>' +
    units.map(u => `<tr><td>${u.title}</td><td>${document.getElementById('propCurrency').value} ${u.rate}</td><td>${u.rooms}</td></tr>`).join('');

  window.__units = units;
  const evTable = document.getElementById('eventsTable');
  evTable.innerHTML = '<tr><th>Type</th><th>Channel</th><th>Category</th><th>Received</th></tr>';
}

function simulateBooking() {
  const units = window.__units || [];
  if (!units.length) return;
  const unit = units[Math.floor(Math.random() * units.length)];
  const channels = ['Booking.com', 'Airbnb', 'Expedia'];
  const channel = channels[Math.floor(Math.random() * channels.length)];
  const types = ['reservation.created', 'reservation.modified', 'reservation.cancelled'];
  const type = types[Math.floor(Math.random() * types.length)];
  const now = new Date().toLocaleTimeString();

  const row = document.createElement('tr');
  row.className = 'event-new';
  row.innerHTML = `<td>${type}</td><td>${channel}</td><td>${unit.title}</td><td>${now}</td>`;
  const table = document.getElementById('eventsTable');
  table.insertBefore(row, table.children[1] || null);
  eventCount++;
}

function restart() {
  for (let i = 1; i <= 5; i++) {
    document.getElementById('step-' + i).classList.add('hidden');
  }
  step = 1;
  document.getElementById('step-1').classList.remove('hidden');
  setDots();
}

document.addEventListener('DOMContentLoaded', function () {
  setDots();
  document.querySelectorAll('[data-action]').forEach(function (el) {
    el.addEventListener('click', function () {
      const action = el.dataset.action;
      if (action === 'goStep2') {
        const codeEl = document.getElementById('invitePreview');
        if (codeEl) codeEl.textContent = Array.from({length: 32}, () => '0123456789abcdef'[Math.floor(Math.random() * 16)]).join('');
        goStep(2);
      }
      else if (action === 'goStep3') goStep(3);
      else if (action === 'goStep5') goStep(5);
      else if (action === 'simulateBooking') simulateBooking();
      else if (action === 'restart') restart();
    });
  });
});
