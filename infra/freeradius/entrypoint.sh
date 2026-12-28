#!/bin/sh
set -e

# Load secrets from Docker secrets directory (mounted as a bind volume).
# FreeRADIUS's native ${ENV:VAR} expansion is unreliable in this image, so we
# substitute the values directly into the config files at container startup.
SECRETS_DIR="/run/secrets"
RADIUS_SECRET=""
RADIUS_STATUS_SECRET=""
DB_USERNAME="${DB_USERNAME:-isp_admin}"
DB_PASSWORD=""

if [ -f "${SECRETS_DIR}/radius_secret.txt" ]; then
    RADIUS_SECRET=$(cat "${SECRETS_DIR}/radius_secret.txt" | tr -d '\r\n')
elif [ -f "${SECRETS_DIR}/radius_secret" ]; then
    RADIUS_SECRET=$(cat "${SECRETS_DIR}/radius_secret" | tr -d '\r\n')
fi
if [ -f "${SECRETS_DIR}/radius_status_secret.txt" ]; then
    RADIUS_STATUS_SECRET=$(cat "${SECRETS_DIR}/radius_status_secret.txt" | tr -d '\r\n')
elif [ -f "${SECRETS_DIR}/radius_status_secret" ]; then
    RADIUS_STATUS_SECRET=$(cat "${SECRETS_DIR}/radius_status_secret" | tr -d '\r\n')
fi
if [ "${DB_USERNAME}" = "isp_app" ] && [ -f "${SECRETS_DIR}/app_db_password.txt" ]; then
    DB_PASSWORD=$(cat "${SECRETS_DIR}/app_db_password.txt" | tr -d '\r\n')
elif [ "${DB_USERNAME}" = "freeradius_app" ] && [ -f "${SECRETS_DIR}/freeradius_db_password.txt" ]; then
    DB_PASSWORD=$(cat "${SECRETS_DIR}/freeradius_db_password.txt" | tr -d '\r\n')
elif [ -f "${SECRETS_DIR}/db_password.txt" ]; then
    DB_PASSWORD=$(cat "${SECRETS_DIR}/db_password.txt" | tr -d '\r\n')
elif [ -f "${SECRETS_DIR}/db_password" ]; then
    DB_PASSWORD=$(cat "${SECRETS_DIR}/db_password" | tr -d '\r\n')
fi

# freeradius/freeradius-server:3.2.3-alpine reads its configuration from
# /opt/etc/raddb (compiled-in sysconfdir with prefix=/opt). Copy the custom
# RADIUS config there, substituting secrets via sed.
RADDB_DIR="/opt/etc/raddb"

sed "s|\${ENV:RADIUS_SECRET}|${RADIUS_SECRET}|g" /tmp/custom_raddb/clients.conf > "${RADDB_DIR}/clients.conf"
sed -e "s|\${ENV:DB_USERNAME}|${DB_USERNAME}|g" -e "s|\${ENV:DB_PASSWORD}|${DB_PASSWORD}|g" /tmp/custom_raddb/sql.conf > "${RADDB_DIR}/mods-enabled/sql"
cp /tmp/custom_raddb/radiusd.conf "${RADDB_DIR}/radiusd.conf"
if [ -f "/tmp/custom_raddb/queries.conf" ]; then
    mkdir -p "${RADDB_DIR}/mods-config/sql/main/postgresql"
    cp /tmp/custom_raddb/queries.conf "${RADDB_DIR}/mods-config/sql/main/postgresql/queries.conf"
    chmod 640 "${RADDB_DIR}/mods-config/sql/main/postgresql/queries.conf"
fi
if [ -f "/tmp/custom_raddb/sites-available/default" ]; then
    mkdir -p "${RADDB_DIR}/sites-available" "${RADDB_DIR}/sites-enabled"
    cp /tmp/custom_raddb/sites-available/default "${RADDB_DIR}/sites-available/default"
    chmod 640 "${RADDB_DIR}/sites-available/default"
fi
[ -f "${RADDB_DIR}/sites-available/default" ] && ln -sf "${RADDB_DIR}/sites-available/default" "${RADDB_DIR}/sites-enabled/default"
if [ -f "/tmp/custom_raddb/sites-available/coa" ]; then
    mkdir -p "${RADDB_DIR}/sites-available" "${RADDB_DIR}/sites-enabled"
    cp /tmp/custom_raddb/sites-available/coa "${RADDB_DIR}/sites-available/coa"
    chmod 640 "${RADDB_DIR}/sites-available/coa"
fi
[ -f "${RADDB_DIR}/sites-available/coa" ] && ln -sf "${RADDB_DIR}/sites-available/coa" "${RADDB_DIR}/sites-enabled/coa"
if [ -n "${RADIUS_STATUS_SECRET}" ] && [ -f "/tmp/custom_raddb/sites-available/status" ]; then
    sed "s|\${ENV:RADIUS_STATUS_SECRET}|${RADIUS_STATUS_SECRET}|g" /tmp/custom_raddb/sites-available/status > "${RADDB_DIR}/sites-available/status"
    chmod 640 "${RADDB_DIR}/sites-available/status"
    ln -sf "${RADDB_DIR}/sites-available/status" "${RADDB_DIR}/sites-enabled/status"
fi
if [ -f "/tmp/custom_raddb/mods-available/pap" ]; then
    mkdir -p "${RADDB_DIR}/mods-available" "${RADDB_DIR}/mods-enabled"
    cp /tmp/custom_raddb/mods-available/pap "${RADDB_DIR}/mods-available/pap"
    chmod 640 "${RADDB_DIR}/mods-available/pap"
fi
[ -f "${RADDB_DIR}/mods-available/pap" ] && ln -sf "${RADDB_DIR}/mods-available/pap" "${RADDB_DIR}/mods-enabled/pap"

chmod 640 "${RADDB_DIR}/radiusd.conf" "${RADDB_DIR}/clients.conf" "${RADDB_DIR}/mods-enabled/sql"
# Ensure the freerad user can read all config files and traverse directories.
chmod -R o+rX "${RADDB_DIR}" 2>/dev/null || true

# rlm_sql_postgresql.so needs libpq.so.5 (baked into isp-billing/freeradius:3.2.3-libpq).
if [ ! -e /usr/lib/libpq.so.5 ]; then
    apk add --no-cache libpq 2>/dev/null || true
fi

# The image ships no freerad user/group; create them so radiusd can drop
# privileges (security { user = freerad; group = freerad; } in radiusd.conf).
if ! getent group freerad >/dev/null 2>&1; then
    addgroup -S freerad 2>/dev/null || true
fi
if ! getent passwd freerad >/dev/null 2>&1; then
    adduser -S -D -G freerad -s /sbin/nologin freerad 2>/dev/null || true
fi

# radiusd writes its log + pid as freerad after dropping privileges.
mkdir -p /var/log/freeradius /var/run/freeradius
chown -R freerad:freerad /var/log/freeradius /var/run/freeradius 2>/dev/null || true

# freeradius/freeradius-server:3.2.3-alpine installs the daemon at /opt/sbin/radiusd
# (not on PATH). Use the absolute path so the container does not crash with exit 127.
if [ -x /opt/sbin/radiusd ]; then
    exec /opt/sbin/radiusd -f -l stdout
elif command -v radiusd >/dev/null 2>&1; then
    exec radiusd -f
else
    exec freeradius -f
fi
