// Portal front end: plain JS, no libraries. Polls api.php every second.
'use strict';

const POLL_MS = 1000;
const TZ = 'Africa/Johannesburg';
const timeFmt = new Intl.DateTimeFormat('en-ZA', {
  timeZone: TZ, hour: '2-digit', minute: '2-digit', second: '2-digit',
  hour12: false, fractionalSecondDigits: 3,
});

// Small DOM helper. Everything uses textContent, never innerHTML, so tag data can't inject markup.
function el(tag, attrs, ...kids) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (k === 'class') e.className = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else e.setAttribute(k, v);
  }
  for (const kid of kids) e.append(kid);
  return e;
}

async function api(action, body) {
  const opt = body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {};
  const r = await fetch('api.php?a=' + action, opt);
  return r.json();   // api.php always answers JSON, including errors
}

/* ------------------------------------------------------------ readers */

const cards = new Map();   // reader id -> { root, ctl: {...} }

function buildCard(r) {
  const ctl = {};
  const msg = el('div', { class: 'msg' });
  const tests = el('div');

  // Marks a control as being edited so a poll doesn't overwrite what the user is typing.
  const dirty = (c) => c.addEventListener('input', () => { c.dataset.dirty = '1'; });

  ctl.power = el('input', { type: 'range', min: 0, max: 30, step: 1 });
  ctl.powerOut = el('span', { class: 'readout' }, '');
  ctl.power.addEventListener('input', () => { ctl.powerOut.textContent = ctl.power.value + ' dBm'; });
  dirty(ctl.power);

  ctl.preset = el('select', {},
    el('option', { value: 'sa' }, 'SA 915–921 MHz'),
    el('option', { value: 'full' }, 'Full 902–928 MHz'),
    el('option', { value: 'custom' }, 'Custom'));
  ctl.minCh = el('input', { type: 'number', min: 0, max: 62, title: 'min channel' });
  ctl.maxCh = el('input', { type: 'number', min: 0, max: 62, title: 'max channel' });
  ctl.custom = el('div', { class: 'row' }, el('label', {}, 'Channels'), ctl.minCh, '–', ctl.maxCh);
  const showCustom = () => { ctl.custom.hidden = ctl.preset.value !== 'custom'; };
  ctl.preset.addEventListener('input', showCustom);
  [ctl.preset, ctl.minCh, ctl.maxCh].forEach(dirty);

  ctl.scan = el('input', { type: 'number', min: 100, max: 25500, step: 100 });
  dirty(ctl.scan);

  const buttons = [];
  const run = async (btn, op, args, describe) => {
    ctl.busy = true;   // stops a poll from re-enabling the buttons mid-command
    buttons.forEach((b) => { b.disabled = true; });
    msg.className = 'msg'; msg.textContent = 'Working…';
    try {
      const res = await api('cmd', { reader_id: r.id, op, args });
      if (res.ok) {
        msg.className = 'msg ok';
        msg.textContent = describe(res.confirmed);
        return res.confirmed;
      }
      msg.className = 'msg bad'; msg.textContent = 'Failed: ' + res.error;
    } catch (e) {
      msg.className = 'msg bad'; msg.textContent = 'Failed: portal could not reach api.php';
    } finally {
      ctl.busy = false;
      buttons.forEach((b) => { b.disabled = false; });
      poll();   // refresh the displayed settings from what the reader reports
    }
  };
  const button = (label, onclick, cls) => {
    const b = el('button', { class: cls || '', onclick }, label);
    buttons.push(b);
    return b;
  };
  const clearDirty = (...cs) => cs.forEach((c) => delete c.dataset.dirty);
  const mismatch = (want, got) => (String(want) === String(got) ? '' : ` (requested ${want})`);

  const applyPower = button('Apply', async () => {
    await run(applyPower, 'power', { dbm: Number(ctl.power.value) },
      (c) => { clearDirty(ctl.power); return `Power confirmed by reader: ${c.power_dbm} dBm${mismatch(c.requested, c.power_dbm)}`; });
  });
  const applyFreq = button('Apply', async () => {
    const args = ctl.preset.value === 'custom'
      ? { min_ch: Number(ctl.minCh.value), max_ch: Number(ctl.maxCh.value) }
      : { preset: ctl.preset.value };
    await run(applyFreq, 'frequency', args, (c) => {
      clearDirty(ctl.preset, ctl.minCh, ctl.maxCh);
      return `Frequency confirmed by reader: ${c.min_mhz}–${c.max_mhz} MHz (channels ${c.min_ch}–${c.max_ch})`;
    });
  });
  const applyScan = button('Apply', async () => {
    await run(applyScan, 'scantime', { ms: Number(ctl.scan.value) },
      (c) => { clearDirty(ctl.scan); return `Scan time confirmed by reader: ${c.scan_ms} ms${mismatch(c.requested, c.scan_ms)}`; });
  });
  ctl.modeBtn = button('', async () => {
    const target = ctl.modeBtn.dataset.target;
    if (target === 'answer' && !confirm(`Switch ${r.name} to ANSWER mode?\n\nIt will stop reporting tags (nothing is timed) until you switch it back to active.`)) return;
    await run(ctl.modeBtn, 'mode', { mode: target }, (c) => `Mode confirmed by reader: ${c.mode}`);
  });
  const beep = button('Beep', () => run(beep, 'beep', {}, () => 'Beep sent'));
  const test = button('Test read', async () => {
    tests.replaceChildren();
    const c = await run(test, 'inventory', { tid: true }, (c) =>
      (c.tags.length ? `${c.tags.length} tag(s) found.` : 'No tag in the field.') +
      (c.mode_restored ? ` Mode restored to ${c.mode_restored}.` : ''));
    if (c && c.tags.length) {
      const t = el('table', { class: 'test-table' }, el('tr', {}, el('th', {}, 'Bib'), el('th', {}, 'EPC'), el('th', {}, 'TID')));
      for (const tag of c.tags) {
        t.append(el('tr', {}, el('td', {}, tag.bib || '?'), el('td', { class: 'mono' }, tag.epc),
          el('td', { class: 'mono' }, tag.tid || tag.tid_error || '')));
      }
      tests.append(t);
    }
  }, 'primary');

  ctl.status = el('span', { class: 'pill' }, '');
  ctl.name = el('h3', {}, r.name);
  ctl.stats = el('dl', { class: 'stats' });
  ctl.form = el('div', {},
    el('div', { class: 'row' }, el('label', {}, 'Power'), ctl.power, ctl.powerOut, applyPower),
    el('div', { class: 'row' }, el('label', {}, 'Frequency'), ctl.preset, applyFreq),
    ctl.custom,
    el('div', { class: 'row' }, el('label', {}, 'Scan time'), ctl.scan, 'ms', applyScan),
    el('div', { class: 'actions' }, ctl.modeBtn, beep, test));
  showCustom();

  const root = el('div', { class: 'card' },
    el('div', { class: 'card-head' }, ctl.name, ctl.status), ctl.stats, ctl.form, msg, tests);
  ctl.buttons = buttons;
  ctl.showCustom = showCustom;
  return { root, ctl };
}

