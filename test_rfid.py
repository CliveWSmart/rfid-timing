"""Offline tests: python3 -m unittest -v test_rfid  (no hardware needed)."""
import asyncio
import json
import os
import sqlite3
import subprocess
import tempfile
import unittest

import collector as C
import rfidproto as P
from fake_reader import FakeReader

INFO_REPLY = bytes.fromhex("0D 00 21 00 02 50 09 03 3E 00 1E 0A 08 96")          # spec 2.5
INV_REPLY = bytes.fromhex("0F 00 01 01 01 08 30 30 30 30 32 00 00 00 1F 17")      # spec 2.5


class ProtoTests(unittest.TestCase):
    def test_crc_and_known_request(self):
        self.assertEqual(P.build_frame(P.CMD_INFO), bytes.fromhex("04 00 21 D9 6A"))

    def test_set_frequency_sa_matches_spec(self):
        # spec 2.5: "send 22 2E 1F" for channels 31-46
        self.assertEqual(P.build_frame(P.CMD_FREQ, bytes([46, 31]))[2:5], bytes.fromhex("22 2E 1F"))

    def test_forbidden_commands_cannot_be_built(self):
        for cmd in (0x28, 0x05, 0x06, 0x04, 0x03, 0xFF):
            with self.assertRaises(P.ProtocolError):
                P.build_frame(cmd)

    def test_decode_info(self):
        (f,) = P.FrameParser().feed(INFO_REPLY)
        i = P.decode_info(f.data)
        self.assertEqual((i["fw"], i["power_dbm"], i["scan_ms"], i["min_ch"], i["max_ch"]),
                         ("2.50", 30, 1000, 0, 62))

    def test_read_tid_request_matches_hardware_probe(self):
        # Exact frame that worked on Reader 3 (answer mode) on 2026-10-04.
        data = P.build_read_tid_data(bytes.fromhex("3030303034000000"))
        self.assertEqual(P.build_frame(P.CMD_READ_MEM, data),
                         bytes.fromhex("14 00 02 04 30 30 30 30 34 00 00 00 02 00 06 00 00 00 00 4A 23"))
        with self.assertRaises(P.ProtocolError):
            P.build_read_tid_data(b"\x01")

    def test_decode_inventory_spec_example(self):
        (f,) = P.FrameParser().feed(INV_REPLY)
        self.assertEqual(P.decode_inventory(f.data), ["3030303032000000"])
        self.assertEqual(P.decode_inventory(b""), [])
        with self.assertRaises(P.ProtocolError):
            P.decode_inventory(bytes([1, 8, 0x30]))

    def test_parser_split_merged_and_garbage(self):
        push = bytes.fromhex("0D 00 EE 00 30 30 30 30 32 00 00 00")
        push += P.crc16(push)
        p = P.FrameParser()
        stream = b"\x00\xff" + push + INFO_REPLY + push[:6]
        out = []
        for i in range(len(stream)):          # feed one byte at a time
            out += p.feed(stream[i:i + 1])
        self.assertEqual([f.cmd for f in out], [0xEE, 0x21])
        out = p.feed(push[6:])                # remainder of the split frame
        self.assertEqual([f.cmd for f in out], [0xEE])
        self.assertEqual(out[0].data, bytes.fromhex("30 30 30 30 32 00 00 00"))

    def test_parser_bad_crc_resyncs_to_next_frame(self):
        bad = bytearray(INFO_REPLY)
        bad[-1] ^= 0xFF
        out = P.FrameParser().feed(bytes(bad) + INFO_REPLY)
        self.assertEqual(len(out), 1)
        self.assertEqual(out[0].raw, INFO_REPLY)

    def test_epc_ascii(self):
        self.assertEqual(P.epc_ascii("3030303032000000"), "00002")
        self.assertEqual(P.epc_ascii("E200341200000000"), "")


