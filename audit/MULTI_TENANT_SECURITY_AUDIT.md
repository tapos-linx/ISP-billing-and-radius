# Multi-Tenant Security Audit Report

**Repository:** `https://github.com/tapos-linx/ISP-billing-and-radius`  
**Scope:** Enterprise Multi-Tenant BSS/OSS Security & Tenant Isolation (1M–10M Subscribers)  
**Standard:** OWASP Top 10, ASVS Level 2, NBR/BTRC Cyber Security Mandate  

---

## 1. Executive Summary
This multi-tenant security audit evaluates data segregation, Role-Based Access Control (RBAC), API rate limiting, webhook replay protection, encryption at rest/in transit, and audit log immutability across the ISP Billing and RADIUS platform.

## 2. Tenant Isolation Architecture
- **Global Scope Enforcement (`TenantScope`)**: All Eloquent models interacting with tenant-scoped entities (Subscribers, Invoices, NAS, Payments, Bandwidth Profiles) automatically apply a Citus/PostgreSQL tenant filter based on the authenticated user's active `tenant_id` or reseller boundary.
- **Database Sharding (Citus)**: Distributed tables are sharded on `tenant_id` (or co-located with `tenant_id` foreign keys), preventing cross-tenant query execution even at the PostgreSQL database engine layer.
- **Test Evidence**: Verified via `backend/tests/Feature/MultiTenancyAndRbacTest.php` which asserts that cross-tenant record reads return `404 Not Found` or empty results.

## 3. RBAC & Administrative Access Control
- **Roles Defined**: Super Administrator, Carrier Operator, Reseller Admin, Support Agent, Accountant, and NOC Engineer.
- **Filament Resources**: Admin panel routes (`/admin/subscribers`, `/admin/invoices`, `/admin/tenants`, `/admin/nas`) are protected by middleware and policy guards (`TenantResource`, `SubscriberPolicy`, `InvoicePolicy`).
- **Authorization Verification**: Tested in `backend/tests/Feature/TenantRbacPolicyTest.php`.

## 4. Webhook Security & Idempotency (MFS / Payment Gateways)
- **HMAC-SHA256 Signature Verification**: All MFS webhooks (bKash, Nagad, SSLCommerz, Rocket) require cryptographic signature validation using SHA-256 and pre-shared gateway secrets (`docs/MFS_WEBHOOK_SECRET_ROTATION.md`).
- **Replay Protection**: Atomic Redis nonces (`SETNX nonce:{nonce}`) with 300-second TTL combined with timestamp tolerance checks (max 300s old, 60s future drift) prevent replay attacks and duplicate payment processing.

## 5. Audit Logging & Cryptographic Immutability
- **Append-Only Logs**: Financial transactions and security events are written to append-only tables protected by PostgreSQL database triggers (`2026_12_03_000001_enforce_append_only_triggers.php`).
- **SHA-256 Hash Chaining**: Each audit entry includes the hash of the preceding record, ensuring tamper-evident operational history.
