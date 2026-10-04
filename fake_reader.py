#!/usr/bin/env python3
"""Fake UHF reader for testing the collector without hardware.

Speaks the same protocol as the real readers (spec section 2) for the commands
the collector uses, pushes 0xEE frames in active mode, and records every
command it receives so tests can assert that 0x28/0x05/0x06 never arrive.

    python3 fake_reader.py --port 6001 --tags 3030303031000000,3030303032000000 --chaos
    python3 collector.py run --reader 1=127.0.0.1:6001 --data-dir /tmp/fake --watch --activate

Tags come and go: tag i is "in the field" for --on seconds out of every
--on+--off seconds, offset by i seconds, giving distinct passes.
"""
import argparse
import asyncio
import logging
import random
import time

import rfidproto as P

log = logging.getLogger("fake_reader")


class FakeReader:
    def __init__(self, tags=(), rate=15.0, on=2.0, off=5.0, chaos=False, always=False):
        self.tags = [bytes.fromhex(t) for t in tags]
        self.rate, self.on, self.off = rate, on, off
        self.chaos = chaos      # split frames, inject junk bytes and bad-CRC frames
        self.always = always    # tags permanently in the field
        # Same defaults as Reader 03 in the spec.
        self.power, self.scan, self.maxfre, self.minfre = 30, 10, 0x3E, 0x00
        self.mode_state, self.mem_inven, self.first_adr, self.word_num, self.tag_time = 2, 4, 2, 4, 0
        self.read_mode = 0  # answer
        self.received = []  # (cmd, data) of every command received
        self.server = None
        self.port = None
        self.t0 = time.monotonic()
        self._wlock = asyncio.Lock()  # a real reader never interleaves a reply inside a frame
        self.drop = {}  # cmd -> number of upcoming commands to ignore completely (no effect, no reply)
        self.silent = False  # when True, ignore commands (to test health-check timeouts)

    async def start(self, host="127.0.0.1", port=0):
        self.server = await asyncio.start_server(self._client, host, port)
        self.port = self.server.sockets[0].getsockname()[1]
        return self.port

    async def stop(self):
        self.server.close()
        await self.server.wait_closed()

    @staticmethod
    def reply(cmd, status=0, data=b""):
        body = bytes([len(data) + 5, P.ADR, cmd, status]) + data
        return body + P.crc16(body)

    def _handle(self, cmd, data):
        if cmd == 0x21:
            return self.reply(cmd, 0, bytes([2, 0x50, 9, 3, self.maxfre, self.minfre, self.power, self.scan]))
        if cmd == 0x01:
            here = [t for i, t in enumerate(self.tags) if self._in_field(i)]
            if not here:
                return self.reply(cmd, 0xFB)
            return self.reply(cmd, 0x01, bytes([len(here)]) + b"".join(bytes([len(t)]) + t for t in here))
        if cmd == 0x02:
            if self.read_mode == 1:
                return self.reply(0x00, 0xFE)  # real reader refuses memory reads in active mode
            n = data[0] * 2 if data else 0
            epc = data[1:1 + n]
            if any(t == epc and self._in_field(i) for i, t in enumerate(self.tags)) and len(data) == n + 8 \
                    and data[1 + n:] == bytes([2, 0, 6, 0, 0, 0, 0]):
                return self.reply(cmd, 0, bytes.fromhex("E2003412") + epc)
            return self.reply(cmd, 0xFB)
        if cmd == 0x36:
            return self.reply(cmd, 0, bytes([0, 0, 0, 0, self.read_mode, self.mode_state, self.mem_inven,
                                             self.first_adr, self.word_num, self.tag_time, 0, 0]))
        if cmd == 0x35 and len(data) == 6:
            (self.read_mode, self.mode_state, self.mem_inven,
             self.first_adr, self.word_num, self.tag_time) = data
            return self.reply(cmd)
        if cmd == 0x2F and len(data) == 1 and data[0] <= 30:
            self.power = data[0]
            return self.reply(cmd)
        if cmd == 0x22 and len(data) == 2:
            self.maxfre, self.minfre = data
            return self.reply(cmd)
        if cmd == 0x25 and len(data) == 1:
            self.scan = data[0]
            return self.reply(cmd)
        if cmd == 0x33 and len(data) == 3:
            return self.reply(cmd)
        return self.reply(0x00, 0xFE)  # unknown opcode: generic error frame, Cmd 0x00

    def _in_field(self, i):
        if self.always:
            return True
        period = self.on + self.off
        return (time.monotonic() - self.t0 - i) % period < self.on

    async def _client(self, r, w):
        parser = P.FrameParser()
        pusher = asyncio.create_task(self._push(w))
        try:
            while True:
                chunk = await r.read(1024)
                if not chunk:
                    break
                # The fake accepts ANY command byte so tests can prove the
                # collector never sends forbidden ones; the parser is for
                # request frames here (no Status byte), so decode by hand.
                parser.buf += chunk
                while parser.buf:
                    n = parser.buf[0]
                    if n < 4 or len(parser.buf) < n + 1:
                        break
                    raw = bytes(parser.buf[:n + 1])
                    del parser.buf[:n + 1]
                    if P.crc16(raw[:-2]) != raw[-2:]:
                        continue
                    cmd, data = raw[2], raw[3:-2]
                    self.received.append((cmd, data))
                    if self.drop.get(cmd):
                        self.drop[cmd] -= 1
                        continue
                    if cmd in (0x28, 0x05, 0x06):
                        log.error("FORBIDDEN COMMAND 0x%02X RECEIVED", cmd)
                    if not self.silent:
                        async with self._wlock:
                            w.write(self._handle(cmd, data))
        except ConnectionError:
            pass
        finally:
            pusher.cancel()
            w.close()

    async def _push(self, w):
        try:
            while True:
                await asyncio.sleep(1 / self.rate)
                if self.read_mode != 1:
                    continue
                async with self._wlock:
                    for i, epc in enumerate(self.tags):
                        if self._in_field(i):
                            body = bytes([len(epc) + 5, P.ADR, 0xEE, 0x00]) + epc
                            frame = body + P.crc16(body)
                            if self.chaos and random.random() < 0.1:
                                w.write(frame[:5]); await w.drain(); await asyncio.sleep(0.01)
                                w.write(frame[5:])
                            else:
                                w.write(frame)
                            if self.chaos and random.random() < 0.05:
                                w.write(bytes(random.randrange(256) for _ in range(random.randrange(1, 6))))
                            if self.chaos and random.random() < 0.05:
                                w.write(frame[:-1] + bytes([frame[-1] ^ 0xFF]))  # bad CRC
                await w.drain()
        except (ConnectionError, asyncio.CancelledError):
            pass


async def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, default=6001)
    ap.add_argument("--tags", default="3030303031000000,3030303032000000")
    ap.add_argument("--rate", type=float, default=15)
    ap.add_argument("--on", type=float, default=2)
    ap.add_argument("--off", type=float, default=5)
    ap.add_argument("--chaos", action="store_true")
    ap.add_argument("--always", action="store_true", help="tags are permanently in the field")
    a = ap.parse_args()
    logging.basicConfig(level=logging.INFO)
    f = FakeReader(a.tags.split(",") if a.tags else [], a.rate, a.on, a.off, a.chaos, a.always)
    await f.start(port=a.port)
    log.info("fake reader on 127.0.0.1:%d", f.port)
    await asyncio.Event().wait()


if __name__ == "__main__":
    asyncio.run(main())
