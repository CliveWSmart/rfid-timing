# NOTES

Decisions and hardware learnings, so each phase starts with context. Spec: `SPEC.md`.

## Phase 1 decisions (agreed 2026-10-04)

- **Stack:** Python 3.11+ standard library only (dev box: 3.12.3). No pip.
- **Files:** `rfidproto.py` (framing, CRC, parser, decoders, command allow-list), `collector.py` (everything else), `fake_reader.py` (simulator), `test_rfid.py` (unittest), `rfid.py` (original probe tool, untouched).
- **Active mode is NOT switched on automatically.** The collector only reads and reports the mode on connect. Use `--activate` or `POST /readers/{id}/mode {"mode":"active"}`. Both read back and report the confirmed value. Mode change keeps the other 5 work-mode bytes as the reader reports them (so beeper bit etc. is preserved); only ReadMode changes.
- **Readers** are seeded into the `readers` table (ids 1-3, 192.168.1.3-5:6000) only if missing. The reader list is read at startup; editing the table needs a collector restart. `--readers 3` limits which run; `--reader ID=HOST:PORT` overrides (used for the fake reader).
- **Events/outbox not in Phase 1.** `passes.event_id` is NULL, pass gap is 3000 ms (`--pass-gap-ms`). Passes keep first/last/count so first/last/midpoint can be chosen later. No outbox table until Phase 4; `synced` columns exist.
- **API in Phase 1:** `GET /readers`, `GET /stream` (SSE), `POST /readers/{id}/power|frequency|scantime|mode|beep`. Deferred to Phase 2: `inventory`, `read-tid`, beeper on/off (ModeState bit2 unverified).
- **SSE:** raw-read events throttled to 1 per reader+EPC per 250 ms. Passes and status are never throttled.
- **Durability:** each raw read is its own SQLite transaction (WAL, synchronous=NORMAL), then appended to `data/reads-YYYY-MM-DD.csv` (UTC date) and flushed. Passes are inserted when they *close* (gap expired); on clean shutdown open passes are flushed. If the collector is killed, up to one gap's worth of open passes is not in `passes`, but the raw reads are, and passes can be rebuilt from them.
- **Keep the DB on the Linux filesystem** (e.g. `~/projects/...`), not `/mnt/c/...`. SQLite WAL over the 9p mount is slow and unreliable.
- **Local API hardening:** binds 127.0.0.1 only, rejects non-localhost Host headers, and POSTs must be `Content-Type: application/json` (stops drive-by web pages). There is no CORS, so a browser page on another origin can't call it. For Phase 2, PHP should call the API server-side, or we revisit this.
- **Hardware safety is in code:** `rfidproto.build_frame` only builds commands in `SENDABLE` (0x21, 0x22, 0x25, 0x2F, 0x33, 0x35, 0x36) and refuses 0x28/0x05/0x06 explicitly. Address is always 0x00. A test asserts none of the forbidden commands reach the (fake) reader.
- **Parser:** frame length = Len+1, CRC checked, bad CRC drops one byte and resyncs. Plus a plausibility check (Adr must be 0x00, Status must be one of the spec 2.3 codes) so a junk byte can't make the parser wait for up to 256 bytes and swallow good frames. This was found by a failing test. Consequence: a reply with a status code outside the 2.3 table would be discarded and show up as "bytes discarded" in the log.
- **Reconnect:** backoff 1, 2, 5, 10 s then every 10 s. Health check = 0x21 every 10 s; 3 missed replies drops the connection.

## Phase 2 decisions (agreed 2026-10-04)

