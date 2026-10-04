# RFID Timing System — Specification v0.1

Owner: Clive · Date: 2026-10-04 · Status: draft for implementation by Claude Code

## 1. Purpose

Use three legacy UHF integrated RFID readers for race/bib timing. Deliver:

1. A **collector** (Python) that owns the reader connections, captures every tag read with a timestamp, and never loses data.
2. A **local admin portal** (PHP + JS) to configure readers, watch live reads, manage events/participants, and view results.
3. **Cloud sync** of reads/passes to a hosted backend when internet is available.

Runtime at an event: one laptop at the venue, readers on an isolated switch, internet optional.

## 2. Hardware — verified facts

Everything in this section was tested against Reader 03 on 2026-10-04 unless marked *(unverified)*.

### 2.1 Units

| Reader | IP | Port | Notes |
|---|---|---|---|
| Reader 01 | 192.168.1.3 | 6000 | confirmed working |
| Reader 02 | 192.168.1.4 | 6000 | confirmed working |
| Reader 03 | 192.168.1.5 | 6000 | fully probed, S/N 13110109 |

Reader id = last IP octet − 2. The readers share the office LAN (192.168.1.x); .3–.5 are kept free of other devices. At venues, use an isolated switch on the same range.

Reader board: UHFReader18-family, firmware 2.50, type 0x09, supports EPC Gen2 (ISO18000-6C) and ISO18000-6B. Single built-in circular antenna. Power 0–30 dBm, 1 dB steps.

Network: internal 3onedata serial-to-Ethernet module (MAC OUI 00:22:6F). Only TCP 6000 is open. IP settings are **not** configurable via the reader protocol and are out of scope. Assume the module accepts **one TCP client at a time** — the collector must be the only client.

Tags in hand: button-and-wire UHF tags, Alien Higgs-3 chip (TID `E2 00 34 12 …`), 64-bit EPC programmed as ASCII bib number, e.g. `30 30 30 30 32 00 00 00` = "00002". USER memory present.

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
| 0x21 | Get reader info | — | verified |
| 0x2F | Set power | 1 byte, 0–30 dBm | verified (persists) |
| 0x22 | Set frequency range | MaxFre, MinFre | verified |
| 0x25 | Set scan time | 1 byte, ×100 ms | verified |
| 0x24 | Set reader address | 1 byte | verified (same value only) |
| 0x33 | Beep/LED control | ActiveT, SilentT, Times | verified |
| 0x35 | Set work mode | 6 bytes, see 2.6 | verified |
| 0x36 | Get work mode | — | verified |
| 0x01 | Inventory Gen2 (multi) | — | verified |
| 0x0F | Inventory Gen2 (single) | — | verified |
| 0x50 | Inventory 6B | — | supported, no 6B tag to test |
| 0x02 | Read tag memory | ENum, EPC, Mem, WordPtr, Num, Pwd[4] | verified (TID/USER/EPC) |
| 0x0D | Check EAS | — | supported |
| 0x04 | Write EPC | *(unverified, phase 2)* | |
| 0x28 | Set baud rate | **NEVER SEND** — breaks the module↔board link | |
| 0x05/0x06 | Kill / Lock | **NEVER SEND** | |

### 2.5 Response layouts

Get info (0x21) data: `FwMaj FwMin Type Proto MaxFre MinFre Power ScanTime`
Example: `0D 00 21 00 02 50 09 03 3E 00 1E 0A 08 96` → fw 2.50, type 09, proto 03, maxfre 0x3E, minfre 0x00, power 30, scan 1000 ms.

Frequency bytes: bits 7–6 of MaxFre and MinFre form the band code; bits 5–0 are channel numbers. Band 0 (user band): f = 902.6 + N × 0.4 MHz. Current config: channels 0–62 (902.6–927.4 MHz). **South Africa target: channels 31–46 = 915.0–921.0 MHz** → send `22 2E 1F`. Other band codes *(unverified)*: 1 China, 2 US, 3 Korea, 4 EU (865.1 + N × 0.2).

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

Command replies arrive **interleaved** with push frames on the same socket, and the reader accepts commands while in active mode.

## 3. Architecture

```
[Reader 01] [Reader 02] [Reader 03]        isolated switch, 192.168.1.x
      \          |          /
       TCP 6000 (one client each)
               |
        ┌──────────────┐   SQLite (WAL)   ┌──────────────────┐
        │  Collector   │ ───────────────► │  PHP admin portal│ ◄── browser
        │  (Python,    │ ◄── HTTP/SSE ─── │  + JS (Clive's   │
        │   asyncio)   │   127.0.0.1:8765 │   form framework)│
        └──────────────┘                  └──────────────────┘
               │ outbox
               ▼
        Cloud backend (PHP + MariaDB, xneelo) — HTTPS batch sync
```

**Database:** SQLite file shared by the collector (writer) and PHP (reader/writer for event data), WAL mode. No server to install on the laptop.

**Control path:** the portal never talks to readers directly. Config commands go to the collector's local API, which sends them on the existing connection.

## 4. Collector

