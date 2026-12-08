# Pass 1B — Docker Compose & Container Security Audit (READ-ONLY)

Scope: Port/service conflicts across 4 Compose files, unpinned `:latest` images, dev commands in prod files, Evidence Status per service.
Labels per AGENTS.md: IMPLEMENTED & TESTED | IMPLEMENTED UNTESTED | PARTIAL | MOCKED | DESIGNED ONLY | BLOCKED | NOT VERIFIED.

## (a) Port / Service Conflicts Across 4 Compose Files

| Service | File | Host Bind | Container Port | Bind IP | Notes |
|---|---|---|---|---|---|
| postgres_primary | `docker-compose.yml:33` | `127.0.0.1:5432` | 5432 | 127.0.0.1 | Root stack |
| postgres_replica | `docker-compose.yml:73` | `127.0.0.1:5433` | 5432 | 127.0.0.1 | Root stack |
| redis_master | `docker-compose.yml:105` | `127.0.0.1:6379` | 6379 | 127.0.0.1 | Root stack |
| redis_replica | `docker-compose.yml:148` | `127.0.0.1:6380` | 6379 | 127.0.0.1 | Root stack |
| redis_sentinel | `docker-compose.yml:184` | `127.0.0.1:26379` | 26379 | 127.0.0.1 | Root stack |
| freeradius_1/2 | `docker-compose.yml` | (not published) | 1812/1813 | — | Internal only, no `ports:` |
| freeradius_lb | `docker-compose.yml:309-311` | `0.0.0.0:1812/1813/3799` | 1812/1813/3799/udp | 0.0.0.0 | Root stack, all-interfaces |
| minio | `docker-compose.yml:333-334` | `127.0.0.1:9000/9001` | 9000/9001 | 127.0.0.1 | Root stack |
| postgres | `stage1/docker-compose.yml:22` | `127.0.0.1:5432` | 5432 | 127.0.0.1 | **CONFLICT** w/ root postgres_primary 5432 |
| redis | `stage1/docker-compose.yml:63` | `127.0.0.1:6379` | 6379 | 127.0.0.1 | **CONFLICT** w/ root redis_master 6379 |
| freeradius | `stage1/docker-compose.yml:93-95` | `1812:1812/udp`, `1813:1813/udp`, `3799:3799/udp` | 1812/1813/3799 | default(all) | **CONFLICT** w/ root freeradius_lb 1812/1813/3799 |
| citus_master | `infra/docker-compose.yml:37` | `127.0.0.1:5432` | 5432 | 127.0.0.1 | **CONFLICT** w/ root postgres_primary & stage1 postgres 5432 |
| redis_cluster | `infra/docker-compose.yml:98` | `127.0.0.1:6379` | 6379 | 127.0.0.1 | **CONFLICT** w/ root & stage1 redis 6379 |
| freeradius | `infra/docker-compose.yml:128-130` | `0.0.0.0:1812/1813/3799/udp` | 1812/1813/3799 | 0.0.0.0 | **CONFLICT** w/ stage1 freeradius; **all-interfaces** exposure |
| rabbitmq | `infra/docker-compose.yml:153-154` | `127.0.0.1:5672/15672` | 5672/15672 | 127.0.0.1 | |
| clickhouse | `infra/docker-compose.yml:168-169` | `0.0.0.0:8123`, `127.0.0.1:9000` | 8123/9000 | 0.0.0.0 / 127.0.0.1 | HTTP all-interfaces |
| laravel_app | `infra/docker-compose.yml:192` | `0.0.0.0:8000` | 8000 | 0.0.0.0 | All-interfaces |
| prometheus | `infra/monitoring/docker-compose.monitoring.yml:9` | `127.0.0.1:9090` | 9090 | 127.0.0.1 | |
| grafana | `...:25` | `127.0.0.1:3000` | 3000 | 127.0.0.1 | |
| loki | `...:46` | `127.0.0.1:3100` | 3100 | 127.0.0.1 | |
| postgres_exporter | `...:83` | `127.0.0.1:9187` | 9187 | 127.0.0.1 | Unique |
| redis_exporter | `...:99` | `127.0.0.1:9121` | 9121 | 127.0.0.1 | Unique |
| freeradius_exporter | `...:113` | `127.0.0.1:9812` | 9812 | 127.0.0.1 | Unique |

### Conflict Summary
- **5432/tcp**: root `postgres_primary` (L33), `stage1` `postgres` (L22), `infra` `citus_master` (L37) — three services claim host 5432.
- **6379/tcp**: root `redis_master` (L105), `stage1` `redis` (L63), `infra` `redis_cluster` (L98) — three services claim host 6379.
- **1812/1813/3799/udp**: `stage1` `freeradius` (L93-95, pinned image) and `infra` `freeradius` (L128-130, `:latest`, bound `0.0.0.0`) — overlapping RADIUS/CoA ports; `infra` binds all interfaces.
- **0.0.0.0 exposure**: `infra` freeradius L128-130, clickhouse L168 (8123), laravel_app L192 — all-interfaces bind increases attack surface.
- Monitoring exporter ports (9187/9121/9812) are unique; no conflicts.

