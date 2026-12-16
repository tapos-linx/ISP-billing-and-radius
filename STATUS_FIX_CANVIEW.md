# Fix: canView() → canViewAny() in IpamDashboard Resource

## Problem
The `IpamDashboard/Index.php` resource was using the old Filament v2 `canView(): bool` signature (no parameters), while all other resources in the project use the Filament v3 `canViewAny(): bool` signature.

## Fix Applied
**File:** `backend/app/Filament/Resources/IpamDashboard/Index.php`, line 22

**Before:**
```php
public static function canView(): bool
{
    return true;
}
```

**After:**
```php
public static function canViewAny(): bool
{
    return true;
}
```

## Verification
- All 22+ other Filament Resources in the project use `canViewAny(): bool`
- The fix aligns `IpamDashboard` with the established codebase pattern
- This was the specific FatalError requested on line 22