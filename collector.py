#!/usr/bin/env python3
"""RFID race-timing collector (Phase 1). Standard library only.

One asyncio task per reader keeps a TCP connection open (the readers accept ONE
client, so this process must be the only one), parses the byte stream, and
writes every tag read to SQLite + a daily CSV before doing anything else.
A small HTTP/SSE API on 127.0.0.1 exposes status, config commands and a live
event stream.

    python3 collector.py run --watch              # all enabled readers
    python3 collector.py run --readers 3 --watch  # only reader 3
    python3 collector.py run --activate           # also switch readers to active mode

Hardware safety: only commands in rfidproto.SENDABLE can be sent. Baud rate
(0x28), kill (0x05) and lock (0x06) cannot be built at all.
"""
import argparse
import asyncio
import collections
import contextlib
import csv
import json
import logging
import logging.handlers
import os
import re
import signal
import socket
import sqlite3
import subprocess
import sys
import time
import uuid
from datetime import datetime, timezone

import rfidproto as P

log = logging.getLogger("collector")

HEALTH_INTERVAL_S = 10      # spec 4.1: 0x21 every 10 s
HEALTH_MAX_MISSES = 3       # three missed replies -> offline + reconnect
COMMAND_TIMEOUT_S = 2.0     # spec 4.2
CONNECT_TIMEOUT_S = 3.0
BACKOFF_S = [1, 2, 5, 10]   # then every 10 s
DEFAULT_PASS_GAP_MS = 3000  # spec 4.3 (per-event setting arrives in Phase 3)
SSE_READ_THROTTLE_NS = 250_000_000  # max one raw-read event per reader+EPC per 250 ms

# Spec 2.5: SA target is channels 31-46 (915.0-921.0 MHz). Band 0 only.
FREQ_PRESETS = {"sa": (31, 46), "full": (0, 62)}

# Default readers: id = last IP octet - 2 (spec 2.1). Seeded only if missing.
DEFAULT_READERS = [(i, f"Reader {i:02d}", f"192.168.1.{i + 2}", 6000) for i in (1, 2, 3)]

SCHEMA = """
CREATE TABLE IF NOT EXISTS readers(
  id INTEGER PRIMARY KEY, name TEXT, ip TEXT, port INTEGER DEFAULT 6000,
  timing_point TEXT, enabled INTEGER DEFAULT 1,
  power INTEGER, min_ch INTEGER, max_ch INTEGER, scan_ms INTEGER,
  beeper INTEGER, mode TEXT, fw TEXT, last_seen INTEGER);
CREATE TABLE IF NOT EXISTS sessions(
  id TEXT PRIMARY KEY, started_at INTEGER, laptop_id TEXT);
CREATE TABLE IF NOT EXISTS raw_reads(
  id TEXT PRIMARY KEY, session_id TEXT, reader_id INTEGER, epc TEXT,
  ts_utc_ms INTEGER, mono_ns INTEGER, synced INTEGER DEFAULT 0);
CREATE INDEX IF NOT EXISTS raw_reads_ts ON raw_reads(ts_utc_ms);
CREATE TABLE IF NOT EXISTS passes(
  id TEXT PRIMARY KEY, event_id INTEGER, reader_id INTEGER, epc TEXT,
  first_ms INTEGER, last_ms INTEGER, read_count INTEGER, synced INTEGER DEFAULT 0);
CREATE INDEX IF NOT EXISTS passes_first ON passes(first_ms);
CREATE TABLE IF NOT EXISTS events(
  id INTEGER PRIMARY KEY, name TEXT, date TEXT, gun_ms INTEGER,
  pass_gap_ms INTEGER, min_time_ms INTEGER);
CREATE TABLE IF NOT EXISTS timing_points(
  id INTEGER PRIMARY KEY, event_id INTEGER, name TEXT, kind TEXT,
  reader_id INTEGER, seq INTEGER);
CREATE TABLE IF NOT EXISTS participants(
  id INTEGER PRIMARY KEY, event_id INTEGER, bib INTEGER, name TEXT,
  gender TEXT, category TEXT);
CREATE TABLE IF NOT EXISTS tag_map(epc TEXT PRIMARY KEY, tid TEXT, bib INTEGER);
"""


# Bump this when adding a migration to Db.migrate(). portal/lib.php has the same number
# and refuses to write until the collector has upgraded the database.
SCHEMA_VERSION = 2


def now_ms():
    return time.time_ns() // 1_000_000


# ------------------------------------------------------------------ storage

