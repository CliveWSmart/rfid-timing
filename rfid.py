#!/usr/bin/env python3
import socket, sys, time

import os
import os
IP, PORT, ADDR = os.environ.get('RFID_IP','192.168.1.5'), 6000, 0x00

def crc16(b):
    c = 0xFFFF
    for x in b:
        c ^= x
        for _ in range(8):
            c = (c >> 1) ^ 0x8408 if c & 1 else c >> 1
    return bytes([c & 0xFF, c >> 8])

def frame(cmd, data=b''):
    body = bytes([len(data) + 4, ADDR, cmd]) + data
    return body + crc16(body)

def rx(s, wait=2.0):
    s.settimeout(wait); out = b''
    try:
        while True:
            d = s.recv(1024)
            if not d: break
            out += d
            s.settimeout(0.3)
    except socket.timeout:
        pass
    return out

def show(label, f, r):
    print(f'{label}\n  -> {f.hex(" ").upper()}\n  <- {r.hex(" ").upper() or "(nothing)"}')

cmds = {
    'info':  (0x21, b''),
    'inv':   (0x01, b''),
    'power': (0x2F, None),   # power N  (0-30 dBm)
    'band':  (0x22, None),   # band MAX MIN  (channel numbers)
    'raw':   (None, None),   # raw CMD [DATA...] in hex
}

a = sys.argv[1:] or ['info']
name = a[0]
if name == 'power':
    cmd, data = 0x2F, bytes([int(a[1])])
elif name == 'band':
    cmd, data = 0x22, bytes([int(a[1]), int(a[2])])
elif name == 'raw':
    cmd, data = int(a[1], 16), bytes(int(x, 16) for x in a[2:])
else:
    cmd, data = cmds[name]

s = socket.create_connection((IP, PORT), timeout=3)
f = frame(cmd, data)
s.sendall(f)
r = rx(s)
show(name, f, r)
if name == 'info' and len(r) >= 12 and r[3] == 0:
    print(f'  fw {r[4]}.{r[5]:02X}  type 0x{r[6]:02X}  proto 0x{r[7]:02X}  '
          f'maxch {r[8]&0x3F}  minch {r[9]&0x3F}  power {r[10]} dBm  scan {r[11]*100} ms')
s.close()
