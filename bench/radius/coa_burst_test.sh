#!/usr/bin/env bash
# Gate 19 Isolated-Lab RADIUS Auth (RFC 2865) & CoA (RFC 5176) UDP Burst Harness
# Strictly loopback-only by default (127.0.0.1). Zero live ISP hardware access.
set -Eeuo pipefail

TARGET_HOST="${TARGET_HOST:-127.0.0.1}"
AUTH_PORT="${AUTH_PORT:-18120}"
COA_PORT="${COA_PORT:-13799}"
RADIUS_SECRET="${RADIUS_SECRET:-isolated-lab-mock-secret}"
BURST_COUNT="${BURST_COUNT:-200}"
CONCURRENCY="${CONCURRENCY:-20}"
AUTH_SLO_P95_MS="${AUTH_SLO_P95_MS:-10.0}"
COA_SLO_P95_MS="${COA_SLO_P95_MS:-500.0}"
ALLOW_NON_LOOPBACK="${ALLOW_NON_LOOPBACK:-0}"

if [[ "$TARGET_HOST" != "127.0.0.1" && "$TARGET_HOST" != "::1" && "$TARGET_HOST" != "localhost" && "$ALLOW_NON_LOOPBACK" != "1" ]]; then
  echo "ABORT: TARGET_HOST=$TARGET_HOST is not loopback. Set ALLOW_NON_LOOPBACK=1 only for an isolated lab host." >&2
  exit 2
fi

python3 - "$TARGET_HOST" "$AUTH_PORT" "$COA_PORT" "$RADIUS_SECRET" "$BURST_COUNT" "$CONCURRENCY" "$AUTH_SLO_P95_MS" "$COA_SLO_P95_MS" << 'PYEOF'
import concurrent.futures
import hashlib
import json
import os
import socket
import struct
import sys
import time

host = sys.argv[1]
auth_port = int(sys.argv[2])
coa_port = int(sys.argv[3])
secret = sys.argv[4].encode("utf-8")
burst_count = int(sys.argv[5])
concurrency = int(sys.argv[6])
auth_slo_ms = float(sys.argv[7])
coa_slo_ms = float(sys.argv[8])

def tlv(attr_type: int, value: bytes) -> bytes:
    return struct.pack("!BB", attr_type, len(value) + 2) + value

def percentile(values, pct):
    if not values:
        return 0.0
    s = sorted(values)
    idx = min(len(s) - 1, max(0, int((pct / 100.0) * len(s) + 0.999999) - 1))
    return s[idx]

def run_auth_one(idx: int):
    ident = (idx + 1) & 0xFF
    req_auth = os.urandom(16)
    attrs = tlv(1, f"lab-sub-{idx}@isp.local".encode("utf-8")) + tlv(4, socket.inet_aton("127.0.0.1"))
    length = 20 + len(attrs)
    pkt = struct.pack("!BBH", 1, ident, length) + req_auth + attrs

    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.settimeout(2.0)
    try:
        t0 = time.perf_counter()
        sock.sendto(pkt, (host, auth_port))
        resp, _ = sock.recvfrom(4096)
        t1 = time.perf_counter()
        if len(resp) < 20:
            return (False, 0.0)
        r_code, r_id, r_len = struct.unpack("!BBH", resp[:4])
        r_auth = resp[4:20]
        r_attrs = resp[20:r_len]
        expected = hashlib.md5(struct.pack("!BBH", r_code, r_id, r_len) + req_auth + r_attrs + secret).digest()
        ok = (r_code == 2 and r_id == ident and r_auth == expected)
        return (ok, (t1 - t0) * 1000.0)
    except Exception:
        return (False, 0.0)
    finally:
        sock.close()

def run_coa_one(idx: int):
    ident = (idx + 1) & 0xFF
    attrs = (
        tlv(1, f"lab-sub-{idx}@isp.local".encode("utf-8"))
        + tlv(44, f"sess-lab-{idx:06d}".encode("utf-8"))
    )
    length = 20 + len(attrs)
    hdr = struct.pack("!BBH", 43, ident, length)
    req_auth = hashlib.md5(hdr + (b"\x00" * 16) + attrs + secret).digest()
    pkt = hdr + req_auth + attrs

    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.settimeout(2.0)
    try:
        t0 = time.perf_counter()
        sock.sendto(pkt, (host, coa_port))
        resp, _ = sock.recvfrom(4096)
        t1 = time.perf_counter()
        if len(resp) < 20:
            return (False, 0.0)
        r_code, r_id, r_len = struct.unpack("!BBH", resp[:4])
        r_auth = resp[4:20]
        r_attrs = resp[20:r_len]
        expected = hashlib.md5(struct.pack("!BBH", r_code, r_id, r_len) + req_auth + r_attrs + secret).digest()
        ok = (r_code == 44 and r_id == ident and r_auth == expected)
        return (ok, (t1 - t0) * 1000.0)
    except Exception:
        return (False, 0.0)
    finally:
        sock.close()

def run_suite(fn, count):
    t_start = time.perf_counter()
    latencies = []
    ok_count = 0
    fail_count = 0
    with concurrent.futures.ThreadPoolExecutor(max_workers=concurrency) as ex:
        for ok, ms in ex.map(fn, range(count)):
            if ok:
                ok_count += 1
                latencies.append(ms)
            else:
                fail_count += 1
    elapsed = max(1e-6, time.perf_counter() - t_start)
    return {
        "count": count,
        "ok": ok_count,
        "fail": fail_count,
        "rps": round(ok_count / elapsed, 2),
        "p50_ms": round(percentile(latencies, 50), 3),
        "p95_ms": round(percentile(latencies, 95), 3),
        "p99_ms": round(percentile(latencies, 99), 3),
        "max_ms": round(max(latencies) if latencies else 0.0, 3),
    }

auth_res = run_suite(run_auth_one, burst_count)
coa_res = run_suite(run_coa_one, burst_count)

auth_pass = (auth_res["fail"] == 0 and auth_res["p95_ms"] < auth_slo_ms)
coa_pass = (coa_res["fail"] == 0 and coa_res["p95_ms"] < coa_slo_ms)

summary = {
    "mode": "ISOLATED_LAB_MOCK_MODE",
    "target_host": host,
    "concurrency": concurrency,
    "radius_auth": {**auth_res, "slo_p95_ms": auth_slo_ms, "pass": auth_pass},
    "radius_coa": {**coa_res, "slo_p95_ms": coa_slo_ms, "pass": coa_pass},
}
print(json.dumps(summary, indent=2))

if not (auth_pass and coa_pass):
    sys.exit(1)
PYEOF
