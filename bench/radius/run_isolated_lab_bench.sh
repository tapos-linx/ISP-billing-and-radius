#!/usr/bin/env bash
# Gate 19 Isolated-Lab End-to-End Loopback Benchmark Runner
# Strictly loopback-only (127.0.0.1). Zero impact on /opt/isp-billing, live DBs, or live ISP hardware.
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
AUTH_PORT="${AUTH_PORT:-18120}"
COA_PORT="${COA_PORT:-13799}"
MFS_PORT="${MFS_PORT:-18089}"
RADIUS_SECRET="${RADIUS_SECRET:-isolated-lab-mock-secret}"
BURST_COUNT="${BURST_COUNT:-200}"
CONCURRENCY="${CONCURRENCY:-20}"
MFS_COUNT="${MFS_COUNT:-50}"
MFS_SLO_P95_MS="${MFS_SLO_P95_MS:-3000.0}"

MOCK_PID=""
cleanup() {
  if [[ -n "${MOCK_PID:-}" ]] && kill -0 "$MOCK_PID" 2>/dev/null; then
    kill "$MOCK_PID" 2>/dev/null || true
    wait "$MOCK_PID" 2>/dev/null || true
  fi
}
trap cleanup EXIT INT TERM

echo "=================================================================="
echo " GATE 19 BENCHMARK — ISOLATED_LAB_MOCK_MODE (LOOPBACK 127.0.0.1)"
echo " Zero impact on /opt/isp-billing, live DBs, or live ISP hardware."
echo "=================================================================="

python3 - "$AUTH_PORT" "$COA_PORT" "$MFS_PORT" "$RADIUS_SECRET" << 'PYEOF' &
import hashlib
import http.server
import json
import socket
import socketserver
import struct
import sys
import threading
import time

auth_port = int(sys.argv[1])
coa_port = int(sys.argv[2])
mfs_port = int(sys.argv[3])
secret = sys.argv[4].encode("utf-8")

def tlv(attr_type: int, value: bytes) -> bytes:
    return struct.pack("!BB", attr_type, len(value) + 2) + value

def serve_auth():
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    sock.bind(("127.0.0.1", auth_port))
    while True:
        data, addr = sock.recvfrom(4096)
        if len(data) < 20:
            continue
        code, ident, length = struct.unpack("!BBH", data[:4])
        if code != 1:
            continue
        req_auth = data[4:20]
        reply_attrs = tlv(18, b"ISOLATED_LAB_MOCK_OK")
        r_len = 20 + len(reply_attrs)
        r_hdr = struct.pack("!BBH", 2, ident, r_len)
        r_auth = hashlib.md5(r_hdr + req_auth + reply_attrs + secret).digest()
        sock.sendto(r_hdr + r_auth + reply_attrs, addr)

def serve_coa():
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    sock.bind(("127.0.0.1", coa_port))
    while True:
        data, addr = sock.recvfrom(4096)
        if len(data) < 20:
            continue
        code, ident, length = struct.unpack("!BBH", data[:4])
        if code != 43:
            continue
        req_auth = data[4:20]
        req_attrs = data[20:length]
        expected_req = hashlib.md5(struct.pack("!BBH", code, ident, length) + (b"\x00" * 16) + req_attrs + secret).digest()
        if req_auth != expected_req:
            continue
        reply_attrs = tlv(18, b"COA_ACK_OK")
        r_len = 20 + len(reply_attrs)
        r_hdr = struct.pack("!BBH", 44, ident, r_len)
        r_auth = hashlib.md5(r_hdr + req_auth + reply_attrs + secret).digest()
        sock.sendto(r_hdr + r_auth + reply_attrs, addr)

def send_loopback_coa(sub_id: str, ident: int):
    attrs = tlv(1, sub_id.encode("utf-8")) + tlv(44, f"mfs-{ident}".encode("utf-8"))
    length = 20 + len(attrs)
    hdr = struct.pack("!BBH", 43, ident & 0xFF, length)
    req_auth = hashlib.md5(hdr + (b"\x00" * 16) + attrs + secret).digest()
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.settimeout(2.0)
    try:
        t0 = time.perf_counter()
        sock.sendto(hdr + req_auth + attrs, ("127.0.0.1", coa_port))
        resp, _ = sock.recvfrom(4096)
        t1 = time.perf_counter()
        if len(resp) < 20:
            return (False, 0.0)
        r_code, r_id, r_len = struct.unpack("!BBH", resp[:4])
        r_auth = resp[4:20]
        r_attrs = resp[20:r_len]
        expected = hashlib.md5(struct.pack("!BBH", r_code, r_id, r_len) + req_auth + r_attrs + secret).digest()
        return (r_code == 44 and r_id == (ident & 0xFF) and r_auth == expected, (t1 - t0) * 1000.0)
    finally:
        sock.close()

