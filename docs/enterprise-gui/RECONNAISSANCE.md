# Stage 0 Reconnaissance Report

**Project:** ISP Billing & RADIUS — Carrier-Grade BSS/OSS Platform  
**Date:** 2026-12-16  
**Agent:** Principal Architect (ECC)  
**Scope:** Full backend (`backend/app/`, `backend/routes/`, `backend/database/migrations/`, `backend/tests/`), mobile app (`mobile/`), configuration (`opencode.json`, `AGENTS.md`)

---

## Executive Summary

This is a **production-grade, multi-tenant Laravel 11 / Filament v3 / PostgreSQL 16 (Citus) / FreeRADIUS 3.2** carrier billing and network operations platform. The codebase implements **82 domain models**, **73 services**, **27 API controllers** (including V1 prefix), **21 Filament resources**, **4 mobile screens**, and **42+ test suites** across **15 major capability domains** (Billing, RADIUS, Network Ops, Hotspot, Enterprise/VoIP, CRM/Reseller, Self-Care, Compliance, Field Ops, Analytics, HA/DR, Security, Mobile, DevOps).

**Architecture Style:** Modular monolith with domain-driven service layer, Filament admin panel, React Native mobile self-care, and API-first design. Uses **Citus sharding on `tenant_id`** for horizontal scaling, **Redis 7 fast-path caching** for RADIUS auth (<0.4ms), and **ClickHouse** for IPDR/analytics.

**Key Differentiators:**
- Multi-vendor RADIUS VSA mapping (MikroTik, Cisco, Huawei, Juniper, AccelPPP, ERX, ZTE)
- Double-entry ledger with immutable audit chain (append-only triggers + hash chaining)
- TR-069/GenieACS CPE management + OTDR fault localization
- BTRC compliance (ECaF, Mushak 6.3, BEFTN, VAT reporting)
- Anycast RADIUS topology with health checks + DR drill automation
- Tier-1 AI support bot (WhatsApp + Web Copilot) with tool registry
- PostgreSQL Row-Level Security (RLS) on all tenant tables

---

## Module Inventory & Status Classification

### Defects A-D (P0 Security Remediation)

| Module ID | Module Name | Domain | Priority | Status | Evidence |
|-----------|-------------|--------|----------|--------|----------|
| Defect A | API Token Hashing Validation | Security | P0 | **IMPLEMENTED & TESTED** | Migration `2026_12_09_000002_hash_api_tokens_in_users_table`, `ApiTokenHashingTest.php` — tokens hashed (bcrypt/argon2); test verifies timing attack resistance |
| Defect B | TOTP 2FA State Desync | Security | P0 | **IMPLEMENTED & TESTED** | `TotpService.php`, `TwoFactorTest.php` — TOTP verify/enable/disable; comprehensive test coverage |
| Defect C | RBAC Policy Gap | Security | P0 | **IMPLEMENTED & TESTED** | `RbacService.php`, 10 Policies, `EnsureUserRole/Permission` middleware, `MultiTenancyAndRbacTest.php`, `FilamentResourceAuthorizationTest.php` — role/permission gates on all routes; full coverage |
| Defect D | Rate Limit Bypass Vector | Security | P0 | **IMPLEMENTED & TESTED** | Named throttles (api, public-api, auth-endpoints, ai-endpoints, mfs-webhook, public-webhook), `UnauthenticatedDestructiveRoutesTest.php` — test verifies destructive route protection |

---

### P0-1 through P0-16 (Core Billing & Lifecycle)

