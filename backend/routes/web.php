<?php

declare(strict_types=1);

use App\Http\Controllers\AuditTrackerController;
use App\Http\Controllers\HotspotWebController;
use App\Http\Controllers\NocConsoleController;
use App\Http\Controllers\Portal\PortalDashboardController;
use App\Http\Controllers\SelfCareController;
use Illuminate\Support\Facades\Route;

/**
 * Public web routes (captive portal, hotspot landing, public home).
 */
Route::get('/', [SelfCareController::class, 'index'])->name('home');

/**
 * Authenticated self-care / 2FA / audit / NOC web routes.
 * P1-02: these are protected by the web `auth` middleware so unauthenticated
 * access is denied (redirect to login / 401) instead of being reachable anonymously.
 */
Route::middleware(['auth'])->group(function (): void {
    Route::get('/self-care', [SelfCareController::class, 'index'])->name('self-care.index');
    Route::get('/portal/dashboard', function () {
        return redirect()->route('self-care.index');
    })->name('portal.dashboard');
    Route::post('/self-care/pay/{gateway}', [SelfCareController::class, 'initiatePayment'])->name('self-care.pay');
    Route::post('/two-factor-challenge', [SelfCareController::class, 'twoFactorChallenge'])->name('two-factor.challenge');
    Route::post('/self-care/2fa/toggle', [SelfCareController::class, 'toggleTwoFactor'])->name('self-care.2fa.toggle');

    // Gemini Audit Tracker & Progress Intelligence Console
    // Gated behind config('features.gemini_audit') — default OFF for production safety
    if (config('features.gemini_audit')) {
        Route::get('/gemini/audit', [AuditTrackerController::class, 'index'])->name('gemini.audit');
        Route::get('/audit/progress', [AuditTrackerController::class, 'index'])->name('audit.progress');
    }

    // P0-1: NOC Command Console
    Route::get('/noc/dashboard', [NocConsoleController::class, 'dashboard'])->name('noc.dashboard');
    Route::get('/noc/carrier', [NocConsoleController::class, 'carrierOperations'])->name('noc.carrier');
    Route::get('/noc/resources/{resource}', [NocConsoleController::class, 'resources'])->name('noc.resources');
});

/**
 * Release 2.1: Wi-Fi Hotspot Captive Portal & Reseller POS Printing (public).
 */
Route::get('/hotspot/login', [HotspotWebController::class, 'login'])->name('hotspot.login');
Route::get('/hotspot/print/{batchId}', [HotspotWebController::class, 'printBatch'])->name('hotspot.print');
Route::get('/hotspot/print-voucher/{code}', [HotspotWebController::class, 'printVoucher'])->name('hotspot.print.voucher');