class PassTests(unittest.TestCase):
    def test_gap_splits_passes(self):
        closed = []
        d = C.PassDetector(3000, closed.append)
        ms = 1_000_000
        for t in (0, 100, 200, 2900):              # one pass (gaps < 3 s)
            d.observe(1, "AA", 1000 + t, t * ms)
        d.observe(2, "AA", 1000, 0)                 # other reader: separate pass
        d.observe(1, "AA", 9000, 8000 * ms)         # 5.1 s gap: new pass, old one closes
        self.assertEqual([(p["reader_id"], p["read_count"], p["first_ms"], p["last_ms"]) for p in closed],
                         [(1, 4, 1000, 3900)])
        d.sweep(20_000 * ms)
        self.assertEqual(len(closed), 3)
        self.assertEqual(d.open, {})

    def test_gap_exactly_equal_closes(self):
        closed = []
        d = C.PassDetector(3000, closed.append)
        d.observe(1, "AA", 0, 0)
        d.observe(1, "AA", 3000, 3000 * 1_000_000)  # gap must be < 3000 to continue
        self.assertEqual(len(closed), 1)


class MigrationTests(unittest.TestCase):
    def cols(self, con, table):
        return [r[1] for r in con.execute(f"PRAGMA table_info({table})")]

    def test_fresh_database_is_current_and_reopen_is_safe(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "x.db")
            db = C.Db(path)
            self.assertEqual(db.con.execute("PRAGMA user_version").fetchone()[0], C.SCHEMA_VERSION)
            self.assertIn("merge_window_ms", self.cols(db.con, "events"))
            self.assertIn("timing_point_readers", [r[0] for r in db.con.execute(
                "SELECT name FROM sqlite_master WHERE type='table'")])
            db.con.close()
            C.Db(path).con.close()          # second open must not fail (no duplicate ALTER)

    def test_old_v0_database_keeps_its_data(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "old.db")
            old = sqlite3.connect(path)
            old.executescript(C.SCHEMA)     # the version-0 layout, as Phase 1/2 created it
            old.execute("INSERT INTO raw_reads(id,session_id,reader_id,epc,ts_utc_ms,mono_ns) VALUES('a','s',1,'AA',1,1)")
            old.execute("INSERT INTO events(id,name,pass_gap_ms) VALUES(7,'Parkrun',2500)")
            old.commit(); old.close()
            db = C.Db(path)
            self.assertEqual(db.con.execute("SELECT COUNT(*) FROM raw_reads").fetchone()[0], 1)
            ev = db.con.execute("SELECT name, pass_gap_ms, merge_window_ms, end_ms FROM events").fetchone()
            self.assertEqual(tuple(ev), ("Parkrun", 2500, 5000, None))
            self.assertEqual(db.latest_event_pass_gap(), 2500)
            self.assertEqual(db.con.execute("PRAGMA user_version").fetchone()[0], 2)   # v0 -> v2 in one go
            self.assertEqual(self.cols(db.con, "event_tags"), ["event_id", "epc", "bib", "linked_ms"])
            with self.assertRaises(sqlite3.IntegrityError):   # one participant per bib per event
                db.con.execute("INSERT INTO participants(event_id,bib,name) VALUES(7,1,'A')")
                db.con.execute("INSERT INTO participants(event_id,bib,name) VALUES(7,1,'B')")

    def test_newer_database_is_refused(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "new.db")
            con = sqlite3.connect(path)
            con.execute(f"PRAGMA user_version = {C.SCHEMA_VERSION + 1}")
            con.close()
            with self.assertRaises(RuntimeError):
                C.Db(path)


class ClockTests(unittest.TestCase):
    def test_detects_backward_and_forward_steps_but_not_normal_drift(self):
        wall, mono = [1_000_000], [0]
        cw = C.ClockWatch(wall=lambda: wall[0], mono=lambda: mono[0])
        wall[0] += 1005; mono[0] += 1000 * 1_000_000        # 5 ms jitter: fine
        self.assertIsNone(cw.check())
        wall[0] += 1000 - 2250; mono[0] += 1000 * 1_000_000  # wall jumped back 2.25 s
        self.assertEqual(cw.check()["step_ms"], -2250)
        wall[0] += 1000; mono[0] += 1000 * 1_000_000         # normal again
        self.assertIsNone(cw.check())
        wall[0] += 1000 + 3000; mono[0] += 1000 * 1_000_000  # forward 3 s
        self.assertEqual(cw.check()["step_ms"], 3000)
        self.assertEqual(cw.summary()["steps"], 2)


