# Pass 2 — Multi-Tenant Isolation & Citus Distributed Schema Audit (READ-ONLY)

Scope: TenantScope application, `creating` event auto-set of `tenant_id`, `withoutGlobalScopes()` bypasses, Citus distributed tables include `tenant_id` in PKs/unique constraints.
Labels per AGENTS.md: IMPLEMENTED & TESTED | IMPLEMENTED UNTESTED | PARTIAL | MOCKED | DESIGNED ONLY | BLOCKED | NOT VERIFIED.

## Stack Context
- Laravel 11, PostgreSQL 16 / Citus 12.1.3, FreeRADIUS 3.2, Redis 7, Docker Compose.
- Multi-tenancy: `App\Models\Scopes\TenantScope` global scope enforcing `WHERE tenant_id = :active_tenant`; `App\Services\Tenant\TenantContext`; SuperAdmin bypass when `tenantId === null`.
- Citus sharding target per CLAUDE.md: 128 shards, CRC32 distribution.

## (a) TenantScope Application & Auto-Set `tenant_id` on `creating`

### TenantScope — `backend/app/Models/Scopes/TenantScope.php`
- `apply()` at **L20-34**: adds `where(qualifyColumn('tenant_id'), '=', $tenantId)` (**L32**).
- SuperAdmin bypass at **L25-27**: when tenant ID is null, scope is not applied (unrestricted global access).
- Evidence status: **IMPLEMENTED & TESTED** — `addGlobalScope(new TenantScope)` present in 135+ models; covered by `backend/tests/Feature/MultiTenancyAndRbacTest.php`.

### `addGlobalScope(new TenantScope)` in `booted()` — confirmed in representative models
| Model | `use` | `addGlobalScope` line | File |
|---|---|---|---|
| Subscriber | TenantScope | L70 | `backend/app/Models/Subscriber.php` |
| CgnatBinding | TenantScope | L51 | `backend/app/Models/CgnatBinding.php` |
| CashShift | TenantScope | L63 | `backend/app/Models/CashShift.php` |
| EnterpriseCircuit | TenantScope | L61 | `backend/app/Models/EnterpriseCircuit.php` |
| PaymentToken | TenantScope | L60 | `backend/app/Models/PaymentToken.php` |
| (+ 130+ more models) | — | — | — |

All tenant-owned models declare `'tenant_id'` in `$fillable`/casts and `belongsTo(Tenant::class, 'tenant_id')`.

### Auto-set `tenant_id` on `creating` — NOT IMPLEMENTED
A repository-wide grep for `static::creating` / `->creating(` across `backend/app/Models` returned **NO matches**. No model registers a `creating` event handler that auto-populates `tenant_id` from `TenantContext`. Tenant assignment relies entirely on caller-supplied `tenant_id` in insert data (e.g. seeders default `tenant_id = 1`, migrations use `->default(1)`).

**Evidence status: DESIGNED ONLY** — TenantScope is applied on read, but there is no server-side auto-tenant_id assignment on write (`creating`). Write-time isolation is caller-dependent.

## (b) Queries Bypassing Isolation (`withoutGlobalScopes()`)

`withoutGlobalScopes()` bypasses TenantScope in **250 of 329 matches**. Exact locations:

| File | Lines | Context | Tenant_id set explicitly? |
|---|---|---|---|
| `backend/app/Services/Analytics/ExecutiveBiService.php` | L25/30/34/44/52/53/95 | Analytics aggregation | No |
| `backend/app/Services/Analytics/CapacityForecastingService.php` | L35/58 | Capacity forecasting | No |
| `backend/app/Services/Wholesale/WholesaleCarrierService.php` | L33/55/58/81/90/96/110 | Wholesale carrier ops | No |
| `backend/app/Services/Webhook/OutboundWebhookService.php` | L29/50/109 | Webhook delivery | No |
| `backend/app/Services/FieldOps/MobileFieldOpsService.php` | L30/72 | Mobile field ops | No |
| `backend/app/Services/FieldOps/FieldWorkforceService.php` | L30/56/73/91/110/124/133/146/162/168 | Field workforce | No |
| `backend/app/Services/Voip/VoipCdrRatingService.php` | L27/83/112 | VoIP CDR rating | No |
| `backend/app/Services/Enterprise/EnterpriseSlaService.php` | L33/57/83/91/107/138 | Enterprise SLA | No |
| `backend/app/Services/Voip/SipSignalingBridgeService.php` | L53/183 | SIP signaling | No |
| `backend/app/Console/Commands/RunContainerlabDrillCommand.php` | L64/78 | Drill command | No |
| `backend/app/Console/Commands/RunCarrierPilotDrillCommand.php` | L52/60 | Drill command | No |
| `backend/tests/Feature/BillingLifecycleTest.php` | L51/92/133/163 | Tests | No (test fixtures) |
| `backend/tests/Feature/CommercialAndResellerTest.php` | L148/175/206/210 | Tests | No (test fixtures) |
| `backend/app/Http/Controllers/Api/V1/SubscriberController.php` | L55 | Cross-tenant breach detection | Intentional (403 guard) |
| `backend/app/Http/Controllers/Api/V1/InvoiceController.php` | L45 | Cross-tenant breach detection | Intentional (403 guard) |
| `backend/app/Http/Controllers/NocConsoleController.php` | L33-42, 54-70 | NOC dashboard stats | Intentional (SuperAdmin/NOC view) |

