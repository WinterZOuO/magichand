#!/bin/bash
# MagicHand Streamer entrypoint.
#
# A pinned, documented variant of the official AVideo deploy/apache/docker-entrypoint
# (v29.10.0). Differences, and why:
#   - does NOT `git clone` the Encoder master branch at runtime and does not run an
#     Encoder inside this container: the Encoder is a separate, pinned service;
#   - TLS comes from mounted certificates (deployment/scripts/make-certs.sh), not a
#     4096-bit self-signed key generated on every start;
#   - the public HTTPS port is configurable (the official script assumes 443);
#   - the 213 MB User_Location IP-database import is skipped;
#   - the official script ends in an interactive `bash`; this one does not;
#   - cron jobs run as www-data (the official crontab is installed for root).
# The official installer itself (install/cli.php) and updater (install/updatedb.php)
# are used unmodified.
set -Eeuo pipefail

log() { printf 'magichand-entrypoint -- %s\n' "$*"; }
die() { printf 'magichand-entrypoint -- ERROR: %s\n' "$*" >&2; exit 1; }

APP=/var/www/html/AVideo
PUBLIC_HOST="${PUBLIC_HOST:-localhost}"
PUBLIC_HTTPS_PORT="${PUBLIC_HTTPS_PORT:-8443}"
ENCODER_INTERNAL_PORT="${ENCODER_INTERNAL_PORT:-8002}"
STREAMER_MAX_WORKERS="${STREAMER_MAX_WORKERS:-10}"
CONTACT_EMAIL="${CONTACT_EMAIL:-admin@magichand.test}"

# Origin string AVideo stores as webSiteRootURL host part. Port 443 is implicit.
if [ "$PUBLIC_HTTPS_PORT" = "443" ]; then SERVER_NAME="$PUBLIC_HOST"; else SERVER_NAME="${PUBLIC_HOST}:${PUBLIC_HTTPS_PORT}"; fi
export SERVER_NAME

for v in DB_MYSQL_HOST DB_MYSQL_PORT DB_MYSQL_NAME DB_MYSQL_USER DB_MYSQL_PASSWORD SYSTEM_ADMIN_PASSWORD; do
  [ -n "${!v:-}" ] || die "required environment variable $v is empty (see .env.example)"
done
case "$SYSTEM_ADMIN_PASSWORD" in password|CHANGE_ME) die "SYSTEM_ADMIN_PASSWORD is a placeholder; run deployment/scripts/gen-secrets.sh";; esac

# ---- 1. TLS material ---------------------------------------------------------------
for f in server.crt server.key; do
  [ -s "/certs/$f" ] || die "/certs/$f missing - run deployment/scripts/make-certs.sh (dev) or mount real certificates (prod)"
done
if [ -s /certs/ca.crt ]; then
  # Trust the dev CA inside this container so PHP/curl TLS verification works for
  # same-origin calls (AVideo: CustomizeAdvanced "Verify SSL certificates").
  cp /certs/ca.crt /usr/local/share/ca-certificates/magichand-dev-ca.crt
  update-ca-certificates >/dev/null 2>&1 || log "WARN: update-ca-certificates failed"
fi

# ---- 2. Apache configuration ---------------------------------------------------------
log "rendering Apache configuration (origin https://${SERVER_NAME}/)"
sed -e "s#__PUBLIC_HOST__#${PUBLIC_HOST}#g" \
    -e "s#__PUBLIC_HTTPS_PORT__#${PUBLIC_HTTPS_PORT}#g" \
    -e "s#__CONTACT_EMAIL__#${CONTACT_EMAIL}#g" \
    /etc/magichand/apache/vhost.conf.tmpl > /etc/apache2/sites-enabled/000-default.conf
sed -e "s#__ENCODER_INTERNAL_PORT__#${ENCODER_INTERNAL_PORT}#g" \
    -e "s#__PUBLIC_PORT_FOR_HEADER__#${PUBLIC_HTTPS_PORT}#g" \
    /etc/magichand/apache/app-common.conf.tmpl > /etc/magichand/apache/app-common.conf
