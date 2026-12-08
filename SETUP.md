# Setting up and running an event

For a Linux laptop or a Raspberry Pi (Raspberry Pi OS). Development on WSL works the same way.

## 1. One-time setup

```
sudo apt install python3 php-cli php-sqlite3
```

Copy this folder to the machine (or `git clone` it). Nothing else is installed: no pip, no Composer, no npm.

**Network.** Put the machine on the readers' network (the isolated switch) with a fixed address on the same range,
for example `192.168.1.2`. The readers use `192.168.1.3`, `.4` and `.5`; do not reuse those. Nothing else may
connect to a reader: each one accepts a single connection and the collector holds it.

## 2. Run it

```
python3 start.py
```

This starts the collector and the portal and prints the portal's address (normally http://127.0.0.1:8181/; if
that port is busy it picks the next free one). **Ctrl-C** stops both cleanly. Anything extra is passed to the
collector, for example `python3 start.py --activate` to switch the readers to active mode on start.

The readers are configured on the **Readers** page (names, addresses, enabled). Changes apply after a restart.

## 3. Start automatically on boot (Linux with systemd)

```
sudo deploy/install.sh          # install and start
systemctl status rfid-timing
journalctl -u rfid-timing -f    # live log; the collector also writes logs/collector.log (rotated daily)
sudo deploy/install.sh remove   # uninstall
```

The portal listens on this machine only (127.0.0.1) and has no login. To use it from another computer, tunnel to it:
`ssh -L 8181:127.0.0.1:8181 pi@<address-of-the-pi>` and open http://127.0.0.1:8181/ on your computer.

### Optional: a fixed address through Apache, and access from other computers

If Apache runs on this machine, the portal can also appear at http://localhost/rfid-timing/ and, with a password,
to other computers on the local network at `http://<this machine's address>/rfid-timing/`:

```
sudo deploy/apache-install.sh            # install or update (asks for a password the first time; restarts Apache)
sudo deploy/apache-install.sh password   # change the password
sudo deploy/apache-install.sh remove     # uninstall
```

- On this machine there is no password. Other computers must be on a private network address (192.168.x.x,
  10.x.x.x, 172.16-31.x.x) and log in with user name `rfid` and the password. Anything else is refused.
- It is plain http, so the password crosses the network unencrypted. Use it on your own cabled network or a
  Wi-Fi you control, not on a network shared with strangers.
- Apache only passes requests on to the portal on port 8181, so `start.py` (or the service above) must still be
  running; without it the address answers "503 Service Unavailable".

## 4. Clock

Race times are measured from the gun time on this machine's own clock, so they stay right as long as the clock does
not jump. The collector warns (amber banner in the portal) when the clock steps, and when it is not synchronised with
a time server. A Raspberry Pi has no battery clock: with no internet at the venue it starts with the time it was last
shut down at. Race times are unaffected, but times of day (and cloud sync later) need the right time, so before an
event connect it to the internet (a phone hotspot is enough) until the portal stops showing the warning, or fit an RTC module.

## 5. Backups

```
python3 backup.py /media/usb/rfid
```

Safe while the collector runs. It copies the database (checked) and the daily CSV files of raw reads.
Back up after the event, and before changing anything.

## 6. Event checklist

Before the day
- [ ] **Readers** page: all readers online. Power set (the finish readers are at 15 dBm), same frequency band.
- [ ] **Events**: create the event; add a **finish timing point** and tick every reader at the finish.
- [ ] **Participants**: import the CSV (`bib`, `name` or `first_name`+`last_name`, `gender`, `category`, optional `tag`
      for permanent tags). Link every other tag with **Read tag**. Results shows who has no tag linked.
- [ ] Dry run at the finish with two or three tags: they appear on **Live** with names, and on **Results**.
      Seeing a tag on just one reader is fine (a runner on the far left may miss the others).
- [ ] Clock banner: no warning, or you know why.
- [ ] Run **Backup**.

Start
- [ ] **Events** → **Start** records the gun time. Do not use Read tag / Test read on a finish reader while the event runs.

Finish
- [ ] **Events** → **End event** (passes after this moment stop counting; you can reopen it).
- [ ] **Results** → **Export CSV**. Check **Unmatched tags** and **No result yet**.
- [ ] Run **Backup** again.
