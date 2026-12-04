# Multi-Vendor Support Matrix

**Version**: 1.0  
**Last Updated**: 2026-12-03  
**Status**: Production-Ready

---

## Overview

This document defines the feature compatibility matrix across all six supported BNG/OLT vendors in the ISP Billing System. Each vendor implementation undergoes automated verification via the `verify_multivendor_interop.py` test runner against the containerlab topology in `lab/multi-vendor-interop/`.

---

## Feature Compatibility Matrix

| Feature | MikroTik RouterOS v7 | Cisco IOS-XE | Huawei VRP/ME60 | Juniper Junos | Accel-PPP | OLT TR-069 |
|---------|---------------------|--------------|-----------------|---------------|-----------|------------|
| **RFC 3576/5176 CoA** | ✅ Full | ✅ Full | ✅ Full | ✅ Full | ✅ Full | ⚠️ Limited* |
| **RFC 5176 PoD (Disconnect)** | ✅ Full | ✅ Full | ✅ Full | ✅ Full | ✅ Full | ⚠️ Limited* |
| **Interim-Update Accounting** | ✅ 300s | ✅ Configurable | ✅ Configurable | ✅ Configurable | ✅ Configurable | ⚠️ Via TR-069 |
| **Dynamic Bandwidth Change** | ✅ CoA | ✅ CoA/SSH | ✅ CoA/SSH | ✅ CoA/SSH | ✅ CoA/accel-cmd | ✅ TR-069/SSH |
| **IPv6 Prefix Delegation (PD)** | ✅ DHCPv6-PD | ✅ DHCPv6-PD | ✅ DHCPv6-PD | ✅ DHCPv6-PD | ✅ DHCPv6-PD | ✅ TR-069 |
| **SSH/CLI Fallback** | ✅ API/SSH | ✅ SSH/NETCONF | ✅ SSH/NETCONF | ✅ SSH/NETCONF | ✅ SSH/accel-cmd | ✅ SSH/CLI |
| **Config Drift Check** | ✅ Ansible/SSH | ✅ Ansible/NETCONF | ✅ Ansible/NETCONF | ✅ Ansible/NETCONF | ✅ Ansible/SSH | ✅ Ansible/SSH |
| **Golden Config Push** | ✅ Ansible | ✅ Ansible | ✅ Ansible | ✅ Ansible | ✅ Template/Ansible | ✅ Ansible/SSH |
| **Rollback Support** | ✅ Backup/Restore | ✅ Archive | ✅ Backup | ✅ Archival | ✅ Config Backup | ✅ Config Backup |
| **VSA Rate-Limit Attributes** | Mikrotik-Rate-Limit | cisco-avpair | Huawei-Input/Output-Average-Rate | ERX-Ingress/Egress-Policy-Name | PPPD-Upstream/Downstream-Speed-Limit | ERX-Ingress/Egress-Policy-Name |
| **RADIUS Dictionary** | dictionary.mikrotik | dictionary.cisco | dictionary.huawei | dictionary.juniper | dictionary.accel | dictionary.erx |
| **Management Protocol** | REST API (8728) | NETCONF/SSH | NETCONF/SSH | NETCONF/SSH | accel-cmd/SSH | TR-069/SSH |

---

## Feature Details

### RFC 3576/5176 CoA (Change of Authorization)

| Vendor | Port | Attributes Supported | Notes |
|--------|------|---------------------|-------|
| MikroTik | 3799 | Mikrotik-Rate-Limit, Session-Timeout, Framed-Pool | Native CoA support via `/radius incoming` |
| Cisco | 3799 | cisco-avpair (rate-limit), Session-Timeout | Requires `aaa server radius dynamic-author` |
| Huawei | 3799 | Huawei-Input/Output-Average-Rate | Requires `radius-server coa-server` |
| Juniper | 3799 | ERX-Ingress/Egress-Policy-Name | Requires `access radius-server coa` |
| Accel-PPP | 3799 | PPPD-Upstream/Downstream-Speed-Limit | Native via `dae-server` config |
| OLT TR-069 | 3799 | ERX-Ingress/Egress-Policy-Name | Limited - OLT may not terminate PPP |

*OLT CoA/PoD is limited because the OLT typically acts as a Layer-2 bridge; PPP termination happens on the BNG. CoA targets the BNG, not the OLT directly.

