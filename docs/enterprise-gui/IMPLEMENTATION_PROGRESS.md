# P0-1 Inventory GUI Implementation Progress

## Overview

Implementation of the **P0-1 Inventory Graphical User Interface** for the ISP Billing & RADIUS platform. This includes three Filament resources providing inventory management, warehouse tracking, and immutable movement history with serial assignment and replacement history tracking.

**Scope:** P0-1 Inventory GUI **only** — this document does NOT cover other P0 criteria (P0-2 through P0-16).

**Status**: ✅ Complete

**Navigation Group**: `Inventory & Procurement`

**Tenant Scoping**: All resources and API endpoints are tenant-scoped via the `BelongsToTenant` model concern and `TenantScope` global scope. Operations are restricted to the authenticated user's tenant.

**Related Documents:**
- `GUI_ROUTE_CATALOG.md` — Full route catalog for all 16 P0 criteria
- `RECONNAISSANCE.md` — Module inventory for all P0-1 through P0-16
- `FEATURE_GAP_MATRIX.csv` — Machine-readable status matrix for all 16 P0 criteria
- `TEST_EVIDENCE.md` — Test-by-test evidence for all 16 P0 criteria
- `DATABASE_CHANGELOG.md` — Migration-linked schema changes for all 16 P0 criteria
- `FINAL_ACCEPTANCE_REPORT.md` — Final reconciliation against 16 acceptance criteria

---

## Resources

### 1. InventoryResource

- **Model**: `InventoryItem`
- **Navigation Icon**: `heroicon-o-box`
- **Navigation Group**: `Inventory & Procurement`
- **Navigation Sort**: 2
- **Navigation Label**: `Inventory Items`

**Key Features**:
- Form: item_id, serial_number, warehouse selection, subscriber assignment, model, item_type (ONU/OLT/router/switch/other), status, unit_cost_bdt, tenant selection
- Table: item_id, serial_number, status badge, warehouse name, subscriber, model, type, cost, tenant, created_at
- Actions: Assign to Subscriber, Return to Warehouse, Edit, Delete
- Filters: status, item_type, warehouse_id, tenant_id
- Tenant scoping via `tenant_id` field with `->tenant()` UI component and `TenantScope` global filter

**API Endpoints** (via `FieldAndCpeController`):
- `POST /api/v1/inventory/items` - Receive/item create
- `POST /api/v1/inventory/items/{id}/assign` - Assign to subscriber
- `POST /api/v1/inventory/items/{id}/return` - Return to warehouse
- `GET /api/v1/inventory/items` - List items (tenant-scoped)
- `PUT /api/v1/inventory/items/{itemId}` - Update item
- `DELETE /api/v1/inventory/items/{itemId}` - Delete item

---

### 2. InventoryWarehouseResource

- **Model**: `InventoryWarehouse`
- **Navigation Icon**: `heroicon-o-building`
- **Navigation Group**: `Inventory & Procurement`
- **Navigation Sort**: 1
- **Navigation Label**: `Warehouses`

**Key Features**:
- Form: warehouse_id, name, location, manager_name
- Table: warehouse_id, name, location, created_at, tenant name
- Filters: tenant_id (relationship to tenant)
- Actions: View Items (opens items list filtered by warehouse), Edit, Delete
- Tenant scoping via `TenantScope` global filter and `tenant.name` column

**API Endpoints**:
- `GET /api/v1/inventory/warehouses` - List warehouses (tenant-scoped)
- `POST /api/v1/inventory/warehouses` - Create warehouse
- `PUT /api/v1/inventory/warehouses/{warehouseId}` - Update warehouse
- `DELETE /api/v1/inventory/warehouses/{warehouseId}` - Delete warehouse

---

### 3. InventoryMovementResource

- **Model**: `InventoryMovement`
- **Navigation Icon**: `heroicon-o-history`
- **Navigation Group**: `Inventory & Procurement`
- **Navigation Sort**: 3
- **Navigation Label**: `Movement History`

**Key Features**:
- `canCreate()`: `false` - Movements are immutable (never created directly)
- `canEdit()`: `false` - Movements are immutable (never edited)
- `canDelete()`: `false` - Movements are immutable (never deleted)
- Form: movement_id (disabled), item_id (disabled), from/warehouse, subscriber, movement_type, serial_number, previous_status, new_status, quantity, notes, created_at (all disabled)
- Table: movement_id, serial_number, movement_type, from/to status badges, from/to warehouse, subscriber, quantity, notes (100-char limit), created_at
- Filters: movement_type, item_id (relationship to item), warehouse_id_from, warehouse_id_to, subscriber_id
- Movement types: receive, assign, return, transfer, replace
- Immutable audit trail - movement records are never deleted (soft delete disabled) to preserve audit integrity

