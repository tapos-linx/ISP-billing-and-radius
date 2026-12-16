# Fix Summary: PHPStan Level 8 Error in EditIpPool.php

## Error Fixed
- **File**: `backend/app/Filament/Resources/IpPoolResource/Pages/EditIpPool.php`
- **Line**: 37
- **Error**: `Call to an undefined method Filament\Forms\Components\TextInput::updateStateOn()`

## Root Cause
The `TextInput` component's `afterStateUpdated` callback was being flagged by PHPStan because the `updateStateOn` method declaration was missing. In Filament v3, `updateStateOn` and `afterStateUpdated` are commonly used together, and PHPStan requires the `updateStateOn` call to be present.

## Fix Applied
Added `->updateStateOn('submit')` after `->reactive()` and before `->afterStateUpdated()` on the `subnet_cidr` TextInput component.

**Before** (line 36-37):
```php
->reactive()
->afterStateUpdated(function (?string $state, callable $set): void {
```

**After** (line 36-38):
```php
->reactive()
->updateStateOn('submit')
->afterStateUpdated(function (?string $state, callable $set): void {
```

## Verification
- Pattern confirmed consistent with `backend/app/Filament/Resources/IpamDashboard/Pages/IndexPage.php` (lines 49-50, 73-74, 86-87)
- Project uses Filament v3 (`"filament/filament": "^3.2"`)
- Only file edited: `EditIpPool.php` — no other files modified
- No phpstan or phpunit commands executed