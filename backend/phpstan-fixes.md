PHPStan Level 8 Fix Plan
=========================

This document tracks all PHPStan Level 8 errors found and their fixes.

=== 1. BdcomGponDriver::readOpticalDiagnostics ()===
File: app/Services/Olt/Drivers/BdcomGponDriver.php
Errors: 
  - rx_power_dbm (float) does not accept type float|null
  - tx_power_dbm (float) does not accept type float|null  
  - distance_m (int) does not accept type int|null
  - status has union type 'blocked_live_access'|'normal' instead of string

Fix: Initialize variables with proper default types and ensure return values are never null.
- Initialize $rxPower, $txPower, $distance with default non-null values
- Ensure status always has a string value (not union)

=== 2. CdataGponDriver::provisionOnu ()===
File: app/Services/Olt/Drivers/CdataGponDriver.php
Error: Offset 'pon_port' (string) does not accept type int

Fix: Cast $onu->pon_port to string: (string) $onu->pon_port

=== 3. HuaweiGponDriver::provisionOnu ()===
File: app/Services/Olt/Drivers/HuaweiGponDriver.php
Error: Offset 'pon_port' (string) does not accept type int

Fix: Cast $onu->pon_port to string: (string) $onu->pon_port

=== 4. VsolGponDriver::provisionOnu ()===
File: app/Services/Olt/Drivers/VsolGponDriver.php
Error: Offset 'pon_port' (string) does not accept type int

Fix: Cast $onu->pon_port to string: (string) $onu->pon_port

=== 5. ZteGponDriver::provisionOnu ()===
File: app/Services/Olt/Drivers/ZteGponDriver.php
Error: Offset 'pon_port' (string) does not accept type int

Fix: Cast $onu->pon_port to string: (string) $onu->pon_port

=== 6. OltManagerService::getDriver ()===
File: app/Services/Olt/OltManagerService.php
Error: Parameter #1 $vendor expects string, string|null given

Fix: Update method signature to accept ?string and handle null case

=== 7. DirectDebitClearingService::generateBatch ()===
File: app/Services/Payment/DirectDebitClearingService.php
Errors:
  - Should return BeftnBatch but returns BeftnBatch|null
  - Parameter $tenantId expects int, int|null given (in recordJournalEntry calls)
  - Cannot access property $status on BeftnBatch|null

Fix: 
  - Ensure generateBatch always returns BeftnBatch (not null)
  - Cast $batch->tenant_id to int when calling recordJournalEntry
  - Ensure $batch is not null before accessing properties

=== 8. SubscriberUsageService::getMonthlySummary ()===
File: app/Services/SelfCare/SubscriberUsageService.php
Errors:
  - Strict comparison using === between Carbon\Carbon|null and false will always evaluate to false
  - Cannot call method startOfMonth() on Carbon\Carbon|null

Fix: 
  - Replace $period === false with proper null/false check
  - Ensure $period is never null before calling startOfMonth()

=== 9. CopilotToolRegistry property accesses ()===
File: app/Services/Support/CopilotToolRegistry.php
Errors:
  - Access to undefined property object::$username (line 77)
  - Access to undefined property object::$expires_at (line 86)
  - Access to undefined property object::$last_seen_at (line 119)

Fix: Use data_get() helper for safe property access

=== 10. Tier1AiSupportBotService::handleQuery ()===
File: app/Services/Support/Tier1AiSupportBotService.php
Errors:
  - Method should return array{intent, reply, diagnostics?, action_taken?, quick_replies?, payment_url?} but returns array
  - Access to undefined property object::$framedipaddress

Fix:
  - Add all missing keys (diagnostics, action_taken, payment_url) to all return statements
  - Use (string) ($activeSession->framedipaddress ?? null) for framedipaddress access

=== 11. WholesaleCarrierService::generateWholesaleInvoice ()===
File: app/Services/Wholesale/WholesaleCarrierService.php
Error: Parameter $tenantId expects int, int|null given

Fix: Cast $carrier->tenant_id to int when calling recordJournalEntry

=== 12. DirectDebitClearingService::processSettlementReturn ()===
File: app/Services/Payment/DirectDebitClearingService.php
Errors:
  - Parameter $tenantId expects int, int|null given
  - Cannot access property $status on BeftnBatch|null

Fix: Cast $batch->tenant_id to int; ensure $batch is non-null