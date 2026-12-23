# IpamController.php PHPStan Level 8 Errors - Fixed

## Changes Made

### 1. Fixed import for `ipam_check_conflict` (line 7)
- **Before**: `use function App\Helpers\ipam_check_conflict;`
- **After**: `use function ipam_check_conflict;`
- **Reason**: The function `ipam_check_conflict` is defined at the global namespace level in `app/Helpers/IpamHelper.php`, which is auto-loaded by Laravel as a global helper via the `"files"` section in `composer.json`. The original import incorrectly placed it under the `App\Helpers` namespace.

### 2. Fixed nullable User handling in `release` method (lines 173-178)
- **Before**: Used `$user?->subscriber_id` and `$user?->tenant_id` with the null-safe operator. The `if ($user && ...)` check short-circuited without returning when `$user` was null, leading to null values being passed to `releaseIpAssignment`.
- **After**: Added explicit `if (! $user)` guard clause returning HTTP 401 Unauthenticated response. Replaced null-safe operators (`?->`) with regular `->` operators since `$user` is now guaranteed non-null after the guard clause.

### 3. `ipam_check_conflict` call at line 208
- Now resolves correctly because the import on line 7 was fixed. The function call `ipam_check_conflict($ip, $user->tenant_id ?? null)` uses the globally-loaded helper function.

## Verification
- PHP syntax check: Passed (`php -l`)
- All changes confined to `IpamController.php` only
- No other files were modified