// Set a control from the reader's reported value unless the user is editing it.
function sync(control, value) {
  if (control.dataset.dirty || document.activeElement === control) return;
  control.value = value;
}

function updateCard(card, r, now, rate) {
  const { ctl } = card;
  const info = r.info, wm = r.work_mode;
  card.root.classList.toggle('offline', !r.online);
  ctl.name.textContent = r.name;
  ctl.status.className = 'pill ' + (r.online ? (wm && wm.mode !== 'active' ? 'warn' : 'ok') : 'bad');
  ctl.status.textContent = !r.online ? 'offline' : (wm && wm.mode === 'active' ? 'collecting' : 'NOT collecting');

  const last = r.last_read_ms ? `${Math.max(0, Math.round((now - r.last_read_ms) / 1000))} s ago` : 'never';
  const rows = [
    ['Address', `${r.host}:${r.port}`],
    ['Firmware', info ? info.fw : '—'],
    ['Mode', wm ? wm.mode : '—'],
    ['Reads/sec', rate === undefined ? '0' : String(rate)],
    ['Last read', last],
  ];
  if (r.last_error && !r.online) rows.push(['Error', r.last_error]);
  ctl.stats.replaceChildren(...rows.flatMap(([k, v]) => [el('dt', {}, k), el('dd', {}, v)]));

  if (info) {
    sync(ctl.power, info.power_dbm);
    if (!ctl.power.dataset.dirty) ctl.powerOut.textContent = info.power_dbm + ' dBm';
    sync(ctl.scan, info.scan_ms);
    sync(ctl.minCh, info.min_ch);
    sync(ctl.maxCh, info.max_ch);
    const preset = info.min_ch === 31 && info.max_ch === 46 ? 'sa'
      : info.min_ch === 0 && info.max_ch === 62 ? 'full' : 'custom';
    sync(ctl.preset, preset);
    ctl.showCustom();
  }
  ctl.modeBtn.dataset.target = wm && wm.mode === 'active' ? 'answer' : 'active';
  ctl.modeBtn.textContent = wm && wm.mode === 'active' ? 'Switch to answer mode' : 'Switch to active mode';
  // Config buttons only make sense while the reader is online.
  if (!r.online) ctl.buttons.forEach((b) => { b.disabled = true; });
  else if (!ctl.busy) ctl.buttons.forEach((b) => { b.disabled = false; });
}

