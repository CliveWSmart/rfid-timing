# CLAUDE.md — RFID race-timing system

Clive's race-timing system: three UHF RFID readers at a finish line → a Python **collector** → SQLite → a plain PHP **portal**. Read first: `SPEC.md` (what it is and why; section 2 = hardware facts verified on the real readers, treat as ground truth, *(unverified)* means unproven), `NOTES.md` (decisions and hardware learnings, newest at the bottom), `SETUP.md` (running an event). Clive's own preferences matter as much as the code: see "Working with Clive".

## Hardware safety (non-negotiable)
- **Never send 0x28 (baud rate), 0x05 (kill) or 0x06 (lock)** to a reader, in code or tests. `rfidproto.build_frame` refuses them and anything not on `SENDABLE`; keep it that way.
- **Never write to a tag** unless Clive explicitly asks. (Phase 5, writing EPCs, was dropped.)
- Always reader address 0x00, never broadcast 0xFF.
- Any command that changes reader settings must **read the setting back** and report the confirmed value, not the requested one.
- Each reader accepts **one TCP client**. Only the collector connects. Don't run `rfid.py` (a probe tool) while it runs.
- Don't invent reader commands or byte layouts. If something needs the hardware, write a small test (e.g. via `rfid.py raw ...`) and ask Clive to run it and paste the output.

## Stack rules
Python standard library only (asyncio, sqlite3, raw asyncio HTTP); plain PHP 8 + PDO SQLite (no Composer, no framework); vanilla JS (no npm, no build, no CDN). Prefer few readable files; comment protocol code properly because Clive maintains it. Times: UTC milliseconds stored, Africa/Johannesburg (UTC+2, no DST) displayed. The portal and collector API listen on localhost only.

## Layout
- `rfidproto.py` framing, CRC, stream parser, decoders, command allow-list. `collector.py` readers, pipeline, passes, SQLite schema + migrations, local API (`127.0.0.1:8765`), clock watch, CLI. `start.py` runs collector + portal. `fake_reader.py` simulator. `rfid.py` old probe tool. `backup.py`.
- `portal/` one `*.php` page + `*.js` per screen (index = Live, events, participants, results, readers), `api.php` router including `events_api.php`, `participants_api.php`, `results_api.php`, `readers_api.php`; pure logic in `participants_lib.php`, `tags_lib.php`, `results_lib.php`; `lib.php` (DB, collector calls), `common.js`, `style.css`.
- `tests/` PHP tests, `test_rfid.py` Python tests, `deploy/` systemd unit + installer, `data/` and `logs/` are git-ignored.

## Commands
- Run everything: `python3 start.py` (portal on the first free port from 8181; Ctrl-C stops both). Collector alone: `python3 collector.py run --watch [--readers 3] [--activate]`.
- Tests (all must pass): `python3 -m unittest test_rfid` · `php tests/test_portal.php` · `php tests/test_results.php`.
- No hardware: `python3 fake_reader.py --port 6001 --tags E200341201000001 [--always] [--chaos]`, then `python3 collector.py run --reader 1=127.0.0.1:6001 --data-dir <scratch dir> --api-port 8800`, portal with `RFID_DB=<dir>/rfid.db RFID_COLLECTOR=http://127.0.0.1:8800 PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8801 -t portal`. Never point tests at `data/rfid.db`.
- UI checks: headless Chromium from the Playwright cache (`~/.cache/ms-playwright/chromium-*/chrome-linux64/chrome`) for screenshots (`--headless --no-sandbox --virtual-time-budget=4000 --screenshot=...`), or drive it over the DevTools protocol with Node's built-in WebSocket to click buttons and read results.

## Things that are easy to get wrong
- **Schema ownership:** the collector creates and migrates the database (`PRAGMA user_version`, now 2). To change the schema: add an additive `if v < N` block in `Db.migrate()`, bump `SCHEMA_VERSION` in `collector.py` **and** `portal/lib.php`, add a migration test, update `SPEC.md` section 7. The portal refuses to write to an older database.
- **Memory reads (0x02, TID) only work in answer mode**; active mode returns the generic error `05 00 00 FE`. One-off inventory/read-tid go through `Reader.answer_mode()`, which restores active mode (3 retries, loud error if it fails).
- **Only linked tags count.** Tags are identified by EPC (unique from the supplier) and linked per event (`event_tags`, by bib) via Read tag or the CSV `tag` column. There is no "EPC text = bib" convention any more.
- **Results** (`results_lib.php`): passes from all finish readers for one participant merge into one crossing (earliest first read, merge window); one antenna seeing a tag is fine; first crossing at/after gun + minimum time counts; tenths truncated. Change the rules only with Clive, and update `tests/test_results.php` first.
- The portal never talks to readers; it calls the collector API. Read tag / Test read pause collection on that reader for 1–3 s, so the portal refuses them on a finish reader of a *running* event (gun time set, no end time).
- The collector timestamps per received TCP chunk, so tags in one burst tie; wall-clock steps (WSL does this, about −2.3 s) are warned about, pass detection uses the monotonic clock.
- Debugging flaky tests: run the suite repeatedly; the WSL stalls above caused real failures once and exposed a real bug.

## Working with Clive
- **Ask if unsure.** If the spec is ambiguous or silent, stop and ask; don't guess. Give a recommendation, not a survey.
- **Give instructions one small step at a time**: which terminal, the exact command to paste, what output to expect. He got lost with long lists.
- Commit after each logical step with an imperative summary line and a body saying what and why; run `git status` and `git diff --stat` first. Never commit databases, logs, CSVs, `config.local.*` or secrets. **Never force-push or rewrite history.** Pushing to `origin` is allowed during this development.
- During development Clive allows: stopping/starting the collector (stop it with SIGINT, same as Ctrl-C, by exact PID) and resetting databases (rename `data/rfid.db` to `data/rfid.db.backup-<timestamp>` rather than deleting) — **but tell him, and never while an event is running** (gun time set, no end time). Once real events use the system, ask first.
- Report faithfully: failing tests, skipped steps, things not run on real hardware (say so).

## Shell pitfalls seen here
- `pkill -f` / `pgrep -f` patterns that also appear in your own command text kill your own shell (exit 144). Kill by PID or by listening port, in a separate command from the one that launches the process; never `pgrep -x php | xargs kill` (it also stops Clive's own portal).
- Don't `rm -rf $VAR/*`; the safety check blocks it. Use fresh scratch directories under the session scratchpad.
- Clive's machine has other things on ports 8080/8090; `start.py` picks a free port.