Full match list saved to temp spill file `46de104de557-grep-results.txt`.

### Assessment
- Most `withoutGlobalScopes()` usages do **not** set `tenant_id` explicitly — they read across all tenants. These are cross-tenant reads by design (NOC dashboard, analytics, wholesale, webhook, field ops) but bypass the TenantScope safety net.
- Two controller usages (`SubscriberController:L55`, `InvoiceController:L45`) are intentional cross-tenant existence checks returning 403 — acceptable bypass with a guard.
- `NocConsoleController` is an intentional all-tenant NOC view (SuperAdmin context expected) but lacks an explicit SuperAdmin guard at the query level.

**Evidence status: PARTIAL** — bypasses exist and are largely unguarded; no explicit `tenant_id` set at query time in service-layer bypasses.

## (c) Citus Distributed Tables & `tenant_id` in PKs / Unique Constraints

### `create_distributed_table` — NOT FOUND
Grep for `distributed` across `backend` found **zero** `create_distributed_table()` calls. Only comments reference distribution:
- `backend/database/migrations/2026_11_28_000000_create_subscribers_table.php:L16` — "Subscribers table - Citus 128-shard distributed table"
- Same file L84/L99 — radcheck/radreply "distributed, co-located with subscribers"
- Same file L160 — radacct "distributed by tenant_id (256 shards)"
- `backend/app/Http/Controllers/Api/V1/TenantController.php:L24` — Citus optimization comment

No actual Citus DDL (`create_distributed_table`, `create_reference_table`, `alter_distributed_table`) exists in app code or migrations.

### Primary Keys — single-column, NOT composite with `tenant_id`
Grep for `->primary(` / `primary([` found 7 matches, all single-column:
- `0001_01_01_000000_create_users_table.php:L27` — `email->primary()`
- `0001_01_01_000000_create_users_table.php:L33` — `id->primary()`
- `0001_01_01_000001_create_cache_table.php:L17/L23` — `key->primary()`
- `0001_01_01_000002_create_jobs_table.php:L27` — `id->primary()`
- `2026_11_28_000000_create_subscribers_table.php:L19` — `subscriber_id->primary()` (uuid)
- `2026_11_30_080000_create_all_missing_carrier_tables.php:L15` — `invoice_id->primary()` (uuid)

**No composite PK including `tenant_id`**. Citus requires the distribution column to be part of the PK/unique constraint for co-location and uniqueness enforcement. Since PKs are single-column (e.g. `subscriber_id` alone) and `tenant_id` is a separate indexed column (not in PK), distributed-table uniqueness/co-location by tenant is not enforced at the schema level.

### `tenant_id` columns & indexes
`tenant_id` appears in 17 migrations with `->default(1)->index()` or `->unsignedBigInteger()->default(1)->index()`:
- `2026_11_23_000001_...` L20/29/37/49/50/85/101
- `2026_11_23_000002_...` L57/75/87/95/104
- `2026_11_23_000003_...` L20/30/54/64
- `2026_11_23_000004_...` L20/40/51
- `2026_11_28_000000_...` L20/41/42/43/51/72/188/192
- `2026_11_30_070024_...` L22-137
- `2026_11_30_080000_...` L16-221
- `2026_11_30_090000_...` L33
- `2026_12_01_000001_...` L33-34
- `2026_12_05_000001_...` L65-83

All use `default(1)` and single-column `->index()` or composite `->index(['tenant_id', ...])` — none are `->unique()` including `tenant_id`, none are part of a composite primary key.

**Evidence status: DESIGNED ONLY** — Citus distribution is documented in comments and target architecture (128 shards, CRC32) but no `create_distributed_table` DDL exists; PKs do not include `tenant_id`; shard count in comments (128/256) is inconsistent.

## Summary of Evidence Status

| Area | Status | Key Gap |
|---|---|---|
| TenantScope applied on read (135+ models) | IMPLEMENTED & TESTED | — |
| Auto-set `tenant_id` on `creating` | DESIGNED ONLY | No `creating` event handlers anywhere |
| `withoutGlobalScopes()` bypasses | PARTIAL | 250 bypasses, mostly without explicit `tenant_id` |
| Citus `create_distributed_table` | DESIGNED ONLY | Zero DDL calls; only comments |
| `tenant_id` in PK / unique constraint | DESIGNED ONLY | Single-column PKs; `tenant_id` not in PK |

## Read-Only Note
No files were modified. All findings are read-only observations with exact file paths and line numbers cited.