class Db:
    """SQLite in WAL mode. Autocommit: every statement is its own transaction,
    so a raw read is durable the moment insert_raw() returns."""

    def __init__(self, path):
        self.con = sqlite3.connect(path, isolation_level=None)
        self.con.row_factory = sqlite3.Row
        self.con.execute("PRAGMA journal_mode=WAL")
        self.con.execute("PRAGMA synchronous=NORMAL")
        self.con.execute("PRAGMA busy_timeout=5000")  # PHP may hold a lock briefly
        self.con.executescript(SCHEMA)
        self.migrate()

    def migrate(self):
        """Upgrade an existing database in place. SCHEMA above is version 0; each
        step is additive (no data is dropped or rewritten) and runs in a transaction."""
        v = self.con.execute("PRAGMA user_version").fetchone()[0]
        if v > SCHEMA_VERSION:
            raise RuntimeError(f"database is version {v}, this collector only knows {SCHEMA_VERSION}")
        if v < 1:
            try:
                self.con.executescript("""
                BEGIN;
                -- Phase 3: events can be closed, and the 3 readers at a finish are merged
                -- into one crossing within merge_window_ms (earliest first read wins).
                ALTER TABLE events ADD COLUMN end_ms INTEGER;
                ALTER TABLE events ADD COLUMN merge_window_ms INTEGER DEFAULT 5000;
                -- A timing point can have several readers (finish = left + right + overhead).
                -- timing_points.reader_id from the v0 schema is no longer used.
                CREATE TABLE IF NOT EXISTS timing_point_readers(
                  timing_point_id INTEGER NOT NULL, reader_id INTEGER NOT NULL,
                  PRIMARY KEY(timing_point_id, reader_id));
                CREATE UNIQUE INDEX IF NOT EXISTS participants_event_bib ON participants(event_id, bib);
                PRAGMA user_version = 1;
                COMMIT;""")
            except Exception:
                self.con.execute("ROLLBACK") if self.con.in_transaction else None
                raise
        if v < 2:
            try:
                self.con.executescript("""
                BEGIN;
                -- Tag registry: every tag ever linked, keyed by EPC (what the readers report during a
                -- race). tid is the chip's unique serial, kept to detect two tags sharing one EPC.
                -- kind 'permanent' = bought by a participant (owner = their name when it was linked).
                CREATE TABLE IF NOT EXISTS tags(
                  epc TEXT PRIMARY KEY, tid TEXT,
                  kind TEXT NOT NULL DEFAULT 'event' CHECK(kind IN ('event','permanent')),
                  owner TEXT, created_ms INTEGER);
                -- Which tag belongs to which bib in which event. Only linked tags count in results.
                -- Linked by bib (not participants.id) so re-importing a corrected CSV keeps the links.
                CREATE TABLE IF NOT EXISTS event_tags(
                  event_id INTEGER NOT NULL, epc TEXT NOT NULL, bib INTEGER NOT NULL, linked_ms INTEGER,
                  PRIMARY KEY(event_id, epc));
                CREATE INDEX IF NOT EXISTS event_tags_bib ON event_tags(event_id, bib);
                PRAGMA user_version = 2;
                COMMIT;""")
            except Exception:
                self.con.execute("ROLLBACK") if self.con.in_transaction else None
                raise

    def seed_readers(self):
        for rid, name, ip, port in DEFAULT_READERS:
            self.con.execute(
                "INSERT OR IGNORE INTO readers(id,name,ip,port,enabled) VALUES(?,?,?,?,1)",
                (rid, name, ip, port))

    def upsert_reader(self, rid, host, port):
        self.con.execute(
            "INSERT INTO readers(id,name,ip,port,enabled) VALUES(?,?,?,?,1) "
            "ON CONFLICT(id) DO UPDATE SET ip=excluded.ip, port=excluded.port",
            (rid, f"Reader {rid:02d}", host, port))

    def enabled_readers(self):
        return [(r["id"], r["name"], r["ip"], r["port"]) for r in
                self.con.execute("SELECT id,name,ip,port FROM readers WHERE enabled=1 ORDER BY id")]

    def latest_event_pass_gap(self):
        """pass_gap_ms of the most recently created event, or None."""
        r = self.con.execute("SELECT pass_gap_ms FROM events WHERE pass_gap_ms IS NOT NULL "
                             "ORDER BY id DESC LIMIT 1").fetchone()
        return r[0] if r else None

    def start_session(self, sid):
        self.con.execute("INSERT INTO sessions(id,started_at,laptop_id) VALUES(?,?,?)",
                         (sid, now_ms(), socket.gethostname()))

    def insert_raw(self, session_id, reader_id, epc, ts_ms, mono_ns):
        self.con.execute(
            "INSERT INTO raw_reads(id,session_id,reader_id,epc,ts_utc_ms,mono_ns) VALUES(?,?,?,?,?,?)",
            (str(uuid.uuid4()), session_id, reader_id, epc, ts_ms, mono_ns))

    def insert_pass(self, p):
        self.con.execute(
            "INSERT INTO passes(id,event_id,reader_id,epc,first_ms,last_ms,read_count) "
            "VALUES(?,NULL,?,?,?,?,?)",
            (p["id"], p["reader_id"], p["epc"], p["first_ms"], p["last_ms"], p["read_count"]))

    def reader_seen(self, rid, fw):
        self.con.execute("UPDATE readers SET fw=?, last_seen=? WHERE id=?", (fw, now_ms(), rid))