class NtpTests(unittest.TestCase):
    def fake_run(self, stdout="", code=0, exc=None):
        class R:
            returncode, stdout_ = code, stdout
        def run(cmd, **kw):
            if exc:
                raise exc
            r = R(); r.returncode = code; r.stdout = stdout
            return r
        return run

    def test_ntp_status(self):
        self.assertEqual(C.ntp_status(self.fake_run("yes\n")), "synced")
        self.assertEqual(C.ntp_status(self.fake_run("no\n")), "not_synced")
        self.assertEqual(C.ntp_status(self.fake_run("maybe")), "unknown")
        self.assertEqual(C.ntp_status(self.fake_run("", code=1)), "unknown")           # e.g. systemd not running
        self.assertEqual(C.ntp_status(self.fake_run(exc=FileNotFoundError())), "unknown")   # no timedatectl
        self.assertEqual(C.ntp_status(self.fake_run(exc=subprocess.TimeoutExpired("x", 5))), "unknown")


class IntegrationTests(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.fake = FakeReader(["3030303031000000", "3030303032000000"], rate=50, on=0.5, off=0.6, chaos=True)
        port = await self.fake.start()
        self.c = C.Collector(self.tmp.name, [(1, "Reader 01", "127.0.0.1", port)],
                             api_port=0, pass_gap_ms=300)
        self.run_task = asyncio.create_task(self.c.run())
        for _ in range(100):                        # wait until online and API is up
            await asyncio.sleep(0.05)
            if self.c.server and self.c.readers[1].online:
                break
        self.api = self.c.server.sockets[0].getsockname()[1]

    async def asyncTearDown(self):
        self.run_task.cancel()
        await asyncio.gather(self.run_task, return_exceptions=True)
        await self.fake.stop()
        self.tmp.cleanup()

    async def http(self, method, path, body=None, ctype="application/json"):
        r, w = await asyncio.open_connection("127.0.0.1", self.api)
        data = json.dumps(body).encode() if body is not None else b""
        w.write(f"{method} {path} HTTP/1.1\r\nHost: 127.0.0.1:{self.api}\r\n"
                f"Content-Type: {ctype}\r\nContent-Length: {len(data)}\r\n\r\n".encode() + data)
        raw = await r.read()
        w.close()
        head, _, payload = raw.partition(b"\r\n\r\n")
        return int(head.split()[1]), json.loads(payload)

    async def test_online_and_status(self):
        status, j = await self.http("GET", "/readers")
        self.assertEqual(status, 200)
        rd = j["readers"][0]
        self.assertTrue(rd["online"])
        self.assertEqual(j["clock"], {"steps": 0, "last_step": None, "ntp": j["clock"]["ntp"]})
        self.assertIn(j["clock"]["ntp"], ("synced", "not_synced", "unknown"))
        self.assertEqual(rd["info"]["fw"], "2.50")
        self.assertEqual(rd["work_mode"]["mode"], "answer")

    async def test_setters_return_confirmed_values_while_pushes_interleave(self):
        status, j = await self.http("POST", "/readers/1/mode", {"mode": "active"})
        self.assertEqual((status, j["confirmed"]["mode"]), (200, "active"))
        self.assertEqual(self.fake.mode_state, 2)           # other work-mode bytes preserved
        for _ in range(5):                                   # commands during a push storm
            status, j = await self.http("POST", "/readers/1/power", {"dbm": 20})
            self.assertEqual((status, j["confirmed"]["power_dbm"]), (200, 20))
        status, j = await self.http("POST", "/readers/1/frequency", {"preset": "sa"})
        self.assertEqual((j["confirmed"]["min_ch"], j["confirmed"]["max_ch"]), (31, 46))
        self.assertEqual(j["confirmed"]["min_mhz"], 915.0)
        status, j = await self.http("POST", "/readers/1/scantime", {"ms": 500})
        self.assertEqual(j["confirmed"]["scan_ms"], 500)
        status, j = await self.http("POST", "/readers/1/beep")
        self.assertEqual(status, 200)

    async def test_baseline_mode_applies_known_good_bytes(self):
        self.fake.mode_state, self.fake.mem_inven, self.fake.word_num = 0, 1, 1   # like Reader 1
        status, j = await self.http("POST", "/readers/1/mode", {"mode": "active", "baseline": True})
        self.assertEqual(status, 200)
        wm = j["confirmed"]["work_mode"]
        self.assertEqual((wm["mode"], wm["mode_state"], wm["mem_inven"], wm["first_adr"], wm["word_num"], wm["tag_time"]),
                         ("active", 2, 4, 2, 4, 0))
        self.assertEqual([d for c, d in self.fake.received if c == 0x35], [bytes.fromhex("01 02 04 02 04 00")])

    async def test_inventory_restores_active_mode(self):
        self.fake.always = True
        await self.http("POST", "/readers/1/mode", {"mode": "active"})
        status, j = await self.http("POST", "/readers/1/inventory")
        self.assertEqual(status, 200, j)
        self.assertEqual({t["epc"] for t in j["confirmed"]["tags"]}, {"3030303031000000", "3030303032000000"})
        self.assertEqual(j["confirmed"]["tags"][0]["bib"] in ("00001", "00002"), True)
        self.assertEqual(j["confirmed"]["mode_restored"], "active")
        self.assertEqual(self.fake.read_mode, 1)
        self.assertEqual(self.fake.mode_state, 2)

    async def test_inventory_with_tid_and_read_tid(self):
        self.fake.always = True
        await self.http("POST", "/readers/1/mode", {"mode": "active"})
        status, j = await self.http("POST", "/readers/1/inventory", {"tid": True})
        self.assertEqual(status, 200, j)
        self.assertEqual(len(j["confirmed"]["tags"]), 2)
        for tag in j["confirmed"]["tags"]:
            self.assertTrue(tag["tid"].startswith("E2003412"), tag)
        self.assertEqual(j["confirmed"]["mode_restored"], "active")
        self.assertEqual(self.fake.read_mode, 1)
        status, j = await self.http("POST", "/readers/1/read-tid", {"epc": "3030303032000000"})
        self.assertEqual((status, j["confirmed"]["tid"][:8]), (200, "E2003412"))
        self.assertEqual(self.fake.read_mode, 1)
        status, j = await self.http("POST", "/readers/1/read-tid", {"epc": "3030303039000000"})
        self.assertEqual(status, 502)              # no such tag: reader says FB
        self.assertEqual(self.fake.read_mode, 1)   # still restored after the failure
        self.assertEqual((await self.http("POST", "/readers/1/read-tid", {"epc": "xyz"}))[0], 400)
        self.assertEqual((await self.http("POST", "/readers/1/read-tid", {"epc": "30"}))[0], 400)

    async def test_restore_active_mode_is_retried(self):
        self.fake.always = True
        C.COMMAND_TIMEOUT_S = 0.4          # keep the test quick (restored in tearDown below)
        self.addCleanup(setattr, C, "COMMAND_TIMEOUT_S", 2.0)
        await self.http("POST", "/readers/1/mode", {"mode": "active"})
        # Switching to answer works; the first restore attempt is lost, the second succeeds.
        orig = self.c.readers[1].set_mode
        async def set_mode_then_drop(mode, baseline=False):
            r = await orig(mode, baseline)
            if mode == "answer":
                self.fake.drop[0x35] = 1
            return r
        self.c.readers[1].set_mode = set_mode_then_drop
        status, j = await self.http("POST", "/readers/1/inventory")
        self.assertEqual(status, 200, j)
        self.assertEqual(j["confirmed"]["mode_restored"], "active")
        self.assertEqual(self.fake.read_mode, 1)

    async def test_failed_restore_is_reported_loudly(self):
        self.fake.always = True
        C.COMMAND_TIMEOUT_S = 0.3
        self.addCleanup(setattr, C, "COMMAND_TIMEOUT_S", 2.0)
        await self.http("POST", "/readers/1/mode", {"mode": "active"})
        orig = self.c.readers[1].set_mode
        async def set_mode_then_drop(mode, baseline=False):
            r = await orig(mode, baseline)
            if mode == "answer":
                self.fake.drop[0x35] = 3      # every restore attempt is lost
            return r
        self.c.readers[1].set_mode = set_mode_then_drop
        status, j = await self.http("POST", "/readers/1/inventory")
        self.assertEqual(status, 502)
        self.assertIn("COULD NOT RESTORE ACTIVE MODE", j["error"])
        self.assertEqual(self.fake.read_mode, 0)    # honest: it really is in answer mode

    async def test_inventory_empty_field(self):
        self.fake.tags = []
        status, j = await self.http("POST", "/readers/1/inventory")
        self.assertEqual((status, j["confirmed"]["tags"]), (200, []))

    async def test_bad_requests(self):
        self.assertEqual((await self.http("POST", "/readers/1/power", {"dbm": 31}))[0], 400)
        self.assertEqual((await self.http("POST", "/readers/1/power", {"dbm": True}))[0], 400)
        self.assertEqual((await self.http("POST", "/readers/1/scantime", {"ms": 150}))[0], 400)
        self.assertEqual((await self.http("POST", "/readers/1/frequency", {"min_ch": 40, "max_ch": 3}))[0], 400)
        self.assertEqual((await self.http("POST", "/readers/9/power", {"dbm": 5}))[0], 404)
        self.assertEqual((await self.http("POST", "/readers/1/power", {"dbm": 5}, ctype="text/plain"))[0], 415)

    async def test_active_reads_are_stored_and_passes_detected(self):
        await self.http("POST", "/readers/1/mode", {"mode": "active"})
        q = self.c.hub.subscribe()
        await asyncio.sleep(2.5)
        con = sqlite3.connect(os.path.join(self.tmp.name, "rfid.db"))
        n_raw = con.execute("SELECT COUNT(*) FROM raw_reads").fetchone()[0]
        epcs = {r[0] for r in con.execute("SELECT DISTINCT epc FROM raw_reads")}
        passes = con.execute("SELECT epc, read_count, first_ms, last_ms FROM passes").fetchall()
        self.assertGreater(n_raw, 40)
        self.assertEqual(epcs, {"3030303031000000", "3030303032000000"})   # chaos junk never became a read
        self.assertGreaterEqual(len(passes), 2)
        # (no check on first/last ms: WSL's wall clock can step back mid-run, and the noisy fake can drop reads)
        self.assertTrue(all(p[1] >= 1 for p in passes))
        self.assertTrue(any(p[1] >= 2 for p in passes))
        # CSV backup has the same number of rows as sqlite (+ header)
        csvs = [f for f in os.listdir(self.tmp.name) if f.endswith(".csv")]
        with open(os.path.join(self.tmp.name, csvs[0])) as f:
            self.assertEqual(sum(1 for _ in f) - 1, n_raw)
        types = set()
        while not q.empty():
            types.add(q.get_nowait()["type"])
        self.assertIn("read", types)
        self.assertIn("pass", types)

    async def test_forbidden_commands_never_sent(self):
        await self.http("POST", "/readers/1/mode", {"mode": "active"})
        await self.http("POST", "/readers/1/power", {"dbm": 10})
        await asyncio.sleep(0.3)
        sent = {cmd for cmd, _ in self.fake.received}
        self.assertTrue(sent <= P.SENDABLE, sent)
        self.assertFalse(sent & {0x28, 0x05, 0x06})


class ReconnectTests(unittest.IsolatedAsyncioTestCase):
    async def test_reconnects_after_drop(self):
        with tempfile.TemporaryDirectory() as tmp:
            fake = FakeReader()
            port = await fake.start()
            c = C.Collector(tmp, [(1, "R", "127.0.0.1", port)], api_port=0)
            task = asyncio.create_task(c.run())
            for _ in range(60):
                await asyncio.sleep(0.05)
                if c.readers[1].online:
                    break
            self.assertTrue(c.readers[1].online)
            c.readers[1]._writer.close()                    # drop the link from our side
            for _ in range(60):                             # offline, then back after 1 s backoff
                await asyncio.sleep(0.1)
                if not c.readers[1].online:
                    break
            for _ in range(60):
                await asyncio.sleep(0.1)
                if c.readers[1].online:
                    break
            self.assertTrue(c.readers[1].online)
            task.cancel()
            await asyncio.gather(task, return_exceptions=True)
            await fake.stop()


if __name__ == "__main__":
    unittest.main()
