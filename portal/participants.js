// Participants page: CSV import, participant list, tag overrides. Plain JS, no libraries.
'use strict';

const state = { events: [], eventId: null, participants: [], tags: [] };

function flash(text, ok, details) {
  const f = $('flash');
  f.hidden = !text;
  f.className = 'flash ' + (ok ? 'ok' : 'bad');
  f.replaceChildren(text || '');
  if (details && details.length) f.append(el('ul', {}, ...details.map((d) => el('li', {}, d))));
}

// Send a write to api.php; show the problem if it fails. Returns the reply, or null on failure.
async function save(action, body) {
  try {
    const res = await api(action, body);
    if (!res.ok) { flash(res.error, false, res.details && res.more ? [...res.details, `…and ${res.more} more`] : res.details); return null; }
    return res;
  } catch (e) {
    flash('The portal could not reach api.php', false);
    return null;
  }
}

async function loadEvents() {
  try {
    const res = await api('events');
    if (!res.ok) { flash(res.error, false); return; }
    state.events = res.events;
  } catch (e) { flash('The portal could not reach api.php', false); return; }
  const sel = $('event-select');
  sel.replaceChildren(...state.events.map((e) => el('option', { value: e.id }, e.name + (e.date ? ` (${e.date})` : ''))));
  if (!state.events.length) {
    $('content').replaceChildren(el('p', {}, 'There are no events yet. ', el('a', { href: 'events.php' }, 'Create one on the Events page'), ' first.'));
    return;
  }
  const saved = Number(localStorage.getItem('rfid.eventId'));
  state.eventId = state.events.some((e) => e.id === saved) ? saved : state.events[0].id;
  sel.value = String(state.eventId);
  loadParticipants();
}

async function loadParticipants() {
  try {
    const res = await fetch(`api.php?a=participants&event_id=${state.eventId}`).then((r) => r.json());
    if (!res.ok) { flash(res.error, false); return; }
    state.participants = res.participants; state.tags = res.tags;
  } catch (e) { flash('The portal could not reach api.php', false); return; }
  render();
}

// CSV files from Excel are usually UTF-8, but "CSV (Comma delimited)" on Windows is Windows-1252
// (accented letters break in UTF-8). Try UTF-8 strictly, then fall back.
async function readCsvFile(file) {
  const bytes = await file.arrayBuffer();
  try { return new TextDecoder('utf-8', { fatal: true }).decode(bytes); }
  catch (e) { return new TextDecoder('windows-1252').decode(bytes); }
}

function renderImport() {
  const file = el('input', { type: 'file', accept: '.csv,.txt,text/csv' });
  const go = el('button', { class: 'primary', onclick: async () => {
    if (!file.files.length) { flash('Choose a CSV file first.', false); return; }
    if (state.participants.length &&
        !confirm(`This replaces the ${state.participants.length} participants already in this event. Continue?`)) return;
    go.disabled = true;
    const res = await save('participants_import', { event_id: state.eventId, csv: await readCsvFile(file.files[0]) });
    go.disabled = false;
    if (res) { flash(`Imported ${res.imported} participants.`, true); file.value = ''; loadParticipants(); }
  } }, 'Import (replaces the list)');
  return el('div', { class: 'panel' }, el('h3', {}, 'Import from CSV'),
    el('p', { class: 'muted small' },
      'The first row must be a header with the columns bib and name (or first_name and last_name); gender (M, F or X) and category are optional. ' +
      'Comma or semicolon separated (Excel\'s "CSV" works). Importing replaces the whole list for this event. ' +
      'If anything in the file is wrong, nothing is imported and you are told which rows to fix.'),
    el('pre', { class: 'sample' }, 'bib,name,gender,category\n12,Anna Smith,F,Senior\n13,Jan Botha,M,Vet 40'),
    el('div', { class: 'status-line' }, file, go));
}