class CsvBackup:
    """Daily CSV of raw reads: belt and braces next to SQLite (spec 4.3)."""

    HEADER = ["ts_utc_ms", "reader_id", "epc", "mono_ns", "session_id"]

    def __init__(self, data_dir):
        self.dir = data_dir
        self.day = None
        self.fh = None
        self.w = None

    def write(self, session_id, reader_id, epc, ts_ms, mono_ns):
        day = datetime.fromtimestamp(ts_ms / 1000, timezone.utc).strftime("%Y-%m-%d")
        if day != self.day:
            self.close()
            path = os.path.join(self.dir, f"reads-{day}.csv")
            new = not os.path.exists(path) or os.path.getsize(path) == 0
            self.fh = open(path, "a", newline="")
            self.w = csv.writer(self.fh)
            self.day = day
            if new:
                self.w.writerow(self.HEADER)
        self.w.writerow([ts_ms, reader_id, epc, mono_ns, session_id])
        self.fh.flush()

    def close(self):
        if self.fh:
            self.fh.close()
        self.fh = self.w = self.day = None


# ----------------------------------------------------------- pass detection

class PassDetector:
    """Software de-dup (spec 4.3). A pass = run of reads of the same EPC at the
    same reader with gaps < gap_ms. The reader's own TagTime filter does nothing
    on TCP, so this is where de-dup really happens.

    Gaps are measured on the monotonic clock (immune to wall-clock jumps);
    first_ms/last_ms are wall-clock UTC ms. The pass is emitted when it closes,
    i.e. when sweep() sees the gap has expired. Pass time (first/last/midpoint)
    is chosen later; we keep first, last and count so any choice is possible.
    """

    def __init__(self, gap_ms, on_close):
        self.gap_ns = gap_ms * 1_000_000
        self.on_close = on_close
        self.open = {}  # (reader_id, epc) -> dict

    def observe(self, reader_id, epc, ts_ms, mono_ns):
        key = (reader_id, epc)
        p = self.open.get(key)
        if p is not None and mono_ns - p["last_mono"] >= self.gap_ns:
            self._close(key)  # gap expired before the sweeper noticed
            p = None
        if p is None:
            self.open[key] = {"id": str(uuid.uuid4()), "reader_id": reader_id, "epc": epc,
                              "first_ms": ts_ms, "last_ms": ts_ms, "last_mono": mono_ns,
                              "read_count": 1}
        else:
            p["last_ms"] = ts_ms
            p["last_mono"] = mono_ns
            p["read_count"] += 1

    def sweep(self, mono_ns):
        for key in [k for k, p in self.open.items() if mono_ns - p["last_mono"] >= self.gap_ns]:
            self._close(key)

    def flush_all(self):
        for key in list(self.open):
            self._close(key)

    def _close(self, key):
        p = self.open.pop(key)
        p.pop("last_mono")
        self.on_close(p)


# -------------------------------------------------------------- clock watch

class ClockWatch:
    """Detects steps in the wall clock (NTP corrections, WSL2 clock sync, manual
    changes). Every check() compares how far the wall clock moved with how far
    the monotonic clock moved over the same interval; they should agree. A
    difference means ts_utc_ms values around that moment may be off by that much.
    Gradual slewing is not detected. Pass detection itself uses the monotonic
    clock, so it is not affected.
    """
    THRESHOLD_MS = 200

    def __init__(self, wall=now_ms, mono=time.monotonic_ns):
        self.wall, self.mono = wall, mono
        self.w0, self.m0 = wall(), mono()
        self.steps = 0
        self.last = None   # {"at_ms", "step_ms"}; step_ms < 0 = clock went backwards

    def check(self):
        w, m = self.wall(), self.mono()
        step = (w - self.w0) - (m - self.m0) // 1_000_000
        self.w0, self.m0 = w, m
        if abs(step) < self.THRESHOLD_MS:
            return None
        self.steps += 1
        self.last = {"at_ms": w, "step_ms": step}
        return self.last

    def summary(self):
        return {"steps": self.steps, "last_step": self.last}


def ntp_status(run=subprocess.run):
    """Is the system clock synchronised with a time server? 'synced', 'not_synced' or 'unknown'.
    Uses systemd's timedatectl (Linux laptops, Raspberry Pi OS). Where it is missing or systemd is
    not running (WSL, containers) the answer is 'unknown': we do not guess."""
    try:
        out = run(["timedatectl", "show", "-p", "NTPSynchronized", "--value"],
                  capture_output=True, text=True, timeout=5)
    except (OSError, subprocess.SubprocessError):
        return "unknown"
    if out.returncode != 0:
        return "unknown"
    return {"yes": "synced", "no": "not_synced"}.get(out.stdout.strip().lower(), "unknown")


# ---------------------------------------------------------------------- SSE

class Hub:
    """Fan-out of events to SSE clients. A slow client loses events rather than
    blocking the read pipeline."""

    def __init__(self):
        self.clients = set()

    def subscribe(self):
        q = asyncio.Queue(maxsize=1000)
        self.clients.add(q)
        return q

    def unsubscribe(self, q):
        self.clients.discard(q)

    def publish(self, event):
        for q in self.clients:
            try:
                q.put_nowait(event)
            except asyncio.QueueFull:
                pass


# ------------------------------------------------------------------- reader

class ReaderError(Exception):
    pass


class CommandTimeout(ReaderError):
    pass


