# SaasSubscriptionController PHPStan Fixes

## Errors to Fix (12 total):

1. **Line 78**: map() callback unresolvable type - add SaasPlan type hint
2. **Lines 122-124**: toISOString() on string - use instanceof Carbon check
3. **Line 145 (part 1)**: $tenantId int given, expects string - change (int) to (string)
4. **Line 145 (part 2)**: $data array shape mismatch - explicitly construct array
5. **Line 157**: toISOString() on string - use instanceof Carbon check
6. **Line 170**: $tenantId int given, expects string - change (int) to (string)
7. **Line 190**: $tenantId int given, expects string - change (int) to (string)
8. **Line 205**: toISOString() on string - use instanceof Carbon check
9. **Line 223**: $tenantId int given, expects string - change (int) to (string)

## Fix Plan:

### Fix 1: Line 78 - map() callback type hint
- Change `fn ($p) =>` to `fn (SaasPlan $p) =>`

### Fix 2: Lines 122-124 - toISOString() calls
- Replace `$subscription->current_period_start?->toISOString()` with `$subscription->current_period_start instanceof \Carbon\Carbon ? $subscription->current_period_start->toISOString() : null`
- Same pattern for current_period_end and created_at

### Fix 3: Line 145 - $tenantId type cast
- Change `(int) ($this->tenantContext->getTenantId() ?? 1)` to `(string) ($this->tenantContext->getTenantId() ?? 1)`

### Fix 4: Line 145 - $data array shape
- Replace `array_merge($data, ['subscription_id' => $subscriptionId])` with explicit array construction matching the expected shape

### Fix 5: Line 157 - toISOString() on recorded_at
- Replace `$record->recorded_at?->toISOString()` with `$record->recorded_at instanceof \Carbon\Carbon ? $record->recorded_at->toISOString() : null`

### Fix 6: Line 170 - $tenantId in generateInvoice
- Same Fix 3: change (int) to (string)

### Fix 7: Line 190 - $tenantId in cancelSubscription
- Same Fix 3: change (int) to (string)

### Fix 8: Line 205 - toISOString() on cancelled_at
- Replace `$subscription->cancelled_at?->toISOString()` with `$subscription->cancelled_at instanceof \Carbon\Carbon ? $subscription->cancelled_at->toISOString() : null`

### Fix 9: Line 223 - $tenantId in getUsageReport
- Same Fix 3: change (int) to (string)