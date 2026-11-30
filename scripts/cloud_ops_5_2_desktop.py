#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
===============================================================================
Cloud Ops 5.2 - Desktop Command Center for Carrier ISP Billing & FreeRADIUS
===============================================================================
Zero-third-party-dependency Python 3 tkinter application.

Features:
  1. SSH Target & Git/Migrate Controls (one-click health, pull, migrate, optimize:clear)
  2. Audit Remediation & E2E Test Runners (live streaming stdout in dark-mode console)
  3. Client Demo HTTPS Tunnel (cloudflared + SSH tunnel with auto URL extraction & copy)
  4. Post-Demo MikroTik RouterOS v7 BNG Onboarding (Citus NAS upsert, RouterOS CLI gen)

Requirements: Python 3.8+, tkinter (stdlib), paramiko (pip install paramiko)
===============================================================================
"""

import os
import sys
import json
import threading
import subprocess
import time
import queue
import shlex
import webbrowser
from pathlib import Path
from datetime import datetime
from typing import Optional, List, Dict, Any

import tkinter as tk
from tkinter import ttk, scrolledtext, messagebox, filedialog

# Optional: paramiko for SSH (install with: pip install paramiko)
try:
    import paramiko
    PARAMIKO_AVAILABLE = True
except ImportError:
    PARAMIKO_AVAILABLE = False

# ==============================================================================
# CONFIGURATION
# ==============================================================================
DEFAULT_CONFIG = {
    "ssh_host": "billing-t-d",
    "ssh_user": "root",
    "ssh_key_path": str(Path.home() / ".ssh" / "id_rsa"),
    "ssh_port": 22,
    "remote_path": "/opt/isp-billing",
    "cloudflared_path": "cloudflared",
    "local_port": 8000,
    "remote_port": 8000,
}

CONFIG_FILE = Path(__file__).with_suffix(".json")

# ==============================================================================
# COLOR SCHEME (Dark Mode)
# ==============================================================================
COLORS = {
    "bg": "#1e1e2e",
    "fg": "#cdd6f4",
    "accent": "#89b4fa",
    "accent_hover": "#74c7ec",
    "success": "#a6e3a1",
    "warning": "#f9e2af",
    "error": "#f38ba8",
    "panel_bg": "#181825",
    "border": "#313244",
    "button_bg": "#313244",
    "button_fg": "#cdd6f4",
    "button_active": "#45475a",
    "console_bg": "#11111b",
    "console_fg": "#a6e3a1",
    "console_error": "#f38ba8",
    "console_warning": "#f9e2af",
    "input_bg": "#1e1e2e",
    "input_fg": "#cdd6f4",
    "readonly_bg": "#181825",
}

# ==============================================================================
# UTILITY FUNCTIONS
# ==============================================================================
def load_config() -> Dict[str, Any]:
    if CONFIG_FILE.exists():
        try:
            with open(CONFIG_FILE, "r", encoding="utf-8") as f:
                return {**DEFAULT_CONFIG, **json.load(f)}
        except Exception:
            pass
    return DEFAULT_CONFIG.copy()


def save_config(config: Dict[str, Any]) -> None:
    try:
        with open(CONFIG_FILE, "w", encoding="utf-8") as f:
            json.dump(config, f, indent=2)
    except Exception as e:
        print(f"Failed to save config: {e}")


def now_str() -> str:
    return datetime.now().strftime("%H:%M:%S")


# ==============================================================================
# SSH EXECUTOR (Threaded)
# ==============================================================================
class SSHExecutor:
    def __init__(self, config: Dict[str, Any], output_queue: queue.Queue):
        self.config = config
        self.output_queue = output_queue
        self.client: Optional[paramiko.SSHClient] = None
        self.connected = False

    def connect(self) -> bool:
        if not PARAMIKO_AVAILABLE:
            self._emit("ERROR", "paramiko not installed. Run: pip install paramiko")
            return False

        try:
            self.client = paramiko.SSHClient()
            self.client.set_missing_host_key_policy(paramiko.AutoAddPolicy())

            key_path = Path(self.config["ssh_key_path"]).expanduser()
            if key_path.exists():
                self.client.connect(
                    hostname=self.config["ssh_host"],
                    port=self.config["ssh_port"],
                    username=self.config["ssh_user"],
                    key_filename=str(key_path),
                    timeout=10,
                )
            else:
                self._emit("ERROR", f"SSH key not found: {key_path}")
                return False

            self.connected = True
            self._emit("INFO", f"Connected to {self.config['ssh_user']}@{self.config['ssh_host']}")
            return True
        except Exception as e:
            self._emit("ERROR", f"SSH connection failed: {e}")
            return False

    def disconnect(self) -> None:
        if self.client:
            try:
                self.client.close()
            except Exception:
                pass
            self.client = None
        self.connected = False

    def execute(self, command: str, cwd: Optional[str] = None) -> bool:
        if not self.connected or not self.client:
            if not self.connect():
                return False

        try:
            full_cmd = command
            if cwd:
                full_cmd = f"cd {shlex.quote(cwd)} && {command}"

            self._emit("CMD", f"$ {full_cmd}")

            stdin, stdout, stderr = self.client.exec_command(full_cmd, timeout=300)

            # Stream stdout
            for line in stdout:
                self._emit("OUT", line.rstrip("\n"))

            # Stream stderr
            for line in stderr:
                self._emit("ERR", line.rstrip("\n"))

            exit_code = stdout.channel.recv_exit_status()
            if exit_code == 0:
                self._emit("OK", f"Command exited with code {exit_code}")
            else:
                self._emit("ERROR", f"Command exited with code {exit_code}")
            return exit_code == 0

        except Exception as e:
            self._emit("ERROR", f"Execution failed: {e}")
            return False

    def execute_background(self, command: str, cwd: Optional[str] = None) -> subprocess.Popen:
        """Execute command in background, returns Popen for later termination."""
        full_cmd = command
        if cwd:
            full_cmd = f"cd {shlex.quote(cwd)} && {command}"

        self._emit("CMD", f"$ {full_cmd} (background)")

        # Use ssh directly for background processes
        ssh_cmd = [
            "ssh",
            "-i", str(Path(self.config["ssh_key_path"]).expanduser()),
            "-p", str(self.config["ssh_port"]),
            f"{self.config['ssh_user']}@{self.config['ssh_host']}",
            full_cmd
        ]
        return subprocess.Popen(ssh_cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)

    def _emit(self, level: str, message: str) -> None:
        self.output_queue.put((level, message))


# ==============================================================================
# LOCAL COMMAND RUNNER (for cloudflared, etc.)
# ==============================================================================
class LocalRunner:
    def __init__(self, output_queue: queue.Queue):
        self.output_queue = output_queue
        self.processes: Dict[str, subprocess.Popen] = {}

    def run(self, name: str, cmd: List[str], cwd: Optional[str] = None) -> bool:
        self._emit("CMD", f"$ {' '.join(shlex.quote(c) for c in cmd)}")
        try:
            proc = subprocess.Popen(
                cmd,
                stdout=subprocess.PIPE,
                stderr=subprocess.STDOUT,
                text=True,
                cwd=cwd,
                bufsize=1,
            )
            self.processes[name] = proc

            def reader():
                for line in proc.stdout:
                    self._emit("OUT", line.rstrip("\n"))
                proc.wait()
                self._emit("OK", f"{name} exited with code {proc.returncode}")
                if name in self.processes:
                    del self.processes[name]

            threading.Thread(target=reader, daemon=True).start()
            return True
        except Exception as e:
            self._emit("ERROR", f"Failed to start {name}: {e}")
            return False

    def stop(self, name: str) -> None:
        if name in self.processes:
            proc = self.processes[name]
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()
            self._emit("INFO", f"Stopped {name}")
            del self.processes[name]

    def stop_all(self) -> None:
        for name in list(self.processes.keys()):
            self.stop(name)

    def _emit(self, level: str, message: str) -> None:
        self.output_queue.put((level, message))


# ==============================================================================
# CONSOLE WIDGET (Dark Mode)
# ==============================================================================
class DarkConsole(scrolledtext.ScrolledText):
    def __init__(self, parent, **kwargs):
        super().__init__(
            parent,
            bg=COLORS["console_bg"],
            fg=COLORS["console_fg"],
            insertbackground=COLORS["fg"],
            font=("Consolas", 9),
            wrap=tk.WORD,
            state=tk.DISABLED,
            **kwargs
        )
        self.tag_config("INFO", foreground=COLORS["accent"])
        self.tag_config("CMD", foreground=COLORS["warning"])
        self.tag_config("OUT", foreground=COLORS["console_fg"])
        self.tag_config("ERR", foreground=COLORS["console_error"])
        self.tag_config("OK", foreground=COLORS["success"])
        self.tag_config("ERROR", foreground=COLORS["error"])

    def append(self, level: str, message: str) -> None:
        self.config(state=tk.NORMAL)
        timestamp = now_str()
        self.insert(tk.END, f"[{timestamp}] ", "INFO")
        self.insert(tk.END, f"[{level}] ", level)
        self.insert(tk.END, f"{message}\n", "OUT" if level == "OUT" else level)
        self.see(tk.END)
        self.config(state=tk.DISABLED)

    def clear(self) -> None:
        self.config(state=tk.NORMAL)
        self.delete(1.0, tk.END)
        self.config(state=tk.DISABLED)


# ==============================================================================
# MAIN APPLICATION
# ==============================================================================
class CloudOpsApp:
    def __init__(self, root: tk.Tk):
        self.root = root
        self.root.title("Cloud Ops 5.2 - Carrier ISP Billing & FreeRADIUS Command Center")
        self.root.geometry("1400x900")
        self.root.minsize(1100, 700)

        self.config = load_config()
        self.output_queue = queue.Queue()
        self.ssh_executor = SSHExecutor(self.config, self.output_queue)
        self.local_runner = LocalRunner(self.output_queue)
        self.tunnel_process: Optional[subprocess.Popen] = None
        self.cloudflared_process: Optional[subprocess.Popen] = None
        self.tunnel_url: Optional[str] = None

        self._setup_styles()
        self._build_ui()
        self._start_output_poller()
        self._bind_shortcuts()

        # Try auto-connect on startup
        self.root.after(500, self._auto_connect)

    def _setup_styles(self) -> None:
        style = ttk.Style()
        style.theme_use("clam")

        style.configure("TFrame", background=COLORS["bg"])
        style.configure("TLabel", background=COLORS["bg"], foreground=COLORS["fg"], font=("Segoe UI", 10))
        style.configure("TLabelframe", background=COLORS["bg"], bordercolor=COLORS["border"])
        style.configure("TLabelframe.Label", background=COLORS["bg"], foreground=COLORS["accent"], font=("Segoe UI", 10, "bold"))
        style.configure("TButton", background=COLORS["button_bg"], foreground=COLORS["button_fg"], font=("Segoe UI", 9), padding=6)
        style.map("TButton", background=[("active", COLORS["button_active"]), ("disabled", COLORS["border"])])
        style.configure("Accent.TButton", background=COLORS["accent"], foreground="#1e1e2e", font=("Segoe UI", 9, "bold"))
        style.map("Accent.TButton", background=[("active", COLORS["accent_hover"])])
        style.configure("Danger.TButton", background=COLORS["error"], foreground="#1e1e2e")
        style.configure("Success.TButton", background=COLORS["success"], foreground="#1e1e2e")
        style.configure("TEntry", fieldbackground=COLORS["input_bg"], foreground=COLORS["input_fg"], bordercolor=COLORS["border"])
        style.configure("TCombobox", fieldbackground=COLORS["input_bg"], foreground=COLORS["input_fg"])
        style.configure("Horizontal.TProgressbar", background=COLORS["accent"], troughcolor=COLORS["panel_bg"])

        self.root.configure(bg=COLORS["bg"])

    def _build_ui(self) -> None:
        # Main container with paned window
        main_pane = ttk.PanedWindow(self.root, orient=tk.HORIZONTAL)
        main_pane.pack(fill=tk.BOTH, expand=True, padx=8, pady=8)

        # Left panel - Controls
        left_frame = ttk.Frame(main_pane, width=500)
        main_pane.add(left_frame, weight=1)
        self._build_left_panel(left_frame)

        # Right panel - Console
        right_frame = ttk.Frame(main_pane)
        main_pane.add(right_frame, weight=2)
        self._build_right_panel(right_frame)

        # Status bar
        self.status_var = tk.StringVar(value="Ready")
        status_bar = ttk.Label(self.root, textvariable=self.status_var, relief="sunken", anchor=tk.W)
        status_bar.pack(fill=tk.X, padx=8, pady=(0, 8))

    def _build_left_panel(self, parent: ttk.Frame) -> None:
        notebook = ttk.Notebook(parent)
        notebook.pack(fill=tk.BOTH, expand=True)

        # Tab 1: SSH & Git/Migrate
        tab1 = ttk.Frame(notebook)
        notebook.add(tab1, text="🔧 SSH & Deploy")
        self._build_tab_ssh(tab1)

        # Tab 2: Audit & E2E Runners
        tab2 = ttk.Frame(notebook)
        notebook.add(tab2, text="🧪 Audit & E2E")
        self._build_tab_audit(tab2)

        # Tab 3: Client Demo Tunnel
        tab3 = ttk.Frame(notebook)
        notebook.add(tab3, text="🌐 Demo Tunnel")
        self._build_tab_tunnel(tab3)

        # Tab 4: MikroTik Onboarding
        tab4 = ttk.Frame(notebook)
        notebook.add(tab4, text="📡 MikroTik BNG")
        self._build_tab_mikrotik(tab4)

    def _build_right_panel(self, parent: ttk.Frame) -> None:
        # Console with toolbar
        toolbar = ttk.Frame(parent)
        toolbar.pack(fill=tk.X, pady=(0, 4))

        ttk.Label(toolbar, text="Live Console").pack(side=tk.LEFT)
        ttk.Button(toolbar, text="Clear", command=lambda: self.console.clear()).pack(side=tk.RIGHT, padx=2)
        ttk.Button(toolbar, text="Save Log", command=self._save_console_log).pack(side=tk.RIGHT, padx=2)

        self.console = DarkConsole(parent)
        self.console.pack(fill=tk.BOTH, expand=True)

    def _build_tab_ssh(self, parent: ttk.Frame) -> None:
        # SSH Connection Config
        conn_frame = ttk.LabelFrame(parent, text="SSH Connection", padding=10)
        conn_frame.pack(fill=tk.X, pady=4)

        ttk.Label(conn_frame, text="Host:").grid(row=0, column=0, sticky=tk.W, pady=2)
        self.ssh_host_var = tk.StringVar(value=self.config["ssh_host"])
        ttk.Entry(conn_frame, textvariable=self.ssh_host_var, width=25).grid(row=0, column=1, sticky=tk.EW, pady=2, padx=4)

        ttk.Label(conn_frame, text="User:").grid(row=1, column=0, sticky=tk.W, pady=2)
        self.ssh_user_var = tk.StringVar(value=self.config["ssh_user"])
        ttk.Entry(conn_frame, textvariable=self.ssh_user_var, width=25).grid(row=1, column=1, sticky=tk.EW, pady=2, padx=4)

        ttk.Label(conn_frame, text="Port:").grid(row=2, column=0, sticky=tk.W, pady=2)
        self.ssh_port_var = tk.IntVar(value=self.config["ssh_port"])
        ttk.Entry(conn_frame, textvariable=self.ssh_port_var, width=25).grid(row=2, column=1, sticky=tk.EW, pady=2, padx=4)

        ttk.Label(conn_frame, text="Key Path:").grid(row=3, column=0, sticky=tk.W, pady=2)
        self.ssh_key_var = tk.StringVar(value=self.config["ssh_key_path"])
        key_frame = ttk.Frame(conn_frame)
        key_frame.grid(row=3, column=1, sticky=tk.EW, pady=2, padx=4)
        ttk.Entry(key_frame, textvariable=self.ssh_key_var, width=20).pack(side=tk.LEFT, fill=tk.X, expand=True)
        ttk.Button(key_frame, text="Browse", command=self._browse_ssh_key).pack(side=tk.LEFT, padx=2)

        ttk.Label(conn_frame, text="Remote Path:").grid(row=4, column=0, sticky=tk.W, pady=2)
        self.remote_path_var = tk.StringVar(value=self.config["remote_path"])
        ttk.Entry(conn_frame, textvariable=self.remote_path_var, width=25).grid(row=4, column=1, sticky=tk.EW, pady=2, padx=4)

        conn_frame.columnconfigure(1, weight=1)

        btn_frame = ttk.Frame(conn_frame)
        btn_frame.grid(row=5, column=0, columnspan=2, pady=8)
        ttk.Button(btn_frame, text="Connect", style="Accent.TButton", command=self._ssh_connect).pack(side=tk.LEFT, padx=4)
        ttk.Button(btn_frame, text="Disconnect", command=self._ssh_disconnect).pack(side=tk.LEFT, padx=4)
        ttk.Button(btn_frame, text="Save Config", command=self._save_config).pack(side=tk.LEFT, padx=4)

        # One-Click Operations
        ops_frame = ttk.LabelFrame(parent, text="One-Click Operations", padding=10)
        ops_frame.pack(fill=tk.BOTH, expand=True, pady=4)

        ops = [
            ("🏥 Health Check (Containers + HTTP)", self._op_health_check),
            ("📥 Git Pull Origin Main", self._op_git_pull),
            ("🗄️ PHP Artisan Migrate --force", self._op_migrate),
            ("🧹 PHP Artisan Optimize:Clear", self._op_optimize_clear),
            ("🔄 Full Deploy (Pull + Migrate + Clear)", self._op_full_deploy),
            ("📊 Show Container Status", self._op_container_status),
        ]

        for i, (label, cmd) in enumerate(ops):
            btn = ttk.Button(ops_frame, text=label, command=lambda c=cmd: self._run_ssh_op(c))
            btn.pack(fill=tk.X, pady=3)

        # Quick command entry
        quick_frame = ttk.LabelFrame(parent, text="Custom Command", padding=10)
        quick_frame.pack(fill=tk.X, pady=4)

        self.custom_cmd_var = tk.StringVar()
        ttk.Entry(quick_frame, textvariable=self.custom_cmd_var).pack(fill=tk.X, side=tk.LEFT, expand=True, padx=(0, 4))
        ttk.Button(quick_frame, text="Run", command=self._run_custom_cmd).pack(side=tk.LEFT)

    def _build_tab_audit(self, parent: ttk.Frame) -> None:
        # Test runners
        runners_frame = ttk.LabelFrame(parent, text="Automated Test Suites (Streaming Output)", padding=10)
        runners_frame.pack(fill=tk.BOTH, expand=True, pady=4)

        tests = [
            ("✅ E2E MFS Settlement (8 Gates)", "test_e2e_mfs_settlement.py"),
            ("🔒 Multi-Tenancy Isolation (7 Gates)", "test_multitenancy_isolation.py"),
            ("🚀 Phase 7 Production Readiness (11 Gates)", "test_phase7_production_readiness.py"),
            ("⚡ Reconnect Storm Benchmark", "benchmark_reconnect_storm.py"),
            ("📊 Observability & SLA (7 Gates)", "test_observability_and_sla.py"),
            ("🔥 Phase 8 Concurrency & Storm", "test_phase8_concurrency_and_storm.py"),
        ]

        for label, script in tests:
            btn = ttk.Button(runners_frame, text=label, command=lambda s=script: self._run_test_script(s))
            btn.pack(fill=tk.X, pady=3)

        # Benchmark options
        bench_frame = ttk.LabelFrame(parent, text="Benchmark Options", padding=10)
        bench_frame.pack(fill=tk.X, pady=4)

        ttk.Label(bench_frame, text="Requests:").grid(row=0, column=0, sticky=tk.W)
        self.bench_requests = tk.IntVar(value=500)
        ttk.Entry(bench_frame, textvariable=self.bench_requests, width=10).grid(row=0, column=1, sticky=tk.W, padx=4)

        ttk.Label(bench_frame, text="Concurrency:").grid(row=0, column=2, sticky=tk.W)
        self.bench_concurrency = tk.IntVar(value=20)
        ttk.Entry(bench_frame, textvariable=self.bench_concurrency, width=10).grid(row=0, column=3, sticky=tk.W, padx=4)

        ttk.Label(bench_frame, text="Subscribers:").grid(row=1, column=0, sticky=tk.W)
        self.bench_subs = tk.IntVar(value=50)
        ttk.Entry(bench_frame, textvariable=self.bench_subs, width=10).grid(row=1, column=1, sticky=tk.W, padx=4)

        self.bench_cleanup = tk.BooleanVar(value=False)
        ttk.Checkbutton(bench_frame, text="Cleanup after run", variable=self.bench_cleanup).grid(row=1, column=2, columnspan=2, sticky=tk.W)

    def _build_tab_tunnel(self, parent: ttk.Frame) -> None:
        # Tunnel Configuration
        config_frame = ttk.LabelFrame(parent, text="Cloudflared Tunnel Configuration", padding=10)
        config_frame.pack(fill=tk.X, pady=4)

        ttk.Label(config_frame, text="cloudflared Path:").grid(row=0, column=0, sticky=tk.W, pady=2)
        self.cf_path_var = tk.StringVar(value=self.config.get("cloudflared_path", "cloudflared"))
        cf_frame = ttk.Frame(config_frame)
        cf_frame.grid(row=0, column=1, sticky=tk.EW, pady=2, padx=4)
        ttk.Entry(cf_frame, textvariable=self.cf_path_var, width=25).pack(side=tk.LEFT, fill=tk.X, expand=True)
        ttk.Button(cf_frame, text="Browse", command=self._browse_cloudflared).pack(side=tk.LEFT, padx=2)

        ttk.Label(config_frame, text="Local Port:").grid(row=1, column=0, sticky=tk.W, pady=2)
        self.local_port_var = tk.IntVar(value=self.config["local_port"])
        ttk.Entry(config_frame, textvariable=self.local_port_var, width=10).grid(row=1, column=1, sticky=tk.W, pady=2, padx=4)

        ttk.Label(config_frame, text="Remote Port:").grid(row=2, column=0, sticky=tk.W, pady=2)
        self.remote_port_var = tk.IntVar(value=self.config["remote_port"])
        ttk.Entry(config_frame, textvariable=self.remote_port_var, width=10).grid(row=2, column=1, sticky=tk.W, pady=2, padx=4)

        config_frame.columnconfigure(1, weight=1)

        # Tunnel Controls
        ctrl_frame = ttk.LabelFrame(parent, text="Tunnel Controls", padding=10)
        ctrl_frame.pack(fill=tk.X, pady=4)

        btn_frame = ttk.Frame(ctrl_frame)
        btn_frame.pack(fill=tk.X)
        self.tunnel_start_btn = ttk.Button(btn_frame, text="🚀 Start Tunnel (SSH + cloudflared)", style="Accent.TButton", command=self._start_tunnel)
        self.tunnel_start_btn.pack(side=tk.LEFT, padx=4)
        self.tunnel_stop_btn = ttk.Button(btn_frame, text="🛑 Stop Tunnel", style="Danger.TButton", command=self._stop_tunnel, state=tk.DISABLED)
        self.tunnel_stop_btn.pack(side=tk.LEFT, padx=4)

        # URL Display
        url_frame = ttk.LabelFrame(parent, text="Public HTTPS URL", padding=10)
        url_frame.pack(fill=tk.X, pady=4)

        self.tunnel_url_var = tk.StringVar(value="Tunnel not started")
        url_entry = ttk.Entry(url_frame, textvariable=self.tunnel_url_var, state="readonly", font=("Consolas", 10))
        url_entry.pack(fill=tk.X, pady=4)

        url_btn_frame = ttk.Frame(url_frame)
        url_btn_frame.pack(fill=tk.X)
        ttk.Button(url_btn_frame, text="📋 Copy URL", command=self._copy_tunnel_url).pack(side=tk.LEFT, padx=4)
        ttk.Button(url_btn_frame, text="🌐 Open in Browser", command=self._open_tunnel_url).pack(side=tk.LEFT, padx=4)
        ttk.Button(url_btn_frame, text="🔗 Open /admin", command=lambda: self._open_tunnel_url("/admin")).pack(side=tk.LEFT, padx=4)

        # Tunnel log
        log_frame = ttk.LabelFrame(parent, text="Tunnel Log", padding=10)
        log_frame.pack(fill=tk.BOTH, expand=True, pady=4)

        self.tunnel_log = DarkConsole(log_frame, height=10)
        self.tunnel_log.pack(fill=tk.BOTH, expand=True)

    def _build_tab_mikrotik(self, parent: ttk.Frame) -> None:
        # MikroTik Input Fields
        input_frame = ttk.LabelFrame(parent, text="MikroTik RouterOS v7 BNG Details", padding=10)
        input_frame.pack(fill=tk.X, pady=4)

        ttk.Label(input_frame, text="Real IP / Hostname:").grid(row=0, column=0, sticky=tk.W, pady=2)
        self.mt_ip_var = tk.StringVar()
        ttk.Entry(input_frame, textvariable=self.mt_ip_var, width=30).grid(row=0, column=1, sticky=tk.EW, pady=2, padx=4)

        ttk.Label(input_frame, text="RADIUS Shared Secret:").grid(row=1, column=0, sticky=tk.W, pady=2)
        self.mt_secret_var = tk.StringVar()
        ttk.Entry(input_frame, textvariable=self.mt_secret_var, width=30, show="*").grid(row=1, column=1, sticky=tk.EW, pady=2, padx=4)

        ttk.Label(input_frame, text="NAS Shortname:").grid(row=2, column=0, sticky=tk.W, pady=2)
        self.mt_nas_var = tk.StringVar()
        ttk.Entry(input_frame, textvariable=self.mt_nas_var, width=30).grid(row=2, column=1, sticky=tk.EW, pady=2, padx=4)

        ttk.Label(input_frame, text="NAS Type:").grid(row=3, column=0, sticky=tk.W, pady=2)
        self.mt_type_var = tk.StringVar(value="mikrotik")
        ttk.Combobox(input_frame, textvariable=self.mt_type_var, values=["mikrotik", "cisco", "other"], width=28).grid(row=3, column=1, sticky=tk.EW, pady=2, padx=4)

        input_frame.columnconfigure(1, weight=1)

        # Action Buttons
        action_frame = ttk.LabelFrame(parent, text="Actions", padding=10)
        action_frame.pack(fill=tk.X, pady=4)

        ttk.Button(action_frame, text="📝 Upsert NAS in Citus + Restart FreeRADIUS", style="Accent.TButton", command=self._upsert_nas).pack(fill=tk.X, pady=3)
        ttk.Button(action_frame, text="📋 Generate RouterOS v7 CLI Commands", command=self._generate_routeros_cli).pack(fill=tk.X, pady=3)
        ttk.Button(action_frame, text="✅ Verify CoA with radclient (Single Subscriber)", command=self._verify_coa).pack(fill=tk.X, pady=3)

        # Output Area
        output_frame = ttk.LabelFrame(parent, text="Generated RouterOS v7 Commands", padding=10)
        output_frame.pack(fill=tk.BOTH, expand=True, pady=4)

        self.mikrotik_output = DarkConsole(output_frame)
        self.mikrotik_output.pack(fill=tk.BOTH, expand=True)

        btn_frame = ttk.Frame(output_frame)
        btn_frame.pack(fill=tk.X, pady=(4, 0))
        ttk.Button(btn_frame, text="📋 Copy All", command=lambda: self._copy_text(self.mikrotik_output)).pack(side=tk.LEFT, padx=4)
        ttk.Button(btn_frame, text="💾 Save to File", command=lambda: self._save_text(self.mikrotik_output)).pack(side=tk.LEFT, padx=4)

    def _bind_shortcuts(self) -> None:
        self.root.bind("<Control-s>", lambda e: self._save_config())
        self.root.bind("<Control-l>", lambda e: self.console.clear())
        self.root.bind("<F5>", lambda e: self._op_health_check())

    def _start_output_poller(self) -> None:
        def poll():
            try:
                while True:
                    level, message = self.output_queue.get_nowait()
                    self.console.append(level, message)
            except queue.Empty:
                pass
            self.root.after(100, poll)

        poll()

    def _auto_connect(self) -> None:
        if PARAMIKO_AVAILABLE and Path(self.config["ssh_key_path"]).expanduser().exists():
            self._ssh_connect()

    # ==========================================================================
    # SSH OPERATIONS
    # ==========================================================================
    def _ssh_connect(self) -> None:
        self.config["ssh_host"] = self.ssh_host_var.get()
        self.config["ssh_user"] = self.ssh_user_var.get()
        self.config["ssh_port"] = self.ssh_port_var.get()
        self.config["ssh_key_path"] = self.ssh_key_var.get()
        self.config["remote_path"] = self.remote_path_var.get()
        self.ssh_executor.config = self.config
        self.status_var.set("Connecting...")

        def connect_thread():
            ok = self.ssh_executor.connect()
            self.root.after(0, lambda: self.status_var.set("Connected" if ok else "Connection Failed"))

        threading.Thread(target=connect_thread, daemon=True).start()

    def _ssh_disconnect(self) -> None:
        self.ssh_executor.disconnect()
        self.status_var.set("Disconnected")

    def _save_config(self) -> None:
        self.config["ssh_host"] = self.ssh_host_var.get()
        self.config["ssh_user"] = self.ssh_user_var.get()
        self.config["ssh_port"] = self.ssh_port_var.get()
        self.config["ssh_key_path"] = self.ssh_key_var.get()
        self.config["remote_path"] = self.remote_path_var.get()
        self.config["cloudflared_path"] = self.cf_path_var.get()
        self.config["local_port"] = self.local_port_var.get()
        self.config["remote_port"] = self.remote_port_var.get()
        save_config(self.config)
        self.status_var.set("Config saved")

    def _run_ssh_op(self, operation) -> None:
        if not self.ssh_executor.connected:
            self._ssh_connect()
            # Wait a bit for connection
            self.root.after(1000, lambda: self._run_ssh_op(operation))
            return

        def run_thread():
            operation()

        threading.Thread(target=run_thread, daemon=True).start()

    def _run_custom_cmd(self) -> None:
        cmd = self.custom_cmd_var.get().strip()
        if not cmd:
            return
        if not self.ssh_executor.connected:
            self._ssh_connect()
            self.root.after(1000, self._run_custom_cmd)
            return

        def run_thread():
            self.ssh_executor.execute(cmd, self.config["remote_path"])

        threading.Thread(target=run_thread, daemon=True).start()

    def _op_health_check(self) -> None:
        cmds = [
            "docker ps --format 'table {{.Names}}\\t{{.Status}}\\t{{.Ports}}'",
            "curl -s -o /dev/null -w 'HTTP %{http_code} | %{time_total}s' http://127.0.0.1:8000/api/v1/health",
            "curl -s -o /dev/null -w 'HTTP %{http_code} | %{time_total}s' http://127.0.0.1:8000/admin",
        ]
        for cmd in cmds:
            self.ssh_executor.execute(cmd, self.config["remote_path"])

    def _op_git_pull(self) -> None:
        self.ssh_executor.execute("git pull origin main", self.config["remote_path"])

    def _op_migrate(self) -> None:
        self.ssh_executor.execute("docker exec laravel_bss_oss php artisan migrate --force", self.config["remote_path"])

    def _op_optimize_clear(self) -> None:
        self.ssh_executor.execute("docker exec laravel_bss_oss php artisan optimize:clear", self.config["remote_path"])

    def _op_full_deploy(self) -> None:
        self._op_git_pull()
        time.sleep(2)
        self._op_migrate()
        time.sleep(2)
        self._op_optimize_clear()

    def _op_container_status(self) -> None:
        self.ssh_executor.execute("docker ps -a --format 'table {{.Names}}\\t{{.Status}}\\t{{.Image}}'", self.config["remote_path"])

    # ==========================================================================
    # TEST RUNNERS
    # ==========================================================================
    def _run_test_script(self, script_name: str) -> None:
        if script_name == "benchmark_reconnect_storm.py":
            cmd = [
                "python3", f"/opt/isp-billing/scripts/{script_name}",
                f"--requests={self.bench_requests.get()}",
                f"--concurrency={self.bench_concurrency.get()}",
                f"--subscribers={self.bench_subs.get()}",
            ]
            if self.bench_cleanup.get():
                cmd.append("--cleanup")
        else:
            cmd = ["python3", f"/opt/isp-billing/scripts/{script_name}"]

        def run_thread():
            self.ssh_executor.execute(" ".join(shlex.quote(c) for c in cmd), self.config["remote_path"])

        threading.Thread(target=run_thread, daemon=True).start()

    # ==========================================================================
    # TUNNEL OPERATIONS
    # ==========================================================================
    def _start_tunnel(self) -> None:
        self.tunnel_start_btn.config(state=tk.DISABLED)
        self.tunnel_stop_btn.config(state=tk.NORMAL)
        self.tunnel_log.clear()
        self.tunnel_url_var.set("Starting tunnel...")

        # Start SSH tunnel in background
        local_port = self.local_port_var.get()
        remote_port = self.remote_port_var.get()
        ssh_cmd = [
            "ssh",
            "-i", str(Path(self.config["ssh_key_path"]).expanduser()),
            "-p", str(self.config["ssh_port"]),
            "-N", "-L", f"{local_port}:127.0.0.1:{remote_port}",
            f"{self.config['ssh_user']}@{self.config['ssh_host']}",
            "-o", "ExitOnForwardFailure=yes",
            "-o", "ServerAliveInterval=15",
            "-o", "ServerAliveCountMax=3",
        ]

        self.tunnel_log.append("CMD", f"$ {' '.join(shlex.quote(c) for c in ssh_cmd)}")

        def ssh_thread():
            try:
                self.tunnel_process = subprocess.Popen(
                    ssh_cmd,
                    stdout=subprocess.PIPE,
                    stderr=subprocess.STDOUT,
                    text=True,
                    bufsize=1,
                )
                for line in self.tunnel_process.stdout:
                    self.output_queue.put(("TUNNEL", line.rstrip("\n")))
                self.tunnel_process.wait()
            except Exception as e:
                self.output_queue.put(("ERROR", f"SSH tunnel failed: {e}"))
            finally:
                self.root.after(0, self._on_tunnel_stopped)

        threading.Thread(target=ssh_thread, daemon=True).start()

        # Wait a moment for SSH tunnel to establish, then start cloudflared
        self.root.after(3000, self._start_cloudflared)

    def _start_cloudflared(self) -> None:
        cf_path = self.cf_path_var.get()
        local_port = self.local_port_var.get()

        cf_cmd = [cf_path, "tunnel", "--url", f"http://127.0.0.1:{local_port}", "--no-autoupdate"]

        self.tunnel_log.append("CMD", f"$ {' '.join(shlex.quote(c) for c in cf_cmd)}")

        def cf_thread():
            try:
                self.cloudflared_process = subprocess.Popen(
                    cf_cmd,
                    stdout=subprocess.PIPE,
                    stderr=subprocess.STDOUT,
                    text=True,
                    bufsize=1,
                )
                url_found = False
                for line in self.cloudflared_process.stdout:
                    self.output_queue.put(("TUNNEL", line.rstrip("\n")))

                    # Extract the trycloudflare URL
                    if not url_found and "https://" in line and "trycloudflare.com" in line:
                        import re
                        match = re.search(r"(https://[a-zA-Z0-9-]+\.trycloudflare\.com)", line)
                        if match:
                            self.tunnel_url = match.group(1)
                            url_found = True
                            self.root.after(0, lambda: self.tunnel_url_var.set(f"{self.tunnel_url}/admin"))
                            self.root.after(0, lambda: self.status_var.set(f"Tunnel active: {self.tunnel_url}"))

                self.cloudflared_process.wait()
            except Exception as e:
                self.output_queue.put(("ERROR", f"cloudflared failed: {e}"))
            finally:
                self.root.after(0, self._on_tunnel_stopped)

        threading.Thread(target=cf_thread, daemon=True).start()

    def _stop_tunnel(self) -> None:
        self.tunnel_log.append("INFO", "Stopping tunnel...")
        if self.tunnel_process:
            self.tunnel_process.terminate()
            self.tunnel_process = None
        if self.cloudflared_process:
            self.cloudflared_process.terminate()
            self.cloudflared_process = None
        self._on_tunnel_stopped()

    def _on_tunnel_stopped(self) -> None:
        self.tunnel_start_btn.config(state=tk.NORMAL)
        self.tunnel_stop_btn.config(state=tk.DISABLED)
        if not self.tunnel_url:
            self.tunnel_url_var.set("Tunnel stopped")
        self.status_var.set("Tunnel stopped")

    def _copy_tunnel_url(self) -> None:
        if self.tunnel_url:
            self.root.clipboard_clear()
            self.root.clipboard_append(f"{self.tunnel_url}/admin")
            self.status_var.set("URL copied to clipboard")

    def _open_tunnel_url(self, path: str = "") -> None:
        if self.tunnel_url:
            webbrowser.open(f"{self.tunnel_url}{path}")

    # ==========================================================================
    # MIKROTIK ONBOARDING
    # ==========================================================================
    def _upsert_nas(self) -> None:
        ip = self.mt_ip_var.get().strip()
        secret = self.mt_secret_var.get().strip()
        nas_name = self.mt_nas_var.get().strip()
        nas_type = self.mt_type_var.get().strip()

        if not all([ip, secret, nas_name]):
            messagebox.showerror("Missing Fields", "Please fill in Real IP, RADIUS Secret, and NAS Shortname")
            return

        # Build SQL for upsert
        sql = f"""
        INSERT INTO nas (nasname, shortname, type, ports, secret, server, community, description)
        VALUES ('{ip}', '{nas_name}', '{nas_type}', 3799, '{secret}', NULL, NULL, 'Client Demo - {nas_name}')
        ON CONFLICT (nasname) DO UPDATE SET
            shortname = EXCLUDED.shortname,
            type = EXCLUDED.type,
            ports = EXCLUDED.ports,
            secret = EXCLUDED.secret,
            description = EXCLUDED.description;
        """

        def run_thread():
            self.ssh_executor.execute(
                f"docker exec -i citus_master psql -U isp_admin -d isp_bss_oss -c {shlex.quote(sql)}",
                self.config["remote_path"]
            )
            self.ssh_executor.execute("docker restart freeradius_aaa", self.config["remote_path"])

        threading.Thread(target=run_thread, daemon=True).start()

    def _generate_routeros_cli(self) -> None:
        ip = self.mt_ip_var.get().strip()
        secret = self.mt_secret_var.get().strip()
        nas_name = self.mt_nas_var.get().strip()

        if not all([ip, secret, nas_name]):
            messagebox.showerror("Missing Fields", "Please fill in Real IP, RADIUS Secret, and NAS Shortname")
            return

        cli = f"""# ==============================================================================