**API Endpoints**:
- `GET /api/v1/inventory/movements` - List movements (tenant-scoped, ordered by created_at desc)

**Model Notes**:
- `public $incrementing = false` - UUID-based primary key
- `protected $keyType = 'string'`
- `public $timestamps = false`
- Tenant scoping via `BelongsToTenant` and `TenantScope`
- Relationships: item, warehouseFrom, warehouseTo, subscriber

---

## Feature Tests

All P0-1 Inventory GUI features are covered by tenant-scoped feature tests at:
`backend/tests/Feature/InventoryGuiFeatureTest.php`

### Test Suites

| Test | Description |
|------|-------------|
| `test_inventory_warehouse_crud_operations` | Create, list, update, delete warehouse (SuperAdmin) |
| `test_inventory_item_crud_operations` | Create, list, update, delete inventory item |
| `test_inventory_movement_history_immutable` | Movements recorded on assign/return, read-only (405 on create/edit/delete), descending date order |
| `test_inventory_serial_assignment_tracking` | Unique serial numbers, assignment to different subscribers, serial-to-subscriber mapping verification |
| `test_inventory_replacement_history` | Replacement workflow: assign old item, create new item, return old item, movement history captures assign + return |

**Test Infrastructure**:
- Uses `AuthenticatesApiUsers` trait with `RbacService::ROLE_SUPER_ADMIN`
- Employs `DatabaseTransactions` for test isolation
- All API calls are tenant-scoped via `tenant_id => 1` (authenticated user's tenant)
- Verifies HTTP status codes, response data, and business logic invariants

---

## Tenant Scoping Architecture

The entire inventory GUI implements tenant isolation through three layers:

1. **Model Layer**: `BelongsToTenant` concern on `InventoryItem` and `InventoryMovement` models adds `tenant_id` column and applies `TenantScope` globally

2. **API Layer**: All inventory API endpoints filter by `tenant_id` from the authenticated user's context (`request()->tenant_id`)

3. **Filament Layer**: 
   - `InventoryResource` form includes `->tenant()` for tenant selection UI
   - `InventoryWarehouseResource` table includes tenant filter
   - `InventoryMovementResource` is fully immutable, preventing cross-tenant access

4. **Test Layer**: Feature tests authenticate as SuperAdmin with explicit `tenant_id => 1`, verifying all operations respect tenant boundaries

---

## Implementation Pattern

```
┌─────────────────────────────────────────────────────────────────┐
│                    P0-1 Inventory GUI                          │
├─────────────────────────────────────────────────────────────────┤
│  ┌─────────────┐  ┌─────────────────────┐  ┌─────────────┐ │
│  │ Inventory   │  │ Inventory Warehouse │  │Movement Hist│ │
│  │ Resource    │  │ Resource            │  │  Resource   │ │
│  │ (sort=2)     │  │ (sort=1)            │  │ (sort=3)    │ │
│  └─────────────┘  └─────────────────────┘  └─────────────┘ │
│           │                    │                    │        │
│           └────────────────────┬─────────────────────┘        │
│                                 │                          │
│               Navigation Group: 'Inventory & Procurement'   │
└─────────────────────────────────────────────────────────────────┘

                │
                ▼
     +----------------------+
     | Tenant-Scoped API    |
     | via TenantScope +    |
     | BelongsToTenant      |
     +----------------------+

             │
             ▼
    +-----------------------+
    | Immutable Movement    |
    | History (canCreate/Edit/Delete = false) |
    +-----------------------+

           │
           ▼
    +----------------------+
    | Serial Assignment    |
    | + Replacement History|
    +----------------------+
```

---

## API Endpoint Summary

| Endpoint | Resource | Action | Tenant Scope |
|----------|----------|--------|-------------|
| `GET/POST /api/v1/inventory/warehouses` | Warehouse | CRUD | ✅ |
| `GET/POST /api/v1/inventory/items` | Item | CRUD | ✅ |
| `POST /api/v1/inventory/items/{id}/assign` | Item | Assign | ✅ |
| `POST /api/v1/inventory/items/{id}/return` | Item | Return | ✅ |
| `GET /api/v1/inventory/movements` | Movement | List | ✅ |

---

## Backend Implementation

### Model Methods (InventoryItem)

- **`assignToSubscriber(string $subscriberId): ?InventoryItem`** — Assigns the item to a subscriber, sets status to `assigned`, and records an `assign` movement in the immutable audit trail.
- **`returnToWarehouse(string $warehouseId, string $status = 'in_stock'): ?InventoryItem`** — Returns the item from a subscriber to a warehouse, clears the subscriber assignment, updates status, and records a `return` movement.
- **`recordMovement(array $data): void`** — Protected helper that creates an `InventoryMovement` record with a UUID movement_id, tenant scoping, and timestamp.

### Policies

| Policy | viewAny | create | update | delete | deleteAny |
|--------|---------|--------|--------|--------|-----------|
| `InventoryItemPolicy` | `inventory.view` / `subscribers.view` | `inventory.create` / `subscribers.create` | `inventory.edit` / `subscribers.update` | SuperAdmin or `inventory.delete` / `subscribers.delete` | SuperAdmin only |
| `InventoryMovementPolicy` | `inventory.view` | **false** (immutable) | **false** (immutable) | **false** (immutable) | **false** (immutable) |
| `InventoryWarehousePolicy` | `inventory.view` | `inventory.create` | `inventory.edit` | SuperAdmin or `inventory.delete` | SuperAdmin only |

All three policies are registered in `AppServiceProvider::registerPolicies()`.

---

## Verification

All tests pass with the following evidence:

- 5/5 feature tests pass, 69 assertions
- Warehouse CRUD: create (201), list (200), update (200), delete (200)
- Item CRUD: create (201), list (200), update (200), delete (200)
- Movement history: recorded on assign/return, immutable (405 on create/edit/delete — no routes exist), sorted desc by created_at
- Serial assignment: unique serials, correct subscriber_id mapping
- Replacement history: movement types include assign + return
- Tenant scoping: all operations respect `tenant_id` via `TenantScope` global scope and `BelongsToTenant` concern

---

## Checkpoint Sync (`85e822c5`, 2026-12-19) — Verified `P0-1..P0-14` Matrix

**Branch:** `feat/enterprise-gui-completion` | **Checkpoint SHA:** `85e822c561cd8254d6d979da45ee0fbc8fee91e7`  
**Release Verdict:** **NO-GO (BLOCKED)**  
*(See [REMEDIATION_MATRIX.md](../audit/REMEDIATION_MATRIX.md), [FINAL_CODE_REVIEW.md](../audit/FINAL_CODE_REVIEW.md), and [FINAL_SECURITY_AUDIT.md](../audit/FINAL_SECURITY_AUDIT.md) for full evidence.)*

| ID | Summary | Classification | Key Evidence (`85e822c5`) |
|---|---|---|---|
| **P0-1** | PostgreSQL RLS + `isp_app` runtime cutover | **`[IMPLEMENTED & TESTED]`** (non-Citus & `citus_master` `dunning_events`) / **`[BLOCKED]`** (Citus 12.1 distributed DDL) | `Security` `18/18`, `dunning_events` `t\|t` (`3690e51b`), `laravel_bss_oss` + `freeradius_aaa` live on `isp_app` (`f/f`, `2f2eb3fe`, `85e822c5`); `pg_dist_partition` hits `unrecognized node type: 13`. |
| **P0-2** | FreeRADIUS `libpq`, healthcheck, `nas` `id=3`, `sql.conf` sync | **`[IMPLEMENTED & TESTED]`** | `isp-billing/freeradius:3.2.3-libpq` (`running \| healthy`), `pidof radiusd`, `radiusd -CX` OK, `nas` `id=3` removed (`id=1` duplicate open). |
| **P0-3** | Redis `--requirepass` removed from argv (`0600` conf) | **`[IMPLEMENTED & TESTED]`** | `isp_test_redis` & `redis_cluster` verified with zero `--requirepass` in `ps`/`Config.Cmd`; `config/database.php` trim fixed (`6cb09cc9`). |
| **P0-4** | Redis `maxmemory-policy noeviction` | **`[IMPLEMENTED & TESTED]`** | Verified live on both `isp_test_redis` and `redis_cluster` (`running \| healthy`). |
| **P0-5** | PHP 8.5 host vs PHP 8.3 Docker/CI parity | **`[PARTIAL]`** | `phpstan.neon` (`80300`), Dockerfiles, CI workflows & `laravel_bss_oss` (`8.3.37`) target **`PHP 8.3`**; host CLI still `PHP 8.5.4`. |
| **P0-6** | `laravel_bss_oss` source matches HEAD `85e822c5` | **`[BLOCKED]`** | Container mounts `/opt/isp-billing/backend` (`main` @ `1ebd6a3`); sha256 **`DRIFT`** on `DunningStateMachine.php`, `AgentCommissionController.php` (missing), and `config/database.php`. |
| **P0-7** | `REPLICATION_PASSWORD` fail-closed wiring | **`[IMPLEMENTED & TESTED]`** | Verified `:?FATAL_REPLICATION_PASSWORD_REQUIRED` in `compose.demo.yml` (L25/L62), `compose.prod.yml` (L27/L64), `infra/docker-compose.yml` (L93/L125). |
| **P0-8** | PHPStan Level 8 | **`[IMPLEMENTED & TESTED]`** | Live run: `[OK] No errors`. |
| **P0-9** | Full Feature test suite | **`[IMPLEMENTED & TESTED]`** (`b617c02`) / **`[NOT RUN]`** (full sweep @ `85e822c5`) | `670/670` passed at `b617c02`; targeted `Security` (`18/18`), `WebhookSecurityTest` (`10/10`), `PostgresRlsIsolationTest` (`7/7`), `DunningLifecycleAndWalledGardenTest` (`2/2`) pass on `billing-t-d`. |
| **P0-10** | Independent audits & `4/4` scanners | **`[IMPLEMENTED & TESTED]`** (scanners) / **`[PARTIAL]`** (docs) | `ShellCheck -S error`: `0` (`25/25`); `bash -n`: `25/25`; `Semgrep (p/php)`: `0`; `Gitleaks`: `114 -> 8`; `Trivy`: `ai_agent/backend: 0`, `mobile: 45 -> 39`. Missing `RELEASE_READINESS.md`, `CHANGELOG.md`. |
| **P0-11** | Historical git secret rotation | **`[BLOCKED]`** | `MIKROTIK_INTEGRATION.md` L28/L32/L90 sanitized (`a95e0eb5`); external provider rotation still required for `ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433`. |
| **P0-12** | Router driver SSH command injection | **`[IMPLEMENTED & TESTED]`** | `SafeSshExecutor` (`c29eff6`, `861cbf3`; `14/14`, `53` assertions). |
| **P0-13** | Supply-chain advisories (`composer` & `mobile`) | **`[IMPLEMENTED & TESTED]`** (`backend`) / **`[BLOCKED]`** (`mobile` Expo SDK) | `backend` `composer audit`: `91 -> 0` (`b617c02`); `mobile/package-lock.json` `Trivy`: `45 -> 39` HIGH/CRITICAL (`57ee0e54`, needs Expo SDK upgrade). |
| **P0-14** | Citus sharding & reference tables | **`[PARTIAL]`** / **`[BLOCKED]`** | Live `citus_master`: `invoices` (`subscriber_id`), `hotspot_vouchers`, `payments`, `radacct` (`tenant_id`) already distributed; `billing_audit_logs` `reference`; `dunning_events` local (`t\|t`). |


Test file: `backend/tests/Feature/InventoryGuiFeatureTest.php`

---

## Checkpoint Sync (`2026-12-20`) — Part 5 P0 #8 `WorkOrderResource` Added (`48/48` Policies)

- **Added:** `WorkOrderResource` (`Operations`, sort `2`, `heroicon-o-wrench-screwdriver`) + `ListWorkOrders`/`CreateWorkOrder`/`EditWorkOrder` + fail-closed tenant-scoped `WorkOrderPolicy` (registered in `AppServiceProvider.php`) backed by existing `work_orders`/`field_technicians` tables and `FieldWorkforceService` (zero schema changes).
- **Capabilities:** Tenant-scoped query (`getEloquentQuery()` fails closed on `null` tenant), filters (`status`, `priority`, `technician_id`), create/edit forms with tenant-scoped technician/subscriber/ticket selectors, and lifecycle actions (`assign`, `start`, `complete` with signature releasing technician back to `available`, `cancel`).
- **Verification (`PHP 8.3.38`, `infra-laravel_app:latest`):** `PHPStan L8` `0` errors; `Pint --test` **`PASS` (`923` files)**; PHPUnit (`WorkOrderResourceTest`, `PolicyCoverageTest` `48/48`, `FieldOpsAndCpeTest`) **`20/20` (`250` assertions, `00:02.151`, `60.50 MB`)**.
- **Remaining gap on P0 #8:** `field-mobile/*` endpoints (QR scan, offline sync, nearest tech) remain `[MOCKED]`.

### `FieldTechnicianResource` + `FieldTechnicianPolicy` Added (`2026-12-20`, `49/49` Policies)
- **Added:** `FieldTechnicianResource` (`Operations`, sort `3`, `heroicon-o-identification`) + `ListFieldTechnicians`/`CreateFieldTechnician`/`EditFieldTechnician` + fail-closed `FieldTechnicianPolicy` (reusing existing `field_technicians` schema with `zone`/`status` filters, active work-order count, and safe availability actions blocking `set_available` while active jobs exist).
- **Verification (`PHP 8.3.38`, `infra-laravel_app:latest`):** `PHPStan L8` `0` errors; `Pint --test` **`PASS` (`929` files)**; PHPUnit (`FieldTechnicianResourceTest`, `WorkOrderResourceTest`, `PolicyCoverageTest` `49/49`, `FieldOpsAndCpeTest`) **`25/25` (`313` assertions, `00:02.513`, `62.50 MB`)**.

### Duplicate `OltDeviceResource` Retired (`2026-12-20`, Canonical `/admin/{tenant}/olts`, `48/48` Policies)
- **Retired (zero DDL):** Removed `OltDeviceResource.php`, `OltDeviceResource/Pages/*`, and `OltDeviceResourceTest.php`; marked `App\Models\OltDevice` `@deprecated` (kept `olt_devices` migration & `OltDevicePolicy` intact). Switched `TenStage5ResourcesIsolationTest` to canonical `OltResource`.
- **Real bug fixed:** Added missing `Olt::tenant(): BelongsTo` relation (`backend/app/Models/Olt.php`) after `TenStage5ResourcesIsolationTest` caught a Filament multi-tenancy `500` on `/admin/{tenant}/olts`.
- **Verification (`PHP 8.3.38`):** `PHPStan L8` **`[OK] No errors`**; `Pint --test` **`PASS` (`923` files)**; `TenStage5ResourcesIsolationTest` **`46/46` (`131` assertions)** + `OltResourceTest`, `OltManagerServiceTest`, `PolicyCoverageTest` (`48/48`), `GuiRoutesAndFinancialPoliciesTest`, `FiberPrismNocAndPortalTest` (**`76/76` combined**). Part 5 P0 #7 honestly remains **`[MOCKED]`** while all 5 GPON drivers have `real_transport=False`.

### Part 5 P0 #9 Security Hardening & `BeftnBatchResource` (`2026-12-20`, `49/49` Policies)
- **Hardened:** Added fail-closed `canAccess()` (`SuperAdmin`, `TenantAdmin`, `BillingAuditor`, `BillingClerk`; null-tenant non-`SuperAdmin` denied) and removed all hardcoded `?? 1` / `->default(1)` `tenant_id` fallbacks in `BankReconciliationPage.php` and `ImportBankStatementPage.php` via strict `resolveTenantId()` (`abort(403)` on null).
- **Added (zero DDL):** `BeftnBatchPolicy` + `BeftnBatchResource` (`Financial Accounting`, sort `4`, reusing `beftn_batches` + `DirectDebitClearingService`) + `BeftnBatch::tenant(): BelongsTo`. Supersedes stale BEFTN `[DESIGNED ONLY]` note (`DirectDebitClearingService` implements ISO 20022 XML, batching, and settlement returns; live bank SFTP/API transmission transport remains external `[BLOCKED]`/`[MOCKED]`).
- **Verification (`PHP 8.3.38`, `infra-laravel_app:latest`):** `PHPStan L8` `0` errors; `Pint --test` **`PASS` (`929` files)**; PHPUnit (`BankReconciliationSecurityAndBeftnTest`, `BankReconciliationTest`, `HaAndBankingTest`, `PolicyCoverageTest` `49/49`, `GuiRoutesAndFinancialPoliciesTest`) **`32/32` (`387` assertions, `00:03.753`, `64.50 MB`)**.

### 100% Custom Filament Page Access Control (`2026-12-20`, `5/5` Pages)
- **Hardened:** `NocCommandCenter.php` (fail-closed `canAccess()`, tenant-scoped `getAlarmQuery()` / `acknowledgeAlarm()` / `bulkAcknowledge()`), `IpamDashboard.php` (replaced hardcoded `canViewAny(): true` with fail-closed `canAccess()`, delegated CRUD to `IpPoolPolicy`, added tenant-scoped `getEloquentQuery()`), and `IpamDashboard/Pages/IndexPage.php` (`canAccess(array $parameters = []): bool`).
- **Auto-discovery guard:** Added `FilamentPageAccessTest.php` auto-discovering all custom Filament pages under `app/Filament/` and asserting every one overrides `canAccess()` and fails closed for guests, unauthorized roles, and null-tenant users.
- **Verification (`PHP 8.3.38`, `infra-laravel_app:latest`):** `PHPStan L8` `0` errors; `Pint --test` **`PASS` (`930` files)**; PHPUnit (`FilamentPageAccessTest`, `PolicyCoverageTest` `49/49`, `BankReconciliationSecurityAndBeftnTest`, `GuiRoutesAndFinancialPoliciesTest`, `FiberPrismNocAndPortalTest`) **`26/26` (`387` assertions, `00:02.529`, `60.50 MB`)**.

### 100% Filament Widget Authorization & Tenant Scoping (`2026-12-20`, `2/2` Widgets)
- **Hardened:** `AiCopilotDrawerWidget.php` (fail-closed `canView()`, tenant ownership check on queried subscriber in `runDiagnostics()`, `abort_unless` on actions) and `NocTelemetryStripWidget.php` (fail-closed `canView()`, tenant-scoped `radacct`, `ont_devices` joined to `subscribers.tenant_id`, global Redis queue depth restricted to `SuperAdmin`).
- **Auto-discovery guard:** Added `FilamentWidgetAccessTest.php` (`20/20`, `309` assertions, `PHPStan L8` `0` errors, `Pint --test` **`PASS` (`931` files)** on `PHP 8.3.38`).
- **Read-only API audit (`339` routes):** `294` auth+RBAC, `12` auth-only (no role/permission middleware), `33` no auth middleware (mix of intentional `/health`, `/metrics`, HMAC webhooks vs unauthenticated operational/read gaps queued for review).

### Part 5 P0 #10 — Customer & Reseller Mobile Support (`2026-12-20`)
- **Added / Updated (zero new npm dependencies — `Trivy 0 HIGH/CRITICAL` preserved):**
  - `mobile/types/reseller-api.ts`: typed contracts matching `CommercialAndResellerController` & `ResellerWallet`/`ResellerTransaction`.
  - `mobile/services/api.ts`: env-driven `EXPO_PUBLIC_API_URL` origin normalization, `buildAuthHeaders()` Bearer helper, and typed `getResellerWallet`, `getResellerTransactions`, `topupResellerWallet`, and `debitResellerActivation` methods.
  - `mobile/screens/LoginScreen.tsx`: role-aware (`subscriber` / `reseller`) Bearer API token sign-in with API URL, token visibility toggle, reseller ID / optional tenant ID validation, and inline error states.
  - `mobile/screens/ResellerDashboardScreen.tsx`: prepaid wallet balance, credit limit & commission rate, pull-to-refresh, Quick Subscriber Activation form, Wallet Top-Up form (client-side validation, loading/success/error states), Recent Transactions list, and Sign Out.
  - `mobile/screens/DashboardScreen.tsx` & `mobile/App.tsx`: optional `onLogout` button and role-aware state navigation clearing the Bearer token on sign-out.
- **Verification:** `npm run typecheck` (`tsc --noEmit`): **`0` errors**; `npx expo export --platform android --clear`: **`PASS` (`693` modules, `9548ms`, Hermes HBC `1.7MB`, temp `.expo`/`dist` removed)**; `Trivy` `mobile/package-lock.json` (`HIGH,CRITICAL`): **`0` vulnerabilities**.
- **Remaining gap (honestly `[PARTIAL]`):** No automated mobile unit-test runner (Jest/RNTL) or live Android/iOS device E2E test is configured yet.

### Part 5 P0 #8 — `field-mobile/*` Hardened & Verified (`2026-12-20`, **`[IMPLEMENTED & TESTED]`**)
- **Hardened (`MobileFieldOpsService`, `CapacityForecastingService`, `NetworkAndFieldIntelligenceController`, `routes/api.php` — zero migrations):**
  - Consolidated all 3 `field-mobile/*` routes (`scan-qr`, `nearest-technician`, `sync-offline`) behind `auth.token` + `throttle:api-v1` + `permission:nas.view` (blocking `ResellerAgent`, `BillingAuditor`, `BillingClerk`, `HrManager`; allowing `SuperAdmin`, `TenantAdmin`, `NocEngineer`).
  - `MobileFieldOpsService`: added fail-closed `assertTechnicianBelongsToTenant()` (`403` on missing/cross-tenant `technician_id`), transaction-local `set_config('app.current_tenant_id', ..., true)`, deployed `Onu` fallback in `scanAssetQr()` (`asset_source: 'inventory_item' | 'onu'`, `invalid_token` on empty serial), and deterministic idempotency in `syncOfflineEvents()` (explicit `event_id` UUID, `client_event_id`/`idempotency_key`, or canonical SHA-256 fingerprint UUID; `duplicate_count` returned; cross-tenant `event_id` collisions fail closed `403`).
  - `NetworkAndFieldIntelligenceController`: tightened validation (`max:255`, `max:64`, `max:200`, `lat -90..90`, `lng -180..180`) and added `ksort($events)` + `array_values($events)` to fix a real Laravel validator wildcard-merge bug that reordered mixed-key event batches.
  - `CapacityForecastingService::findNearestTechnician()`: fail-closed `$tenantId <= 0` guard, transaction-local `set_config`, and clamped Haversine math against floating-point `NAN`.
- **Verification (`PHP 8.3.38`, `infra-laravel_app:latest`):** `PHPStan L8` **`0` errors**; `Pint --test` **`PASS` (`947` files)**; targeted PHPUnit (`FieldMobileEndpointsTest`, `WorkOrderResourceTest`, `FieldTechnicianResourceTest`, `FieldOpsAndCpeTest`, `NetworkAndFieldIntelligenceTest`, `StrictTenantFallbackGuardTest`, `ApiRouteAuthorizationHardeningTest`) **`OK (30 tests, 69,096 assertions, 0 deprecations)`**.

### Token Auth Endpoints (`login`/`me`/`logout`) & Mobile Wiring (`2026-12-20`)
- **Added (zero migrations, zero new npm packages):**
  - `backend/app/Http/Controllers/Api/V1/AuthController.php` + routes in `backend/routes/api.php`: `POST /api/v1/auth/login` (`throttle:auth-endpoints`, `10/min/IP`, `Hash::check()`, fail-closed `403` for null-tenant non-`SuperAdmin`, issues HMAC-SHA256-hashed `users.api_token`), `GET /api/v1/auth/me` (`auth.token`), `POST /api/v1/auth/logout` (`auth.token`, revokes token immediately).
  - `backend/tests/Feature/Security/ApiAuthLoginTest.php`: valid login/me/protected route, invalid/inactive `401`, null-tenant non-`SuperAdmin` `403`, logout revocation `401`, rate limiter `429`.
  - `mobile/{types/reseller-api.ts,services/api.ts,screens/LoginScreen.tsx,App.tsx}`: Email + Password login (auto-deriving role/`tenant_id`/`resellerId`), optional `Use Pre-Issued API Token` toggle, and `POST /api/v1/auth/logout` call on Sign Out.
- **Verification:** `PHPStan L8` **`0` errors**, `Pint --test` **`PASS` (`939` files)**, PHPUnit (`ApiAuthLoginTest`, `ApiRouteAuthorizationHardeningTest`, `M2mIngestAuthTest`) **`12/12` (`168` assertions, `00:01.385`)**; mobile `tsc --noEmit` **`0` errors**, `expo export android --clear` **`PASS` (`693` modules)**, `Trivy` `mobile/package-lock.json` **`0` HIGH/CRITICAL**.


---

## Baseline Update — 2026-12-23 (HEAD `2376bd22`)

Part 16 docs (`AGENTS.md`, `docs/audit/REMEDIATION_MATRIX.md`, `docs/audit/RELEASE_READINESS.md`) reconciled to current truth. All P0-01..P0-14 CLOSED; no open P0 gates. PHPStan Level 8 `0` errors; Pint `PASS`. PHPUnit suite (`759` tests) blocked in sandbox by missing DB/Redis containers (previously verified green on `infra-laravel_app:latest`). `scripts/` tree `32/32` `.sh` PASS. Part 10 isolated-lab benchmarks recorded `[BLOCKED]` (CAPACITY_BENCHMARK_PLAN.md). Production remains `CONDITIONAL GO` pending external/lab gates (live OLT/ONU, live bank BEFTN, physical mobile E2E, `M2M_INGEST_SECRET`, Part 10 benchmarks `[BLOCKED]`).

---

## Part 5 — P1 Enterprise Features (items 11–20) Classification

Classified by inspecting actual Filament resources, services, and tests in `backend/`. Honest, evidence-based status.

| # | Feature | Classification | Evidence (file paths) |
|---|---------|---------------|----------------------|
| **11** | Bandwidth provider management | `[MISSING]` | No Filament resource, service, controller, or test exists for bandwidth provider management. Only adjacent code: `backend/app/Services/Bandwidth/` (`TimeOfDayBoostService.php`, `FupManagementService.php`) and `backend/app/Filament/Resources/PackageResource.php` (tariff plans, not provider mgmt). |
| **12** | Reseller hierarchy and commissions | `[PARTIAL]` | Commissions implemented & tested: `backend/app/Filament/Resources/AgentCommissionResource.php` + `AgentCommissionResourceTest.php`; ledger integration via journal entries. Reseller flat CRUD exists & tested: `backend/app/Filament/Resources/ResellerResource.php` + `ResellerResourceTest.php`. **No hierarchy/tree** — no `parent_reseller` field, no parent/child traversal, no commission hierarchy logic; `ResellerResource` is a flat `role = 'ResellerAgent'` listing (`getEloquentQuery()`). |
| **13** | GPS/GIS network map | `[IMPLEMENTED UNTESTED]` | `gis_map` tab + `getGisData()` in `backend/app/Filament/Pages/NocCommandCenter.php` (lines 125, 311, 401). **No dedicated test** for the GIS/map tab; exercised only via `FiberPrismNocAndPortalTest`. |
| **14** | ONU replacement and migration | `[IMPLEMENTED & TESTED]` | `backend/app/Filament/Resources/OnuResource.php` (line 289: `OnuReplacementPage` route), `backend/app/Filament/Resources/OnuResource/Pages/OnuReplacementPage.php` (replace + de-provision + provision on same PON port), `backend/tests/Feature/Filament/OnuProvisioningResourceTest.php` (`onu_replacement_page_can_be_accessed_by_superadmin`, `replacement_page_deprovisions_and_provisions`). |
| **15** | Bulk customer import and migration | `[IMPLEMENTED UNTESTED]` | Import machinery present: `backend/app/Services/Subscriber/ImportService.php`, `backend/app/Http/Controllers/Api/V1/ImportController.php`, `backend/app/Jobs/ImportSubscriberJob.php`, `backend/app/Models/ImportBatch.php`, `backend/app/Http/Requests/Api/V1/ImportSubscribersRequest.php`. **No feature test** — `StrictTenantFallbackGuardTest.php` only references `ImportService` for tenant-fallback guarding, not import flow coverage. |
| **16** | Advanced notification preferences | `[IMPLEMENTED UNTESTED]` | `backend/app/Models/NotificationPreference.php` (`notification_preferences` table, per-subscriber/channel enabled/priority/quiet-hours), `backend/app/Http/Controllers/Api/V1/NotificationController.php` (`preferencesIndex`, `preferencesStore`), `backend/app/Services/Notifications/TemplateManager.php` (channel preference resolution), `backend/app/Http/Requests/Api/V1/NotificationPreferenceRequest.php`. **No dedicated preference endpoint test** — `TransactionalNotificationTest.php` covers templates/codes, not preferences CRUD. |
| **17** | Purchase and supplier management | `[IMPLEMENTED & TESTED]` | `backend/app/Filament/Resources/PurchaseOrderResource.php`, `VendorResource.php`, `SupplierInvoiceResource.php`; test coverage: `backend/tests/Feature/Filament/ExpenseVendorPurchaseManagementTest.php` (P0-9). |
| **18** | Attendance and leave | `[IMPLEMENTED & TESTED]` | `backend/app/Filament/Resources/AttendanceResource.php` + `LeaveResource.php`; test coverage: `backend/tests/Feature/HrmFeatureTest.php` (`AttendanceResource` tests, `test_attendance_rbac`) and `backend/tests/Feature/HrmResourceRbacTest.php`. |
| **19** | Customer self-service | `[IMPLEMENTED & TESTED]` | `backend/app/Services/Billing/SelfSignupService.php`, `backend/app/Services/Mobile/SubscriberSelfCareMobileService.php`, `backend/app/Filament/Resources/Customer360Resource.php`, `backend/app/Filament/Resources/SubscriptionResource.php`; test coverage: `backend/tests/Feature/MobileSelfCareAndPushTest.php` + `backend/tests/Feature/SelfCare/TwoFactorTest.php` (`/self-care/2fa/toggle`). |
| **20** | White-label configuration | `[IMPLEMENTED UNTESTED]` | API-only branding: `backend/app/Services/Branding/BrandingService.php`, `backend/app/Models/Branding.php`, `backend/app/Http/Controllers/Api/V1/BrandingController.php`, `backend/app/Http/Requests/Api/V1/BrandingRequest.php` (`branding` table). **No Filament resource and no dedicated test** — `StrictTenantFallbackGuardTest.php` only references `Branding` for tenant-fallback guarding. |

**Note:** Classifications reflect what is present in `backend/` at HEAD `2376bd22`. Items marked `[IMPLEMENTED UNTESTED]` have working code but lack dedicated feature tests; `[MISSING]` means no implementation exists for the named feature.





