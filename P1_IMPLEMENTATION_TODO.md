# P1 Capabilities Implementation TODO

## Phase 1: Multi-field Customer Search - ALREADY IMPLEMENTED ✅
- CustomerSearchScope, SubscriberSearchRequest, SubscriberSearchController, routes

## Phase 2: SMS/WhatsApp/Email Delivery with Retry & Reconciliation
- [ ] Create config/sms.php configuration
- [ ] Create SmsDeliveryService (enhanced from SmsService)
- [ ] Create SmsReconciliationService
- [ ] Create WhatsApp driver (already exists in Notifications/Drivers)
- [ ] Create Email driver (already exists in Notifications/Drivers)
- [ ] Create NotificationDispatcher integration
- [ ] Create SendTransactionalNotificationJob
- [ ] Create migration for notification_templates and notification_logs tables

## Phase 3: Notification Templates & Preferences
- [ ] Create TemplateManager service
- [ ] Create NotificationPreference model
- [ ] Create NotificationTemplate model
- [ ] Create NotificationController
- [ ] Create NotificationTemplateRequest and NotificationPreferenceRequest
- [ ] Create routes for notification management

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
- [ ] Create ResellerController (extend existing)
- [ ] Create ResellerReportRequest
- [ ] Add profitability endpoints to routes

## Phase 7: White-label Branding
- [ ] Create config/branding.php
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
- [ ] Add region_id to Tenant model
- [ ] Create RegionController
- [ ] Add region-aware routes