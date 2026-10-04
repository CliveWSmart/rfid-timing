// Participants page: CSV import, participant list, tag overrides. Plain JS, no libraries.
'use strict';

const state = { events: [], eventId: null, participants: [], readers: [], readerId: null, busy: false };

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
    state.participants = res.participants;
    const poll = await api('poll');            // which readers are online (for Read tag)
    state.readers = poll.readers || [];
  } catch (e) { flash('The portal could not reach api.php', false); return; }
  const saved = Number(localStorage.getItem('rfid.readerId'));
  const online = state.readers.filter((r) => r.online);
  state.readerId = online.some((r) => r.id === saved) ? saved : (online[0] ? online[0].id : null);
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
    if (res) {
      flash(`Imported ${res.imported} participants.`
        + (res.tags_linked ? ` ${res.tags_linked} permanent tag(s) linked${res.tags_moved ? ` (${res.tags_moved} moved from another bib)` : ''}.` : '')
        + (res.dropped_links ? ` ${res.dropped_links} tag link(s) were removed because their bibs are no longer in the list.` : ''), true);
      file.value = ''; loadParticipants();
    }
  } }, 'Import (replaces the list)');
  return el('div', { class: 'panel' }, el('h3', {}, 'Import from CSV'),
    el('p', { class: 'muted small' },
      'The first row must be a header with the columns bib and name (or first_name and last_name); gender (M, F or X) and category are optional. ' +
      'Optional tag column (call it tag, epc or permanent_tag): the EPC of a tag the participant owns, in hex; several tags separated by |. ' +
      'Those tags are linked as permanent tags. ' +
      'Comma or semicolon separated (Excel\'s "CSV" works). Importing replaces the whole list for this event; tags you linked with Read tag stay linked to the same bib. ' +
      'If anything in the file is wrong, nothing is imported and you are told which rows to fix.'),
    el('pre', { class: 'sample' }, 'bib,name,gender,category,tag\n12,Anna Smith,F,Senior,E200341201000010\n13,Jan Botha,M,Vet 40,'),
    el('div', { class: 'status-line' }, file, go));
}

// Read the tag held against the chosen reader and link it to this participant.
async function readTag(p, permanent) {
  if (state.readerId === null) { flash('No reader is online. Start the collector and check the reader is connected.', false); return; }
  if (state.busy) return;
  state.busy = true;
  document.querySelectorAll('.read-btn').forEach((b) => { b.disabled = true; });
  const reader = state.readers.find((r) => r.id === state.readerId);
  flash(`Reading the tag at ${reader ? reader.name : 'the reader'} for ${p.name}…`, true);
  const res = await save('tag_read', { event_id: state.eventId, bib: p.bib, reader_id: state.readerId, permanent });
  state.busy = false;
  if (res) {
    flash(res.already ? `That tag was already linked to ${p.name}.` : `Linked tag ${res.epc} to ${p.name} (bib ${p.bib}).`, true, res.warnings);
    loadParticipants();
  } else {
    document.querySelectorAll('.read-btn').forEach((b) => { b.disabled = false; });
  }
}

function renderList() {
  const filter = el('input', { type: 'text', placeholder: 'Filter by bib, name or category', class: 'wide' });
  const body = el('tbody');
  const linked = state.participants.filter((p) => p.tags.length).length;

  const draw = () => {
    const q = filter.value.trim().toLowerCase();
    const rows = state.participants.filter((p) => !q || `${p.bib} ${p.name} ${p.category}`.toLowerCase().includes(q));
    body.replaceChildren(...(rows.length ? rows.map((p) => el('tr', {},
      el('td', { class: 'num' }, String(p.bib)), el('td', {}, p.name), el('td', {}, p.gender), el('td', {}, p.category),
      el('td', {}, p.tags.length ? el('div', {}, ...p.tags.map((t) => el('div', { class: 'tagline' },
        el('span', { class: 'mono', title: t.tid ? 'TID ' + t.tid : 'TID not read' }, t.epc),
        t.kind === 'permanent' ? el('span', { class: 'pill' }, 'permanent') : '',
        el('button', { class: 'danger small-btn', title: 'Unlink this tag', onclick: async () => {
          if (confirm(`Unlink tag ${t.epc} from ${p.name}?`) && await save('tag_unlink', { event_id: state.eventId, epc: t.epc })) loadParticipants();
        } }, '✕')))) : el('span', { class: 'muted' }, 'no tag')),
      el('td', {}, el('button', { class: 'read-btn', onclick: () => readTag(p, false) }, 'Read tag'), ' ',
        el('button', { class: 'read-btn', title: 'A tag the participant owns and keeps', onclick: () => readTag(p, true) }, 'Read permanent tag'))))
      : [el('tr', {}, el('td', { colspan: 6, class: 'muted' }, state.participants.length ? 'No match.' : 'No participants yet.'))]));
    if (state.readerId === null) body.querySelectorAll('.read-btn').forEach((b) => { b.disabled = true; });
  };
  filter.addEventListener('input', draw);
  draw();

  const readerSel = el('select', {}, ...(state.readers.length ? state.readers.map((r) => {
    const o = el('option', { value: r.id }, r.name + (r.online ? '' : ' (offline)'));
    o.disabled = !r.online;
    return o;
  }) : [el('option', { value: '' }, 'collector not running')]));
  if (state.readerId !== null) readerSel.value = String(state.readerId);
  readerSel.disabled = state.readerId === null;
  readerSel.addEventListener('change', () => {
    state.readerId = Number(readerSel.value);
    try { localStorage.setItem('rfid.readerId', String(state.readerId)); } catch (e) { /* storage can be blocked */ }
  });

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

  return el('div', { class: 'panel' }, el('h3', {}, `Participants (${state.participants.length}), tags linked: ${linked}`),
    el('p', { class: 'muted small' },
      'Hold one tag against the reader below and click Read tag next to the participant. Only linked tags count in the results. ' +
      '"Read permanent tag" is for a tag the participant owns. A reader that is timing a running event cannot be used.'),
    el('div', { class: 'status-line' }, el('label', { class: 'muted' }, 'Reader for Read tag'), readerSel, filter),
    el('div', { class: 'table-wrap' }, el('table', {},
      el('thead', {}, el('tr', {}, el('th', { class: 'num' }, 'Bib'), el('th', {}, 'Name'), el('th', {}, 'Gender'), el('th', {}, 'Category'), el('th', {}, 'Tag (EPC)'), el('th', {}, ''))),
      body)),
    el('h3', { class: 'sub' }, 'Add a participant'), add);
}

function render() { $('content').replaceChildren(renderImport(), renderList()); }

$('event-select').addEventListener('change', (e) => {
  state.eventId = Number(e.target.value);
  try { localStorage.setItem('rfid.eventId', String(state.eventId)); } catch (err) { /* storage can be blocked */ }
  flash('');
  loadParticipants();
});

loadEvents();
