# RFID Timing System — Specification v0.2

Owner: Clive · v0.1 2026-10-04 · v0.2 2026-10-04

Status: Phases 1–3 are built and were confirmed on the real readers. Cloud sync (Phase 4) is deferred until hosting exists; tag programming (Phase 5) is dropped. Where this document says **Built**, it describes the code in this repository; **Deferred** and **Not built** are called out. `NOTES.md` records the day-to-day decisions, `SETUP.md` how to run an event, `CLAUDE.md` the rules for working on the code.

## 0. What changed from v0.1

Changes requested by Clive during construction, and what they replaced.

1. **Tags are identified by EPC and linked to participants per event.** The v0.1 idea that the EPC text equals the bib ("00002") is gone, along with the tag-override table. Tags come from the supplier with unique EPCs. A participant gets a tag by a **Read tag** button (a reader reads the tag held against it and links it), or, for tags the participant owns (**permanent tags**), from a `tag` column in the participants CSV. **Only linked tags count**; anything else is listed as "unmatched".
2. **Three readers sit together at the finish** (one antenna left, one right, one overhead) so a tag is never missed. One antenna seeing a tag is enough; a runner on the far left may not trigger the others. Passes from all finish readers for one participant **merge into one crossing**; its time is the earliest first read (section 5.4). A timing point can therefore have several readers (v0.1 had one).
3. **Finish timing only for now.** Start mats and interim points (mat-to-mat timing) are wanted later; the schema already supports them.
4. **Results details:** times truncated to tenths, tied times share a position, later crossings are listed but do not count, a "no result yet" list with reasons, an "unmatched tags" list, CSV export (opens correctly in Clive's Excel).
5. **No frameworks.** The portal is plain PHP 8 + PDO SQLite and vanilla JavaScript; the "JSON form framework" mentioned in v0.1 is not used. The collector uses only the Python standard library.
6. **Participants CSV is tolerant:** comma or semicolon, UTF-8 or Windows-1252, `name` or `first_name`+`last_name`, Excel's "every row is one quoted cell" files, and an optional `tag` column.
7. **Readers screen**, including adding a spare reader (for example at the registration desk, so linking tags never pauses a finish reader).
8. **Clock.** WSL is only the development machine; production is a Linux laptop or Raspberry Pi. Wall-clock steps are detected and warned about, not worked around. The portal also warns when the clock is not synchronised with a time server.
9. **Deployment and cloud:** a systemd unit, installer, backup script and setup guide were provided; the live hosting and cloud database are deferred ("much later").

## 1. Purpose

Use three legacy UHF integrated RFID readers for race/bib timing. Deliver:

1. A **collector** (Python) that owns the reader connections, captures every tag read with a timestamp, and never loses data. **Built.**
2. A **local admin portal** (PHP + JS) to configure readers, watch live reads, manage events/participants, link tags, and view results. **Built.**
3. **Cloud sync** of reads/passes to a hosted backend when internet is available. **Deferred.**

Runtime at an event: one laptop (or Raspberry Pi) at the venue, readers on an isolated switch, internet optional.

## 2. Hardware — verified facts

Sections 2.1–2.7 were tested against Reader 03 on 2026-10-04 unless marked *(unverified)*. Section 2.8 lists what was verified later the same day while building the system.

### 2.1 Units

| Reader | IP | Port | Notes |
|---|---|---|---|
| Reader 01 | 192.168.1.3 | 6000 | working; its work mode differed from the others (see 2.8) |
| Reader 02 | 192.168.1.4 | 6000 | working |
| Reader 03 | 192.168.1.5 | 6000 | fully probed, S/N 13110109 |

Reader id = last IP octet − 2. The readers share the office LAN (192.168.1.x); .3–.5 are kept free of other devices. At venues, use an isolated switch on the same range. More readers can be added on the Readers page (ids follow on from the highest).

Reader board: UHFReader18-family, firmware 2.50, type 0x09, supports EPC Gen2 (ISO18000-6C) and ISO18000-6B. All three readers report firmware 2.50. Single built-in circular antenna each. Power 0–30 dBm, 1 dB steps; Clive has lowered the three readers (15 dBm, later 8 dBm), so check the power before an event.

Network: internal 3onedata serial-to-Ethernet module (MAC OUI 00:22:6F). Only TCP 6000 is open. IP settings are **not** configurable via the reader protocol and are out of scope. The module is assumed to accept **one TCP client at a time** (assumed, not tested with a second client) — the collector must be the only client.

Tags: button-and-wire UHF tags, Alien Higgs-3 chip (TID `E2 00 34 12 …`), USER memory present. Real tags have **unique supplier EPCs**. The early test tags were programmed with an ASCII bib as EPC, e.g. `30 30 30 30 32 00 00 00` = "00002"; that convention is no longer used by the software.

### 2.2 Frame format

Request: `Len | Adr | Cmd | Data… | CRC_LSB | CRC_MSB`
Response: `Len | Adr | Cmd | Status | Data… | CRC_LSB | CRC_MSB`

`Len` = number of bytes after the Len byte (includes CRC). `Adr` = 0x00 (reader's configured address; 0xFF broadcast is ignored for write commands — always use the real address).

CRC-16: preset 0xFFFF, polynomial 0x8408 (reflected), computed over `Len…last data byte`, sent LSB first.

```python
def crc16(b):
    c = 0xFFFF
    for x in b:
        c ^= x
        for _ in range(8):
            c = (c >> 1) ^ 0x8408 if c & 1 else c >> 1
    return bytes([c & 0xFF, c >> 8])
```

Verified example: `04 00 21 D9 6A` (get info).

### 2.3 Status codes

`00` OK · `01` inventory finished · `02` inventory timeout · `03` more data · `04` memory full · `F9` execution error · `FA` poor tag comms · `FB` no tag · `FC` tag error · `FD` length error · `FE` illegal command · `FF` parameter error. An unknown opcode returns a generic error frame with Cmd = 0x00.

### 2.4 Command set

| Cmd | Function | Data (request) | Status |
|---|---|---|---|
| 0x21 | Get reader info | — | verified; used by the collector |
| 0x2F | Set power | 1 byte, 0–30 dBm | verified (persists); used |
| 0x22 | Set frequency range | MaxFre, MinFre | verified; used |
| 0x25 | Set scan time | 1 byte, ×100 ms | verified; used |
| 0x24 | Set reader address | 1 byte | verified (same value only); not used |
| 0x33 | Beep/LED control | ActiveT, SilentT, Times | verified; used by the Beep button with values `01 01 01` *(units unverified)* |
| 0x35 | Set work mode | 6 bytes, see 2.6 | verified; used |
| 0x36 | Get work mode | — | verified; used |
| 0x01 | Inventory Gen2 (multi) | — | verified; used (answer mode) |
| 0x0F | Inventory Gen2 (single) | — | verified; not used |
| 0x50 | Inventory 6B | — | supported, no 6B tag to test; not used |
| 0x02 | Read tag memory | ENum, EPC, Mem, WordPtr, Num, Pwd[4] | verified (TID/USER/EPC); answer mode only (see 2.8); the collector reads the TID only |
| 0x0D | Check EAS | — | supported; not used |
| 0x04 | Write EPC | — | **dropped** (tag programming is not needed: tags are linked by their own EPC) |
| 0x28 | Set baud rate | **NEVER SEND** — breaks the module↔board link | |
| 0x05/0x06 | Kill / Lock | **NEVER SEND** | |

The code enforces this: only the commands marked "used" can be put on the wire; 0x28, 0x05 and 0x06 cannot be built at all.

### 2.5 Response layouts

Get info (0x21) data: `FwMaj FwMin Type Proto MaxFre MinFre Power ScanTime`
Example: `0D 00 21 00 02 50 09 03 3E 00 1E 0A 08 96` → fw 2.50, type 09, proto 03, maxfre 0x3E, minfre 0x00, power 30, scan 1000 ms.

Frequency bytes: bits 7–6 of MaxFre and MinFre form the band code; bits 5–0 are channel numbers. Band 0 (user band): f = 902.6 + N × 0.4 MHz. Full range: channels 0–62 (902.6–927.4 MHz). **South Africa target: channels 31–46 = 915.0–921.0 MHz** → send `22 2E 1F`. All three readers are set to this band. Other band codes *(unverified)*: 1 China, 2 US, 3 Korea, 4 EU (865.1 + N × 0.2).

Inventory (0x01) data: `Num | [EpcLen | EPC…]×Num`
Example: `0F 00 01 01 01 08 30 30 30 30 32 00 00 00 1F 17` → 1 tag, EPC "00002".

### 2.6 Work mode

Get (0x36) returns 12 bytes:
`WgMode WgDataInt WgPulseW WgPulseInt | ReadMode ModeState MemInven FirstAdr WordNum TagTime | Accuracy OffsetTime`

Set (0x35) takes the six bytes `ReadMode ModeState MemInven FirstAdr WordNum TagTime`.

ReadMode: `00` answer (poll only), `01` active (pushes reads), `02/03` trigger *(unverified)*.
ModeState bits: bit0 protocol (0 = Gen2), bit1 output (1 = RS232/485 → TCP), bit2 beeper (0 = on) *(bit2 unverified)*.
MemInven: `04` = multi-tag EPC inventory.
TagTime: duplicate filter in seconds — **has no effect on TCP output** (tested). De-dup in software.

Known-good values: active `35 01 02 04 02 04 00`, answer `35 00 02 04 02 04 00`.

### 2.7 Active-mode push frame

`0D 00 EE 00 <8-byte EPC> CRC CRC` — Cmd 0xEE, status 00. Length varies with EPC length, so parse by the Len byte. Measured rate: ~10–20 frames/s for one stationary tag. No RSSI, antenna number or timestamp.

Command replies arrive **interleaved** with push frames on the same socket, and the reader accepts the configuration commands (power, band, scan time, mode, info) while in active mode.

### 2.8 Verified while building (2026-10-04)

- **Read TID (0x02), Reader 03, answer mode.** Request data: `ENum | EPC | Mem | WordPtr | Num | Pwd[4]` with ENum = EPC length in 16-bit words (`04`), Mem `02` = TID, WordPtr `00`, Num `06` words, Pwd `00 00 00 00`. Exact frame `14 00 02 04 30 30 30 30 34 00 00 00 02 00 06 00 00 00 00 4A 23` → reply `11 00 02 00 E2 00 34 12 01 39 F1 00 0E 8A 88 A4 16 5A` (12 bytes of TID). Status `FB` = no tag.
- **Memory reads only work in answer mode.** In active mode the reader answers 0x02 with the generic error frame `05 00 00 FE …` (Cmd 00, status FE). So one-off inventory and TID reads switch the reader to answer mode and back (section 4.4). Reads are not collected during that window (about 1–3 s).
- Inventory (0x01) replies with status `01` (finished). What an empty field returns is unverified (the code treats `FB` or an empty list as "no tags").
- **ModeState bit1 decides whether reads reach the TCP port.** Reader 1 was found with work mode `ModeState 0, MemInven 1, WordNum 1`: it beeped on tags but sent nothing over TCP. Writing the known-good bytes (2.6) fixed it. The other two readers already had `02 04 02 04`.
- TagTime reads back inconsistently (`02` in answer mode right after `00` was written, `00` in active mode); it has no effect on TCP output, so it is not used for anything.
- The collector timestamps each TCP chunk on arrival, so tags reported in one reader burst share a timestamp (a few ms). Equal times are therefore possible and are treated as ties.
- The beep command's parameter units are unknown; the Beep button sends `01 01 01`.

## 3. Architecture

```
[Reader 01] [Reader 02] [Reader 03]        isolated switch, 192.168.1.x
      \          |          /              (finish: left, right, overhead)
       TCP 6000 (one client each)
               |
        ┌──────────────┐   SQLite (WAL)   ┌──────────────────┐
        │  Collector   │ ───────────────► │  PHP portal      │ ◄── browser
        │  (Python,    │ ◄── HTTP/JSON ── │  (plain PHP 8 +  │     (polls api.php
        │   asyncio)   │   127.0.0.1:8765 │   vanilla JS)    │      every 1-2 s)
        └──────────────┘                  └──────────────────┘
               │ outbox (deferred)
               ▼
        Cloud backend (PHP + MariaDB, xneelo) — HTTPS batch sync (deferred)
```

**Database:** one SQLite file (`data/rfid.db`, WAL mode) shared by the collector (writer of reads and passes) and the PHP portal (reads, and writes events, participants, tags, readers). The collector owns the schema and upgrades it when it starts (`PRAGMA user_version`, currently 2); the portal refuses to write to an older database. Keep the file on the Linux filesystem (not `/mnt/c`).

**Control path:** the portal never talks to readers directly. Config commands, Test read and Read tag go to the collector's local API, which sends them on the existing connection. Because of this the collector must be running whenever tags are read or settings changed.

`start.py` starts both processes with one command; `SETUP.md` covers running on a Linux laptop or Raspberry Pi.

## 4. Collector

Built. File layout: `rfidproto.py` (framing, CRC, parser, decoders, command allow-list), `collector.py` (everything else), `fake_reader.py` (simulator for tests), `test_rfid.py`.

### 4.1 Connection management
One asyncio task per enabled reader. Connect, read info (0x21) and work mode (0x36), store as reader state. Reconnect with backoff (1, 2, 5, 10 s, then every 10 s). Health check every 10 s: 0x21 and 0x36 (so the reported mode is never stale); three missed replies → mark offline and reconnect. Reader status (online/offline, last read time, reads/min, current config) is exposed via the API. The reader list is read from the `readers` table at start-up (changes need a restart); `--readers 3` limits which run.

### 4.2 Stream parser
Buffer the incoming bytes. Repeat: frame length = Len + 1; wait for the full frame; validate CRC. On a CRC failure, drop one byte and resync. A cheap plausibility check runs on a partly received frame (Len ≥ 5, Adr = 0x00, Status one of the codes in 2.3) so a junk byte cannot make the parser wait for up to 256 bytes and swallow good frames. Route `Cmd = 0xEE` to the read pipeline; anything else resolves the pending command. One outstanding command per reader, 2 s timeout, serialised. Never-send commands cannot be built.

### 4.3 Read pipeline
For every push frame, immediately insert into `raw_reads`: reader_id, EPC hex, wall-clock UTC timestamp (ms), monotonic ns, session id. Also append to a daily CSV (`data/reads-YYYY-MM-DD.csv`, UTC date) as a belt-and-braces backup. **Raw reads are never deleted or modified.**

Pass detection (software de-dup): a *pass* is a run of reads of the same EPC at the same reader with gaps < `pass_gap_ms` (default 3000; `--pass-gap-ms`, else the latest event's setting). Gaps are measured on the monotonic clock. When the gap expires, the pass is closed and stored with first_ms, last_ms and read_count; on a clean shutdown open passes are flushed. Pass time is the first read (the per-timing-point first/last/midpoint choice of v0.1 was **not built**: results use the merged crossing's earliest first read). Closed passes are also sent to SSE subscribers. The sync outbox is **not built** (deferred with cloud sync).

### 4.4 Local API (127.0.0.1:8765, JSON)
`GET /readers` — status and config of all readers, plus `clock: {steps, last_step, ntp}`
`POST /readers/{id}/power {dbm}` · `/frequency {preset|min_ch,max_ch}` (presets `sa` = 31–46, `full` = 0–62) · `/scantime {ms}` (multiples of 100) · `/mode {mode: answer|active, baseline?: true}` · `/beep`
`POST /readers/{id}/inventory {tid?: true}` — one-off inventory, optionally with each tag's TID (reader switched to answer mode and back)
`POST /readers/{id}/read-tid {epc}`
`GET /stream` — SSE: raw reads (throttled to one per reader+EPC per 250 ms), passes, reader status, clock events
Every set command reads back (0x21/0x36) and returns the confirmed value, not the requested one. `mode` keeps the reader's other work-mode bytes unless `baseline` is set, which writes the known-good bytes of 2.6. After a one-off command the previous mode is restored with up to 3 retries and read back; if that fails the API returns a loud error ("COULD NOT RESTORE ACTIVE MODE"). Bind to localhost only; the Host header must be localhost and POST bodies must be `application/json`, which keeps other websites from driving it. **Not built:** `/readers/{id}/beeper {on}` (ModeState bit2 is unverified).

### 4.5 Config persistence
**Not built.** v0.1 wanted the desired reader config kept in the `readers` table and compared with the actual config on connect, with an "apply" offer (never automatic). The columns exist but are unused: the portal shows the actual config read back from each reader and changes it on request. Revisit if reader settings drift becomes a problem at events.

### 4.6 Clock watch
`ClockWatch` compares the wall clock with the monotonic clock every second; a difference of 200 ms or more is a **step** (NTP correction, WSL clock sync, manual change): logged, sent as an SSE event, and returned in `GET /readers`. `ntp_status()` asks `timedatectl` every 5 minutes whether the clock is synchronised with a time server (`synced`, `not_synced`, `unknown`). The portal shows an amber banner for a step or for `not_synced`, and a quiet note for `unknown`. Pass detection is unaffected by steps; `raw_reads.mono_ns` allows recovery within a session. Race times are measured from the gun time on the same clock, so they stay right unless the clock jumps.

## 5. Admin portal (PHP)

Built. Plain PHP 8 with PDO SQLite, vanilla JS, no framework or library, no login of its own (it listens on localhost only; to reach it from another computer use an SSH tunnel, or the optional Apache front in `deploy/`, which adds a password for the local network). Pages: **Live**, **Events**, **Participants**, **Results**, **Readers**. The front end polls `api.php` (every second on Live, every 2 s on Results); the portal does not use SSE. Times are shown in Africa/Johannesburg (UTC+2, no daylight saving).

### 5.1 Live
A card per reader: live status (collecting / not collecting / offline), firmware, mode, reads/sec, last read, and controls — power slider, frequency (SA 915–921 / Full 902–928 / custom channels), scan time, mode switch (answer mode asks for confirmation because nothing is timed in it), Beep, and **Test read** (inventory with TID; shows who each tag is linked to). Every Apply shows the value the reader confirmed. Below: a rolling table of the latest 50 passes (time, reader, bib, name, EPC, reads, span), with names from the current event's tag links; an unlinked tag shows only its EPC. The "current event" is the most recent running event, else the most recent event. The beeper toggle of v0.1 is not built (4.4).

### 5.2 Events
Event name, date, **minimum finish time**, **pass gap**, **merge window** (defaults 60 s, 3 s, 5 s). **Start** records the server time as the gun time; it can be typed in by hand (South African time, to the millisecond) or cleared. **End event** closes it (passes after that moment do not count; it can be reopened). An event with a gun time and no end time is *running*. **Finish timing points**: a name plus every reader at the finish line; a reader can be in only one timing point per event. Start and split points are not offered yet.

### 5.3 Participants and tags
- **CSV import** per event: header row with `bib` and `name` (or `first_name` + `last_name`), optional `gender` (M/F/X) and `category`, optional `tag` (also `epc`, `permanent_tag`, …) holding the EPC(s) of tags the participant owns, hex, several separated by `|`. Comma or semicolon separated, UTF-8 or Windows-1252, Excel's one-quoted-cell rows accepted. If anything is wrong nothing is imported and the rows to fix are listed. An import **replaces the event's list**; tags already linked stay linked to the same bib; links for bibs that disappear are dropped and reported. A tag listed for another bib as a permanent tag moves; one that is a hire tag on another bib is refused. Participants can also be added or removed one by one.
- **Read tag / Read permanent tag** next to each participant, with a reader dropdown (online readers only). It inventories on that reader (with TID) and links the single tag found. It refuses when no tag or more than one tag is in the field, when the tag is already linked to someone else in the event, when a different chip is already registered with the same EPC (two tags sharing an EPC cannot be told apart by the readers), and when the reader is a finish reader of a running event (reading pauses collection on it). A missing TID is a warning.
- A tag is linked **per event** by EPC, so hire tags are reusable between events. The registry (`tags`) remembers each tag's TID and whether it is permanent and whose it is.

### 5.4 Results
Computed on the fly from the passes at the event's finish readers (`results_lib.php`; rules covered by `tests/test_results.php`):

1. Only passes from the event's finish readers that start between gun time and end time (if set) are used. Only **linked** tags count; a tag linked nowhere is "unmatched".
2. All passes of one participant (any of their tags, any finish reader) that overlap, or start within the **merge window** of the crossing's latest read, are **one crossing**. Its time is the **earliest first read**. One antenna is enough; the number of readers that saw it is shown but is not a warning.
3. The result is the **first crossing at or after gun time + minimum finish time**. Earlier crossings are "too early" (ignored); later ones are "extra crossings" (listed, not counted).
4. Elapsed time is shown as `h:mm:ss.t`, **truncated** (never rounded) to tenths. Ordered by elapsed time; equal times (to the millisecond) share a position; overall position only.
5. Also shown: participants with no result and why (no tag linked / not seen at the finish / only seen before the minimum finish time), and the unmatched tags. CSV export (UTF-8 with BOM): position, bib, name, gender, category, time, clock time, readers seen, extra crossings.

### 5.5 Readers
List with live status; edit name, IP, port and enabled; add a reader. Saved to the `readers` table; the collector reads it at start, so rows show "restart needed" when the running collector differs. A reader's own IP address cannot be changed from here (2.1). Names from the database are used on the Live page immediately.

## 6. Cloud sync

**Deferred** (hosting will be set up much later). Design unchanged from v0.1: an outbox with client-generated UUIDs for `raw_reads` and `passes`; a background job in the collector POSTs batches of ≤ 500 rows to `https://<backend>/api/sync` with a per-laptop API key; the server upserts by UUID so sync is idempotent; retry with exponential backoff; the portal shows pending count and last success. The `synced` flag columns exist on `raw_reads` and `passes`; the outbox table does not. Which event, participant and tag-link data go to the cloud is to be decided with the hosting.

## 7. Data model (SQLite, schema version 2)

```
readers(id, name, ip, port, enabled, fw, last_seen,
        timing_point, power, min_ch, max_ch, scan_ms, beeper, mode)  -- last six unused (4.5)
sessions(id uuid, started_at, laptop_id)
raw_reads(id uuid, session_id, reader_id, epc, ts_utc_ms, mono_ns, synced)
passes(id uuid, event_id, reader_id, epc, first_ms, last_ms, read_count, synced)  -- event_id unused (NULL)
events(id, name, date, gun_ms, end_ms, pass_gap_ms, min_time_ms, merge_window_ms)
timing_points(id, event_id, name, kind[start|finish|split], seq)  -- only finish used; reader_id unused
timing_point_readers(timing_point_id, reader_id)                    -- v1
participants(id, event_id, bib, name, gender, category)             -- unique (event_id, bib)
tags(epc PK, tid, kind[event|permanent], owner, created_ms)         -- v2: the tag registry
event_tags(event_id, epc, bib, linked_ms)  PK (event_id, epc)       -- v2: links follow the bib
tag_map(epc, tid, bib)                                              -- v0, unused
outbox(...)                                                         -- not built
```

Times are UTC milliseconds. Migrations are additive, run in a transaction by the collector, and keyed on `PRAGMA user_version`. An event's passes are not tagged with the event: they are selected by the event's finish readers and its gun/end times.

## 8. Non-functional

- **No read lost:** each raw read is committed to SQLite and appended to the daily CSV before any processing (**built**).
- **Clock:** warning on wall-clock steps and on no time-server sync (4.6, **built**). All times stored in UTC ms and displayed in Africa/Johannesburg (**built**).
- **Service and logs:** the collector writes `logs/collector.log`, rotated daily (30 kept). `deploy/rfid-timing.service.in` and `deploy/install.sh` make `start.py` a systemd service (unit checked with `systemd-analyze verify`; installing it is **deferred**).
- **Platforms:** Linux (laptop, Raspberry Pi) is the target; WSL works for development. Native Windows is not supported (`start.py` uses POSIX process groups and signals).
- **Backups:** `backup.py` makes an integrity-checked copy of the database (SQLite backup API, safe while running) and the daily CSVs.
- **Security:** the portal and collector API listen on localhost only, no external requests. The portal has no login; the optional Apache front (`deploy/apache-rfid-timing.conf`) lets this machine in freely and private-network computers in with a password (plain http). Hardware safety rules are in `CLAUDE.md` and enforced in code.

## 9. Phases

1. **Collector core** — done: connect, parser, active mode, raw_reads, passes, API, fake reader, tests.
2. **Portal** — done: reader config, live view, Test read.
3. **Events, participants, results** — done: events and timing points, participants and tags, merged results and export, readers screen, clock warnings, `start.py`, deployment files, backup.
4. **Cloud sync** — deferred until hosting exists.
5. **Tag programming** — dropped: not needed now that tags are linked by their own unique EPC. (Writing to tags remains forbidden unless Clive asks.)

## 10. Open items

Done
- Same baseline on all three readers: SA band 915–921 MHz and active mode confirmed on all three; Reader 1's work mode corrected. Power is set deliberately lower than the 30 dBm baseline (8 dBm at last check).
- Antenna placement decided: three antennas at the finish — left, right, overhead.
- Single-client rule: the collector is the sole client and works; a second client was never tried.

Still open
- Read range and multi-tag reads with 10+ tags crossing at running pace, at the real finish, with the final power setting.
- Beep (0x33) parameter units; ModeState bit2 = beeper (and so the beeper toggle).
- Test the other band codes of 0x22 (only band 0 is used).
- What an empty-field inventory returns.
- Dry run of `start.py`, the Readers page and permanent tags on the Linux laptop or Pi that will be used at events, including the clock-sync warning without internet.

Wanted later
- Start mats and interim timing points (mat-to-mat timing).
- Cloud sync and hosting; installing the service on the event machine.
- Desired-config comparison and "apply" (4.5); beeper toggle (4.4); per-timing-point choice of pass time (4.3).