function renderList() {
  const filter = el('input', { type: 'text', placeholder: 'Filter by bib, name or category', class: 'wide' });
  const body = el('tbody');
  const draw = () => {
    const q = filter.value.trim().toLowerCase();
    const rows = state.participants.filter((p) => !q || `${p.bib} ${p.name} ${p.category}`.toLowerCase().includes(q));
    body.replaceChildren(...(rows.length ? rows.map((p) => el('tr', {},
      el('td', { class: 'num' }, String(p.bib)), el('td', {}, p.name), el('td', {}, p.gender), el('td', {}, p.category),
      el('td', {}, el('button', { class: 'danger', onclick: async () => {
        if (confirm(`Remove ${p.name} (bib ${p.bib})?`) && await save('participant_delete', { id: p.id })) loadParticipants();
      } }, 'Remove'))))
      : [el('tr', {}, el('td', { colspan: 5, class: 'muted' }, state.participants.length ? 'No match.' : 'No participants yet.'))]));
  };
  filter.addEventListener('input', draw);
  draw();

  const bib = el('input', { type: 'text', class: 'narrow', placeholder: 'bib' });
  const name = el('input', { type: 'text', placeholder: 'name' });
  const gender = el('select', {}, ...['', 'M', 'F', 'X'].map((g) => el('option', { value: g }, g || '—')));
  const cat = el('input', { type: 'text', class: 'narrow', placeholder: 'category' });
  const add = el('div', { class: 'status-line' }, bib, name, gender, cat,
    el('button', { onclick: async () => {
      if (await save('participant_add', { event_id: state.eventId, bib: bib.value, name: name.value, gender: gender.value, category: cat.value })) {
        flash('Participant added.', true); loadParticipants();
      }
    } }, 'Add participant'));

  return el('div', { class: 'panel' }, el('h3', {}, `Participants (${state.participants.length})`),
    add, el('div', { class: 'status-line' }, filter),
    el('div', { class: 'table-wrap' }, el('table', {},
      el('thead', {}, el('tr', {}, el('th', { class: 'num' }, 'Bib'), el('th', {}, 'Name'), el('th', {}, 'Gender'), el('th', {}, 'Category'), el('th', {}, ''))),
      body)));
}

function renderTags() {
  const epc = el('input', { type: 'text', class: 'wide', placeholder: 'EPC in hex, e.g. E200341201000000' });
  const bib = el('input', { type: 'text', class: 'narrow', placeholder: 'bib' });
  const tid = el('input', { type: 'text', class: 'wide', placeholder: 'TID (optional, for your records)' });
  const rows = state.tags.map((t) => el('tr', {},
    el('td', { class: 'mono' }, t.epc), el('td', { class: 'num' }, String(t.bib)), el('td', { class: 'mono' }, t.tid || ''),
    el('td', {}, el('button', { class: 'danger', onclick: async () => {
      if (confirm('Remove this override?') && await save('tag_delete', { epc: t.epc })) loadParticipants();
    } }, 'Remove'))));
  return el('div', { class: 'panel' }, el('h3', {}, 'Tag overrides'),
    el('p', { class: 'muted small' },
      'Normally a tag\'s EPC is read as text: 3030303032000000 is "00002", bib 2. Add an override only for a tag that doesn\'t follow that ' +
      'rule. Overrides apply to every event. The EPC is shown on the Live page and in Test read.'),
    el('div', { class: 'status-line' }, epc, bib, tid, el('button', { onclick: async () => {
      if (await save('tag_add', { epc: epc.value, bib: Number(bib.value), tid: tid.value })) { flash('Override saved.', true); loadParticipants(); }
    } }, 'Add override')),
    state.tags.length ? el('div', { class: 'table-wrap' }, el('table', {},
      el('thead', {}, el('tr', {}, el('th', {}, 'EPC'), el('th', { class: 'num' }, 'Bib'), el('th', {}, 'TID'), el('th', {}, ''))),
      el('tbody', {}, ...rows))) : el('p', { class: 'muted small' }, 'No overrides.'));
}

function render() { $('content').replaceChildren(renderImport(), renderList(), renderTags()); }

$('event-select').addEventListener('change', (e) => {
  state.eventId = Number(e.target.value);
  try { localStorage.setItem('rfid.eventId', String(state.eventId)); } catch (err) { /* storage can be blocked */ }
  flash('');
  loadParticipants();
});

loadEvents();
