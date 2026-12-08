#!/bin/sh
# Show the portal at http://localhost/rfid-timing/ through Apache, and to other computers on the
# local network with a password (see apache-rfid-timing.conf).
#   sudo deploy/apache-install.sh            install or update (asks for a password the first time)
#   sudo deploy/apache-install.sh password   change the password
#   sudo deploy/apache-install.sh remove     remove
# Apache is restarted, so its other sites are unavailable for a second or two.
set -eu
CONF=/etc/apache2/conf-available/rfid-timing.conf
PASSWD=/etc/apache2/rfid-timing.htpasswd
LOGIN=rfid                       # the user name to type in the browser
DIR=$(cd "$(dirname "$0")" && pwd)

if [ "$(id -u)" -ne 0 ]; then
    echo "Run this with sudo." >&2
    exit 1
fi

set_password() {
    command -v htpasswd >/dev/null || { echo "htpasswd is missing: sudo apt install apache2-utils" >&2; exit 1; }
    echo "Choose the password for other computers (user name: $LOGIN)."
    # Write to a temporary file first, so a mistyped confirmation does not destroy the old password.
    TMP=$(mktemp)
    if htpasswd -c -B "$TMP" "$LOGIN"; then
        install -o root -g www-data -m 640 "$TMP" "$PASSWD"   # Apache may read it, others may not
        rm -f "$TMP"
    else
        rm -f "$TMP"
        echo "No password was set." >&2
        exit 1
    fi
}

case "${1:-}" in
remove)
    a2disconf -q rfid-timing 2>/dev/null || true
    rm -f "$CONF" "$PASSWD"
    # The Apache modules are left enabled: another site may use them by now.
    apache2ctl configtest && systemctl reload apache2
    echo "Removed."
    exit 0
    ;;
password)
    set_password
    echo "Password changed. It applies immediately."
    exit 0
    ;;
esac

[ -f "$PASSWD" ] || set_password
cp "$DIR/apache-rfid-timing.conf" "$CONF"
a2enmod -q proxy proxy_http auth_basic authn_file authz_user
a2enconf -q rfid-timing
if ! apache2ctl configtest; then
    # Never leave Apache with a configuration it cannot start from.
    a2disconf -q rfid-timing
    echo "Apache rejected the configuration; it was switched off again and Apache was not restarted." >&2
    exit 1
fi
systemctl restart apache2
echo "Installed. With start.py running, open:"
echo "  on this machine:      http://localhost/rfid-timing/     (no password)"
echo "  on other computers:   http://$(hostname -I | awk '{print $1}')/rfid-timing/     (user name $LOGIN and the password)"
