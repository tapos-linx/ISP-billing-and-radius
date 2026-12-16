# P1 Capabilities Implementation TODO

## Phase 1: Multi-field Customer Search - ALREADY IMPLEMENTED ✅
- CustomerSearchScope, SubscriberSearchRequest, SubscriberSearchController, routes

## Phase 2: SMS/WhatsApp/Email Delivery with Retry & Reconciliation
- [x] Create config/sms.php configuration — EXISTS
- [x] Create SmsDeliveryService — EXISTS
- [ ] Create SmsReconciliationService
- [x] Create WhatsApp driver (already exists in Notifications/Drivers) — EXISTS
- [x] Create Email driver (already exists in Notifications/Drivers) — EXISTS
- [x] Create NotificationDispatcher integration — EXISTS
- [x] Create SendTransactionalNotificationJob — EXISTS
- [ ] Create migration for notification_templates and notification_logs tables

## Phase 3: Notification Templates & Preferences
- [ ] Create TemplateManager service
- [x] Create NotificationPreference model — EXISTS
- [x] Create NotificationTemplate model — EXISTS
- [x] Create NotificationController — EXISTS
- [x] Create NotificationTemplateRequest and NotificationPreferenceRequest — EXISTS
- [x] Create routes for notification management — EXISTS

## Phase 4: Network Sync History & Retry
- [ ] Create NetworkSyncService
- [ ] Create NetworkSyncEvent model
- [ ] Create NetworkSyncController
- [ ] Create NetworkSyncRequest
- [ ] Create migration for network_sync_events table

## Phase 5: Bulk Subscriber Import/Export with Duplicate Detection
- [ ] Create ImportService
- [ ] Create ImportBatch model
- [ ] Create ImportSubscriberJob
- [ ] Create ImportController
- [ ] Create ImportSubscribersRequest
- [ ] Create migration for import_batches table

## Phase 6: Reseller Profitability & Commission Reports
- [ ] Create ProfitabilityService
- [ ] Create ResellerReportRequest
- [ ] Add profitability endpoints to routes (ResellerController exists)

## Phase 7: White-label Branding
- [x] Create config/branding.php — EXISTS
- [ ] Create Branding model
- [ ] Create BrandingController
- [ ] Create BrandingRequest
- [ ] Create migration for branding table

## Phase 8: Advanced RBAC
- [ ] Create PolicyRegistry
- [ ] Enhance RbacService
- [ ] Create PermissionRequest
- [ ] Update policies

## Phase 9: Multi-region Visibility
- [ ] Create RegionScope
- [x] Add region_id to Tenant model — EXISTS
- [ ] Create RegionController
- [ ] Add region-aware routes