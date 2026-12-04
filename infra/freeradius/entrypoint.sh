#!/bin/sh
set -e

if [ -f "/run/secrets/radius_secret" ]; then
    RADIUS_SECRET=$(cat /run/secrets/radius_secret | tr -d '\r\n')
fi
if [ -f "/run/secrets/db_password" ]; then
    DB_PASSWORD=$(cat /run/secrets/db_password | tr -d '\r\n')
fi

RADDB_DIR="/etc/raddb"
[ -d "/etc/freeradius" ] && RADDB_DIR="/etc/freeradius"

sed "s|\${ENV:RADIUS_SECRET}|${RADIUS_SECRET}|g" /tmp/custom_raddb/clients.conf > "${RADDB_DIR}/clients.conf"
sed "s|\${ENV:DB_PASSWORD}|${DB_PASSWORD}|g" /tmp/custom_raddb/sql.conf > "${RADDB_DIR}/mods-enabled/sql"
cp /tmp/custom_raddb/radiusd.conf "${RADDB_DIR}/radiusd.conf"
if [ -f "/tmp/custom_raddb/queries.conf" ] && [ ! "/tmp/custom_raddb/queries.conf" -ef "${RADDB_DIR}/mods-config/sql/main/postgresql/queries.conf" ]; then
    mkdir -p "${RADDB_DIR}/mods-config/sql/main/postgresql"
    cp /tmp/custom_raddb/queries.conf "${RADDB_DIR}/mods-config/sql/main/postgresql/queries.conf"
    chmod 640 "${RADDB_DIR}/mods-config/sql/main/postgresql/queries.conf"
fi
[ -f "${RADDB_DIR}/sites-available/coa" ] && ln -sf "${RADDB_DIR}/sites-available/coa" "${RADDB_DIR}/sites-enabled/coa"
chmod 640 "${RADDB_DIR}/radiusd.conf" "${RADDB_DIR}/clients.conf" "${RADDB_DIR}/mods-enabled/sql"

if command -v radiusd >/dev/null 2>&1; then
    exec radiusd -f
else
    exec freeradius -f
fi