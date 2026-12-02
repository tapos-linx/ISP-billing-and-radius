#!/usr/bin/env python3
"""
Cloud Ops 5.2 Desktop Command Center (Windows DESKTOP-SHIPU-W2 -> Ubuntu 26.04 billing-t-d)
Carrier-Scale ISP Billing & FreeRADIUS BSS/OSS Operations Console
"""

import re
import subprocess
import threading
import tkinter as tk
from datetime import datetime
from tkinter import messagebox, scrolledtext, ttk


DEFAULT_CONFIG = {
    "ssh_host": "root@billing-t-d",
    "remote_dir": "/opt/isp-billing",
    "local_repo": r"C:\Users\DESKTOP-SHIPU-W2\projects\ISP-billing-and-radius",
    "local_port": "8000",
    "remote_port": "8000",
    "mikrotik_ip": "",
    "mikrotik_secret": "SBNetBNG_Secret_2026",
    "mikrotik_shortname": "client-bng-01",
}


class CloudOpsDesktopApp(tk.Tk):
    def __init__(self) -> None:
        super().__init__()
        self.title("Cloud Ops 5.2 — Carrier ISP Billing & BNG Control Center")
        self.geometry("1180x780")
        self.configure(bg="#0f172a")

        self.tunnel_proc: subprocess.Popen | None = None
        self.ssh_forward_proc: subprocess.Popen | None = None

        self.vars = {k: tk.StringVar(value=v) for k, v in DEFAULT_CONFIG.items()}
        self.tunnel_url_var = tk.StringVar(value="Tunnel Offline — Click 'Start Client Demo Tunnel'")
        self.status_var = tk.StringVar(value="Ready | Target: billing-t-d (/opt/isp-billing)")

        self._build_ui()
        self.protocol("WM_DELETE_WINDOW", self._on_close)

    def _build_ui(self) -> None:
        style = ttk.Style(self)
        style.theme_use("clam")
        style.configure("TFrame", background="#0f172a")
        style.configure("Card.TFrame", background="#1e293b", relief="flat")
        style.configure("TLabel", background="#0f172a", foreground="#e2e8f0", font=("Segoe UI", 10))
        style.configure("Card.TLabel", background="#1e293b", foreground="#e2e8f0", font=("Segoe UI", 10))
        style.configure("Header.TLabel", background="#0f172a", foreground="#38bdf8", font=("Segoe UI", 15, "bold"))
        style.configure("Sub.TLabel", background="#1e293b", foreground="#94a3b8", font=("Segoe UI", 9, "bold"))

        header = ttk.Frame(self, padding=(16, 12))
        header.pack(fill="x")
        ttk.Label(header, text="CLOUD OPS 5.2 — ISP BSS/OSS & BNG LIVE OPERATIONS", style="Header.TLabel").pack(side="left")
        ttk.Label(header, textvariable=self.status_var, foreground="#22c55e").pack(side="right")

        main = ttk.Frame(self, padding=(16, 4))
        main.pack(fill="both", expand=True)

        left_col = ttk.Frame(main, width=430)
        left_col.pack(side="left", fill="y", padx=(0, 12))

        right_col = ttk.Frame(main)
        right_col.pack(side="right", fill="both", expand=True)

        c1 = ttk.Frame(left_col, style="Card.TFrame", padding=12)
        c1.pack(fill="x", pady=(0, 10))
        ttk.Label(c1, text="1. WORKSPACE & SERVER TARGET", style="Sub.TLabel").pack(anchor="w", pady=(0, 6))
        self._add_field(c1, "SSH Target:", "ssh_host")
        self._add_field(c1, "Remote Path:", "remote_dir")
        self._add_field(c1, "Local Repo:", "local_repo")

        btn_row1 = ttk.Frame(c1, style="Card.TFrame")
        btn_row1.pack(fill="x", pady=(8, 0))
        ttk.Button(btn_row1, text="Check Containers & Health", command=self.cmd_health).pack(side="left", fill="x", expand=True, padx=(0, 4))
        ttk.Button(btn_row1, text="Git Pull + Migrate", command=self.cmd_git_migrate).pack(side="left", fill="x", expand=True, padx=(4, 0))

        c2 = ttk.Frame(left_col, style="Card.TFrame", padding=12)
        c2.pack(fill="x", pady=(0, 10))
        ttk.Label(c2, text="2. AUDIT REMEDIATION & VERIFICATION GATES", style="Sub.TLabel").pack(anchor="w", pady=(0, 6))

        ttk.Button(c2, text="Fix Citus Workers + Inspect /tenants 500", command=self.cmd_remediate_discrepancies).pack(fill="x", pady=2)
        ttk.Button(c2, text="Run E2E MFS & CoA Suite (8/8 Gates)", command=lambda: self.run_remote_script("python3 scripts/test_e2e_mfs_settlement.py")).pack(fill="x", pady=2)
        ttk.Button(c2, text="Run Multi-Tenancy & Phase 7 Readiness", command=lambda: self.run_remote_script("python3 scripts/test_multitenancy_isolation.py && python3 scripts/test_phase7_production_readiness.py")).pack(fill="x", pady=2)
        ttk.Button(c2, text="Run Reconnect Storm Benchmark", command=lambda: self.run_remote_script("python3 scripts/benchmark_reconnect_storm.py")).pack(fill="x", pady=2)

        c3 = ttk.Frame(left_col, style="Card.TFrame", padding=12)
        c3.pack(fill="x", pady=(0, 10))
        ttk.Label(c3, text="3. CLIENT DEMO TUNNEL (EXPOSE ADMIN GUI)", style="Sub.TLabel").pack(anchor="w", pady=(0, 6))
        ttk.Entry(c3, textvariable=self.tunnel_url_var, state="readonly", font=("Consolas", 9)).pack(fill="x", pady=(0, 6))

        btn_row3 = ttk.Frame(c3, style="Card.TFrame")
        btn_row3.pack(fill="x")
        ttk.Button(btn_row3, text="Start Client Demo Tunnel", command=self.start_demo_tunnel).pack(side="left", fill="x", expand=True, padx=(0, 4))
        ttk.Button(btn_row3, text="Copy URL", command=self.copy_tunnel_url).pack(side="left", padx=2)
        ttk.Button(btn_row3, text="Stop", command=self.stop_demo_tunnel).pack(side="left", padx=(4, 0))

        c4 = ttk.Frame(left_col, style="Card.TFrame", padding=12)
        c4.pack(fill="x")
        ttk.Label(c4, text="4. LIVE MIKROTIK BNG ONBOARDING (POST-DEMO)", style="Sub.TLabel").pack(anchor="w", pady=(0, 6))
        self._add_field(c4, "MikroTik Real IP:", "mikrotik_ip")
        self._add_field(c4, "RADIUS Secret:", "mikrotik_secret")
        self._add_field(c4, "NAS Shortname:", "mikrotik_shortname")

        btn_row4 = ttk.Frame(c4, style="Card.TFrame")
        btn_row4.pack(fill="x", pady=(8, 0))
        ttk.Button(btn_row4, text="Register NAS & Reload RADIUS", command=self.cmd_register_mikrotik).pack(side="left", fill="x", expand=True, padx=(0, 4))
        ttk.Button(btn_row4, text="Generate RouterOS v7 Script", command=self.cmd_generate_routeros_script).pack(side="left", fill="x", expand=True, padx=(4, 0))

        console_frame = ttk.Frame(right_col, style="Card.TFrame", padding=10)
        console_frame.pack(fill="both", expand=True)

        top_bar = ttk.Frame(console_frame, style="Card.TFrame")
        top_bar.pack(fill="x", pady=(0, 6))
        ttk.Label(top_bar, text="LIVE OPERATIONS TELEMETRY & OUTPUT STREAM", style="Sub.TLabel").pack(side="left")
        ttk.Button(top_bar, text="Clear Log", command=self.clear_log).pack(side="right")

        self.log_box = scrolledtext.ScrolledText(
            console_frame,
            bg="#020617",
            fg="#e2e8f0",
            insertbackground="#38bdf8",
            font=("Consolas", 10),
            wrap="word",
            borderwidth=0,
        )
        self.log_box.pack(fill="both", expand=True)
        self.log("[Cloud Ops 5.2] Desktop Command Center initialized. Ready for billing-t-d operations.")

    def _add_field(self, parent: ttk.Frame, label_text: str, var_key: str) -> None:
        row = ttk.Frame(parent, style="Card.TFrame")
        row.pack(fill="x", pady=2)
        ttk.Label(row, text=label_text, style="Card.TLabel", width=16).pack(side="left")
        ttk.Entry(row, textvariable=self.vars[var_key], font=("Consolas", 9)).pack(side="right", fill="x", expand=True)

    def log(self, text: str) -> None:
        ts = datetime.now().strftime("%H:%M:%S")
        self.after(0, lambda: self._append_log(f"[{ts}] {text}\n"))

    def _append_log(self, line: str) -> None:
        self.log_box.insert("end", line)
        self.log_box.see("end")

    def clear_log(self) -> None:
        self.log_box.delete("1.0", "end")

    def run_ssh_command(self, remote_cmd: str, label: str = "SSH Task") -> None:
        ssh_host = self.vars["ssh_host"].get().strip()
        remote_dir = self.vars["remote_dir"].get().strip()
        full_cmd = f"cd {remote_dir} && {remote_cmd}"

        def worker() -> None:
            self.after(0, lambda: self.status_var.set(f"Running: {label}..."))
            self.log(f"--- {label} ---")
            self.log(f"$ ssh {ssh_host} \"{full_cmd}\"")
            try:
                proc = subprocess.Popen(
                    ["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=10", ssh_host, full_cmd],
                    stdout=subprocess.PIPE,
                    stderr=subprocess.STDOUT,
                    text=True,
                    encoding="utf-8",
                    errors="replace",
                )
                assert proc.stdout is not None
                for line in proc.stdout:
                    self.log(line.rstrip())
                rc = proc.wait()
                self.log(f"--- Completed ({label}) | Exit Code: {rc} ---")
                self.after(0, lambda: self.status_var.set(f"Idle | Last: {label} (exit {rc})"))
            except Exception as exc:
                self.log(f"[ERROR] {exc}")
                self.after(0, lambda: self.status_var.set("Error executing SSH task"))

        threading.Thread(target=worker, daemon=True).start()

    def run_remote_script(self, script_cmd: str) -> None:
        self.run_ssh_command(script_cmd, label=script_cmd)

    def cmd_health(self) -> None:
        cmd = (
            "docker ps --format 'table {{.Names}}\\t{{.Status}}\\t{{.Ports}}' && "
            "curl -s -o /dev/null -w 'Laravel Health HTTP: %{http_code}\\n' http://127.0.0.1:8000/api/v1/health"
        )
        self.run_ssh_command(cmd, "Container & HTTP Health Check")

    def cmd_git_migrate(self) -> None:
        cmd = (
            "git pull origin main && "
            "docker exec -w /var/www/html laravel_bss_oss php artisan migrate --force && "
            "docker exec -w /var/www/html laravel_bss_oss php artisan optimize:clear"
        )
        self.run_ssh_command(cmd, "Git Pull & Artisan Migrate")

    def cmd_remediate_discrepancies(self) -> None:
        cmd = (
            "docker exec -i citus_master psql -U isp_admin -d isp_bss_oss -c \"SELECT citus_add_node('citus_worker_1', 5432);\" || true; "
            "docker exec -i citus_master psql -U isp_admin -d isp_bss_oss -c \"SELECT citus_add_node('citus_worker_2', 5432);\" || true; "
            "docker exec -i citus_master psql -U isp_admin -d isp_bss_oss -c \"SELECT nodename, nodeport, isactive FROM pg_dist_node;\"; "
            "echo '=== Latest Laravel production.ERROR ==='; "
            "docker exec -w /var/www/html laravel_bss_oss grep -n 'production.ERROR' storage/logs/laravel.log | tail -n 3 || true"
        )
        self.run_ssh_command(cmd, "Register Citus Workers & Inspect /tenants Error")

    def start_demo_tunnel(self) -> None:
        if self.tunnel_proc and self.tunnel_proc.poll() is None:
            messagebox.showinfo("Tunnel Active", "Client Demo Tunnel is already running.")
            return

        ssh_host = self.vars["ssh_host"].get().strip()
        local_port = self.vars["local_port"].get().strip()
        remote_port = self.vars["remote_port"].get().strip()

        def worker() -> None:
            self.log(f"Starting SSH local port forward 127.0.0.1:{local_port} -> {ssh_host}:127.0.0.1:{remote_port}...")
            self.ssh_forward_proc = subprocess.Popen(
                ["ssh", "-N", "-L", f"{local_port}:127.0.0.1:{remote_port}", ssh_host],
                stdout=subprocess.PIPE,
                stderr=subprocess.STDOUT,
                text=True,
            )
            self.log("Launching Cloudflare Quick Tunnel (cloudflared)...")
            try:
                self.tunnel_proc = subprocess.Popen(
                    ["cloudflared", "tunnel", "--url", f"http://127.0.0.1:{local_port}"],
                    stdout=subprocess.PIPE,
                    stderr=subprocess.STDOUT,
                    text=True,
                    encoding="utf-8",
                    errors="replace",
                )
            except FileNotFoundError:
                self.log("[ERROR] 'cloudflared' not found in Windows PATH. Install via: winget install Cloudflare.cloudflared")
                return

            assert self.tunnel_proc.stdout is not None
            url_pattern = re.compile(r"https://[a-z0-9-]+\.trycloudflare\.com")
            for line in self.tunnel_proc.stdout:
                clean = line.strip()
                if clean:
                    self.log(f"[cloudflared] {clean}")
                match = url_pattern.search(clean)
                if match:
                    public_url = match.group(0)
                    self.after(0, lambda u=public_url: self.tunnel_url_var.set(f"{u}/admin"))
                    self.log(f"=== CLIENT DEMO URL READY: {public_url}/admin ===")

        threading.Thread(target=worker, daemon=True).start()

    def copy_tunnel_url(self) -> None:
        url = self.tunnel_url_var.get()
        if url.startswith("https://"):
            self.clipboard_clear()
            self.clipboard_append(url)
            self.log(f"Copied demo URL to clipboard: {url}")

    def stop_demo_tunnel(self) -> None:
        for proc in (self.tunnel_proc, self.ssh_forward_proc):
            if proc and proc.poll() is None:
                proc.terminate()
        self.tunnel_proc = None
        self.ssh_forward_proc = None
        self.tunnel_url_var.set("Tunnel Stopped")
        self.log("Stopped Client Demo Tunnel and SSH port forward.")

    def cmd_register_mikrotik(self) -> None:
        ip = self.vars["mikrotik_ip"].get().strip()
        secret = self.vars["mikrotik_secret"].get().strip()
        short = self.vars["mikrotik_shortname"].get().strip()

        if not ip:
            messagebox.showwarning("Missing MikroTik IP", "Enter the client's MikroTik real IP address first.")
            return

        sql = (
            f"INSERT INTO nas (nasname, shortname, type, ports, secret, description) "
            f"VALUES ('{ip}', '{short}', 'mikrotik', 3799, '{secret}', 'Live Client BNG RouterOS v7') "
            f"ON CONFLICT (nasname) DO UPDATE SET secret = EXCLUDED.secret, shortname = EXCLUDED.shortname;"
        )
        cmd = (
            f"docker exec -i citus_master psql -U isp_admin -d isp_bss_oss -c \"{sql}\" && "
            f"docker restart freeradius_aaa && "
            f"echo 'NAS registered and FreeRADIUS reloaded for {ip}'"
        )
        self.run_ssh_command(cmd, f"Register Live MikroTik NAS ({ip})")

    def cmd_generate_routeros_script(self) -> None:
        ip = self.vars["mikrotik_ip"].get().strip() or "<CLIENT_MIKROTIK_PUBLIC_IP>"
        secret = self.vars["mikrotik_secret"].get().strip()
        bss_ip = "<BILLING_T_D_PUBLIC_IP>"
        script = f"""
================ MIKROTIK ROUTEROS v7 LIVE BNG CONFIG ================
# 1. Add FreeRADIUS Authentication & Accounting Server (UDP 1812/1813)
/radius add service=ppp,hotspot address={bss_ip} secret="{secret}" authentication-port=1812 accounting-port=1813 timeout=3000ms comment="SB-BSS-FreeRADIUS"

# 2. Enable Incoming CoA / Disconnect-Request on UDP 3799
/radius incoming set accept=yes port=3799

# 3. Enable RADIUS AAA & Interim Accounting on PPPoE
/ppp aaa set use-radius=yes accounting=yes interim-update=5m

# 4. Firewall Input Rule: Allow RADIUS CoA UDP 3799 ONLY from billing-t-d
/ip firewall filter add chain=input protocol=udp dst-port=3799 src-address={bss_ip} action=accept place-before=0 comment="Allow-BSS-RADIUS-CoA"

# 5. Live CoA Verification from billing-t-d (Single Canary Subscriber):
# echo "User-Name=canary_test_user,Framed-Pool=pppoe_active_pool,Mikrotik-Rate-Limit=20M/20M" | radclient -x {ip}:3799 coa "{secret}"
======================================================================
"""
        self.log(script)

    def _on_close(self) -> None:
        self.stop_demo_tunnel()
        self.destroy()


if __name__ == "__main__":
    app = CloudOpsDesktopApp()
    app.mainloop()