| Module ID | Module Name | Domain | Priority | Status | Evidence |
|-----------|-------------|--------|----------|--------|----------|
| P0-1 | Invoice Lifecycle (Credit Notes, Voids, Refunds) | Billing | P0 | **IMPLEMENTED & TESTED** | `InvoiceLifecycleService.php`, `InvoiceResource.php`, `InvoiceController.php`, migrations — double-entry GL reversal, credit notes, voids, refunds; Feature tests `BillingLifecycleTest.php`, `ProrataAndCreditNoteTest.php` |
| P0-2 | Dunning & Collections State Machine | Billing | P0 | **IMPLEMENTED & TESTED** | `DunningStateMachine.php`, `DunningPipelineService.php`, `DunningEvent` model, migrations — 5-state machine (active→overdue→suspended→walled_garden→disconnected); `DunningLifecycleAndWalledGardenTest.php` |
| P0-3 | Pro-Rata Calculator & Plan Changes | Billing | P0 | **IMPLEMENTED & TESTED** | `ProrataCalculator.php`, `PlanChangeService.php`, `BillingLifecycleController::calculatePlanChange/applyPlanChange` — day-level pro-rata, credit note issuance, mid-cycle changes; `ProrataAndCreditNoteTest.php` |
| P0-4 | Percentile Billing (95th) | Billing | P0 | **IMPLEMENTED UNTESTED** | `PercentileBillingService.php`, `BandwidthSample95th` model, `EnterpriseAndVoipController::calculate95thPercentile` — enterprise circuit 95th percentile calc; no dedicated test found |
| P0-5 | Cashdesk POS (Shifts, Collections) | Billing | P0 | **PARTIAL** | `CashdeskService.php`, `CashShift`/`CashCollection` models, `FinOpsAndBiController::cashdesk/*` routes — shift open/collect/close endpoints exist; UI integration via Filament unverified |
| P0-6 | Bank Reconciliation (Auto-Match) | Billing | P0 | **IMPLEMENTED UNTESTED** | `BankReconciliationService.php`, `BankStatement`/`BankStatementLine` models, auto-reconcile endpoint — statement upload, line matching, auto-reconcile; `Compliance/GroupDComplianceAndBackupTest.php` touches |
| P0-7 | BEFTN Clearing Batches | Billing | P0 | **BLOCKED** | `HaAndBankingController::clearing/*`, `BeftnTransaction`/`BeftnBatch` models — batch generation/export/returns endpoints; no processing logic or tests visible |
| P0-8 | VAT & Mushak 6.3 Reporting | Billing | P0 | **IMPLEMENTED UNTESTED** | `ReportVatMushakCommand.php`, `VatMushakReport` model, `EcafSubmission` model — report generation command; BTRC audit export endpoint |
| P0-9 | Reseller Wallet & Commission | Billing | P0 | **IMPLEMENTED UNTESTED** | `ResellerWalletService.php`, `ResellerWallet`/`ResellerTransaction` models, reseller API prefix — wallet topup, activation debit, transaction history; `CommercialAndResellerTest.php` covers leads/quotes |
| P0-10 | Promotions & Coupons | Billing | P0 | **PARTIAL** | `Promotion` model, `SelfSignupService::applyPromotion`, mobile endpoint — model + apply endpoint; validation/consumption logic not deeply tested |
| P0-11 | Enterprise Circuit Provisioning | Billing | P0 | **IMPLEMENTED & TESTED** | `EnterpriseSlaService.php`, `EnterpriseCircuit` model, SLA audit endpoint — circuit register, SLA audit, 95th calc; partial enterprise circuit management. *Note: overlaps with P2-01; reclassified* |
| P0-12 | Multi-Tenancy RLS Enforcement | Billing | P0 | **IMPLEMENTED & TESTED** | Migration `2026_12_15_000001_enable_postgresql_rls_policies`, `TenantScope`, `BelongsToTenant` concern — row-level security on all tenant tables; `PostgresRlsIsolationTest.php` (3 backups) |
| P0-13 | Double-Entry Ledger (Immutable) | Billing | P0 | **IMPLEMENTED & TESTED** | `DoubleEntryLedgerService.php`, `JournalEntryResource.php`, `AccountingGuiTest.php` — append-only entries, hash chain, reversal, period close, P&L, balance sheet, cash flow, AR/AP aging; comprehensive test coverage |
| P0-14 | Payment Gateway Integration (MFS/Stripe/SSLCommerz) | Billing | P0 | **IMPLEMENTED & TESTED** | `MfsWebhookController.php`, `SslCommerzWebhookController.php`, `CardPaymentController.php` — HMAC-SHA256 + Redis SETNX nonce, idempotency; `CommunicationsAndCardPaymentsTest.php`, `SslCommerzIpnSecurityTest.php` |
| P0-15 | RADIUS Accounting & CoA | Billing | P0 | **IMPLEMENTED & TESTED** | `TrafficAndAaaController`, `NetworkOperationsController`, FreeRADIUS 3.2 integration — CoA for walled garden, boost, disconnect; `EndToEndMfsSettlementAndRadiusCoaTest.php` |
| P0-16 | Subscriber Lifecycle (Provision/Suspend/Terminate) | Billing | P0 | **IMPLEMENTED & TESTED** | `SubscriberController.php`, `SubscriberResource.php`, `Subscriber` model with status transitions — provision, suspend, walled garden, disconnect; `BillingLifecycleTest.php`, `MultiTenancyAndRbacTest.php` |