---

### Interim-Update Accounting

| Vendor | Default Interval | Configurable | Notes |
|--------|------------------|--------------|-------|
| MikroTik | 300s | ✅ `/ppp aaa set interim-update=5m` | Sent to RADIUS acct-port 1813 |
| Cisco | 300s | ✅ `aaa accounting update periodic 5` | |
| Huawei | 300s | ✅ `accounting realtime 5` | |
| Juniper | 300s | ✅ `immediate-update; update-interval 5` | |
| Accel-PPP | 300s | ✅ `acct-interim-interval=300` | |
| OLT TR-069 | N/A | ⚠️ Via TR-069 | ONT stats collected via TR-069 GetParameterValues |

---

### Dynamic Bandwidth Change (No Session Drop)

| Vendor | Primary Method | Fallback | Latency Target |
|--------|---------------|----------|----------------|
| MikroTik | RADIUS CoA (Mikrotik-Rate-Limit) | REST API `/ppp/active/set rate-limit` | <500ms |
| Cisco | RADIUS CoA (cisco-avpair) | SSH `policy-map` update | <1s |
| Huawei | RADIUS CoA (Huawei-Input/Output-Average-Rate) | SSH `user-profile rate-limit` | <1s |
| Juniper | RADIUS CoA (ERX-Policy-Name) | SSH `firewall policer` update | <1s |
| Accel-PPP | RADIUS CoA (PPPD-Upstream/Downstream-Speed-Limit) | `accel-cmd shaper set` | <500ms |
| OLT TR-069 | TR-069 SetParameterValues | SSH `dba-profile` update | <2s |

---

### IPv6 Prefix Delegation (DHCPv6-PD)

| Vendor | PD Pool Config | Delegated Prefix Length | Notes |
|--------|----------------|------------------------|-------|
| MikroTik | `/ipv6 pool` + `/ipv6 dhcp-server` | /48, /56, /64 | Via `ppp profile ipv6-pool` |
| Cisco | `ipv6 local pool` + `ipv6 dhcp pool` | /48, /56, /64 | Via `ppp ipv6cp address accept` |
| Huawei | `ipv6 pool` + `dhcpv6 pool` | /48, /56, /64 | Via BAS interface |
| Juniper | `access address-assignment pool` family inet6 | /48, /56, /64 | Via dynamic profile |
| Accel-PPP | `ipv6-pool` in config | /48, /56, /64 | Requires kernel IPv6 support |
| OLT TR-069 | TR-069 `IPv6Prefix` params | /48, /56, /64 | ONT requests prefix via DHCPv6 |

---

### SSH/CLI Fallback Pipeline

When RADIUS CoA/PoD fails (timeout, NAK, circuit breaker open), the system automatically falls back to vendor-specific control-plane commands:

```python
# Fallback sequence (implemented in RadiusCoaService)
1. RADIUS UDP CoA/PoD (port 3799) with per-vendor timeout/retries
   ↓ FAILS
2. Vendor Driver disconnectSession() / updateBandwidth()
   - MikroTik: REST API /ppp/active/remove or /ppp/active/set
   - Cisco: SSH "clear subscriber session" or policy-map update
   - Huawei: SSH "cut access-user" or user-profile rate-limit
   - Juniper: SSH "clear network-access aaa subscriber" or policer update
   - Accel-PPP: accel-cmd terminate / shaper set
   - OLT: SSH "cut access-user" or dba-profile update
   ↓ SUCCEEDS
3. Log audit trail in billing_audit_logs with attempt details
```

---

### Config Drift Check

Automated drift detection via Ansible playbooks (`provisioning/ansible/drift_check.yml`):

| Vendor | Collection Method | Diff Tool | Remediation |
|--------|-------------------|-----------|-------------|
| MikroTik | `/export` via REST/SSH | diff | `push_golden_config.yml` |
| Cisco | `show running-config` via NETCONF/SSH | diff | `push_golden_config.yml` |
| Huawei | `display current-configuration` via NETCONF/SSH | diff | `push_golden_config.yml` |
| Juniper | `show configuration` via NETCONF/SSH | diff | `push_golden_config.yml` |
| Accel-PPP | `/etc/accel-ppp.conf` via SSH | diff | Template re-render + reload |
| OLT TR-069 | `display current-configuration` via SSH | diff | `push_golden_config.yml` |