/* ------------------------------------------------------------ polling */

const $ = (id) => document.getElementById(id);

function showStatus(data, portalError) {
  const pill = $('collector-pill'), banner = $('banner');
  let text = '';
  if (portalError) {
    pill.className = 'pill bad'; pill.textContent = 'portal error';
    text = 'The portal cannot reach api.php: ' + portalError;
  } else if (!data.collector_ok) {
    pill.className = 'pill bad'; pill.textContent = 'collector offline';
    text = 'The collector is not running. Start it with: python3 collector.py run --activate';
  } else {
    pill.className = 'pill ok'; pill.textContent = 'collector running';
  }
  if (data && data.db_error) text += (text ? ' ' : '') + 'Database: ' + data.db_error;
  banner.hidden = !text;
  banner.textContent = text;
}

// The collector watches for wall-clock steps (NTP, WSL clock sync). Result times come from
// the wall clock, so a step means timestamps around it may be wrong: warn loudly.
function showClock(clock) {
  const box = $('clock-warning');
  if (!clock || !clock.steps) { box.hidden = true; return; }
  const s = clock.last_step, secs = Math.abs(s.step_ms) / 1000;
  box.textContent = `Clock warning: the system clock was stepped ${secs.toFixed(1)} s ` +
    `${s.step_ms < 0 ? 'backwards' : 'forwards'} at ${timeFmt.format(new Date(s.at_ms))} ` +
    `(${clock.steps} step${clock.steps > 1 ? 's' : ''} since the collector started). ` +
    'Times recorded around then may be wrong. Check the time sync before relying on results.';
  box.hidden = false;
}

let polling = false;
async function poll() {
  if (polling) return;
  polling = true;
  try {
    const data = await api('poll');
    showStatus(data);
    showClock(data.clock);
    renderReaders(data);
    renderPasses(data);
  } catch (e) {
    showStatus(null, e.message);
  } finally {
    polling = false;
  }
}

function renderReaders(data) {
  const box = $('readers');
  if (data.readers.length && !cards.size) box.replaceChildren();
  for (const r of data.readers) {
    if (!cards.has(r.id)) {
      const card = buildCard(r);
      cards.set(r.id, card);
      box.append(card.root);
    }
    updateCard(cards.get(r.id), r, data.now_ms, data.rates[String(r.id)]);
  }
}

/* ------------------------------------------------------------ live passes */

// Pass time is the first read of the run (the spec's default); span = first to last read.
function renderPasses(data) {
  const names = new Map(data.readers.map((r) => [r.id, r.name]));
  const body = $('passes').tBodies[0];
  if (!data.passes.length) {
    body.replaceChildren(el('tr', {}, el('td', { colspan: 6, class: 'muted' }, 'No passes yet.')));
    return;
  }
  body.replaceChildren(...data.passes.map((p) => el('tr', {},
    el('td', { class: 'mono' }, timeFmt.format(new Date(p.first_ms))),
    el('td', {}, names.get(p.reader_id) || 'Reader ' + p.reader_id),
    el('td', {}, p.bib || '?'),
    el('td', { class: 'mono' }, p.epc),
    el('td', { class: 'num' }, String(p.read_count)),
    // max(0, ..): a wall-clock step during a pass can make last < first
    el('td', { class: 'num' }, Math.max(0, p.last_ms - p.first_ms) + ' ms'))));
}

poll();
setInterval(poll, POLL_MS);