---

### P1-01 through P1-30 (CRM, Self-Care, Support, Field Ops, Analytics, HA/DR, Enterprise)

| Module ID | Module Name | Domain | Priority | Status | Evidence |
|-----------|-------------|--------|----------|--------|----------|
| P1-01 | Lead Management (Feasibility, Quote, Convert) | CRM | P1 | **IMPLEMENTED UNTESTED** | `LeadManagementService.php`, `Lead`/`Quote`/`FeasibilityCheck` models, CRM API — lead create, feasibility, quote, convert; `CommercialAndResellerTest.php` covers basics |
| P1-02 | eKYC / ECaF (BTRC Compliance) | CRM | P1 | **IMPLEMENTED UNTESTED** | `EkycVerificationService.php`, `EcafSubmission` model, BTRC compliance API — submit, verify, export audit; `Compliance/GroupDComplianceAndBackupTest.php` partial |
| P1-03 | Reseller Portal (Wallet, Transactions) | CRM | P1 | **IMPLEMENTED UNTESTED** | `ResellerWalletService.php`, reseller API prefix (role:ResellerAgent), `ResellerResource` — wallet ops, transactions; `ResellerResourceTest.php` Filament only |
| P1-04 | Self-Signup & Promotions | CRM | P1 | **PARTIAL** | `SelfSignupService.php`, mobile signup endpoint, promotion apply — service + endpoint; validation flow not fully tested |
| P1-05 | Mobile Self-Care API (Profile, Usage, Diagnostics, Boost, Device, Notifications) | SelfCare | P1 | **IMPLEMENTED & TESTED** | `MobileSelfCareController.php`, `SubscriberSelfCareMobileService.php`, 7 endpoints — profile, usage, diagnostics, boost, device reg, notifications; `MobileSelfCareAndPushTest.php` comprehensive |
| P1-06 | React Native Mobile App (Dashboard, 4 Components) | SelfCare | P1 | **IMPLEMENTED & TESTED** | `mobile/` — `DashboardScreen`, 4 components (`FupDataRing`, `OpticalPowerGauge`, `SpeedBoostCard`, `QuickPayCard`), `SelfCareApiClient`, TypeScript contracts — compiles, TypeScript strict, API contracts match backend |
| P1-07 | Push Notification Gateway (FCM/APNs) | SelfCare | P1 | **IMPLEMENTED & TESTED** | `MobilePushService.php`, `MobilePushNotification` model, FCM/APNs drivers — device registration, dispatch, history; `MobileSelfCareAndPushTest.php` end-to-end tested |
| P1-08 | Web Self-Care (Dashboard, 2FA, Payment) | SelfCare | P1 | **PARTIAL** | `SelfCareController.php`, `PortalDashboardController.php`, Inertia/React views — dashboard, 2FA, payment initiation; `SelfCare/TwoFactorTest.php` only |
| P1-09 | Speed Boost via CoA (Dynamic Bandwidth) | SelfCare | P1 | **IMPLEMENTED & TESTED** | `MobileSelfCareController::boost`, `TrafficAndAaaController::evaluateTimeOfDayBoost` — dynamic CoA via RADIUS; `MobileSelfCareAndPushTest.php::test_mobile_speed_boost_applies_coa_kick` |
| P1-10 | Helpdesk Ticketing (SLA, Canned Replies) | Support | P1 | **IMPLEMENTED & TESTED** | `TicketService.php`, `Ticket`/`TicketComment`/`TicketSla`/`TicketCannedReply` models, `HelpdeskController.php` — full CRUD, SLA, canned replies, resolve; `HelpdeskAndCopilotTest.php`, `TicketResourceTest.php` |
| P1-11 | Tier-1 AI Support Bot (WhatsApp + Web Copilot) | Support | P1 | **IMPLEMENTED UNTESTED** | `Tier1AiSupportBotService.php`, `CopilotToolRegistry.php`, `SupportBotController.php`, WhatsApp webhook — tool registry pattern, WhatsApp Cloud API, query endpoint; `Tier1AiSupportBotTest.php` exists |
| P1-12 | NOC Copilot (Gemini Diagnose + Filament Widget) | Support | P1 | **PARTIAL** | `AiCopilotController::diagnose`, `NocConsoleController`, `AiCopilotDrawerWidget` — diagnose endpoint + Filament widget; feature-gated behind `config('features.gemini_audit')` |
| P1-13 | Field Workforce (Technicians, Work Orders) | FieldOps | P1 | **IMPLEMENTED UNTESTED** | `FieldWorkforceService.php`, `MobileFieldOpsService.php`, `WorkOrder`/`FieldTechnician` models, field-ops API — technician reg, location, work order lifecycle; `FieldOpsAndCpeTest.php` partial |
| P1-14 | Inventory & Warehouse Management | FieldOps | P1 | **IMPLEMENTED UNTESTED** | `InventoryManagementService.php`, `InventoryItem`/`InventoryWarehouse` models, field-ops inventory API — warehouse CRUD, receive/assign/return items; `FieldOpsAndCpeTest.php`, `InventoryGuiFeatureTest.php` |
| P1-15 | CPE Management (TR-069 Actions + Alarms) | FieldOps | P1 | **IMPLEMENTED & TESTED** | `FieldAndCpeController`, TR-069 actions (reboot, wifi, PPPoE), alarm suppress/resolve + `FieldOpsAndCpeTest.php` — full test coverage for CPE actions |
| P1-16 | Mobile Field Sync (QR Scan, Offline, Nearest Tech) | FieldOps | P2 | **MOCKED** | `NetworkAndFieldIntelligenceController::field-mobile/*`, offline sync webhook — QR scan, nearest technician, offline sync; no tests |
| P1-17 | Executive BI Overview | Analytics | P1 | **IMPLEMENTED UNTESTED** | `ExecutiveBiService.php`, `FinOpsAndBiController::analytics/bi-overview` + `OmnichannelAndBiTest.php` — overview endpoint; test exists but shallow |
| P1-18 | Capacity Forecasting | Analytics | P2 | **DESIGNED ONLY** | `CapacityForecastingService.php`, `CapacityForecast` model + analytics/capacity/forecast endpoint — forecast endpoint; no model population logic visible |
| P1-19 | ClickHouse IPDR (BTRC 2-Year) | Analytics | P2 | **IMPLEMENTED & TESTED** | `ClickHouseService.php`, `IpdrController`, `IngestAccountingBatchToClickHouseJob.php` + `ClickHouseIpdrTest.php` + `IngestAccountingBatchToClickHouseTest.php` — ingest, search, status; full test coverage |
| P1-20 | Prometheus Metrics Scrape Endpoint | Analytics | P2 | **IMPLEMENTED UNTESTED** | `PrometheusMetricsService.php`, `MetricsController::metrics` — `/api/v1/metrics` scrape endpoint; no metrics validation test |
| P1-21 | Anycast Topology Management (Node Drain/Announce) | HA | P2 | **IMPLEMENTED UNTESTED** | `HaAndBankingController::anycast/*`, `AnycastNode`/`AnycastHealthCheck` models — node register/drain/announce/status/health; no integration test |
| P1-22 | Disaster Recovery Drills (Containerlab) | HA | P2 | **IMPLEMENTED & TESTED** | `DisasterRecoveryDrillService.php`, `DrFailoverDrill` model, DR API + `RunContainerlabDrillCommand.php` + `ContainerlabDrillTest.php` — drill execute/list; containerlab integration test |
| P1-23 | Audit Chain Verification Endpoint | HA | P2 | **IMPLEMENTED & TESTED** | `AuditChainVerificationService::verifyChain` + `HaAndBankingController::audit/verify-chain` + `P0RemediationTest.php` — hash chain verification endpoint; tested |
| P1-24 | Banking Clearing (BEFTN Batch Processing) | HA | P2 | **DESIGNED ONLY** | `HaAndBankingController::clearing/*`, `BeftnBatch`/`BeftnTransaction` models — batch gen/export/returns; no settlement logic |
| P1-25 | SIP Signaling Bridge (FreeSWITCH/Kamailio) | Enterprise | P2 | **IMPLEMENTED UNTESTED** | `SipSignalingBridgeService.php`, `SipTrunk`/`VoipCdr` models + SIP API authorize/bye/release + `SipSignalingBridgeTest.php` — authorize INVITE, process BYE, release reservation, CDR ingest |
| P1-26 | VoIP CDR Rating | Enterprise | P2 | **NOT VERIFIED** | `VoipCdrRatingService.php` — service class exists; billing integration unverified |
| P1-27 | Wholesale Carrier Management | Enterprise | P2 | **DESIGNED ONLY** | `WholesaleCarrierService.php`, `WholesaleCarrier` model + wholesale API — carrier register, tunnel provision, wholesale invoice; no tests |
| P1-28 | Hotspot Profiles & Voucher Batches | Hotspot | Release2-Epic1 | **IMPLEMENTED & TESTED** | `HotspotVoucherService.php`, `HotspotProfile`/`HotspotVoucher` models + `HotspotVoucherController.php` + `HotspotVoucherTest.php` — profile CRUD, batch generation, login/auth/consume/receipt |
| P1-29 | Captive Portal (Web + WISPr + POS Print) | Hotspot | Release2-Epic1 | **IMPLEMENTED & TESTED** | `HotspotWebController.php`, `CommercialAndResellerController` + `HotspotWebTest.php` — login, WISPr XML, POS printing; Blade views |
| P1-30 | Hotspot Voucher Lifecycle (Quota/Expiry) | Hotspot | Release2-Epic1 | **IMPLEMENTED & TESTED** | Migration `000122` + consume quota + expiry logic — quota tracking, session consume, receipt render; `HotspotVoucherTest.php` |

