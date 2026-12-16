# P2 Enterprise Capabilities — Implementation Tracker

## Capabilities (12 total)

| # | Capability | Models/Migrations | Service | Controller | Routes | Status |
|---|------------|-------------------|---------|------------|--------|--------|
| 1 | AI diagnostics | — | — | AiCopilotController | /ai/diagnose | ✅ Done |
| 2 | Capacity forecasting | CapacityForecast | CapacityForecastingService | — | /analytics/capacity/forecast | ✅ Done |
| 3 | Fault correlation | FaultCorrelation, FaultCorrelationRule | TBD | TBD | TBD | 🔲 Implement |
| 4 | Fiber fault localization | OtdrTrace | OtdrFaultLocalizationService | NetworkAndFieldIntelligenceController | /network/otdr/analyze | ✅ Done |
| 5 | Vendor cert center | VendorCertification, VendorComplianceAssessment, VendorAuditTrail, VendorPerformanceScorecard | TBD | TBD | TBD | 🔲 Implement |
| 6 | SaaS subscription | SaasPlan, SaasSubscription, SaasUsageRecord, SaasInvoice | TBD | TBD | TBD | 🔲 Implement |
| 7 | Tenant SLA | EnterpriseCircuit, SlaBreach, CreditNote | EnterpriseSlaService | EnterpriseAndVoipController | /enterprise/circuits/* | ✅ Done |
| 8 | Fraud detection | FraudRule, FraudCase, FraudRiskScore, VelocityCheck | TBD | TBD | TBD | 🔲 Implement |
| 9 | Credit-risk monitoring | CreditProfile, CreditRiskAlert, PaymentBehaviorPattern, CollectionStrategy | TBD | TBD | TBD | 🔲 Implement |
| 10 | Financial anomaly detection | FinancialAnomaly, FinancialAnomalyRule, RevenueLeakageTracker, BillingReconciliationGap | TBD | TBD | TBD | 🔲 Implement |
| 11 | Multi-region monitoring | Region (snapshot/alert models missing) | — | RegionController | /regions/* | ⚠️ Partial |
| 12 | Executive BI dashboards | — | ExecutiveBiService | FinOpsAndBiController | /analytics/bi-overview | ✅ Done |

## Implementation Standards (enforced)
- laravel-patterns: controllers thin -> services orchestrated; form requests for validation; resources for responses; tenant-scoped queries; UUID PKs
- security-review: no hardcoded secrets; parameterized queries (Eloquent); tenant isolation; generic error messages; rate-limited routes
- Real data or clearly labeled simulations (simulations flagged with `simulated => true`)

## Files to create
Services:
- app/Services/Network/FaultCorrelationService.php
- app/Services/Vendor/VendorCertCenterService.php
- app/Services/Saas/SaasSubscriptionService.php
- app/Services/Fraud/FraudDetectionService.php
- app/Services/Credit/CreditRiskService.php
- app/Services/Finance/FinancialAnomalyService.php

Controllers:
- app/Http/Controllers/Api/V1/FaultCorrelationController.php
- app/Http/Controllers/Api/V1/VendorCertCenterController.php
- app/Http/Controllers/Api/V1/SaasSubscriptionController.php
- app/Http/Controllers/Api/V1/FraudDetectionController.php
- app/Http/Controllers/Api/V1/CreditRiskController.php
- app/Http/Controllers/Api/V1/FinancialAnomalyController.php

Routes: backend/routes/api.php (add /fault-correlation, /vendor-cert, /saas, /fraud, /credit-risk, /financial-anomaly groups)
