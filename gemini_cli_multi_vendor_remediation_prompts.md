# ISP-billing-and-radius: Multi-Vendor Production Remediation Prompts

এই ডকুমেন্টে **ISP_Billing_MultiVendor_Production_Audit.pdf** অডিট রিপোর্টের প্রতিটি পর্যবেক্ষণ সমাধানের জন্য **Gemini CLI**-তে চালানোর উপযোগী ৭টি ধাপভিত্তিক প্রম্পট সংকলন করা হয়েছে।

---

## পূর্বশর্ত ও সেফটি গার্ডরেল (Pre-Flight Safety Checklist)

1. প্রজেক্ট ডিরেক্টরিতে যান এবং একটি আলাদা Git ব্রাঞ্চ তৈরি করুন:
   ```powershell
   git checkout -b feat/multi-vendor-readiness
   ```
2. নিশ্চিত করুন `.env` ফাইলে কোনো লাইভ MikroTik রাউটারের আইপি বা প্রোডাকশন ক্রেডেনশিয়াল নেই (`DRY_RUN=true` সেট রাখুন)।
3. প্রতিটি প্রম্পট চালানোর পর `php artisan test` এবং `git commit` করে পরের ধাপে যান।

---

## ধাপ ১: Multi-Vendor Abstraction Layer & Driver Pattern তৈরি

```text
Read AGENTS.md, GEMINI.md, and our 01_PRD.md through 06_Plan.md files first to strictly follow our project conventions and zero-touch live hardware rules.

Based on the Multi-Vendor Production Audit, refactor our router/NAS communication layer in `laravel_bss_oss` to eliminate MikroTik RouterOS v7 lock-in:
1. Create a central contract `App\Contracts\Network\RouterDriverInterface` with strict methods: `pushProfile(Subscriber $subscriber, Package $package): DriverResponse`, `disconnectSession(string $sessionId, array $context = []): DriverResponse`, `updateBandwidth(Subscriber $subscriber, BandwidthProfile $profile): DriverResponse`, and `testConnection(): HealthCheckResult`.
2. Implement concrete driver classes under `App\Services\Network\Drivers\`:
   - `MikrotikRouterOsDriver` (refactor existing RouterOS v7 CoA/PoD + API logic here without breaking existing tests)
   - `CiscoIosDriver` (IOS-XE/IOS-XR RADIUS CoA + SSH/NETCONF support)
   - `HuaweiNeDriver` (Huawei NE-Series VSA + CoA/SSH support)
   - `JuniperJunosDriver` (Junos ERX/Juniper VSA + CoA support)
   - `LinuxAccelPppDriver` (Accel-PPP / VPP `accel-cmd` + RFC 5176 support)
   - `OltTr069Driver` (ZTE/VSOL OLT layer-2/TR-069/OMCI stub & webhook adapter)
3. Build `App\Services\Network\RouterDriverFactory` to resolve the correct driver dynamically at runtime based on the NAS/Router `vendor_type` enum/column, eliminating all vendor-specific `if/else` or `switch` statements from business logic and billing jobs.
4. Write comprehensive PHPUnit unit and feature tests mocking all 6 drivers, then run PHPStan Level 5+ and Laravel Pint to verify zero regressions.
```

---

## ধাপ ২: Database Schema (`vendor_type`) ও FreeRADIUS VSA Dictionary ম্যাপিং

```text
Following our Citus-compatible PostgreSQL 16 schema rules (no unsupported triggers on reference/distributed tables) and FreeRADIUS 3.2 setup:
1. Create a Laravel migration adding `vendor_type` (defaulting to `mikrotik`), `driver_config` (JSONB for vendor-specific ports, SSH/NETCONF credentials, and timeout/retry policies), and `firmware_family` to the `nas` / `routers` table.
2. Update `App\Models\Nas` (or Router model) and FilamentPHP v3 NAS Resource forms/tables so admins can select the vendor (`mikrotik`, `cisco`, `huawei`, `juniper`, `accel_ppp`, `olt_tr069`) and configure vendor-specific parameters cleanly.
3. Update our FreeRADIUS 3.2 configuration and Laravel `radgroupreply` / `radreply` synchronization services to include official vendor dictionaries (`dictionary.mikrotik`, `dictionary.cisco`, `dictionary.huawei`, `dictionary.juniper`, `dictionary.accel`) and map bandwidth/rate-limit attributes dynamically per vendor VSA (e.g., `Mikrotik-Rate-Limit`, `Cisco-AVPair`, `Huawei-Input-Average-Rate`, `ERX-Ingress-Policy-Name`, `Accel-Rate-Limit`).
4. Ensure all new/updated migrations run cleanly on Citus and pass existing + new PHPUnit tests.
```

---

## ধাপ ৩: CoA/PoD Fallback মেকানিজম এবং Per-Vendor Timeout/Retry পলিসি

