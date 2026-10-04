"""UHFReader18-family wire protocol: framing, CRC, stream parser, decoders.

Pure functions, no I/O. Everything here follows SPEC.md section 2 (verified
against the real readers). Nothing is guessed: if a layout isn't in the spec it
isn't in this file.

Frame layout
    request : Len | Adr | Cmd | Data... | CRC_LSB | CRC_MSB
    response: Len | Adr | Cmd | Status | Data... | CRC_LSB | CRC_MSB
Len = number of bytes AFTER the Len byte (so it includes the 2 CRC bytes).
"""
from typing import NamedTuple

ADR = 0x00  # the readers' configured address. Never use broadcast 0xFF.

# Commands this code is allowed to put on the wire.
CMD_INFO = 0x21
CMD_FREQ = 0x22
CMD_SCAN = 0x25
CMD_POWER = 0x2F
CMD_BEEP = 0x33
CMD_SET_MODE = 0x35
CMD_GET_MODE = 0x36
CMD_INVENTORY = 0x01  # Gen2 multi-tag inventory (spec 2.4, verified)
CMD_READ_MEM = 0x02   # read tag memory. Only ever used for TID (read-only). Layout verified on Reader 3 2026-10-04
SENDABLE = {CMD_INVENTORY, CMD_READ_MEM, CMD_INFO, CMD_FREQ, CMD_SCAN, CMD_POWER, CMD_BEEP, CMD_SET_MODE, CMD_GET_MODE}

# Hardware safety: these break the reader / destroy tags. build_frame() refuses
# them, and anything not in SENDABLE, so they cannot be sent even by mistake.
NEVER_SEND = {0x28: "set baud rate", 0x05: "kill tag", 0x06: "lock tag"}

CMD_PUSH = 0xEE  # active-mode tag report pushed by the reader (spec 2.7)

STATUS_NAMES = {
    0x00: "OK", 0x01: "inventory finished", 0x02: "inventory timeout",
    0x03: "more data", 0x04: "memory full", 0xF9: "execution error",
    0xFA: "poor tag comms", 0xFB: "no tag", 0xFC: "tag error",
    0xFD: "length error", 0xFE: "illegal command", 0xFF: "parameter error",
}

READ_MODE_ACTIVE = 1
READ_MODES = {0: "answer", 1: "active", 2: "trigger", 3: "trigger"}  # 2/3 unverified


class ProtocolError(Exception):
    pass


class Frame(NamedTuple):
    adr: int
    cmd: int
    status: int
    data: bytes   # bytes between Status and CRC
    raw: bytes


def crc16(b):
    """CRC-16, preset 0xFFFF, reflected poly 0x8408. Returned LSB first."""
    c = 0xFFFF
    for x in b:
        c ^= x
        for _ in range(8):
            c = (c >> 1) ^ 0x8408 if c & 1 else c >> 1
    return bytes([c & 0xFF, c >> 8])


def build_frame(cmd, data=b""):
    """Build a request frame for reader address 0x00."""
    if cmd in NEVER_SEND:
        raise ProtocolError(f"refusing to build 0x{cmd:02X} ({NEVER_SEND[cmd]}): never send")
    if cmd not in SENDABLE:
        raise ProtocolError(f"command 0x{cmd:02X} is not on the allowed list")
    body = bytes([len(data) + 4, ADR, cmd]) + bytes(data)  # +4 = Adr, Cmd, 2 CRC
    return body + crc16(body)


class FrameParser:
    """Turns an arbitrary TCP byte stream into validated frames.

    Replies and 0xEE push frames arrive interleaved and TCP can split or merge
    them anywhere, so we buffer. Frame length = first byte + 1. If the CRC
    fails we drop ONE byte and try again (resync), never the whole frame, since
    the "frame" may have started in the middle of garbage.
    """

    MIN_LEN = 5  # Adr, Cmd, Status, CRC, CRC. Anything smaller can't be a reply.

    def __init__(self):
        self.buf = bytearray()
        self.discarded = 0  # bytes thrown away while resyncing (for logging)

    def _plausible_start(self):
        """Cheap checks on a partly-received frame so that a junk byte can't make
        us wait for up to 256 bytes (and swallow good frames behind it). Replies
        always carry Adr 0x00 and a status code from the spec 2.3 table."""
        b = self.buf
        if b[0] < self.MIN_LEN:
            return False
        if len(b) >= 2 and b[1] != ADR:
            return False
        if len(b) >= 4 and b[3] not in STATUS_NAMES:
            return False
        return True

    def feed(self, chunk):
        self.buf += chunk
        frames = []
        while self.buf:
            if not self._plausible_start():
                del self.buf[0]
                self.discarded += 1
                continue
            total = self.buf[0] + 1
            if len(self.buf) < total:
                break  # wait for the rest of the frame
            raw = bytes(self.buf[:total])
            if crc16(raw[:-2]) == raw[-2:]:
                frames.append(Frame(raw[1], raw[2], raw[3], raw[4:-2], raw))
                del self.buf[:total]
            else:
                del self.buf[0]
                self.discarded += 1
        return frames