- **Portal = `portal/`**: `index.php` (static page), `style.css`, `app.js` (vanilla JS), `api.php` (JSON), `lib.php` (PDO + collector call). Plain PHP 8.2, no Composer. Needs `php8.2-sqlite3` (installed on the dev box).
- **Run it:** `PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t portal` then open http://127.0.0.1:8080/ . The workers matter: Test read can hold a request for a few seconds and would otherwise block the one-second polls.
- **Live updates by polling** `api.php?a=poll` every second (not SSE). It returns collector `/readers`, reads/sec (from `raw_reads`, 5 s window) and the latest 50 passes (from `passes`).
- **The portal never talks to readers.** Commands go browser -> `api.php?a=cmd` -> collector API. Only these ops are allowed through: power, frequency, scantime, mode, beep, inventory, read-tid. POSTs are same-origin only.
- **Portal DB access is read-only** (`PRAGMA query_only`). Phase 3 will need a writable connection for events/participants.
- **Test read** = `inventory {"tid":true}`: briefly pauses collection on that reader (about 1-3 s), shows EPC, bib and TID, restores active mode. The mode switch to answer asks for confirmation because nothing is timed in answer mode.
- **No names yet** (participants are Phase 3): the live table shows bib (EPC decoded as ASCII) and EPC.
- **Not in Phase 2:** reader edit screen (name/IP/port/timing point/enabled) -> Phase 3; beeper on/off toggle (ModeState bit2 unverified); "baseline work mode" button (API supports `{"baseline":true}` but the UI doesn't expose it).
- Tested in headless Chromium against the fake reader (clicks, confirmed values, Test read, offline card), then **confirmed on the real readers by Clive (2026-10-04)**: all three cards live, tags recorded from all three readers, Test read (including TID) and mode changes work.
- Ports 8080 and 8090 were taken on Clive's machine (Windows side). The portal can use any free port, e.g. `php -S 127.0.0.1:8181`. The collector API stays on 8765.

## Phase 3 decisions (agreed 2026-10-04)

- **Finish timing only for now**, but timing points can have several readers (`timing_point_readers`) so interim points and start mats can be added later. A reader can be in only one timing point per event.
- **Merging the three finish readers:** passes at the same timing point for the same tag within the event's merge window (default 5 s) are ONE crossing; its time is the earliest first read. The other passes stay stored. (Merge logic is built in the Results step.)
- **Results rule:** a runner's result = first merged finish crossing at or after gun time + minimum finish time, until the event's end time if set. Later crossings are listed as extra. Times truncated (not rounded) to tenths. Overall position only. An "Unmatched tags" list shows linked-nowhere tags seen at the finish.
- **Passes have no event_id**: an event's passes are those from its finish readers between gun time and end time.
- **Schema (collector owns it, `PRAGMA user_version`, currently 2).** v1: `events.end_ms`, `events.merge_window_ms`, `timing_point_readers`, unique (event, bib). v2: `tags` (EPC, TID, kind event/permanent, owner) and `event_tags` (event, EPC, **bib**). The portal refuses to write to an older database ("start the collector once"). The collector takes its pass gap from the latest event unless `--pass-gap-ms` is given.
- **Tags are linked to participants by EPC** (what readers report in a race), only linked tags count. The old "EPC text = bib" convention and the tag overrides table are gone from the portal. `tag_map` (v0) is unused. TID is stored to catch two chips sharing one EPC (refused). Links are by bib so a CSV re-import keeps them; links for bibs that disappear are dropped and reported.
- **Read tag** (`tag_read`): one call that inventories on a chosen reader (with TID) and links the single tag found. Refuses: 0 tags, 2+ tags, a tag already linked to someone else in the event, a different chip with the same EPC, and any reader that is a finish reader of a running event (reading pauses collection on that reader).
- **Permanent tags** (a participant owns it) vs event/hire tags: stored as `tags.kind`. Links are per event so hire tags are reusable. **Open question for Clive:** how permanent tags should carry over to a new event (idea: match by name on import and show a preview to confirm).
- **Participants CSV:** `bib` plus `name` or `first_name`+`last_name`; optional `gender` (M/F/X), `category`. Comma or semicolon, UTF-8 or Windows-1252, and Excel's "every row is one quoted cell" files. Any bad row = nothing imported, rows listed. Import replaces the event's list.
- **Active-mode restore:** after a one-off command (inventory, read-tid) the collector retries restoring active mode 3 times and reports "COULD NOT RESTORE ACTIVE MODE" if it fails; the health check also refreshes the reported mode every 10 s. Found via a flaky test: a lost reply used to leave a reader silently in answer mode.
- **WSL stalls:** several times a ~2.3 s stall (and a matching wall-clock step) was seen during test runs; tests were made robust to it. Production is expected to be Linux/Pi.
- Tests: `python3 -m unittest test_rfid` (collector, fake reader) and `php tests/test_portal.php` (CSV parsing, tag linking, current-event logic).

## Phase 3 status (2026-10-04): done, confirmed on hardware by Clive (Results, CSV in Excel, Read tag)

- Built: database v1/v2, Events, Participants (CSV, Read tag, permanent tags from CSV), Results, Readers screen, clock warnings (steps + NTP), `start.py`, `deploy/` (systemd), `backup.py`, `SETUP.md`.
- **Results page:** `results_lib.php` has the rules, `results_api.php` loads the data. Merge = passes of one participant (any of their tags, any finish reader) that overlap or start within the merge window of the crossing's latest read; time = earliest first read. **One antenna is enough**: seeing a tag on fewer than all readers is NOT a warning (a runner on the far left may miss the others). Ties to the millisecond share a position (all tags in one reader burst get the same timestamp). Export is comma separated with a UTF-8 BOM; Clive's Excel opens it fine.
- **Permanent tags come from the participants CSV** (column `tag`, `epc`, `permanent_tag`...; several separated by `|`). Import links them as permanent in the same transaction as the list. A permanent tag listed for another bib moves (CSV wins); one that is a hire tag on another bib is refused; tags linked with Read tag survive a re-import. Clive's `data/participants.csv` already has a `tag` column (3 permanent tags).
- **Readers screen:** edit name/IP/port/enabled, add a reader (e.g. a spare at the registration desk so linking tags doesn't pause finish readers). Collector reads the list at start; rows show "restart needed". Names come from the DB on the Live page without a restart. A reader's own IP cannot be changed through the protocol.
- **Clock:** `ClockWatch` (steps) and `ntp_status()` via `timedatectl` (synced / not_synced / unknown, every 5 min). On this WSL machine timedatectl works and reports synced, yet the clock still stepped back ~2.3 s several times.
- **start.py** starts collector + portal (free port from 8181, PHP workers in their own process group, clean shutdown on Ctrl-C / SIGTERM). **systemd:** `deploy/rfid-timing.service.in` passed `systemd-analyze verify`; `deploy/install.sh` has NOT been run (would install a service). **backup.py** uses SQLite's backup API (safe while running).
- Still not decided / not built: nothing blocking. Phase 4 (cloud sync) waits for Clive's hosting. Phase 5 (writing EPCs) is probably unnecessary now that tags are linked by their unique EPC.
- Not yet run on the real hardware: `start.py`, the Readers screen, permanent tags from the CSV on a real tag, the NTP banner on a Pi.

## Open / unverified (needs hardware)

- **Wall clock steps (decided 2026-10-04: warn only).** WSL2's clock stepped back about 2.3 s twice during testing (-2252 ms and -2359 ms; a pass even ended up with first_ms > last_ms). Production is expected to be a Linux laptop or Raspberry Pi, where NTP normally slews rather than steps, so we only warn. `ClockWatch` in `collector.py` compares wall vs monotonic clock every second; a difference of 200 ms or more logs `WALL CLOCK STEPPED`, emits an SSE `clock` event, shows in `--watch`, and is returned in `GET /readers` as `clock: {steps, last_step}`. The portal shows an amber banner for the rest of the collector session. Pass detection uses the monotonic clock so it is unaffected; `raw_reads.mono_ns` allows recovery within a session. It does not detect slewing, and it does not check that NTP is synced at all (spec 8 wants a warning if the offset is unknown: still open, and `timedatectl` isn't available under WSL).

- **Beep (0x33) parameter values.** Spec gives the fields (ActiveT, SilentT, Times) but not units. `POST /beep` sends `01 01 01` as a guess at "short beep, once". Check on the real reader and adjust.
- Whether the three readers are in answer or active mode right now. The collector reports it on connect.
- Single-client limit on the 3onedata module (spec section 10): the collector must be the only client. Close any other tool (e.g. `rfid.py`, serial/TCP utilities) before running it.
- Reply frames with Len < 5 have never been seen, so the parser treats them as junk.

## Hardware learnings

- **2026-10-04, first real run.** Readers 1, 2, 3 all connect, fw 2.50, 30 dBm, channels 31-46 (SA band already set), already in active mode. The single-client limit held (collector was the only client).
- **Reader 1 had a different work mode** from 2 and 3: ModeState 0, MemInven 1, WordNum 1 (vs 2, 4, 4). With ModeState bit1 = 0 it beeped on tags but sent nothing to TCP. Fixed with `POST /readers/1/mode {"mode":"active","baseline":true}`, which sends the spec 2.6 known-good bytes `01 02 04 02 04 00` and reads back. Reader 1 then produced reads. Use `baseline` on any reader that beeps but sends nothing.
- Reader 3 had TagTime 2, readers 1 and 2 had 0; no effect on TCP output (spec 2.6).
- **The three readers are deliberately co-located at the finish** (one antenna left, one right, one above) so a tag is never missed. Overlapping reads between readers are expected and wanted. Consequence: passes are per reader, so one runner gives up to 3 passes at the finish. **Phase 3 must merge passes from all readers at the same timing point into one crossing per runner** (e.g. earliest first_ms within a window). Ask Clive before designing this (spec 5/7 map a timing point to one reader).
- Stored data check on Reader 3: raw_reads 12 = CSV 12 rows = sum of pass read counts (9 + 3).
- **2026-10-04, TID read (0x02) verified on Reader 3.** Request `ENum | EPC | Mem | WordPtr | Num | Pwd[4]` with ENum = EPC length in words (`04`), Mem `02` = TID, WordPtr `00`, Num `06` (words), Pwd `00 00 00 00`. Reply `Len 00 02 00 <12 bytes TID> CRC`, e.g. `E2 00 34 12 01 39 F1 00 0E 8A 88 A4` for bib 00004. Status `FB` = no tag.
- **Memory reads only work in ANSWER mode.** In active mode the reader answers 0x02 with the generic error frame `05 00 00 FE ..` (Cmd 00, status FE). So inventory and read-tid go through `Reader.answer_mode()`: switch to answer, run, restore active, read back. Reads are not collected during that window. `POST /readers/{id}/inventory {"tid":true}` does inventory + TID per tag in one window (used by the portal's Test read); `POST .../read-tid {"epc":"<hex>"}` reads one.
- Inventory (0x01) reply status is `01` (finished), as in the spec example. What an empty field returns is still unverified (code treats FB or an empty list as no tags).
- Active pushes can arrive right before a command reply on the same socket (seen when switching to answer mode), which the parser handles.
- TagTime read back as 02 in answer mode right after we sent 00, and as 00 in active mode. Seems cosmetic (no effect on TCP output) but it means TagTime is not a reliable value to compare.
- **Reader power is now 15 dBm** on all three readers (Clive lowered it after the Phase 2 check; the spec baseline was 30 dBm). Re-check this when setting up for an event, and measure read range at the finish before deciding the final level.
- **2026-12-08, Apache front (optional).** Clive wanted a fixed address and access from other computers. `deploy/apache-install.sh` makes Apache pass `/rfid-timing/` on to the portal on 127.0.0.1:8181 (a proxy, not Apache's own PHP: as www-data it could not enter the home folder or share the SQLite/WAL files with the collector). This machine gets in without a password; private-network addresses need user `rfid` and a password (Apache Basic auth, file `/etc/apache2/rfid-timing.htpasswd`); everything else is refused. Plain http by Clive's choice, so the password is unencrypted on the network. The portal itself still listens on localhost only and still has no login. Tested with private Apache copies on high ports, not from a second computer.