### 4.1 Connection management
One asyncio task per enabled reader. Connect, read info (0x21) and work mode (0x36), store as reader state. Reconnect with backoff (1, 2, 5, 10 s, then every 10 s). Health check: send 0x21 every 10 s; three missed replies → mark offline and reconnect. Reader status (online/offline, last read time, reads/min, current config) is exposed via the API.

### 4.2 Stream parser
Buffer the incoming bytes. Repeat: need ≥ 1 byte; frame length = Len + 1; wait for the full frame; validate CRC. On a CRC failure, drop one byte and resync. Route `Cmd = 0xEE` to the read pipeline; anything else resolves the pending command. One outstanding command per reader, 2 s timeout, serialised via a queue.

### 4.3 Read pipeline
For every push frame, immediately insert into `raw_reads`: reader_id, EPC hex, wall-clock UTC timestamp (ms), monotonic ns, session id. Also append to a daily CSV as a belt-and-braces backup. **Raw reads are never deleted or modified.**

Pass detection (software de-dup): a *pass* is a run of reads of the same EPC at the same reader with gaps < `pass_gap_ms` (default 3000). When the gap expires, close the pass with first_seen, last_seen and read_count. Pass time = first_seen by default; configurable per timing point to first, last or midpoint. Emit the pass to SSE subscribers and to the sync outbox.

### 4.4 Local API (127.0.0.1:8765, JSON)
`GET /readers` — status and config of all readers
`POST /readers/{id}/power {dbm}` · `/frequency {preset|min_ch,max_ch}` · `/scantime {ms}` · `/beeper {on}` · `/mode {answer|active}` · `/beep`
`POST /readers/{id}/inventory` — one-off inventory (switches to answer mode temporarily if active, restores afterwards)
`POST /readers/{id}/read-tid {epc}`
`GET /stream` — SSE: raw reads (throttled), passes, reader status changes
Every set command must read back (0x21/0x36) and return the confirmed value, not the requested one. Bind to localhost only.

### 4.5 Config persistence
Desired reader config lives in the `readers` table. On connect, the collector compares the actual config with the desired one and offers "apply" — it does not auto-apply, to avoid surprises at a venue.

## 5. Admin portal (PHP)

Built with Clive's JSON form framework for CRUD screens.

**Readers:** list with live status; edit name, IP, port, timing point, enabled; config panel for power slider (0–30), frequency preset (SA 915–921 default, Full 902–928, Custom), scan time, beeper toggle, mode toggle; "Test read" button showing EPC, decoded bib and TID.

**Live view:** a rolling table of passes per reader (bib, name, time, read count) and reads/sec per reader.

**Events:** event name, date, gun time (a "Start" button records server time; editable afterwards), timing points (start/finish/split N → reader), pass_gap_ms, minimum lap time.

**Participants:** import CSV (bib, name, gender, age category); bib ↔ tag mapping, by default EPC ASCII → integer bib, with an override table for tags that don't follow the convention.

**Results:** finish time = first finish pass after gun time + min time; ordered list, CSV export. Phase 1 is gun time only.

## 6. Cloud sync

Outbox table with rows (raw_reads and passes) carrying a client-generated UUID. A background job in the collector POSTs batches of ≤ 500 rows to `https://<backend>/api/sync` with a per-laptop API key. The server upserts by UUID, so sync is idempotent. Retry with exponential backoff; the portal shows sync status (pending count, last success). The cloud side is a minimal PHP endpoint + MariaDB tables mirroring section 7.

## 7. Data model (SQLite; mirror in MariaDB)

```
readers(id, name, ip, port, timing_point, enabled, power, min_ch, max_ch, scan_ms, beeper, mode, fw, last_seen)
sessions(id uuid, started_at, laptop_id)
raw_reads(id uuid, session_id, reader_id, epc, ts_utc_ms, mono_ns, synced)
passes(id uuid, event_id, reader_id, epc, first_ms, last_ms, read_count, synced)
events(id, name, date, gun_ms, pass_gap_ms, min_time_ms)
timing_points(id, event_id, name, kind[start|finish|split], reader_id, seq)
participants(id, event_id, bib, name, gender, category)
tag_map(epc, tid, bib)   -- overrides only
outbox(id, table_name, row_id, attempts, last_error)
```

## 8. Non-functional

No read lost: write to raw_reads before any processing. Laptop clock is NTP-synced before the event, and the portal shows a warning if the offset is unknown. All times are stored in UTC ms and displayed in Africa/Johannesburg. The collector runs as a service with logs rotated daily. Runs on Linux and Windows (WSL acceptable).

## 9. Phases

1. **Collector core:** connect, parser, active mode, raw_reads, passes, API, CLI test harness against Reader 03.
2. **Portal:** reader config + live view.
3. **Events, participants, results.**
4. **Cloud sync.**
5. **Tag programming:** write EPC = bib via 0x04, verify by read-back. Requires the command to be tested first.

## 10. Open items to verify

Set all three readers to the same baseline (30 dBm, SA band 915–921 MHz, answer mode) and confirm with 0x21 that the configs match. Confirm the single-client limit on the 3onedata module. Test the 0x22 band codes other than 0. Confirm ModeState bit2 = beeper. Measure read range and multi-tag reads with 10+ tags crossing at running pace. Test Write EPC (0x04) on a spare tag. Decide antenna placement (overhead gantry vs side-on) for a finish chute.
