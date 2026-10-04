// Readers page: edit names/addresses, enable or disable, add a reader. Plain JS, no libraries.
// The collector reads this list when it starts, so changes apply after a restart.
'use strict';

function flash(text, ok) {
  const f = $('flash');
  f.hidden = !text;
  f.className = 'flash ' + (ok ? 'ok' : 'bad');
  f.textContent = text || '';
}

async function save(body) {
  try {
    const res = await api('reader_save', body);
    if (!res.ok) { flash('Not saved: ' + res.error, false); return null; }
    return res;
  } catch (e) { flash('Not saved: the portal could not reach api.php', false); return null; }
}

// One editable row. `r` is null for the "add a reader" row.
function rowFor(r) {
  const name = el('input', { type: 'text', maxlength: 50, value: r ? r.name : '', placeholder: 'e.g. Registration desk' });
  const ip = el('input', { type: 'text', value: r ? r.ip : '', placeholder: '192.168.1.6', class: 'narrow-ip' });
  const port = el('input', { type: 'text', value: r ? String(r.port) : '6000', class: 'narrow' });
  const enabled = el('input', { type: 'checkbox' });
  enabled.checked = r ? r.enabled : true;
  const btn = el('button', { class: r ? '' : 'primary', onclick: async () => {
    const res = await save({ ...(r ? { id: r.id } : {}), name: name.value, ip: ip.value, port: Number(port.value), enabled: enabled.checked });
    if (res) {
      flash((r ? 'Saved. ' : 'Reader added. ') + (res.warning ? res.warning + ' ' : '') + 'Restart the collector for the change to take effect.', true);
      load(true);
    }
  } }, r ? 'Save' : 'Add reader');
  const status = !r ? '' : !r.running ? el('span', { class: 'pill' }, r.enabled ? 'not loaded' : 'disabled')
    : el('span', { class: 'pill ' + (r.online ? 'ok' : 'bad') }, r.online ? 'online' : 'offline');
  return el('tr', {}, el('td', { class: 'num' }, r ? String(r.id) : 'new'), el('td', {}, name), el('td', {}, ip), el('td', {}, port),
    el('td', {}, enabled), el('td', {}, status, r && r.restart_needed ? el('span', { class: 'pill warn' }, 'restart needed') : ''), el('td', {}, btn));
}

async function load(keepFlash) {
  let res;
  try { res = await api('readers_list'); } catch (e) { flash('The portal could not reach api.php', false); return; }
  if (!res.ok) { flash(res.error, false); return; }
  if (!keepFlash) flash('');
  $('content').replaceChildren(el('div', { class: 'panel' }, el('h3', {}, 'Readers'),
    el('p', { class: 'muted small' },
      'Changes are saved to the database; the collector reads this list when it starts, so restart it afterwards (Ctrl-C, then start it again). ' +
      'Each reader accepts only one connection, so two readers must never share an address. A reader\'s IP address itself cannot be changed from here: ' +
      'that is set on the reader. A spare reader (for example at the registration desk) lets you link tags without pausing the finish readers.'),
    !res.collector_ok ? el('p', { class: 'warn-text small' }, 'The collector is not running, so live status and "restart needed" are not shown.') : '',
    el('div', { class: 'table-wrap' }, el('table', {},
      el('thead', {}, el('tr', {}, el('th', { class: 'num' }, 'Id'), el('th', {}, 'Name'), el('th', {}, 'IP address'), el('th', {}, 'Port'),
        el('th', {}, 'Enabled'), el('th', {}, 'Status'), el('th', {}, ''))),
      el('tbody', {}, ...res.readers.map(rowFor), rowFor(null))))));
}

load();
