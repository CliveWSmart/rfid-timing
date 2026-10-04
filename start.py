#!/usr/bin/env python3
"""Start the collector and the portal together. Standard library only.

    python3 start.py                  # collector + portal on the first free port from 8181
    python3 start.py --port 8300      # prefer another port
    python3 start.py --activate       # anything else is passed on to the collector (see collector.py run -h)

Ctrl-C stops both: the collector gets a normal shutdown (open passes are saved), then the portal stops.
The collector's messages appear here; the portal's request log goes to logs/portal.log.
"""
import argparse
import os
import signal
import socket
import subprocess
import sys
import time

HERE = os.path.dirname(os.path.abspath(__file__))


def free_port(start):
    for port in range(start, start + 50):
        with socket.socket() as s:
            if s.connect_ex(("127.0.0.1", port)) != 0:   # nothing is listening there
                return port
    sys.exit(f"No free port found from {start} to {start + 49}. Use --port to choose another range.")


def check_php():
    try:
        ok = subprocess.run(["php", "-r", "exit(extension_loaded('pdo_sqlite') ? 0 : 1);"]).returncode == 0
    except FileNotFoundError:
        sys.exit("PHP is not installed. On Linux / Raspberry Pi OS:  sudo apt install php-cli php-sqlite3")
    if not ok:
        sys.exit("PHP is installed but its SQLite driver is missing. On Linux / Raspberry Pi OS:  sudo apt install php-sqlite3")


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--port", type=int, default=8181, help="portal port (the next free one is used if busy)")
    ap.add_argument("--data-dir", default=os.path.join(HERE, "data"))
    ap.add_argument("--log-dir", default=os.path.join(HERE, "logs"))
    ap.add_argument("--api-port", type=int, default=8765, help="the collector's local API port")
    ap.add_argument("--no-portal", action="store_true", help="start only the collector")
    args, collector_args = ap.parse_known_args()

    if not args.no_portal:
        check_php()
    os.makedirs(args.log_dir, exist_ok=True)

    collector = subprocess.Popen(
        [sys.executable, os.path.join(HERE, "collector.py"), "run", "--data-dir", args.data_dir,
         "--log-dir", args.log_dir, "--api-port", str(args.api_port), *collector_args], cwd=HERE)
    procs = {"collector": collector}

    portal = None
    if not args.no_portal:
        port = free_port(args.port)
        env = dict(os.environ, RFID_DB=os.path.join(args.data_dir, "rfid.db"),
                   RFID_COLLECTOR=f"http://127.0.0.1:{args.api_port}",
                   PHP_CLI_SERVER_WORKERS="4")   # Test read can hold a request for a few seconds
        log = open(os.path.join(args.log_dir, "portal.log"), "a")
        # Own process group: PHP forks worker processes, and all of them must stop with the portal.
        portal = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", os.path.join(HERE, "portal")],
                                  cwd=HERE, env=env, stdout=log, stderr=log, start_new_session=True)
        procs["portal"] = portal
        print(f"\nPortal: http://127.0.0.1:{port}/    (Ctrl-C stops everything)\n", flush=True)

    stopping = []
    signal.signal(signal.SIGTERM, lambda *_: stopping.append("signal"))
    try:
        # Wait until Ctrl-C, or until one of the two exits by itself.
        while not stopping:
            for name, p in procs.items():
                if p.poll() is not None:
                    print(f"\nThe {name} stopped (exit code {p.returncode}); stopping the rest.", flush=True)
                    stopping.append(name)
            time.sleep(0.5)
    except KeyboardInterrupt:
        print("\nStopping…", flush=True)

    # Collector first, with the same Ctrl-C it would get in a terminal, so it saves open passes.
    if collector.poll() is None:
        collector.send_signal(signal.SIGINT)
        try:
            collector.wait(timeout=15)
        except subprocess.TimeoutExpired:
            collector.kill()
    if portal is not None:
        for sig in (signal.SIGTERM, signal.SIGKILL):
            try:
                os.killpg(portal.pid, sig)       # the master and its workers
            except ProcessLookupError:
                break
            try:
                portal.wait(timeout=5)
                break
            except subprocess.TimeoutExpired:
                continue
    return 0


if __name__ == "__main__":
    sys.exit(main())
