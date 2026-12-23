# Citus 12.1 Distributed-Table Row-Level Security (RLS) Constraint

**Last Verified:** 2026-12-18  
**Engine Verified:** `citusdata/citus:12.1` (PostgreSQL 16 + Citus 12.1)  
**Database:** `isp_bss_oss`

---

## 1. Engine Limitation Summary

Citus 12.1 does **not** support PostgreSQL Row-Level Security (`CREATE POLICY` / `ENABLE ROW LEVEL SECURITY`) on Citus-managed tables listed in `pg_dist_partition` (both hash-distributed `partmethod = 'h'` and reference `partmethod = 'n'` tables). Attempting to execute `CREATE POLICY` against a Citus-managed table fails at the database engine layer with:

```text
SQLSTATE[XX000]: Internal error: ERROR: unrecognized node type: 13
```

Because `RefreshDatabase` runs `migrate:fresh`, any test using `RefreshDatabase` against Citus also risks aborting migrations mid-flight when DDL touches distributed tables. All feature tests on Citus must therefore use `DatabaseTransactions` rather than `RefreshDatabase`.

---

## 2. Verified Table Enforcement Matrix

| Table | Citus `partmethod` | PostgreSQL Engine RLS (`tenant_rls`) | Compensating Isolation Layer |
|---|---|---|---|
| `tickets` | Local (non-Citus) | **ACTIVE** (`relrowsecurity = true`, `POLICY tenant_rls`) | `TenantScope` + `TicketPolicy` |
| `olts` | Local (non-Citus) | **ACTIVE** (`relrowsecurity = true`, `POLICY tenant_rls`) | `TenantScope` + `OltPolicy` |
| `onus` | Local (non-Citus) | **ACTIVE** (`relrowsecurity = true`, `POLICY tenant_rls`) | `TenantScope` + `OnuPolicy` |
| `subscribers` | Hash (`h`, `subscriber_id`) | Blocked by Citus 12.1 (`unrecognized node type: 13`) | `TenantScope` + `TenantContext` + `SubscriberPolicy` |
| `invoices` | Hash (`h`, `tenant_id`) | Blocked by Citus 12.1 (`unrecognized node type: 13`) | `TenantScope` + `TenantContext` + `InvoicePolicy` |
| `payments` | Hash (`h`, `tenant_id`) | Blocked by Citus 12.1 (`unrecognized node type: 13`) | `TenantScope` + `TenantContext` + `PaymentPolicy` |
| `radcheck`, `radreply`, `radacct`, `cgnat_bindings` | Hash (`h`, `subscriber_id`) | Blocked by Citus 12.1 (`unrecognized node type: 13`) | Scoped via `RadiusSyncService` / `TenantContext` + `CgnatBindingPolicy` |
| `nas`, `tenants`, `tariffs`, `ledger_accounts` | Reference (`n`) | Blocked by Citus 12.1 (`unrecognized node type: 13`) | `TenantScope` + Policies (`NasPolicy`, `TenantPolicy`) |

---

## 3. Defense-in-Depth Requirements & Remediation Path

1. **Non-Citus Tenant Tables:** Must remain protected by PostgreSQL `ENABLE ROW LEVEL SECURITY` and `POLICY tenant_rls` (`current_setting('app.current_tenant_id', true)`), verified by `tests/Feature/Security/PostgresRlsIsolationTest.php` under a `NOSUPERUSER NOBYPASSRLS` role (`rls_probe` or non-super `isp_admin`).
2. **Citus Distributed / Reference Tables:** Every query path MUST enforce `TenantContext` + Eloquent `TenantScope` + Laravel Policy authorization; raw `DB::table()` queries against Citus tables must explicitly filter by `tenant_id`.
3. **Production DB User:** Application connections MUST run as non-superuser, `NOBYPASSRLS` (`isp_admin` on `isp_test_citus` / production).
4. **Long-Term Engine Upgrade Path:** Re-evaluate PostgreSQL engine-level RLS on distributed tables when upgrading Citus to a release with native distributed RLS support, or migrate multi-tenant isolation to Citus schema-based tenancy (`citus_schema_distribute`) per tenant tier.