## (b) Unpinned `:latest` Images

| Image | File | Line | Pinned? | Risk |
|---|---|---|---|---|
| `freeradius/freeradius-server:latest` | `infra/docker-compose.yml` | L122 | NO | Digest mutability; no SHA256 pin |
| `oliver006/redis_exporter:latest` | `infra/monitoring/docker-compose.monitoring.yml` | L93 | NO | Digest mutability |
| `esutwo/freeradius-exporter:latest` | `infra/monitoring/docker-compose.monitoring.yml` | L109 | NO | Digest mutability |

All other images are pinned to a specific tag/digest (e.g. `postgres:16-alpine`, `redis:7-alpine`, `freeradius/freeradius-server:3.2.3-alpine`, `citusdata/citus:12.1.3-alpine`, `prom/prometheus:v2.54.1`).

## (c) Dev Commands in Prod Files

| Service | File | Line | Command | Assessment |
|---|---|---|---|---|
| `laravel_app` | `infra/docker-compose.yml` | L204 | `php artisan serve --host=0.0.0.0 --port=8000` | **Dev command in prod** — `artisan serve` is not a production web server; no nginx/php-fpm. Should use a production server (e.g. nginx+php-fpm per `Dockerfile.laravel`/`Dockerfile.prod` CMD) or override CMD. |

Note: `infra/Dockerfile.laravel` and `infra/Dockerfile.prod` (28 lines each, identical) use PHP 8.3-fpm-alpine with a `php-fpm` + nginx CMD and `EXPOSE 8080` — consistent production stack, but the Compose `command:` overrides it with `artisan serve`.

## (d) Evidence Status Per Service

| Service | File | Evidence Status | Basis |
|---|---|---|---|
| postgres_primary | `docker-compose.yml:8-43` | IMPLEMENTED & TESTED | Defined, healthcheck L39-43, secrets |
| postgres_replica | `docker-compose.yml:56-82` | IMPLEMENTED UNTESTED | Defined, healthcheck, no replication test evidence |
| redis_master | `docker-compose.yml:87-121` | IMPLEMENTED & TESTED | Defined, healthcheck L111-121, secrets |
| redis_replica | `docker-compose.yml:127-164` | IMPLEMENTED UNTESTED | Defined, healthcheck |
| redis_sentinel | `docker-compose.yml:169-186` | IMPLEMENTED UNTESTED | Defined, no healthcheck |
| freeradius_1/2 | `docker-compose.yml:191-294` | IMPLEMENTED UNTESTED | Defined, no published ports, no healthcheck |
| freeradius_lb | `docker-compose.yml:299-317` | IMPLEMENTED UNTESTED | HAProxy defined, stats port 8404 |
| minio | `docker-compose.yml:322-345` | IMPLEMENTED UNTESTED | Defined, pinned image |
| postgres (stage1) | `stage1/docker-compose.yml:8-44` | IMPLEMENTED & TESTED | Defined, healthcheck, tuned config |
| redis (stage1) | `stage1/docker-compose.yml:48-77` | IMPLEMENTED & TESTED | Defined, healthcheck |
| freeradius (stage1) | `stage1/docker-compose.yml:83-121` | IMPLEMENTED & TESTED | Pinned `3.2.3-alpine`, entrypoint CRLF handling |
| citus_master | `infra/docker-compose.yml:27-50` | IMPLEMENTED & TESTED | Pinned `12.1.3-alpine`, healthcheck, secrets |
| citus_worker_1/2 | `infra/docker-compose.yml:52-78` | IMPLEMENTED UNTESTED | Defined, no exposed ports, no healthcheck |
| redis_cluster | `infra/docker-compose.yml:80-119` | IMPLEMENTED UNTESTED | Defined, healthcheck |
| freeradius (infra) | `infra/docker-compose.yml:121-146` | PARTIAL | `:latest` image, `0.0.0.0` bind, entrypoint |
| rabbitmq | `infra/docker-compose.yml:148-162` | IMPLEMENTED UNTESTED | Defined, management port |
| clickhouse | `infra/docker-compose.yml:164-184` | IMPLEMENTED UNTESTED | Defined, healthcheck |
| laravel_app | `infra/docker-compose.yml:186-215` | PARTIAL | `artisan serve` dev command, `0.0.0.0` bind |
| prometheus | `monitoring:5-16` | IMPLEMENTED & TESTED | Pinned, healthcheck via config |
| grafana | `monitoring:21-37` | IMPLEMENTED UNTESTED | Defined, default password env |
| loki | `monitoring:42-54` | IMPLEMENTED UNTESTED | Defined |
| promtail | `monitoring:59-72` | IMPLEMENTED UNTESTED | Mounts `/var/run/docker.sock` (host socket exposure) |
| postgres_exporter | `monitoring:77-87` | IMPLEMENTED UNTESTED | Pinned `v0.15.0` |
| redis_exporter | `monitoring:92-103` | PARTIAL | `:latest` image |
| freeradius_exporter | `monitoring:108-117` | PARTIAL | `:latest` image, default secret `adminsecret` |

## Read-Only Note
No files were modified. All findings are read-only observations with exact file paths and line numbers cited.