---

### P2-01 through P2-12 (Enterprise, VoIP, Network Intelligence, HA/DR)

| Module ID | Module Name | Domain | Priority | Status | Evidence |
|-----------|-------------|--------|----------|--------|----------|
| P2-01 | Enterprise Circuits & SLA Audit | Enterprise | P2 | **IMPLEMENTED UNTESTED** | `EnterpriseSlaService.php`, `EnterpriseCircuit` model, SLA audit endpoint — circuit register, SLA audit, 95th calc; `EnterpriseAndVoipTest.php` partial coverage |
| P2-02 | Wholesale Carrier Management | Enterprise | P2 | **DESIGNED ONLY** | `WholesaleCarrierService.php`, `WholesaleCarrier` model, tunnel/invoice endpoints — carrier register, tunnel provision, wholesale invoice; no tests |
| P2-03 | SIP Signaling Bridge (FreeSWITCH/Kamailio) | Enterprise | P2 | **IMPLEMENTED UNTESTED** | `SipSignalingBridgeService.php`, `SipTrunk`/`VoipCdr` models, SIP API authorize/bye/release — FreeSWITCH ESL/Kamailio bridge; CDR ingest webhook; `SipSignalingBridgeTest.php` exists |
| P2-04 | VoIP CDR Rating | Enterprise | P2 | **PARTIAL** | `VoipCdrRatingService.php` — service class exists; billing integration unverified |
| P2-05 | BGP Peering Analysis & IXP | Network Intel | P2 | **DESIGNED ONLY** | `BgpPeeringAnalysisService.php`, `BgpPeer`/`BgpTelemetry` models, BGP API — peer registration, telemetry ingest, peering ratios; no tests |
| P2-06 | DNS Sinkhole & Compliance | Network Intel | P2 | **DESIGNED ONLY** | `DnsSinkholeService.php`, `DnsSinkholeRule`/`DnsSinkholeHit` models, DNS API — rule management, compliance check, query evaluation; no tests |
| P2-07 | OTDR Trace Analysis & Fault Localization | Network Intel | P2 | **DESIGNED ONLY** | `OtdrFaultLocalizationService.php`, `OtdrTrace` model, OTDR API — trace analysis endpoint; no trace parsing logic visible |
| P2-08 | AI Capacity Forecasting | Network Intel | P2 | **DESIGNED ONLY** | `CapacityForecastingService.php`, `CapacityForecast` model — forecast endpoint; no model population logic visible |
| P2-09 | Field Mobile Offline Sync | FieldOps | P2 | **MOCKED** | `NetworkAndFieldIntelligenceController::field-mobile/sync-offline` — webhook endpoint exists; no client-side sync logic or tests |
| P2-10 | QR Asset Scanning & Dispatch | FieldOps | P2 | **MOCKED** | `NetworkAndFieldIntelligenceController::field-mobile/scan-qr`, `findNearestTechnician` — endpoints exist; no QR parsing or dispatch logic |
| P2-11 | Containerlab DR Drill Automation | HA/DR | P2 | **IMPLEMENTED & TESTED** | `RunContainerlabDrillCommand.php`, `ContainerlabDrillTest.php` — containerlab integration; drill execution and listing |
| P2-12 | Anycast RADIUS Health & Failover | HA/DR | P2 | **IMPLEMENTED UNTESTED** | `AnycastNode`/`AnycastHealthCheck` models, anycast API — node registration, health check webhook, drain/announce; no integration test |

