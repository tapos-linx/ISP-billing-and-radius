#!/usr/bin/env python3
"""Minimal RFC 2865/2869 FreeRADIUS Status-Server Prometheus exporter.

Reads RADIUS_STATUS_SECRET from /run/secrets/radius_status_secret.txt (preferred)
or env var RADIUS_STATUS_SECRET. Never logs secret values.
"""

from __future__ import annotations

import hashlib
import hmac
import os
import socket
import struct
import time
from http.server import BaseHTTPRequestHandler, HTTPServer

RADIUS_HOST = os.environ.get("RADIUS_STATUS_HOST", "freeradius_aaa")
RADIUS_PORT = int(os.environ.get("RADIUS_STATUS_PORT", "18121"))
LISTEN_PORT = int(os.environ.get("LISTEN_PORT", "9812"))
SECRET_FILE = os.environ.get("RADIUS_STATUS_SECRET_FILE", "/run/secrets/radius_status_secret.txt")

FREERADIUS_VENDOR_ID = 11344
VSA_STATS_MAP = {
    128: "freeradius_access_requests_total",
    129: "freeradius_access_accepts_total",
    130: "freeradius_access_rejects_total",
    131: "freeradius_access_challenges_total",
    132: "freeradius_auth_responses_total",
    133: "freeradius_auth_duplicate_requests_total",
    134: "freeradius_auth_malformed_requests_total",
    135: "freeradius_auth_invalid_requests_total",
    136: "freeradius_auth_dropped_requests_total",
    137: "freeradius_auth_unknown_types_total",
    144: "freeradius_accounting_requests_total",
    145: "freeradius_accounting_responses_total",
    146: "freeradius_acct_duplicate_requests_total",
    147: "freeradius_acct_malformed_requests_total",
    148: "freeradius_acct_invalid_requests_total",
    149: "freeradius_acct_dropped_requests_total",
    150: "freeradius_acct_unknown_types_total",
}


def load_secret() -> bytes:
    if os.path.isfile(SECRET_FILE):
        with open(SECRET_FILE, "rb") as fh:
            val = fh.read().strip(b"\r\n")
            if val:
                return val
    env_val = os.environ.get("RADIUS_STATUS_SECRET", "").strip().encode("utf-8")
    if not env_val:
        raise RuntimeError("Missing RADIUS_STATUS_SECRET")
    return env_val


def make_vsa(vendor_id: int, vtype: int, value: bytes) -> bytes:
    v_attr = struct.pack("!BB", vtype, len(value) + 2) + value
    return struct.pack("!BBI", 26, len(v_attr) + 6, vendor_id) + v_attr


def query_status(secret: bytes) -> tuple[bool, float, dict[str, int]]:
    ident = int(time.time()) & 0xFF
    req_auth = os.urandom(16)
    # FreeRADIUS-Statistics-Type (vendor 11344, type 127) = 0x1F (All)
    stats_attr = make_vsa(FREERADIUS_VENDOR_ID, 127, struct.pack("!I", 0x1F))
    msg_auth_placeholder = struct.pack("!BB", 80, 18) + (b"\x00" * 16)
    attrs = stats_attr + msg_auth_placeholder
    length = 20 + len(attrs)
    header = struct.pack("!BBH", 12, ident, length) + req_auth
    mac = hmac.new(secret, header + attrs, hashlib.md5).digest()
    pkt = header + stats_attr + struct.pack("!BB", 80, 18) + mac

    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.settimeout(2.0)
    t0 = time.perf_counter()
    try:
        sock.sendto(pkt, (RADIUS_HOST, RADIUS_PORT))
        resp, _ = sock.recvfrom(4096)
        rtt = time.perf_counter() - t0
    except OSError:
        return False, time.perf_counter() - t0, {}
    finally:
        sock.close()

    if len(resp) < 20:
        return False, rtt, {}
    r_code, r_id, r_len = struct.unpack("!BBH", resp[:4])
    r_auth = resp[4:20]
    r_attrs = resp[20:r_len]
    expected = hashlib.md5(
        struct.pack("!BBH", r_code, r_id, r_len) + req_auth + r_attrs + secret
    ).digest()
    if r_code != 2 or r_id != ident or not hmac.compare_digest(r_auth, expected):
        return False, rtt, {}

    metrics: dict[str, int] = {}
    pos = 0
    while pos + 2 <= len(r_attrs):
        a_type, a_len = struct.unpack("!BB", r_attrs[pos : pos + 2])
        if a_len < 2 or pos + a_len > len(r_attrs):
            break
        if a_type == 26 and a_len >= 8:
            vendor_id = struct.unpack("!I", r_attrs[pos + 2 : pos + 6])[0]
            vpos = pos + 6
            vend = pos + a_len
            if vendor_id == FREERADIUS_VENDOR_ID:
                while vpos + 2 <= vend:
                    vt, vl = struct.unpack("!BB", r_attrs[vpos : vpos + 2])
                    if vl < 2 or vpos + vl > vend:
                        break
                    if vt in VSA_STATS_MAP and vl == 6:
                        metrics[VSA_STATS_MAP[vt]] = struct.unpack(
                            "!I", r_attrs[vpos + 2 : vpos + 6]
                        )[0]
                    vpos += vl
        pos += a_len

    return True, rtt, metrics


SECRET = load_secret()


class Handler(BaseHTTPRequestHandler):
    def do_GET(self) -> None:
        if self.path != "/metrics":
            self.send_response(404)
            self.end_headers()
            return
        healthy, rtt, stats = query_status(SECRET)
        lines = [
            "# HELP radius_probe_healthy FreeRADIUS Status-Server probe health (1=up, 0=down).",
            "# TYPE radius_probe_healthy gauge",
            f"radius_probe_healthy {1 if healthy else 0}",
            "# HELP radius_status_rtt_seconds Round-trip latency of Status-Server probe.",
            "# TYPE radius_status_rtt_seconds gauge",
            f"radius_status_rtt_seconds {rtt:.6f}",
        ]
        for k, v in sorted(stats.items()):
            lines.append(f"# TYPE {k} counter")
            lines.append(f"{k} {v}")
        body = ("\n".join(lines) + "\n").encode("utf-8")
        self.send_response(200)
        self.send_header("Content-Type", "text/plain; version=0.0.4; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, format: str, *args: object) -> None:
        return


if __name__ == "__main__":
    HTTPServer(("0.0.0.0", LISTEN_PORT), Handler).serve_forever()