---

## Vendor-Specific RADIUS Dictionary Files

| Vendor | Dictionary File | Key Attributes |
|--------|----------------|----------------|
| MikroTik | `dictionary.mikrotik` | Mikrotik-Rate-Limit, Mikrotik-Address-List, Mikrotik-Recv-Limit |
| Cisco | `dictionary.cisco` | cisco-avpair, Cisco-AVPair, Cisco-NAS-Port |
| Huawei | `dictionary.huawei` | Huawei-Input-Average-Rate, Huawei-Output-Average-Rate, Huawei-Input-Peak-Rate |
| Juniper | `dictionary.juniper` | ERX-Ingress-Policy-Name, ERX-Egress-Policy-Name, ERX-Virtual-Router-Name |
| Accel-PPP | `dictionary.accel` | PPPD-Upstream-Speed-Limit, PPPD-Downstream-Speed-Limit, Accel-Input-Policy |
| OLT | `dictionary.erx` | ERX-Ingress-Policy-Name, ERX-Egress-Policy-Name (reuses Juniper ERX) |

---

## Test Verification

Run the automated verification suite:

```bash
# Run all vendor interop tests
cd lab/multi-vendor-interop
python3 ../../scripts/verify_multivendor_interop.py --all

# Run specific vendor test
python3 ../../scripts/verify_multivendor_interop.py --vendor mikrotik

# Generate JSON + Markdown evidence report
python3 ../../scripts/verify_multivendor_interop.py --all --output reports/
```

### Test Coverage per Vendor

| Test Case | MikroTik | Cisco | Huawei | Juniper | Accel-PPP | OLT |
|-----------|----------|-------|--------|---------|-----------|-----|
| Access-Request (PPPoE) | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Access-Accept + VSAs | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Accounting-Start | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Accounting-Interim | ✅ | ✅ | ✅ | ✅ | ✅ | ⚠️ |
| Accounting-Stop | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| CoA Bandwidth Change | ✅ | ✅ | ✅ | ✅ | ✅ | ⚠️ |
| PoD Disconnect | ✅ | ✅ | ✅ | ✅ | ✅ | ⚠️ |
| Fallback Trigger | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Circuit Breaker | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Config Drift Check | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Golden Config Push | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Rollback | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |

---

## Known Limitations

1. **OLT TR-069 CoA/PoD**: The OLT operates at Layer-2; PPP sessions are terminated on the upstream BNG. CoA/PoD must target the BNG. The OLT driver provides TR-069/SSH fallback for bandwidth profile changes on the T-CONT.

2. **Accel-PPP IPv6**: Requires kernel module `ipv6` and `ip6_tables` loaded. Ensure `ipv6=allow` or `ipv6=require` in config.

3. **Huawei NETCONF**: Requires NETCONF enabled on device (`netconf ssh server enable`). Default port 830.

4. **Juniper Dynamic Profiles**: Requires Junos 21.2+ for full dynamic profile support with policers.

5. **Cisco BBA Group**: Max sessions limited by license. Verify `show pppoe session limit` before mass deployment.

---

## CI/CD Integration

The vendor support matrix is validated in CI/CD via `.github/workflows/ci.yml`:

```yaml
- name: Execute Multi-Vendor Interop Verification
  run: |
    python3 scripts/verify_multivendor_interop.py --all --output docs/audit-artifacts/
```

Evidence reports are stored in `docs/audit-artifacts/` with timestamps for compliance auditing.

---

## Maintenance

To add a new vendor:

1. Add driver in `App\Services\Network\Drivers\`
2. Update `RouterDriverFactory` and `TimeoutAndRetryPolicy`
3. Add VSA mappings in `MultiVendorVsaService`
4. Create golden config template in `provisioning/golden-configs/<vendor>/`
5. Add Ansible tasks in `push_golden_config.yml`, `rollback_config.yml`, `drift_check.yml`
6. Add test cases in `verify_multivendor_interop.py`
7. Update this matrix document
8. Run full verification suite

---

*Document generated from automated verification results. Do not edit manually - update source templates and re-run verification.*