class Reader:
    def __init__(self, rid, name, host, port, collector):
        self.id, self.name, self.host, self.port = rid, name, host, port
        self.c = collector
        self.online = False
        self.last_error = None
        self.connected_since_ms = None
        self.last_read_ms = None
        self.read_times = collections.deque()  # monotonic ns of recent reads (reads/min)
        self.info = None        # decoded 0x21
        self.workmode = None    # decoded 0x36
        self._writer = None
        self._pending = None    # (cmd, future) for the one outstanding command
        self._cmd_lock = asyncio.Lock()
        self._inv_lock = asyncio.Lock()
        self._attempt = 0

    # ---- connection lifecycle (spec 4.1)

    async def run(self):
        while True:
            try:
                await self._session()
            except asyncio.CancelledError:
                raise
            except Exception as e:
                self.last_error = f"{type(e).__name__}: {e}"
                log.warning("reader %d (%s:%d): %s", self.id, self.host, self.port, self.last_error)
            self._set_online(False)
            delay = BACKOFF_S[min(self._attempt, len(BACKOFF_S) - 1)]
            self._attempt += 1
            await asyncio.sleep(delay)

    async def _session(self):
        r, w = await asyncio.wait_for(asyncio.open_connection(self.host, self.port),
                                      CONNECT_TIMEOUT_S)
        self._writer = w
        rx = asyncio.create_task(self._rx_loop(r))
        try:
            await self.get_info()
            await self.get_workmode()
            self.c.db.reader_seen(self.id, self.info["fw"])
            self._attempt = 0
            self.last_error = None
            self._set_online(True)
            log.info("reader %d online: fw %s, %d dBm, ch %d-%d, mode %s",
                     self.id, self.info["fw"], self.info["power_dbm"],
                     self.info["min_ch"], self.info["max_ch"], self.workmode["mode"])
            if self.c.activate and self.workmode["mode"] != "active":
                confirmed = await self.set_mode("active")
                log.info("reader %d --activate: confirmed mode %s", self.id, confirmed["mode"])
            misses = 0
            while True:
                done, _ = await asyncio.wait({rx}, timeout=HEALTH_INTERVAL_S)
                if done:
                    await rx  # raises the reason the stream ended
                    raise ConnectionError("receive loop ended")
                try:
                    await self.get_info()      # health check, also refreshes config
                    await self.get_workmode()  # so the reported mode is never stale
                    misses = 0
                except CommandTimeout:
                    misses += 1
                    log.warning("reader %d: health check missed (%d/%d)",
                                self.id, misses, HEALTH_MAX_MISSES)
                    if misses >= HEALTH_MAX_MISSES:
                        raise ReaderError("3 health checks missed")
        finally:
            rx.cancel()
            self._writer = None
            if self._pending and not self._pending[1].done():
                self._pending[1].set_exception(ConnectionError("connection lost"))
            w.close()

    def _set_online(self, online):
        if online == self.online:
            return
        self.online = online
        self.connected_since_ms = now_ms() if online else None
        if not online:
            self.workmode = None
        self.c.db.reader_seen(self.id, self.info["fw"] if self.info else None)
        self.c.hub.publish({"type": "status", **self.summary()})

    # ---- receive side (spec 4.2)

    async def _rx_loop(self, reader):
        parser = P.FrameParser()
        warned = 0
        while True:
            chunk = await reader.read(4096)
            if not chunk:
                raise ConnectionError("closed by reader")
            # Timestamp taken as soon as the bytes arrive, before any parsing.
            ts_ms, mono_ns = now_ms(), time.monotonic_ns()
            for f in parser.feed(chunk):
                if f.cmd == P.CMD_PUSH:
                    self._on_push(f, ts_ms, mono_ns)
                else:
                    self._on_reply(f)
            if parser.discarded != warned:
                log.warning("reader %d: %d bytes discarded while resyncing",
                            self.id, parser.discarded - warned)
                warned = parser.discarded

    def _on_push(self, f, ts_ms, mono_ns):
        if f.status != 0 or not f.data:
            log.warning("reader %d: odd push frame %s", self.id, f.raw.hex(" "))
            return
        self.last_read_ms = ts_ms
        self.read_times.append(mono_ns)
        self.c.handle_read(self, f.data.hex().upper(), ts_ms, mono_ns)

    def _on_reply(self, f):
        # Replies are matched by command code; a generic error frame has Cmd 0x00.
        if self._pending and not self._pending[1].done() and f.cmd in (self._pending[0], 0x00):
            self._pending[1].set_result(f)
        else:
            log.debug("reader %d: unexpected frame %s", self.id, f.raw.hex(" "))

    # ---- command side

    async def command(self, cmd, data=b"", ok=(0,), timeout=None):
        """Send one command and wait for its reply (one outstanding at a time).
        `ok` = status codes that count as success (inventory answers 0x01)."""
        frame = P.build_frame(cmd, data)  # refuses anything not allowed
        async with self._cmd_lock:
            if self._writer is None:
                raise ReaderError("reader offline")
            fut = asyncio.get_running_loop().create_future()
            self._pending = (cmd, fut)
            try:
                self._writer.write(frame)
                reply = await asyncio.wait_for(fut, timeout or COMMAND_TIMEOUT_S)
            except asyncio.TimeoutError:
                raise CommandTimeout(f"no reply to 0x{cmd:02X}") from None
            finally:
                self._pending = None
        if reply.cmd == 0x00 or reply.status not in ok:
            raise ReaderError(f"cmd 0x{cmd:02X} failed: "
                              f"{P.STATUS_NAMES.get(reply.status, hex(reply.status))}")
        return reply

    async def get_info(self):
        self.info = P.decode_info((await self.command(P.CMD_INFO)).data)
        return self.info

    async def get_workmode(self):
        self.workmode = P.decode_workmode((await self.command(P.CMD_GET_MODE)).data)
        return self.workmode

    # Every setter reads the value back and returns what the reader reports.

    async def set_power(self, dbm):
        await self.command(P.CMD_POWER, bytes([dbm]))
        info = await self.get_info()
        return {"requested": dbm, "power_dbm": info["power_dbm"]}

    async def set_frequency(self, min_ch, max_ch):
        # Band 0 only (band bits 7-6 = 0), so the bytes are just channel numbers.
        await self.command(P.CMD_FREQ, bytes([max_ch, min_ch]))  # order: MaxFre, MinFre
        info = await self.get_info()
        return {"requested": {"min_ch": min_ch, "max_ch": max_ch},
                **{k: info[k] for k in ("min_ch", "max_ch", "min_mhz", "max_mhz") if k in info}}

    async def set_scantime(self, ms):
        await self.command(P.CMD_SCAN, bytes([ms // 100]))
        info = await self.get_info()
        return {"requested": ms, "scan_ms": info["scan_ms"]}

    async def set_mode(self, mode, baseline=False):
        read_mode = {"answer": 0, "active": 1}[mode]
        # Normally keep the reader's other work-mode bytes as they are. With
        # baseline=True use the spec 2.6 known-good bytes instead (needed when a
        # reader was configured differently, e.g. ModeState bit1 = 0 sends
        # nothing to the TCP port).
        wm = dict(P.BASELINE_WORKMODE) if baseline else await self.get_workmode()
        await self.command(P.CMD_SET_MODE, P.encode_workmode(read_mode, wm))
        wm = await self.get_workmode()
        return {"requested": mode, "mode": wm["mode"], "work_mode": wm}

    @contextlib.asynccontextmanager
    async def answer_mode(self):
        """Temporarily put an active-mode reader into answer mode (spec 4.4).

        In active mode the reader pushes reads continuously and refuses memory
        reads (status FE), so one-off commands need answer mode. The previous
        work mode is restored on exit and read back. Reads are NOT collected
        during this window (typically 1-3 s). One at a time per reader.
        """
        async with self._inv_lock:
            wm = await self.get_workmode()
            was_active = wm["read_mode"] == P.READ_MODE_ACTIVE
            if was_active:
                await self.set_mode("answer")
            try:
                yield was_active
            finally:
                if was_active:
                    await self._restore_active(wm)

    async def _restore_active(self, wm, attempts=3):
        """Put the reader back in active mode after a one-off command. A reader left in answer
        mode reports nothing, so this retries and, if it still fails, raises loudly."""
        for n in range(1, attempts + 1):
            try:
                await self.command(P.CMD_SET_MODE, P.encode_workmode(P.READ_MODE_ACTIVE, wm))
                if (await self.get_workmode())["read_mode"] == P.READ_MODE_ACTIVE:
                    return
            except (ReaderError, ConnectionError) as e:
                log.warning("reader %d: restoring active mode, attempt %d/%d failed: %s", self.id, n, attempts, e)
        log.error("reader %d: COULD NOT RESTORE ACTIVE MODE, it is not collecting", self.id)
        raise ReaderError(f"COULD NOT RESTORE ACTIVE MODE on reader {self.id}: it is NOT collecting. "
                          "Switch it to active mode now.")

    async def _inventory(self):
        # 0xFB = "no tag"; not documented whether an empty field gives FB or
        # status 01 with Num 0, so both mean "no tags".
        try:
            reply = await self.command(P.CMD_INVENTORY, ok=(0x01, 0x00),
                                       timeout=self.info["scan_ms"] / 1000 + 1.5)
            return P.decode_inventory(reply.data)
        except ReaderError as e:
            if "no tag" in str(e):
                return []
            raise

    async def _read_tid(self, epc_hex):
        reply = await self.command(P.CMD_READ_MEM, P.build_read_tid_data(bytes.fromhex(epc_hex)))
        return reply.data.hex().upper()

    async def inventory(self, with_tid=False):
        """One-off inventory; with_tid also reads each tag's TID in the same window."""
        async with self.answer_mode() as was_active:
            tags = []
            for epc in await self._inventory():
                tag = {"epc": epc, "bib": P.epc_ascii(epc)}
                if with_tid:
                    try:
                        tag["tid"] = await self._read_tid(epc)
                    except CommandTimeout:
                        raise
                    except ReaderError as e:
                        tag["tid"], tag["tid_error"] = None, str(e)
                tags.append(tag)
        return {"tags": tags, "mode_restored": self.workmode["mode"] if was_active else None}

    async def read_tid(self, epc_hex):
        async with self.answer_mode() as was_active:
            tid = await self._read_tid(epc_hex)
        return {"epc": epc_hex, "tid": tid, "mode_restored": self.workmode["mode"] if was_active else None}

    async def beep(self):
        # ActiveT, SilentT, Times. Units not documented in the spec: see NOTES.md.
        await self.command(P.CMD_BEEP, bytes([1, 1, 1]))
        return {"beeped": True}

    # ---- status

    def reads_per_min(self):
        cutoff = time.monotonic_ns() - 60_000_000_000
        while self.read_times and self.read_times[0] < cutoff:
            self.read_times.popleft()
        return len(self.read_times)

    def summary(self):
        return {"id": self.id, "name": self.name, "host": self.host, "port": self.port,
                "online": self.online, "connected_since_ms": self.connected_since_ms,
                "last_read_ms": self.last_read_ms, "reads_per_min": self.reads_per_min(),
                "info": self.info, "work_mode": self.workmode, "last_error": self.last_error}


# ---------------------------------------------------------------- collector

class Collector:
    def __init__(self, data_dir, reader_specs, activate=False, watch=False,
                 api_port=8765, pass_gap_ms=DEFAULT_PASS_GAP_MS):
        os.makedirs(data_dir, exist_ok=True)
        self.db = Db(os.path.join(data_dir, "rfid.db"))
        self.csv = CsvBackup(data_dir)
        self.hub = Hub()
        self.session_id = str(uuid.uuid4())
        self.activate = activate
        self.watch = watch
        self.api_port = api_port
        self.passes = PassDetector(pass_gap_ms, self.on_pass_closed)
        self.readers = {rid: Reader(rid, name, host, port, self)
                        for rid, name, host, port in reader_specs}
        self.clock = ClockWatch()
        self.ntp = "unknown"          # see ntp_status(); refreshed every few minutes
        self._last_sse = {}  # (reader_id, epc) -> mono ns of last SSE read event
        self.server = None

    def handle_read(self, reader, epc, ts_ms, mono_ns):
        """The read pipeline. Durable storage first, everything else after."""
        try:
            self.db.insert_raw(self.session_id, reader.id, epc, ts_ms, mono_ns)
        except Exception:
            log.exception("RAW READ NOT STORED in sqlite: reader %d epc %s ts %d", reader.id, epc, ts_ms)
        try:
            self.csv.write(self.session_id, reader.id, epc, ts_ms, mono_ns)
        except Exception:
            log.exception("RAW READ NOT STORED in csv: reader %d epc %s ts %d", reader.id, epc, ts_ms)
        self.passes.observe(reader.id, epc, ts_ms, mono_ns)
        key = (reader.id, epc)
        if mono_ns - self._last_sse.get(key, -SSE_READ_THROTTLE_NS) >= SSE_READ_THROTTLE_NS:
            self._last_sse[key] = mono_ns
            self.hub.publish({"type": "read", "reader_id": reader.id, "epc": epc,
                              "bib": P.epc_ascii(epc), "ts_utc_ms": ts_ms})

    def on_pass_closed(self, p):
        try:
            self.db.insert_pass(p)
        except Exception:
            log.exception("pass not stored (raw reads are safe): %s", p)
        self.hub.publish({"type": "pass", **p, "bib": P.epc_ascii(p["epc"])})

    async def _sweeper(self):
        while True:
            await asyncio.sleep(0.25)
            self.passes.sweep(time.monotonic_ns())

    async def _ntp_task(self):
        """Check time-server sync now and every 5 minutes (at a venue with no internet it stays 'not_synced')."""
        while True:
            status = await asyncio.to_thread(ntp_status)
            if status != self.ntp:
                log.log(logging.WARNING if status == "not_synced" else logging.INFO, "clock sync with a time server: %s", status)
            self.ntp = status
            await asyncio.sleep(300)

    async def _clock_task(self):
        while True:
            await asyncio.sleep(1)
            step = self.clock.check()
            if step:
                log.warning("WALL CLOCK STEPPED by %+d ms (step %d since start): timestamps around "
                            "this moment may be wrong", step["step_ms"], self.clock.steps)
                self.hub.publish({"type": "clock", **step, "steps": self.clock.steps})

    async def _console(self):
        """--watch: print the same events an SSE client would get."""
        q = self.hub.subscribe()
        while True:
            e = await q.get()
            ms = e.get("ts_utc_ms") or e.get("last_ms") or e.get("at_ms") or now_ms()
            t = datetime.fromtimestamp(ms / 1000)  # local time, same as the log
            if e["type"] == "read":
                print(f'{t:%H:%M:%S.%f}'[:-3], f'R{e["reader_id"]} read  {e["epc"]} {e["bib"]!r}', flush=True)
            elif e["type"] == "pass":
                dur = e["last_ms"] - e["first_ms"]
                print(f'{t:%H:%M:%S.%f}'[:-3], f'R{e["reader_id"]} PASS  {e["epc"]} {e["bib"]!r} '
                      f'reads={e["read_count"]} span={dur}ms', flush=True)
            elif e["type"] == "clock":
                print(f'!! WALL CLOCK STEPPED {e["step_ms"]:+d} ms', flush=True)
            elif e["type"] == "status":
                print(f'-- reader {e["id"]} {"ONLINE" if e["online"] else "OFFLINE"}', flush=True)

    async def run(self):
        self.db.start_session(self.session_id)
        log.info("session %s, readers %s", self.session_id, sorted(self.readers))
        tasks = [asyncio.create_task(r.run()) for r in self.readers.values()]
        tasks.append(asyncio.create_task(self._sweeper()))
        tasks.append(asyncio.create_task(self._clock_task()))
        tasks.append(asyncio.create_task(self._ntp_task()))
        if self.watch:
            tasks.append(asyncio.create_task(self._console()))
        self.server = await asyncio.start_server(self._http, "127.0.0.1", self.api_port)
        log.info("API on http://127.0.0.1:%d", self.api_port)
        try:
            await asyncio.Event().wait()
        finally:
            self.server.close()
            for t in tasks:
                t.cancel()
            await asyncio.gather(*tasks, return_exceptions=True)
            self.passes.flush_all()  # open passes would otherwise be lost (raw reads are safe anyway)
            self.csv.close()

    # ---- local HTTP API (spec 4.4). Raw asyncio streams, JSON, localhost only.

    ROUTE = re.compile(r"^/readers/(\d+)/(power|frequency|scantime|mode|beep|inventory|read-tid)$")
    REASONS = {200: "OK", 400: "Bad Request", 403: "Forbidden", 404: "Not Found",
               415: "Unsupported Media Type", 502: "Bad Gateway", 503: "Service Unavailable"}

    async def _http(self, r, w):
        try:
            head = await asyncio.wait_for(r.readuntil(b"\r\n\r\n"), 5)
            lines = head.decode("latin-1").split("\r\n")
            method, path, _ = lines[0].split(" ", 2)
            h = {k.lower(): v.strip() for k, v in (l.split(":", 1) for l in lines[1:] if ":" in l)}
            # Defence against DNS-rebinding and drive-by web pages: only
            # localhost Host headers, and POST must be application/json (which
            # browsers will not send cross-site without a CORS preflight we refuse).
            if h.get("host", "").rsplit(":", 1)[0] not in ("127.0.0.1", "localhost"):
                return self._send(w, 403, {"ok": False, "error": "bad Host header"})
            body = b""
            if method == "POST":
                if not h.get("content-type", "").startswith("application/json"):
                    return self._send(w, 415, {"ok": False, "error": "Content-Type must be application/json"})
                n = int(h.get("content-length", 0))
                if n > 65536:
                    return self._send(w, 400, {"ok": False, "error": "body too large"})
                body = await r.readexactly(n)
            if method == "GET" and path == "/stream":
                return await self._sse(w)
            status, obj = await self._route(method, path, body)
            self._send(w, status, obj)
        except Exception as e:
            log.debug("http error: %r", e)
            try:
                self._send(w, 400, {"ok": False, "error": "bad request"})
            except Exception:
                pass
        finally:
            try:
                await w.drain()
            except Exception:
                pass
            w.close()

    def _send(self, w, status, obj):
        body = json.dumps(obj).encode()
        w.write((f"HTTP/1.1 {status} {self.REASONS.get(status, '')}\r\n"
                 f"Content-Type: application/json\r\nContent-Length: {len(body)}\r\n"
                 f"Connection: close\r\n\r\n").encode() + body)

    async def _route(self, method, path, body):
        if method == "GET" and path == "/readers":
            return 200, {"ok": True, "readers": [r.summary() for r in self.readers.values()],
                         "clock": {**self.clock.summary(), "ntp": self.ntp}}
        m = self.ROUTE.match(path)
        if method != "POST" or not m:
            return 404, {"ok": False, "error": "not found"}
        reader = self.readers.get(int(m.group(1)))
        if reader is None:
            return 404, {"ok": False, "error": "unknown reader"}
        try:
            args = json.loads(body or b"{}")
            if not isinstance(args, dict):
                raise ValueError("body must be a JSON object")
            confirmed = await self._apply(reader, m.group(2), args)
        except ValueError as e:      # includes JSON errors and our validation
            return 400, {"ok": False, "error": str(e)}
        except CommandTimeout as e:
            return 502, {"ok": False, "error": str(e)}
        except ReaderError as e:
            return (503 if not reader.online else 502), {"ok": False, "error": str(e)}
        self.hub.publish({"type": "status", **reader.summary()})
        return 200, {"ok": True, "confirmed": confirmed}

    async def _apply(self, reader, what, a):
        def integer(key, lo, hi):
            v = a.get(key)
            if not isinstance(v, int) or isinstance(v, bool) or not lo <= v <= hi:
                raise ValueError(f"{key} must be an integer {lo}..{hi}")
            return v
        if what == "power":
            return await reader.set_power(integer("dbm", 0, 30))
        if what == "frequency":
            if "preset" in a:
                if a["preset"] not in FREQ_PRESETS:
                    raise ValueError(f"preset must be one of {sorted(FREQ_PRESETS)}")
                lo, hi = FREQ_PRESETS[a["preset"]]
            else:
                lo, hi = integer("min_ch", 0, 62), integer("max_ch", 0, 62)
                if lo > hi:
                    raise ValueError("min_ch must be <= max_ch")
            return await reader.set_frequency(lo, hi)
        if what == "scantime":
            ms = integer("ms", 100, 25500)
            if ms % 100:
                raise ValueError("ms must be a multiple of 100")
            return await reader.set_scantime(ms)
        if what == "mode":
            if a.get("mode") not in ("answer", "active"):
                raise ValueError('mode must be "answer" or "active"')
            return await reader.set_mode(a["mode"], baseline=a.get("baseline") is True)
        if what == "inventory":
            return await reader.inventory(with_tid=a.get("tid") is True)
        if what == "read-tid":
            epc = a.get("epc")
            try:
                if not isinstance(epc, str):
                    raise P.ProtocolError("epc must be a hex string")
                P.build_read_tid_data(bytes.fromhex(epc))
            except (ValueError, P.ProtocolError) as e:
                raise ValueError(f"bad epc: {e}") from None
            return await reader.read_tid(epc.upper())
        return await reader.beep()

    async def _sse(self, w):
        w.write(b"HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n"
                b"Cache-Control: no-cache\r\nConnection: close\r\n\r\n")
        q = self.hub.subscribe()
        try:
            for r in self.readers.values():  # current state first
                w.write(self._sse_frame({"type": "status", **r.summary()}))
            while True:
                try:
                    w.write(self._sse_frame(await asyncio.wait_for(q.get(), 15)))
                except asyncio.TimeoutError:
                    w.write(b": keepalive\n\n")
                await w.drain()
        except (ConnectionError, asyncio.CancelledError):
            pass
        finally:
            self.hub.unsubscribe(q)

    @staticmethod
    def _sse_frame(event):
        return f"event: {event['type']}\ndata: {json.dumps(event)}\n\n".encode()


# ---------------------------------------------------------------------- CLI

def setup_logging(log_dir, verbose):
    os.makedirs(log_dir, exist_ok=True)
    fmt = logging.Formatter("%(asctime)s %(levelname)s %(message)s")
    fileh = logging.handlers.TimedRotatingFileHandler(
        os.path.join(log_dir, "collector.log"), when="midnight", backupCount=30)
    cons = logging.StreamHandler(sys.stderr)
    for h in (fileh, cons):
        h.setFormatter(fmt)
    logging.basicConfig(level=logging.DEBUG if verbose else logging.INFO, handlers=[fileh, cons])


def parse_reader_override(s):
    m = re.fullmatch(r"(\d+)=([^:]+):(\d+)", s)
    if not m:
        raise argparse.ArgumentTypeError("use ID=HOST:PORT, e.g. 3=192.168.1.5:6000")
    return int(m.group(1)), m.group(2), int(m.group(3))


async def amain(args):
    # Reader list: --reader overrides (used with the fake reader) or the DB.
    c = Collector(args.data_dir, [], args.activate, args.watch, args.api_port, DEFAULT_PASS_GAP_MS)
    # Pass gap: --pass-gap-ms wins, else the latest event's setting, else the default.
    event_gap = c.db.latest_event_pass_gap()
    gap = args.pass_gap_ms or event_gap or DEFAULT_PASS_GAP_MS
    c.passes.gap_ns = gap * 1_000_000
    log.info("pass gap %d ms (%s)", gap, "command line" if args.pass_gap_ms else
             "latest event" if event_gap else "default")
    if args.reader:
        for rid, host, port in args.reader:
            c.db.upsert_reader(rid, host, port)
        wanted = {rid for rid, _, _ in args.reader}
    else:
        c.db.seed_readers()
        wanted = set(args.readers) if args.readers else None
    specs = [s for s in c.db.enabled_readers() if wanted is None or s[0] in wanted]
    if not specs:
        sys.exit("no readers selected")
    c.readers = {rid: Reader(rid, name, host, port, c) for rid, name, host, port in specs}

    stop = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGINT, signal.SIGTERM):
        loop.add_signal_handler(sig, stop.set)
    run = asyncio.create_task(c.run())
    await asyncio.wait({run, asyncio.create_task(stop.wait())}, return_when=asyncio.FIRST_COMPLETED)
    log.info("shutting down")
    run.cancel()
    await asyncio.gather(run, return_exceptions=True)


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    r = sub.add_parser("run", help="run the collector")
    r.add_argument("--data-dir", default="data")
    r.add_argument("--log-dir", default="logs")
    r.add_argument("--api-port", type=int, default=8765)
    r.add_argument("--readers", type=lambda s: [int(x) for x in s.split(",")],
                   help="only these reader ids, e.g. 3 or 1,2")
    r.add_argument("--reader", action="append", type=parse_reader_override,
                   help="override/define a reader: ID=HOST:PORT (repeatable; used for the fake reader)")
    r.add_argument("--activate", action="store_true", help="switch readers to active mode (with readback)")
    r.add_argument("--watch", action="store_true", help="print reads and passes to the console")
    r.add_argument("--pass-gap-ms", type=int, default=None,
                   help=f"default: the latest event's setting, else {DEFAULT_PASS_GAP_MS}")
    r.add_argument("-v", "--verbose", action="store_true")
    args = ap.parse_args()
    setup_logging(args.log_dir, args.verbose)
    asyncio.run(amain(args))


if __name__ == "__main__":
    main()