# ---------------------------------------------------------------- decoders

def decode_info(data):
    """0x21 reply data: FwMaj FwMin Type Proto MaxFre MinFre Power ScanTime (spec 2.5)."""
    if len(data) < 8:
        raise ProtocolError(f"info reply too short ({len(data)} bytes)")
    maj, mn, typ, proto, maxfre, minfre, power, scan = data[:8]
    info = {
        "fw": f"{maj}.{mn:02X}",   # 02 50 -> "2.50"
        "type": typ,
        "proto": proto,
        # bits 7-6 = band code, bits 5-0 = channel number
        "max_band": maxfre >> 6, "min_band": minfre >> 6,
        "max_ch": maxfre & 0x3F, "min_ch": minfre & 0x3F,
        "power_dbm": power,
        "scan_ms": scan * 100,
    }
    if info["max_band"] == 0 and info["min_band"] == 0:
        # Band 0 (user band): f = 902.6 + N * 0.4 MHz. Other bands unverified.
        info["min_mhz"] = round(902.6 + info["min_ch"] * 0.4, 1)
        info["max_mhz"] = round(902.6 + info["max_ch"] * 0.4, 1)
    return info


def decode_workmode(data):
    """0x36 reply data, 12 bytes (spec 2.6)."""
    if len(data) < 12:
        raise ProtocolError(f"work mode reply too short ({len(data)} bytes)")
    (wg_mode, wg_data_int, wg_pulse_w, wg_pulse_int,
     read_mode, mode_state, mem_inven, first_adr, word_num, tag_time,
     accuracy, offset_time) = data[:12]
    return {
        "read_mode": read_mode,
        "mode": READ_MODES.get(read_mode, "unknown"),
        "mode_state": mode_state,
        "mem_inven": mem_inven,
        "first_adr": first_adr,
        "word_num": word_num,
        "tag_time": tag_time,
    }


def decode_inventory(data):
    """0x01 reply data: Num | [EpcLen | EPC...] x Num (spec 2.5). Returns EPC hex strings."""
    if not data:
        return []
    num, i, epcs = data[0], 1, []
    for _ in range(num):
        if i >= len(data) or i + 1 + data[i] > len(data):
            raise ProtocolError("inventory reply truncated")
        n = data[i]
        epcs.append(data[i + 1:i + 1 + n].hex().upper())
        i += 1 + n
    return epcs


def build_read_tid_data(epc):
    """0x02 request data to read a tag's TID (read-only):
    ENum | EPC | Mem | WordPtr | Num | Pwd[4]
    ENum = EPC length in 16-bit words, Mem 02 = TID, start at word 0, 6 words
    (12 bytes), access password 00000000. Verified on Reader 3, answer mode only:
    in active mode the reader answers 'illegal command' (status FE, Cmd 00).
    """
    epc = bytes(epc)
    if not 2 <= len(epc) <= 30 or len(epc) % 2:
        raise ProtocolError("EPC must be 2..30 bytes, a whole number of words")
    return bytes([len(epc) // 2]) + epc + bytes([0x02, 0x00, 0x06, 0, 0, 0, 0])


def encode_workmode(read_mode, wm):
    """0x35 request data: ReadMode ModeState MemInven FirstAdr WordNum TagTime.

    Only ReadMode is changed; the other five bytes are taken from the reader's
    own current work mode (decoded by decode_workmode), so e.g. the beeper bit
    is preserved. Known-good: active = 01 02 04 02 04 00.
    """
    return bytes([read_mode, wm["mode_state"], wm["mem_inven"],
                  wm["first_adr"], wm["word_num"], wm["tag_time"]])


# Spec 2.6 known-good work mode (all but ReadMode): ModeState 02 (TCP output, Gen2),
# MemInven 04 (multi-tag EPC), FirstAdr 02, WordNum 04, TagTime 00.
BASELINE_WORKMODE = {"mode_state": 2, "mem_inven": 4, "first_adr": 2, "word_num": 4, "tag_time": 0}


def epc_ascii(epc_hex):
    """Display helper: EPC programmed as ASCII bib, zero padded. '' if not printable."""
    raw = bytes.fromhex(epc_hex).rstrip(b"\x00")
    if raw and all(0x20 <= c < 0x7F for c in raw):
        return raw.decode("ascii")
    return ""
