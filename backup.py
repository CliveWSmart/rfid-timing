#!/usr/bin/env python3
"""Make a safe copy of the timing database. Standard library only.

    python3 backup.py                      # copies to backups/ in this folder
    python3 backup.py /media/usb/rfid      # copies to another folder (e.g. a USB stick)

Safe to run while the collector is running: it uses SQLite's backup, which gives a consistent copy
(a plain file copy of a database in WAL mode can be inconsistent). The copy is checked before it
is reported as good. The daily CSV files in data/ (reads-YYYY-MM-DD.csv) are copied too.
"""
import os
import shutil
import sqlite3
import sys
import time

HERE = os.path.dirname(os.path.abspath(__file__))
DATA = os.path.join(HERE, "data")


def main():
    dest = os.path.abspath(sys.argv[1]) if len(sys.argv) > 1 else os.path.join(HERE, "backups")
    src_path = os.path.join(DATA, "rfid.db")
    if not os.path.isfile(src_path):
        sys.exit(f"No database at {src_path} (has the collector run yet?)")
    os.makedirs(dest, exist_ok=True)
    stamp = time.strftime("%Y%m%d-%H%M%S")
    out_path = os.path.join(dest, f"rfid-{stamp}.db")

    src = sqlite3.connect(f"file:{src_path}?mode=ro", uri=True)
    out = sqlite3.connect(out_path)
    src.backup(out)
    result = out.execute("PRAGMA integrity_check").fetchone()[0]
    counts = {t: out.execute(f"SELECT COUNT(*) FROM {t}").fetchone()[0] for t in ("raw_reads", "passes", "participants", "event_tags")}
    out.close()
    src.close()
    if result != "ok":
        sys.exit(f"The copy FAILED its integrity check ({result}): {out_path}")

    csvs = [f for f in os.listdir(DATA) if f.startswith("reads-") and f.endswith(".csv")]
    for f in csvs:
        shutil.copy2(os.path.join(DATA, f), os.path.join(dest, f))
    print(f"Backed up to {out_path}")
    print("  " + ", ".join(f"{n} {t}" for t, n in counts.items()) + f"; {len(csvs)} CSV file(s) copied")


if __name__ == "__main__":
    main()