class MockMfsHandler(http.server.BaseHTTPRequestHandler):
    def log_message(self, format, *args):
        return

    def do_GET(self):
        if self.path == "/health":
            body = b'{"status":"ok","mode":"ISOLATED_LAB_MOCK_MODE"}'
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
        else:
            self.send_response(404)
            self.end_headers()

    def do_POST(self):
        if self.path != "/api/v1/mock/mfs/webhook":
            self.send_response(404)
            self.end_headers()
            return
        clen = int(self.headers.get("Content-Length", "0"))
        raw = self.rfile.read(clen) if clen > 0 else b"{}"
        payload = json.loads(raw.decode("utf-8"))
        sub_id = str(payload.get("subscriber_id", "sub-unknown"))
        seq = int(payload.get("seq", 1))
        ok, coa_ms = send_loopback_coa(sub_id, seq)
        status = 200 if ok else 502
        body = json.dumps({
            "mode": "ISOLATED_LAB_MOCK_MODE",
            "status": "reconnected" if ok else "coa_failed",
            "coa_ack": ok,
            "coa_ms": round(coa_ms, 3),
        }).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

class ReusableThreadingHTTPServer(socketserver.ThreadingMixIn, http.server.HTTPServer):
    allow_reuse_address = True
    daemon_threads = True

threading.Thread(target=serve_auth, daemon=True).start()
threading.Thread(target=serve_coa, daemon=True).start()
srv = ReusableThreadingHTTPServer(("127.0.0.1", mfs_port), MockMfsHandler)
srv.serve_forever()
PYEOF
MOCK_PID=$!

# Wait for loopback mock HTTP health endpoint
python3 - "$MFS_PORT" << 'PYEOF'
import sys, time, urllib.request
url = f"http://127.0.0.1:{sys.argv[1]}/health"
for _ in range(50):
    try:
        with urllib.request.urlopen(url, timeout=0.5) as r:
            if r.status == 200:
                sys.exit(0)
    except Exception:
        time.sleep(0.1)
print("ERROR: Mock server failed to become ready on loopback.", file=sys.stderr)
sys.exit(1)
PYEOF

echo "--- 1. RADIUS Auth & CoA UDP Burst (BURST_COUNT=${BURST_COUNT}, CONCURRENCY=${CONCURRENCY}) ---"
TARGET_HOST="127.0.0.1" \
AUTH_PORT="$AUTH_PORT" \
COA_PORT="$COA_PORT" \
RADIUS_SECRET="$RADIUS_SECRET" \
BURST_COUNT="$BURST_COUNT" \
CONCURRENCY="$CONCURRENCY" \
bash "${SCRIPT_DIR}/coa_burst_test.sh"

echo "--- 2. MFS Webhook -> CoA Reconnect Latency (${MFS_COUNT} requests, SLO P95 < ${MFS_SLO_P95_MS}ms) ---"
python3 - "$MFS_PORT" "$MFS_COUNT" "$MFS_SLO_P95_MS" << 'PYEOF'
import json, sys, time, urllib.request

mfs_port = int(sys.argv[1])
count = int(sys.argv[2])
slo_ms = float(sys.argv[3])
url = f"http://127.0.0.1:{mfs_port}/api/v1/mock/mfs/webhook"

latencies = []
ok = 0
fail = 0
for i in range(count):
    body = json.dumps({"subscriber_id": f"lab-sub-{i}@isp.local", "tx_id": f"MFS-{i:06d}", "seq": i + 1}).encode("utf-8")
    req = urllib.request.Request(url, data=body, headers={"Content-Type": "application/json"}, method="POST")
    t0 = time.perf_counter()
    try:
        with urllib.request.urlopen(req, timeout=3.0) as resp:
            data = json.loads(resp.read().decode("utf-8"))
            t1 = time.perf_counter()
            if resp.status == 200 and data.get("coa_ack") is True:
                ok += 1
                latencies.append((t1 - t0) * 1000.0)
            else:
                fail += 1
    except Exception:
        fail += 1

def pct(vals, p):
    if not vals:
        return 0.0
    s = sorted(vals)
    idx = min(len(s) - 1, max(0, int((p / 100.0) * len(s) + 0.999999) - 1))
    return s[idx]

p95 = round(pct(latencies, 95), 3)
passed = (fail == 0 and p95 < slo_ms)
print(json.dumps({
    "mode": "ISOLATED_LAB_MOCK_MODE",
    "mfs_webhook_to_coa": {
        "count": count,
        "ok": ok,
        "fail": fail,
        "p50_ms": round(pct(latencies, 50), 3),
        "p95_ms": p95,
        "p99_ms": round(pct(latencies, 99), 3),
        "slo_p95_ms": slo_ms,
        "pass": passed,
    }
}, indent=2))

if not passed:
    sys.exit(1)
PYEOF

echo "=== GATE 19 ISOLATED_LAB_MOCK_MODE: ALL 3 SLOs PASSED ==="
