# Pinned FreeRADIUS 3.2.3 image with PostgreSQL driver library (libpq) baked in.
# Eliminates runtime `apk add --no-cache libpq` dependency and ensures the
# non-privileged `freerad` user/group exist at build time.
FROM freeradius/freeradius-server:3.2.3-alpine

USER root

RUN apk add --no-cache libpq \
    && (getent group freerad >/dev/null 2>&1 || getent group freerad >/dev/null 2>&1 || addgroup -S freerad) \
    && (getent passwd freerad >/dev/null 2>&1 || adduser -S -D -G freerad -s /sbin/nologin freerad) \
    && mkdir -p /var/log/freeradius /var/run/freeradius \
    && chown -R freerad:freerad /var/log/freeradius /var/run/freeradius

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD pgrep -x radiusd >/dev/null 2>&1 || exit 1
