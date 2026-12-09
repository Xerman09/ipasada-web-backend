#!/usr/bin/env bash
# Makes the Nginx, Supervisor and cron files for a second copy of iPasada on a server (staging),
# from the production files in deploy/. Each copy gets its own folder, domain, process names and
# Reverb port, so the two never share workers or live updates.
#
#   bash deploy/make-site.sh ipasada-staging staging.portal.example.ph /var/www/ipasada-staging 8081
#
# Writes deploy/out/<name>/{nginx.conf,supervisor.conf,cron}. docs/STAGING.md says where to copy them.
set -euo pipefail

if [ $# -ne 4 ]; then
  echo "Usage: bash deploy/make-site.sh <name> <domain> <app folder> <reverb port>" >&2
  echo "Example: bash deploy/make-site.sh ipasada-staging staging.portal.example.ph /var/www/ipasada-staging 8081" >&2
  exit 1
fi

NAME="$1" DOMAIN="$2" DIR="${3%/}" PORT="$4"
[[ "$NAME" =~ ^[a-z0-9-]+$ ]] || { echo "Name: lowercase letters, digits and dashes only." >&2; exit 1; }
[[ "$PORT" =~ ^[0-9]+$ ]] || { echo "Reverb port must be a number." >&2; exit 1; }
[ "$PORT" != 8080 ] || [ "$NAME" = ipasada ] || { echo "Port 8080 is production's Reverb; pick another (8081)." >&2; exit 1; }

HERE="$(cd "$(dirname "$0")" && pwd)"
OUT="$HERE/out/$NAME"
mkdir -p "$OUT"

render() {
  sed -e "s#/var/www/ipasada#${DIR}#g" \
      -e "s#portal\.example\.ph#${DOMAIN}#g" \
      -e "s#127\.0\.0\.1:8080#127.0.0.1:${PORT}#g" \
      -e "s#--port=8080#--port=${PORT}#g" \
      -e "s#program:ipasada-#program:${NAME}-#g" \
      -e "s#/etc/nginx/sites-available/ipasada#/etc/nginx/sites-available/${NAME}#g" \
      -e "s#/etc/supervisor/conf.d/ipasada\.conf#/etc/supervisor/conf.d/${NAME}.conf#g" \
      -e "s#/etc/cron\.d/ipasada#/etc/cron.d/${NAME}#g" \
      "$1"
}

render "$HERE/nginx/ipasada.conf" > "$OUT/nginx.conf"
render "$HERE/supervisor/ipasada.conf" > "$OUT/supervisor.conf"
render "$HERE/cron/ipasada" > "$OUT/cron"

echo "Wrote $OUT/nginx.conf, supervisor.conf and cron for $NAME ($DOMAIN, $DIR, Reverb on $PORT)."