```text
Implement resilient session termination and per-vendor latency/timeout handling as required by Section 2.2 of the Multi-Vendor Production Audit:
1. Enhance `RouterDriverInterface` implementations with a configurable per-vendor `TimeoutAndRetryPolicy` (loaded from `nas.driver_config` with sensible defaults per vendor).
2. Implement an automatic fallback mechanism for session disconnection and bandwidth updates: when RFC 5176 CoA/PoD fails or times out, automatically trigger a secondary vendor-specific fallback via SSH/CLI or Vendor API (e.g., MikroTik API `/ppp/active/remove`, Cisco `clear subscriber session`, Huawei `cut access-user`, Accel-PPP `terminate`) and log the fallback event to `billing_audit_logs`.
3. Add a circuit-breaker state in Redis 7 per NAS IP so unreachable BNG routers do not block Horizon/RabbitMQ queue workers during mass billing cutoffs.
4. Add unit tests simulating RFC 5176 UDP timeout followed by successful SSH/API fallback verification.
```

---

## ধাপ ৪: Automated Config Push, Rollback ও Golden Config টেমপ্লেট

```text
Eliminate manual copy-paste router provisioning as flagged in Section 2.3 of the audit:
1. Create a `provisioning/golden-configs/` directory containing version-controlled, parameterized Jinja2/Blade Golden Configuration templates for:
   - MikroTik RouterOS v7 (PPPoE + RADIUS + CoA + FastTrack/Queue rules)
   - Cisco IOS-XE BNG (AAA + RADIUS CoA + Virtual-Template)
   - Huawei NE-Series BNG (RADIUS Group + AAA Domain + QoS)
   - Juniper Junos BNG (Access Profile + Dynamic Profile)
   - Linux Accel-PPP (`accel-ppp.conf` template)
2. Build a `provisioning/ansible/` multi-vendor playbook structure (`push_golden_config.yml`, `rollback_config.yml`, `drift_check.yml`) supporting Ansible network modules and Python Netmiko fallback.
3. Create an Artisan command `php artisan network:config-drift-check` and a FilamentPHP v3 action button (strictly gated behind a `DRY_RUN=true` default safety flag so live hardware is never touched without explicit confirmation) to preview diffs and validate config syntax.
```

---

## ধাপ ৫: Multi-Vendor Interoperability Lab এবং Vendor Support Matrix ডকুমেন্ট

```text
Address Section 2.4 of the audit regarding simulated vs. real interoperability validation:
1. Create `docs/VENDOR_SUPPORT_MATRIX.md` documenting exact feature compatibility across MikroTik RouterOS v7, Cisco IOS-XE/XR, Huawei NE-Series, Juniper Junos, Linux Accel-PPP, and ZTE/VSOL OLT across: RFC 3576/5176 CoA/PoD, RADIUS Interim-Update Accounting, Dynamic Bandwidth Change, IPv6-PD, SSH/API Fallback, and Golden Config Drift Check.
2. Create an EVE-NG / GNS3 containerlab topology definition under `lab/multi-vendor-interop/` along with a verification script `scripts/verify_multivendor_interop.py` that tests RADIUS Access-Request, Accounting-Start/Interim/Stop, and CoA/PoD packets against simulated/virtual BNG targets and generates a verifiable JSON + Markdown test report artifact.
3. Update our 12-stage tracker documentation to clearly distinguish between "Simulated Lab Verified" and "Hardware/EVE-NG Interop Verified" states.
```

---

## ধাপ ৬: Multi-Tenancy / Reseller Data Isolation ও RBAC হার্ডেনিং

```text
Fix the multi-tenancy and reseller isolation gaps identified in Section 3 of the audit (and ensure our `/tenants` endpoints and Citus distributed tables have zero 500 errors):
1. Audit all Eloquent models, Citus distributed tables, and API/Filament controllers to enforce strict `tenant_id` / `reseller_id` global scoping so resellers and sub-brands can never access another tenant's subscribers, NAS routers, invoices, or MFS transactions.
2. Implement granular Role-Based Access Control (RBAC) policies (`SuperAdmin`, `TenantAdmin`, `ResellerAgent`, `NocEngineer`, `BillingAuditor`) across FilamentPHP v3 panels and REST API routes.
3. Write automated PHPUnit tenant-isolation tests verifying that cross-tenant read/write/CoA requests return `403 Forbidden` or `404 Not Found` and that `/tenants` routes return clean `200 OK` responses.
```

---

## ধাপ ৭: Geo-Redundancy, MFS Webhook Security Audit ও CI/CD Evidence Pipeline

```text
Complete the remaining Section 3 production-readiness gaps:
1. **Security & Webhook Hardening:** Audit all payment gateway webhook controllers (`bKash`, `Nagad`, `SSLCommerz`) and API key storage. Enforce HMAC signature verification, IP allowlisting, replay-attack protection via Redis idempotency keys, encrypted secret storage at rest, and rate limiting. Generate a security audit checklist and automated penetration-test suite (`tests/Feature/Security/WebhookSecurityTest.php`).
2. **Geo-Redundancy & Disaster Recovery:** Create `docs/GEO_REDUNDANCY_DR_RUNBOOK.md` and Docker Compose / PostgreSQL Citus + FreeRADIUS replication configs for a primary-on-prem (`billing-t-d`) + secondary standby site architecture with automated RPO/RTO failover verification scripts.
3. **Verifiable CI/CD Evidence:** Update `.github/workflows/` so every stage gate runs PHPUnit, PHPStan, Pint, and the Python readiness suites, exporting timestamped, signed test artifact summaries into `docs/audit-artifacts/` so every tracker claim is backed by verifiable pipeline logs.
```