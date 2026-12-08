#!/bin/sh
# Show the portal at http://localhost/rfid-timing/ through Apache (see apache-rfid-timing.conf).
#   sudo deploy/apache-install.sh            install
#   sudo deploy/apache-install.sh remove     remove
# Apache is restarted, so its other sites are unavailable for a second or two.
set -eu
CONF=/etc/apache2/conf-available/rfid-timing.conf
DIR=$(cd "$(dirname "$0")" && pwd)

if [ "$(id -u)" -ne 0 ]; then
    echo "Run this with sudo." >&2
    exit 1
fi

if [ "${1:-}" = "remove" ]; then
    a2disconf -q rfid-timing 2>/dev/null || true
    rm -f "$CONF"
    # The proxy modules are left enabled: another site may use them by now.
    apache2ctl configtest && systemctl reload apache2
    echo "Removed."
    exit 0
fi

cp "$DIR/apache-rfid-timing.conf" "$CONF"
a2enmod -q proxy proxy_http
a2enconf -q rfid-timing
if ! apache2ctl configtest; then
    # Never leave Apache with a configuration it cannot start from.
    a2disconf -q rfid-timing
    echo "Apache rejected the configuration; it was switched off again and Apache was not restarted." >&2
    exit 1
fi
systemctl restart apache2
echo "Installed. With start.py running, open:  http://localhost/rfid-timing/"
