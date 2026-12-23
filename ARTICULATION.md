# Articulation: Fixed PHPStan Level 8 errors in ProfitabilityService.php

## What was done

Fixed two PHPStan Level 8 unresolvable type errors at `backend/app/Services/Reseller/ProfitabilityService.php:120` by adding an explicit type hint to the `Collection::map()` closure parameter.

## The fix

**Before:**
```php
return $rows->map(function ($row) use ($commissionRate): array {
```

**After:**
```php
return $rows->map(function (ResellerTransaction $row) use ($commissionRate): array {
```

## Why this works

The `$rows` collection originates from `$query->get()` where the query is built on `ResellerTransaction::`. Adding `ResellerTransaction $row` as the closure parameter type tells PHPStan the exact type of each item, which:

1. Resolves the "Parameter #1 $callback contains unresolvable type" error
2. Allows PHPStan to properly infer the return type from the `array` literal, fixing the "Return type of call to ::map() contains unresolvable type" error

No other files were modified. The change is minimal and targeted.

## Verification

The edit was verified by reading the file post-modification to confirm the type hint is correctly applied at line 120.