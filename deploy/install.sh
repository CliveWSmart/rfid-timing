#!/bin/sh
# Install the RFID timing service so it starts on boot (Linux with systemd, e.g. Raspberry Pi OS).
#   sudo deploy/install.sh            install and start
#   sudo deploy/install.sh remove     stop and remove
# It runs as the user who owns this folder, with this folder as the working directory.
set -eu
UNIT=/etc/systemd/system/rfid-timing.service
DIR=$(cd "$(dirname "$0")/.." && pwd)

if [ "$(id -u)" -ne 0 ]; then
    echo "Run this with sudo." >&2
    exit 1
fi

if [ "${1:-}" = "remove" ]; then
    systemctl disable --now rfid-timing.service 2>/dev/null || true
    rm -f "$UNIT"
    systemctl daemon-reload
    echo "Removed."
    exit 0
fi

USER_NAME=$(stat -c %U "$DIR")
command -v php >/dev/null || { echo "PHP is missing: sudo apt install php-cli php-sqlite3" >&2; exit 1; }
php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' || { echo "PHP's SQLite driver is missing: sudo apt install php-sqlite3" >&2; exit 1; }

sed -e "s|@USER@|$USER_NAME|g" -e "s|@DIR@|$DIR|g" "$DIR/deploy/rfid-timing.service.in" > "$UNIT"
systemctl daemon-reload
systemctl enable --now rfid-timing.service
echo "Installed and started as user $USER_NAME from $DIR."
echo "Status:  systemctl status rfid-timing"
echo "Logs:    journalctl -u rfid-timing -f      (and $DIR/logs/collector.log)"
echo "Portal:  http://127.0.0.1:8181/   (the port is in the log if 8181 was busy)"
