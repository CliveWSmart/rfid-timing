// Results page: finish times, who has no result yet, unmatched tags. Refreshes every 2 seconds.
'use strict';

const REFRESH_MS = 2000;
let eventId = null;

function flash(text) {
  const f = $('flash');
  f.hidden = !text;
  f.className = 'flash bad';
  f.textContent = text || '';
}

// '2026-10-04 12:26:40.123' -> '12:26:40.123' (time of day, South African time)
const clockTime = (ms) => fmtDateTime(ms).slice(11);

const readerNames = new Map();   // reader id -> name (from the poll)

function renderFinished(r) {
  const total = r.finish_readers.length;
  const rows = r.finished.map((f) => el('tr', {},
    el('td', { class: 'num' }, String(f.position)),
    el('td', { class: 'num' }, String(f.bib)),
    el('td', {}, f.name), el('td', {}, f.gender), el('td', {}, f.category),
    el('td', { class: 'mono time' }, f.time),
    el('td', { class: 'mono dim' }, clockTime(f.crossing_ms)),
    // One antenna is enough (a runner on the far left may miss the others), so fewer readers is not a warning.
    el('td', { class: 'dim', title: f.readers.map((id) => readerNames.get(id) || 'Reader ' + id).join(', ') },
      `${f.readers.length} of ${total}`),
    el('td', { class: 'dim' }, [f.extra_crossings ? `+${f.extra_crossings} more crossing(s)` : '', f.too_early ? `${f.too_early} too early` : ''].filter(Boolean).join(', '))));
  return el('div', { class: 'panel' }, el('h3', {}, `Results (${r.finished.length} of ${r.participants} finished)`),
    el('div', { class: 'table-wrap' }, el('table', {},
      el('thead', {}, el('tr', {}, el('th', { class: 'num' }, 'Pos'), el('th', { class: 'num' }, 'Bib'), el('th', {}, 'Name'), el('th', {}, 'Gender'),
        el('th', {}, 'Category'), el('th', {}, 'Time'), el('th', {}, 'Clock time'), el('th', {}, 'Readers'), el('th', {}, 'Notes'))),
      el('tbody', {}, ...(rows.length ? rows : [el('tr', {}, el('td', { colspan: 9, class: 'muted' }, 'Nobody has finished yet.'))])))));
}

function renderNoResult(r) {
  if (!r.no_result.length) return '';
  return el('div', { class: 'panel' }, el('h3', {}, `No result yet (${r.no_result.length})`),
    el('p', { class: 'muted small' }, '"No tag linked" means this participant cannot be timed: link a tag on the Participants page.'),
    el('div', { class: 'table-wrap' }, el('table', {},
      el('thead', {}, el('tr', {}, el('th', { class: 'num' }, 'Bib'), el('th', {}, 'Name'), el('th', {}, 'Category'), el('th', {}, 'Why'))),
      el('tbody', {}, ...r.no_result.map((p) => el('tr', {},
        el('td', { class: 'num' }, String(p.bib)), el('td', {}, p.name), el('td', {}, p.category),
        el('td', { class: p.reason === 'no tag linked' ? 'warn-text' : 'dim' }, p.reason)))))));
}

function renderUnmatched(r) {
  if (!r.unmatched.length) return '';
  return el('div', { class: 'panel' }, el('h3', {}, `Unmatched tags (${r.unmatched.length})`),
    el('p', { class: 'muted small' }, 'Tags read at the finish that are not linked to any participant in this event. They are not in the results.'),
    el('div', { class: 'table-wrap' }, el('table', {},
      el('thead', {}, el('tr', {}, el('th', {}, 'EPC'), el('th', {}, 'First seen'), el('th', { class: 'num' }, 'Passes'), el('th', { class: 'num' }, 'Reads'), el('th', {}, 'Readers'))),
      el('tbody', {}, ...r.unmatched.map((u) => el('tr', {},
        el('td', { class: 'mono' }, u.epc), el('td', { class: 'mono dim' }, clockTime(u.first_ms)),
        el('td', { class: 'num' }, String(u.passes)), el('td', { class: 'num' }, String(u.reads)),
        el('td', {}, u.readers.map((id) => readerNames.get(id) || 'Reader ' + id).join(', '))))))));
}

function renderSummary(r) {
  const e = r.event;
  const status = e.gun_ms === null ? ['Not started', 'pill'] : e.end_ms !== null ? ['Ended', 'pill warn'] : ['Running', 'pill ok'];
  const finishNames = r.finish_readers.map((id) => readerNames.get(id) || 'Reader ' + id).join(', ');
  return el('div', { class: 'status-line' }, el('span', { class: status[1] }, status[0]),
    el('span', {}, e.gun_ms === null ? 'No gun time yet' : 'Gun time ' + fmtDateTime(e.gun_ms)),
    el('span', { class: 'muted small' }, finishNames ? `Finish readers: ${finishNames}` : ''),
    el('span', { class: 'muted small' }, `Minimum finish time ${e.min_time_ms / 1000} s, merge window ${e.merge_window_ms / 1000} s`));
}

async function refresh() {
  if (eventId === null) return;
  try {
    const [r, poll] = await Promise.all([fetch(`api.php?a=results&event_id=${eventId}`).then((x) => x.json()), api('poll')]);
    for (const rd of poll.readers || []) readerNames.set(rd.id, rd.name);
    if (!r.ok) { flash(r.error); return; }
    flash('');
    const parts = [renderSummary(r)];
    if (r.status === 'no_finish_point') {
      parts.push(el('p', {}, 'This event has no finish timing point yet. ', el('a', { href: 'events.php' }, 'Add one on the Events page'), '.'));
    } else if (r.status === 'not_started') {
      parts.push(el('p', {}, 'The event has no gun time yet. ', el('a', { href: 'events.php' }, 'Start it on the Events page'), '.'));
    } else {
      parts.push(renderFinished(r), renderNoResult(r), renderUnmatched(r));
    }
    $('content').replaceChildren(...parts);
  } catch (e) {
    flash('The portal could not reach api.php');
  }
}

async function start() {
  let res;
  try { res = await api('events'); } catch (e) { flash('The portal could not reach api.php'); return; }
  if (!res.ok) { flash(res.error); return; }
  const sel = $('event-select');
  sel.replaceChildren(...res.events.map((e) => el('option', { value: e.id }, e.name + (e.date ? ` (${e.date})` : ''))));
  if (!res.events.length) {
    $('content').replaceChildren(el('p', {}, 'There are no events yet. ', el('a', { href: 'events.php' }, 'Create one on the Events page'), '.'));
    return;
  }
  let saved = NaN;
  try { saved = Number(localStorage.getItem('rfid.eventId')); } catch (e) { /* storage can be blocked */ }
  eventId = res.events.some((e) => e.id === saved) ? saved : res.events[0].id;
  sel.value = String(eventId);
  setCsvLink();
  refresh();
  setInterval(refresh, REFRESH_MS);
}

function setCsvLink() {
  const a = $('csv');
  a.href = `api.php?a=results_csv&event_id=${eventId}`;
  a.hidden = false;
}

$('event-select').addEventListener('change', (e) => {
  eventId = Number(e.target.value);
  try { localStorage.setItem('rfid.eventId', String(eventId)); } catch (err) { /* ignore */ }
  setCsvLink();
  refresh();
});

start();
