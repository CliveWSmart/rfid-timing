// Events page: event details, gun time and timing points. Plain JS, no libraries.
// Only finish timing points for now (start/split are in the database for later).
'use strict';

const DEFAULTS = { pass_gap_ms: 3000, min_time_ms: 60000, merge_window_ms: 5000 };
const state = { events: [], readers: [], selected: null, now: 0 };   // selected: event id, or 'new'

function flash(text, ok) {
  const f = $('flash');
  f.hidden = !text;
  f.textContent = text || '';
  f.className = 'flash ' + (ok ? 'ok' : 'bad');
}

// Send a write to api.php; show the error if it fails. Returns the reply, or null on failure.
async function save(action, body) {
  try {
    const res = await api(action, body);
    if (!res.ok) { flash('Not saved: ' + res.error, false); return null; }
    return res;
  } catch (e) {
    flash('Not saved: the portal could not reach api.php', false);
    return null;
  }
}

async function load(selectId) {
  try {
    const res = await api('events');
    if (!res.ok) { flash(res.error, false); $('editor').replaceChildren(); return; }
    state.events = res.events; state.readers = res.readers; state.now = res.now_ms;
  } catch (e) {
    flash('The portal could not reach api.php', false);
    return;
  }
  if (selectId !== undefined) state.selected = selectId;
  const hash = Number((location.hash.match(/event=(\d+)/) || [])[1]);
  let remembered = NaN;
  try { remembered = Number(localStorage.getItem('rfid.eventId')); } catch (e) { /* storage can be blocked */ }
  if (state.selected === null) {
    state.selected = state.events.find((e) => e.id === hash)?.id ?? state.events.find((e) => e.id === remembered)?.id ?? state.events[0]?.id ?? 'new';
  }
  if (state.selected !== 'new' && !state.events.some((e) => e.id === state.selected)) state.selected = state.events[0]?.id ?? 'new';
  renderSelect();
  renderEditor();
}

function renderSelect() {
  const sel = $('event-select');
  sel.replaceChildren(...state.events.map((e) => el('option', { value: e.id }, e.name + (e.date ? ` (${e.date})` : ''))));
  if (state.selected === 'new') sel.append(el('option', { value: 'new' }, '— new event —'));
  sel.value = String(state.selected);
  sel.disabled = !state.events.length && state.selected === 'new';
}

const seconds = (ms) => String(ms / 1000);
const toMs = (text) => { const n = parseFloat(text); return Number.isFinite(n) && n >= 0 ? Math.round(n * 1000) : null; };

function field(label, input) { return el('label', { class: 'field' }, label, input); }

function renderEditor() {
  const ev = state.selected === 'new' ? null : state.events.find((e) => e.id === state.selected);
  const panels = [renderDetails(ev)];
  if (ev) panels.push(renderGun(ev), renderTimingPoints(ev));
  $('editor').replaceChildren(...panels);
}

function renderDetails(ev) {
  const name = el('input', { type: 'text', maxlength: 100, value: ev ? ev.name : '' });
  const date = el('input', { type: 'text', placeholder: 'YYYY-MM-DD', value: ev?.date || '', class: 'date' });
  const min = el('input', { type: 'text', value: seconds(ev ? ev.min_time_ms : DEFAULTS.min_time_ms), class: 'narrow' });
  const gap = el('input', { type: 'text', value: seconds(ev ? ev.pass_gap_ms : DEFAULTS.pass_gap_ms), class: 'narrow' });
  const merge = el('input', { type: 'text', value: seconds(ev ? ev.merge_window_ms : DEFAULTS.merge_window_ms), class: 'narrow' });
  const saveBtn = el('button', { class: 'primary', onclick: async () => {
    const body = { name: name.value, date: date.value, min_time_ms: toMs(min.value),
      pass_gap_ms: toMs(gap.value), merge_window_ms: toMs(merge.value) };
    if (Object.values(body).includes(null)) { flash('The time fields must be numbers of seconds, e.g. 60 or 2.5.', false); return; }
    if (ev) body.id = ev.id;
    const res = await save('event_save', body);
    if (res) { flash('Event saved.', true); load(res.id); }
  } }, ev ? 'Save details' : 'Create event');
  return el('div', { class: 'panel' }, el('h3', {}, ev ? 'Details' : 'New event'),
    field('Name', name), field('Date', date), el('br'),
    field('Minimum finish time (s)', min), field('Pass gap (s)', gap), field('Merge window (s)', merge),
    el('p', { class: 'muted small' },
      'Minimum finish time: a finish crossing earlier than gun time + this is ignored. ' +
      'Pass gap: reads of a tag closer than this form one pass; the collector picks it up when it restarts. ' +
      'Merge window: passes from the readers at one timing point within this time count as one crossing.'),
    saveBtn);
}