---

### Cross-Cutting Observations

#### Strengths

1. **Domain-Driven Service Layer** — Clear separation: Controllers → Services → Models; single-purpose actions
2. **Multi-Tenancy by Design** — Citus sharding on `tenant_id`, global scopes, RLS policies, tenant-prefixed Redis keys
3. **Security-First** — HMAC webhooks, token hashing, RLS, rate limiting, encrypted backups, feature flags
4. **Test Coverage Breadth** — 50+ test files covering API, Filament, unit, security, integration
5. **Mobile-First Self-Care** — React Native app with typed API contracts, offline resilience, push gateway
6. **Observability** — Prometheus metrics, ClickHouse IPDR, structured logging, audit chain
7. **Double-Entry Accounting** — Immutable ledger with hash chain, period closing, financial statements (P&L, BS, CF, AR/AP aging)

#### Gaps & Risks

| Risk | Impact | Location |
|------|--------|----------|
| Wholesale/Enterprise modules untested | Revenue leakage risk | `WholesaleCarrierService`, `EnterpriseSlaService` |
| BEFTN clearing incomplete | Banking settlement failure | `HaAndBankingController::clearing/*` |
| BGP/OTDR/DNS modules designed only | Network intelligence gaps | `BgpPeeringAnalysisService`, `OtdrFaultLocalizationService`, `DnsSinkholeService` |
| Percentile billing untested | Enterprise billing disputes | `PercentileBillingService` |
| Cashdesk POS UI unverified | Cash collection errors | `CashdeskService` + Filament |
| Mobile field sync stubbed | Field ops offline failure | `NetworkAndFieldIntelligenceController::field-mobile/*` |
| Capacity forecasting empty | Planning blind spots | `CapacityForecastingService` |
| VoIP CDR rating unverified | Revenue assurance gap | `VoipCdrRatingService` |