printf 'Listen 80\nListen %s\n' "${PUBLIC_HTTPS_PORT}" > /etc/apache2/ports.conf
cat > /etc/apache2/conf-enabled/magichand-mpm.conf <<EOF
# Small-VM tuning (mod_php => prefork). Each worker may use up to PHP memory_limit.
<IfModule mpm_prefork_module>
    StartServers            2
    MinSpareServers         1
    MaxSpareServers         3
    MaxRequestWorkers       ${STREAMER_MAX_WORKERS}
    MaxConnectionsPerChild  500
</IfModule>
ServerTokens Prod
ServerSignature Off
EOF
apachectl configtest

# ---- 3. Wait for the database -----------------------------------------------------------
log "waiting for database ${DB_MYSQL_HOST}:${DB_MYSQL_PORT}"
ok=0
for _ in $(seq 1 60); do
  if php -r 'mysqli_report(MYSQLI_REPORT_OFF); $m=@new mysqli(getenv("DB_MYSQL_HOST"),getenv("DB_MYSQL_USER"),(string)getenv("DB_MYSQL_PASSWORD"),getenv("DB_MYSQL_NAME"),(int)getenv("DB_MYSQL_PORT")); exit($m->connect_errno ? 1 : 0);'; then ok=1; break; fi
  sleep 2
done
[ "$ok" = 1 ] || die "database not reachable after 120 s"

# ---- 4. First start: official installer (unmodified) -------------------------------------
if [ ! -f "$APP/videos/configuration.php" ]; then
  log "first start: running the official installer (install/cli.php) - creates schema, admin user, plugin tables"
  (cd "$APP/install" && php ./cli.php)
  [ -f "$APP/videos/configuration.php" ] || die "installer did not create videos/configuration.php"
else
  log "existing installation found (videos/configuration.php) - skipping installer"
fi

# ---- 5. Every start: idempotent configuration -----------------------------------------------
# 'docker mode' marker read by AVideo (objects/functionsDocker.php: isDocker()).
printf '{"SOCKET_PORT":2053, "HTTP_PORT":80, "HTTPS_PORT":%s, "SERVER_NAME":"%s", "NGINX_RTMP_PORT":1935, "NGINX_HTTP_PORT":8080, "NGINX_HTTPS_PORT":8443}\n' \
  "$PUBLIC_HTTPS_PORT" "$PUBLIC_HOST" > /var/www/docker_vars.json
chmod 0644 /var/www/docker_vars.json

# Make the public name resolve to this container for same-origin self requests
# (the official script does the same; "localhost" needs nothing).
if [ "$PUBLIC_HOST" != "localhost" ] && ! grep -q " ${PUBLIC_HOST}\$" /etc/hosts; then
  echo "127.0.0.1 ${PUBLIC_HOST}" >> /etc/hosts
fi

php /usr/local/share/magichand/set-encoder-url.php "https://${SERVER_NAME}/Encoder/"
log "running install/updatedb.php (official core schema updates)"
(cd "$APP/install" && php updatedb.php >/dev/null) || log "WARN: updatedb.php returned non-zero"

rm -rf "$APP/videos/cache"
mkdir -p "$APP/videos"
chown -R www-data:www-data "$APP/videos"
# Never serve the stray lock/temp files of the installer
rm -f "$APP/videos/.installer.lock" 2>/dev/null || true

# ---- 6. Background processing: cron as www-data ----------------------------------------------
log "starting cron (Scheduler plugin every minute, as www-data)"
crontab -u www-data /etc/magichand/crontab
cron

# ---- 7. Apache in the foreground -----------------------------------------------------------------
rm -f /var/run/apache2/apache2.pid
log "starting Apache (https://${SERVER_NAME}/ ; Encoder proxied at /Encoder/ -> 127.0.0.1:${ENCODER_INTERNAL_PORT})"
exec apachectl -DFOREGROUND