function renderGun(ev) {
  const started = ev.gun_ms !== null, ended = ev.end_ms !== null;
  const status = !started ? ['Not started', 'pill'] : ended ? ['Ended', 'pill warn'] : ['Running', 'pill ok'];
  const edit = el('input', { type: 'text', class: 'wide', placeholder: 'YYYY-MM-DD HH:MM:SS.mmm', hidden: '' });
  const editRow = el('div', { class: 'status-line', hidden: '' }, edit,
    el('button', { class: 'primary', onclick: async () => {
      const t = parseDateTime(edit.value);
      if (t === null) { flash('Gun time must look like 2026-10-04 09:30:00.000 (South African time).', false); return; }
      if (await save('event_gun', { id: ev.id, gun_ms: t })) { flash('Gun time saved.', true); load(); }
    } }, 'Save gun time'),
    el('button', { onclick: () => { editRow.hidden = true; } }, 'Cancel'));
  return el('div', { class: 'panel' }, el('h3', {}, 'Gun time'),
    el('div', { class: 'status-line' }, el('span', { class: status[1] }, status[0]),
      el('strong', {}, started ? fmtDateTime(ev.gun_ms) : 'no gun time yet'),
      ended ? el('span', { class: 'muted' }, 'ended ' + fmtDateTime(ev.end_ms)) : ''),
    el('div', { class: 'status-line' },
      el('button', { class: 'primary', onclick: async () => {
        if (started && !confirm('This event already has a gun time. Replace it with the current time?')) return;
        if (await save('event_gun', { id: ev.id, now: true })) { flash('Gun time recorded.', true); load(); }
      } }, started ? 'Restart: gun time = now' : 'Start: gun time = now'),
      el('button', { onclick: () => { edit.value = started ? fmtDateTime(ev.gun_ms) : ''; editRow.hidden = false; edit.hidden = false; edit.focus(); } }, 'Edit gun time'),
      started ? el('button', { class: 'danger', onclick: async () => {
        if (confirm('Clear the gun time? Results will be empty until it is set again.') && await save('event_gun', { id: ev.id, gun_ms: null })) load();
      } }, 'Clear') : '',
      started && !ended ? el('button', { onclick: async () => {
        if (confirm('End this event now? Passes after this moment will no longer count. You can reopen it.') && await save('event_end', { id: ev.id, end: true })) load();
      } }, 'End event') : '',
      ended ? el('button', { onclick: async () => { if (await save('event_end', { id: ev.id, end: false })) load(); } }, 'Reopen') : ''),
    editRow,
    el('p', { class: 'muted small' }, 'Times are South African time. "Now" uses this computer\'s clock; you can correct it afterwards with Edit.'));
}

// One timing point: name + the readers that belong to it.
function tpForm(ev, tp) {
  const name = el('input', { type: 'text', maxlength: 100, value: tp ? tp.name : '', placeholder: 'e.g. Finish' });
  const boxes = state.readers.map((r) => {
    const cb = el('input', { type: 'checkbox', value: r.id });
    cb.checked = !!tp && tp.reader_ids.includes(r.id);
    return { r, cb };
  });
  const checks = el('div', { class: 'checks' }, ...boxes.map(({ r, cb }) => el('label', {}, cb, r.name)));
  const ids = () => boxes.filter((b) => b.cb.checked).map((b) => b.r.id);
  const wrap = el('div', { class: tp ? 'tp' : '' }, field('Name', name), el('br'), el('span', { class: 'muted small' }, 'Readers at this timing point:'), checks);
  return { wrap, name, ids };
}

function renderTimingPoints(ev) {
  const rows = ev.timing_points.map((tp) => {
    const f = tpForm(ev, tp);
    f.wrap.append(
      el('button', { onclick: async () => {
        if (await save('tp_save', { event_id: ev.id, id: tp.id, name: f.name.value, reader_ids: f.ids() })) { flash('Timing point saved.', true); load(); }
      } }, 'Save'), ' ',
      el('button', { class: 'danger', onclick: async () => {
        if (confirm(`Delete timing point "${tp.name}"?`) && await save('tp_delete', { id: tp.id })) load();
      } }, 'Delete'));
    return f.wrap;
  });
  const add = tpForm(ev, null);
  add.name.value = ev.timing_points.length ? '' : 'Finish';
  add.wrap.className = 'tp';
  add.wrap.append(el('button', { class: 'primary', onclick: async () => {
    if (await save('tp_save', { event_id: ev.id, name: add.name.value, reader_ids: add.ids() })) { flash('Timing point added.', true); load(); }
  } }, 'Add finish timing point'));
  return el('div', { class: 'panel' }, el('h3', {}, 'Finish timing points'),
    el('p', { class: 'muted small' }, 'Tick every reader at the finish line. Passes from these readers are merged into one crossing per runner. Start and split points can be added later.'),
    ...rows, add.wrap);
}

$('event-select').addEventListener('change', (e) => {
  state.selected = e.target.value === 'new' ? 'new' : Number(e.target.value);
  location.hash = state.selected === 'new' ? '' : 'event=' + state.selected;
  if (state.selected !== 'new') { try { localStorage.setItem('rfid.eventId', String(state.selected)); } catch (err) { /* ignore */ } }
  flash('');
  renderEditor();
});
$('new-event').addEventListener('click', () => { state.selected = 'new'; flash(''); renderSelect(); renderEditor(); });

load(null);
