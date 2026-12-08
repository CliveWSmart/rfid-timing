# RFID race timing

A small, self-contained timing system for running races: UHF RFID readers at the finish line, a Python
**collector** that records every tag read, a SQLite database, and a plain PHP **portal** in the browser for
events, participants, tags and results.

It was built for three legacy UHF readers and has been run against the real hardware. It needs one Linux laptop
or Raspberry Pi at the venue and no internet.

## Hardware available: offers welcome

I have **three UHF RFID reader/antenna units** available, the same ones this software was written for and tested
on. Any offers are welcome: please [open an issue](../../issues) on this repository to get in touch.

Each unit is an integrated reader with a built-in circular antenna:

- UHFReader18-family board, firmware 2.50, EPC Gen2 (ISO 18000-6C) and ISO 18000-6B
- Ethernet (TCP) connection through a built-in serial-to-Ethernet module
- Output power adjustable from 0 to 30 dBm
- All three working, and used together with this software

## What it does

- **Collects reads** from several readers at once, timestamps them, and stores every raw read so nothing is lost.
- **Turns reads into passes** and merges the passes from all finish-line readers into one crossing per runner
  (the earliest read wins), so a tag seen by only one antenna still counts.
- **Events:** gun time, end time, and which readers form the finish line.
- **Participants:** CSV import that copes with Excel's quirks (comma or semicolon, UTF-8 or Windows-1252).
- **Tags** are linked to participants per event, either by holding a tag against a reader and pressing
  **Read tag**, or from a `tag` column in the CSV. Only linked tags count; anything else is listed as unmatched.
- **Results:** finish times to a tenth of a second, positions with ties, a "no result yet" list with reasons,
  and CSV export.
- **Readers page:** names, addresses, power and work mode, with every setting read back from the reader after
  it is changed.
- **Clock warnings** when the machine's clock jumps or is not synchronised.

Not built: cloud sync (planned for later) and writing to tags.

## How it fits together

```
3 UHF readers ──TCP──> collector.py ──> SQLite (data/rfid.db) <── portal/ (PHP) <── browser
                           └── local API on 127.0.0.1:8765 <── portal (reader commands)
```

The collector is the only program that talks to the readers; each reader accepts a single connection. The
portal reads the database and asks the collector to do anything that involves a reader.

## Requirements

- Linux (a laptop or a Raspberry Pi)
- Python 3, standard library only
- PHP 8 with the SQLite driver

```
sudo apt install python3 php-cli php-sqlite3
```

There is nothing else to install: no pip packages, no Composer, no npm, no build step.

## Quick start

```
python3 start.py
```

This starts the collector and the portal and prints the portal's address (normally http://127.0.0.1:8181/).
Ctrl-C stops both cleanly.

By default the collector looks for readers at `192.168.1.3`, `.4` and `.5`, port 6000. They can be changed on the
portal's **Readers** page.

### Try it without hardware

A simulated reader is included. In three terminals:

```
python3 fake_reader.py --port 6001 --tags E200341201000001 --always
python3 collector.py run --reader 1=127.0.0.1:6001 --data-dir /tmp/rfid-demo --api-port 8800
RFID_DB=/tmp/rfid-demo/rfid.db RFID_COLLECTOR=http://127.0.0.1:8800 php -S 127.0.0.1:8801 -t portal
```

Then open http://127.0.0.1:8801/.

## Running an event

[SETUP.md](SETUP.md) covers everything for a real event: network setup, starting on boot, the clock, backups,
an event-day checklist, and optional access from other computers through Apache with a password.

## Tests

```
python3 -m unittest test_rfid
php tests/test_portal.php
php tests/test_results.php
```

## Documentation

| File | What it is |
|---|---|
| [SETUP.md](SETUP.md) | Setting up and running an event |
| [SPEC.md](SPEC.md) | What the system is and why, including the reader protocol as verified on the real hardware |
| [NOTES.md](NOTES.md) | Decisions and hardware findings, in date order |
| [CLAUDE.md](CLAUDE.md) | Rules for working on the code |

## Licence

[MIT](LICENSE): free to use, change and share, with no warranty.

## A word of caution about the readers

The software deliberately refuses to send the reader commands that change the baud rate, or that kill or lock
a tag, and it never writes to tags. If you adapt it for other hardware, check the protocol against your own
readers first; the byte layouts in [SPEC.md](SPEC.md) were verified only on these units.
