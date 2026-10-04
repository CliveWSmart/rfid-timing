// Helpers shared by all portal pages. Plain JS, no libraries.
'use strict';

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

// POST when a body is given. api.php always answers JSON, including errors.
async function api(action, body) {
  const opt = body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {};
  const r = await fetch('api.php?a=' + action, opt);
  return r.json();   // api.php always answers JSON, including errors
}


const $ = (id) => document.getElementById(id);

// South Africa is UTC+2 all year (no daylight saving), so a fixed offset is exact.
const SAST_OFFSET_MS = 2 * 3600 * 1000;

// 1791100000000 -> '2026-10-04 12:26:40.000' (Africa/Johannesburg)
function fmtDateTime(ms) {
  const p = Object.fromEntries(new Intl.DateTimeFormat('en-ZA', {
    timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', fractionalSecondDigits: 3, hour12: false,
  }).formatToParts(new Date(ms)).map((x) => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}:${p.second}.${p.fractionalSecond}`;
}

// '2026-10-04 12:26:40.123' (Africa/Johannesburg) -> UTC ms, or null if it isn't that format.
function parseDateTime(text) {
  const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,3}))?$/.exec(text.trim());
  if (!m) return null;
  const ms = Number((m[7] || '0').padEnd(3, '0'));
  const t = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6], ms) - SAST_OFFSET_MS;
  return Number.isNaN(t) ? null : t;
}
