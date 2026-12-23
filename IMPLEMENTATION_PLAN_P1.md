# P1 Capabilities Implementation Plan

## Overview
Implementing P1 Capabilities for the ISP Billing & RADIUS platform, covering SMS/WhatsApp/Email delivery, retry & reconciliation, notification templates/preferences, network sync history & retry, multi-field customer search, bulk subscriber import/migration/duplicate detection/background export, reseller profitability & commission reports, self-service, white-label branding, advanced RBAC, and multi-region visibility.

## Implementation Phases

### Phase 1: Multi-field Customer Search
**Files to create/modify:**
- `backend/app/Models/Scopes/CustomerSearchScope.php` - New search scope
- `backend/app/Http/Requests/Api/V1/SubscriberSearchRequest.php` - New form request
- `backend/app/Http/Controllers/Api/V1/SubscriberSearchController.php` - New controller
- `backend/routes/api.php` - Add search routes

**Features:**
- Search by IP address (framedipaddress,NAS IP)
- Search by MAC address
- Search by ONU serial number
- Search by OLT ID
- Search by geo location (zone, subzone, branch)
- Paginated results with tenant scoping

### Phase 2: SMS/WhatsApp/Email Delivery with Retry & Reconciliation
**Files to create/modify:**
- `backend/app/Services/Sms/SmsDeliveryService.php` - New delivery service
- `backend/app/Services/Sms/SmsReconciliationService.php` - New reconciliation service
- `backend/app/Models/SmsDelivery.php` - New delivery model
- `backend/app/Http/Requests/Api/V1/SmsSendRequest.php` - New form request
- Update `backend/app/Services/Sms/SmsService.php`

**Features:**
- Send SMS via multiple gateways (HTTP, Twilio, local)
- Track delivery status (queued, sent, delivered, failed)
- Automatic retry with exponential backoff
- Delivery reconciliation with carrier reports
- WhatsApp message sending
- Email notification sending

### Phase 3: Notification Templates & Preferences
**Files to create/modify:**
- `backend/app/Services/Notification/TemplateManager.php` - New template manager
- `backend/app/Models/NotificationPreference.php` - New preference model
- `backend/app/Http/Requests/Api/V1/NotificationTemplateRequest.php` - New form request
- `backend/app/Http/Controllers/Api/V1/NotificationController.php` - New controller
- Update `backend/app/Services/Notification/OmnichannelAlertService.php`

**Features:**
- Named notification templates (JSON with placeholders)
- User notification preferences (per-channel enable/disable)
- Template rendering with variable substitution
- Per-subscriber preference storage
- Channel priority ordering

### Phase 4: Network Sync History & Retry
**Files to create/modify:**
- `backend/app/Services/Network/NetworkSyncService.php` - New sync service
- `backend/app/Models/NetworkSyncEvent.php` - New sync event model
- `backend/app/Http/Requests/Api/V1/NetworkSyncRequest.php` - New form request
- `backend/app/Http/Controllers/Api/V1/NetworkSyncController.php` - New controller

**Features:**
- Log network synchronization events (OLT, ONU, CPE)
- Track sync status (pending, syncing, completed, failed)
- Automatic retry with configurable backoff
- Sync history viewer
- Conflict detection and resolution

### Phase 5: Bulk Subscriber Import/Export with Duplicate Detection
**Files to create/modify:**
- `backend/app/Services/Subscriber/ImportService.php` - New import service
- `backend/app/Models/ImportBatch.php` - New import batch model
- `backend/app/Jobs/ImportSubscriberJob.php` - New queued job
- `backend/app/Http/Requests/Api/V1/ImportSubscribersRequest.php` - New form request
- `backend/app/Http/Controllers/Api/V1/ImportController.php` - New controller
- Update `backend/routes/api.php`

**Features:**
- CSV/Excel bulk import
- Duplicate detection (by username, MAC, ONU serial)
- Background job processing with progress tracking
- Migration mode for existing subscribers
- Import validation and reporting

### Phase 6: Reseller Profitability & Commission Reports
**Files to create/modify:**
- `backend/app/Services/Reseller/ProfitabilityService.php` - New profitability service
- `backend/app/Http/Requests/Api/V1/ResellerReportRequest.php` - New form request
- `backend/app/Http/Controllers/Api/V1/ResellerController.php` - Enhance existing
- Update `backend/app/Services/Reseller/ResellerWalletService.php`

**Features:**
- Reseller profitability analytics
- Commission rate tracking
- Transaction-based commission calculation
- Monthly/quarterly/annual reports
- Payout history and status
- Revenue share reporting

### Phase 7: White-label Branding
**Files to create/modify:**
- `backend/config/branding.php` - New branding config
- `backend/app/Models/Branding.php` - New branding model
- `backend/app/Http/Requests/Api/V1/BrandingRequest.php` - New form request
- `backend/app/Http/Controllers/Api/V1/BrandingController.php` - New controller
- Update frontend resources with branding variables

**Features:**
- Company name and logo configuration
- Color scheme (primary, secondary, accent)
- Custom domain configuration
- Branding applied to API responses, emails, SMS signatures
- Per-tenant branding override capability

### Phase 8: Advanced RBAC
**Files to create/modify:**
- `backend/app/Policies/PolicyRegistry.php` - New policy registry
- `backend/app/Services/Rbac/RbacService.php` - Enhance existing
- `backend/app/Http/Requests/Api/V1/PermissionRequest.php` - New form request
- Update existing policies and permissions

**Features:**
- Granular permission system
- Role hierarchies
- Permission inheritance
- Dynamic permission granting
- Audit trail for permission changes

### Phase 9: Multi-region Visibility
**Files to create/modify:**
- `backend/app/Models/Scopes/RegionScope.php` - New region scope
- `backend/app/Models/Tenant.php` - Add region_id field
- `backend/routes/api.php` - Add region-aware routes
- `backend/app/Http/Controllers/Api/V1/RegionController.php` - New controller

**Features:**
- Region scoping per tenant
- Multi-region reporting
- Cross-region subscriber visibility (SuperAdmin only)
- Region-based quota allocation
- Geo-distributed operations support

## Security Review Compliance
All implementations must pass the security-review skill checklist:
- No hardcoded secrets
- All inputs validated with schemas
- Parameterized database queries
- XSS prevention on user content
- CSRF protection on state-changing operations
- Rate limiting on all endpoints
- Secure token handling (httpOnly cookies)
- No sensitive data in logs
- Error messages generic for users
- Dependencies up to date

## Laravel Patterns Compliance
- Controllers thin, services orchestrated
- Form requests for validation
- Resources for API responses
- Queue jobs for background work
- Cache read-heavy operations
- Configuration in config/*.php
- Environment variables for secrets
- Model casts for type safety
- Global scopes for tenant/region filtering