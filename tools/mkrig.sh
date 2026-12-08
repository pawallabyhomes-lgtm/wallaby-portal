#!/bin/bash
# The test portal. One command builds a private copy of the portal with made-up jobs and logins, and starts it.
#   bash tools/mkrig.sh <name> <port> [code folder]
# name: any short name. port: for example 8801. code folder: default is portal/ in this repository.
# It lives in $RIGS/<name> (default /tmp/wallaby-rigs). It never touches the live portal, sends no email
# (mail goes to a log file) and cannot send a text (no key, and the text address points nowhere).
# Logins (password rig-password-2026): winston@rig.test owner, celine@rig.test staff, sales@rig.test sales.
# In tests, sign in with  /rigas?e=<email>  (the rig only).
set -e
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(dirname "$HERE")
NAME=${1:?name}; PORT=${2:?port}; SRC=${3:-$REPO/portal}
RIGS=${RIGS:-/tmp/wallaby-rigs}; R=$RIGS/$NAME
pkill -f -- "[-]S 127.0.0.1:$PORT " 2>/dev/null || true
rm -rf "$R"; mkdir -p "$R/var/www" "$R/home/wallabyh/wallaby-secure" "$R/var/wallaby-portal-private"
cp -a "$SRC" "$R/var/www/portal"
ln -s "$R/home/wallabyh/wallaby-secure" "$R/var/wallaby-secure"     # a LINK, as on the server
cp "$HERE/rig/rig-config.php" "$R/var/www/portal/config.php"
sed -i "s#127.0.0.1:8800'#127.0.0.1:$PORT'#" "$R/var/www/portal/config.php"
cp "$HERE/rig/router.php" "$R/router.php"; cp "$HERE/rig/fakesend.sh" "$R/fakesend.sh"; chmod +x "$R/fakesend.sh"
for f in php-errors.log mail.log server.log; do : > "$R/$f"; done
AS=""; if [ "$(id -u)" = 0 ] && id www-data >/dev/null 2>&1; then chown -R www-data:www-data "$R"; AS="runuser -u www-data --"; fi
(cd "$R/var/www/portal" && $AS php -d opcache.enable=0 -d sendmail_path="$R/fakesend.sh $R/mail.log" "$HERE/rig/fixture.php" "$R/var/www/portal")
[ -n "$AS" ] && chown -R www-data:www-data "$R"
(cd "$R" && PHP_CLI_SERVER_WORKERS=4 nohup $AS php -d opcache.enable=0 -d upload_max_filesize=25M -d post_max_size=64M \
  -d display_errors=1 -d error_reporting=-1 -d log_errors=1 -d error_log="$R/php-errors.log" \
  -d sendmail_path="$R/fakesend.sh $R/mail.log" -S 127.0.0.1:$PORT "$R/router.php" > "$R/server.log" 2>&1 &)
for i in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/admin.php" && break; sleep 0.2; done
echo "test portal $NAME: http://127.0.0.1:$PORT  folder: $R"