# MikroTik RouterOS v7 BNG Onboarding Commands
# Generated by Cloud Ops 5.2 for NAS: {nas_name} ({ip})
# ==============================================================================
# 1. RADIUS Client Configuration
/radius
add name=radius_{nas_name} address={ip} secret="{secret}" authentication-port=1812 accounting-port=1813 timeout=3s src-address=<YOUR_BNG_LAN_IP>

# 2. RADIUS Incoming (CoA / Disconnect) on UDP 3799
/radius incoming
set accept=yes port=3799

# 3. PPP AAA Profile
/ppp aaa
set use-radius=yes default-profile=default

# 4. Strict Firewall Allow Rule for CoA (UDP 3799) from BSS only
/ip firewall filter
add chain=input action=accept protocol=udp dst-port=3799 src-address=<YOUR_BSS_IP> comment="Allow CoA from BSS" place-before=0

# 5. Single-Subscriber CoA Verification (run from BSS server)
# radclient -x disconnect 127.0.0.1:3799 {secret} <<EOF
# User-Name = "test_subscriber"
# NAS-IP-Address = {ip}
# EOF

# 6. Verify RADIUS Reachability
/tool netwatch
add host={ip} timeout=5s interval=30s comment="Monitor BNG RADIUS"

# ==============================================================================
# NOTES:
# - Replace <YOUR_BNG_LAN_IP> with the BNG's LAN interface IP facing the BSS
# - Replace <YOUR_BSS_IP> with the BSS server IP (e.g., billing-t-d VPN IP)
# - Test CoA with: radclient -x disconnect {ip}:3799 {secret} <<< 'User-Name="test_user"'
# ==============================================================================
"""
        self.mikrotik_output.config(state=tk.NORMAL)
        self.mikrotik_output.delete(1.0, tk.END)
        self.mikrotik_output.insert(tk.END, cli)
        self.mikrotik_output.config(state=tk.DISABLED)
        self.status_var.set("RouterOS CLI generated")

    def _verify_coa(self) -> None:
        ip = self.mt_ip_var.get().strip()
        secret = self.mt_secret_var.get().strip()

        if not all([ip, secret]):
            messagebox.showerror("Missing Fields", "Please fill in Real IP and RADIUS Secret")
            return

        # This runs on the remote server
        def run_thread():
            self.ssh_executor.execute(
                f'docker exec freeradius_aaa radtest test_user test_pass {ip} 0 {secret}',
                self.config["remote_path"]
            )

        threading.Thread(target=run_thread, daemon=True).start()

    # ==========================================================================
    # UTILITIES
    # ==========================================================================
    def _browse_ssh_key(self) -> None:
        path = filedialog.askopenfilename(title="Select SSH Private Key", filetypes=[("Key Files", "*"), ("All Files", "*.*")])
        if path:
            self.ssh_key_var.set(path)

    def _browse_cloudflared(self) -> None:
        path = filedialog.askopenfilename(title="Select cloudflared executable", filetypes=[("Executables", "*.exe"), ("All Files", "*.*")])
        if path:
            self.cf_path_var.set(path)

    def _save_console_log(self) -> None:
        path = filedialog.asksaveasfilename(defaultextension=".log", filetypes=[("Log Files", "*.log"), ("All Files", "*.*")])
        if path:
            with open(path, "w", encoding="utf-8") as f:
                f.write(self.console.get(1.0, tk.END))
            self.status_var.set(f"Log saved to {path}")

    def _copy_text(self, widget: DarkConsole) -> None:
        self.root.clipboard_clear()
        self.root.clipboard_append(widget.get(1.0, tk.END))
        self.status_var.set("Copied to clipboard")

    def _save_text(self, widget: DarkConsole) -> None:
        path = filedialog.asksaveasfilename(defaultextension=".txt", filetypes=[("Text Files", "*.txt"), ("All Files", "*.*")])
        if path:
            with open(path, "w", encoding="utf-8") as f:
                f.write(widget.get(1.0, tk.END))
            self.status_var.set(f"Saved to {path}")

    def on_closing(self) -> None:
        self._stop_tunnel()
        self.ssh_executor.disconnect()
        self.local_runner.stop_all()
        self.root.destroy()


def main():
    root = tk.Tk()
    app = CloudOpsApp(root)
    root.protocol("WM_DELETE_WINDOW", app.on_closing)
    root.mainloop()


if __name__ == "__main__":
    main()