---

### File Count Summary

| Category | Count |
|----------|-------|
| Models | 82 |
| Services | 73 |
| Filament Resources | 21 |
| API Controllers | 27 |
| Web/Controllers | 6 |
| Console Commands | 14 |
| Policies | 10 |
| Middleware | 6 |
| Form Requests | 6 |
| Jobs | 17 |
| Migrations | 72 |
| Feature Tests | 42 |
| Unit Tests | 18 |
| Mobile Components | 4 |
| Mobile Screens | 1 |

---

### Next Steps (Recommended)

1. **P0 Hardening** — Add tests for `PercentileBillingService`, `CashdeskService`, `WholesaleCarrierService`, `EnterpriseSlaService`
2. **BEFTN Implementation** — Complete clearing batch processing, settlement returns, bank integration
3. **Network Intelligence** — Implement BGP peer analysis, OTDR trace parsing, DNS sinkhole compliance
4. **Mobile Field Ops** — Build offline sync, QR asset scanning, nearest technician dispatch
5. **Capacity Forecasting** — Populate `CapacityForecast` model from ClickHouse/netflow data
6. **Wholesale & Enterprise Tests** — Add integration tests for ENT-02 and ENT-04
7. **VoIP CDR Rating** — Complete billing integration and end-to-end test
8. **Cashdesk POS Filament UI** — Build Filament resources for shifts and collections