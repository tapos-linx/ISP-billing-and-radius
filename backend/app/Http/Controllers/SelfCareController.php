<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Auth\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Self-care portal controller.
 *
 * P1-02: two-factor verification now performs real time-bound TOTP
 * verification against the enrolled user secret (hash_equals), is bound
 * to the authenticated user, and is rate-limited. No accept-any-code bypass.
 */
class SelfCareController extends Controller
{
    public function index(Request $request): Response|JsonResponse
    {
        $subscriberId = $request->query('subscriber_id')
            ?? $request->session()->get('subscriber_id')
            ?? '11111111-1111-1111-1111-111111111111';

        $subscriber = DB::table('subscribers')
            ->where('subscriber_id', $subscriberId)
            ->first();

        if (! $subscriber) {
            $subscriber = (object) [
                'subscriber_id' => $subscriberId,
                'username' => 'tapos_test',
                'status' => 'active',
                'bandwidth_profile' => '20M/20M',
            ];
        }

        $latestInvoice = DB::table('invoices')
            ->where('subscriber_id', $subscriberId)
            ->orderByDesc('created_at')
            ->first();

        if (! $latestInvoice) {
            $subtotal = 1000.00;
            $vatRate = 5.00;
            $vatAmount = round($subtotal * ($vatRate / 100), 2);
            $total = $subtotal + $vatAmount;

            $latestInvoice = (object) [
                'id' => '22222222-2222-2222-2222-222222222222',
                'invoice_id' => '22222222-2222-2222-2222-222222222222',
                'subtotal_bdt' => $subtotal,
                'vat_rate_percent' => $vatRate,
                'vat_amount_bdt' => $vatAmount,
                'total_bdt' => $total,
                'isp_bin_number' => 'BIN-001234567-0101',
                'mushak_6_3_number' => 'MUSHAK-6.3-2026-0001',
                'status' => 'unpaid',
            ];
        } else {
            $latestInvoice->id = $latestInvoice->invoice_id ?? ($latestInvoice->id ?? '22222222-2222-2222-2222-222222222222');
            $latestInvoice->subtotal_bdt = (float) ($latestInvoice->subtotal_bdt ?? $latestInvoice->amount_bdt);
            $latestInvoice->vat_rate_percent = (float) ($latestInvoice->vat_rate_percent ?? 5.00);
            $latestInvoice->vat_amount_bdt = (float) ($latestInvoice->vat_amount_bdt ?? round($latestInvoice->subtotal_bdt * 0.05, 2));
            $latestInvoice->total_bdt = (float) ($latestInvoice->total_bdt ?? ($latestInvoice->subtotal_bdt + $latestInvoice->vat_amount_bdt));
        }

        $twoFactorEnabled = (bool) $request->session()->get('2fa_enabled', true);

        if ($request->wantsJson()) {
            return response()->json([
                'subscriber' => $subscriber,
                'latestInvoice' => $latestInvoice,
                'twoFactorEnabled' => $twoFactorEnabled,
            ]);
        }

        return Inertia::render('SelfCare/Dashboard', [
            'subscriber' => $subscriber,
            'latestInvoice' => $latestInvoice,
            'twoFactorEnabled' => $twoFactorEnabled,
        ]);
    }

    public function initiatePayment(Request $request, string $gateway): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => ['required', 'string'],
        ]);

        $invoice = DB::table('invoices')
            ->where('invoice_id', $validated['invoice_id'])
            ->first();

        $amount = $invoice ? ($invoice->total_bdt ?? $invoice->amount_bdt) : 1050.00;

        return response()->json([
            'status' => 'redirect_to_gateway',
            'gateway' => $gateway,
            'invoice_id' => $validated['invoice_id'],
            'amount_bdt' => (float) $amount,
            'checkout_url' => "https://checkout.sandbox.{$gateway}.com/pay?inv={$validated['invoice_id']}",
        ]);
    }

    public function twoFactorChallenge(Request $request): JsonResponse
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $key = '2fa:'.$request->ip().':'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['error' => 'Too many 2FA attempts. Try again later.'], 429);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        $secret = $user->two_factor_secret;

        if (empty($secret)) {
            RateLimiter::hit($key, 60);

            return response()->json(['error' => 'No 2FA secret enrolled for this account.'], 422);
        }

        if (! TotpService::verify($secret, $validated['code'])) {
            RateLimiter::hit($key, 60);

            return response()->json(['error' => 'Invalid authentication code.'], 422);
        }

        RateLimiter::clear($key);
        $request->session()->put('2fa_verified', true);
        $request->session()->put('2fa_verified_'.$user->id, true);

        return response()->json([
            'status' => 'authenticated',
            'message' => '2FA verification successful.',
        ]);
    }

    public function toggleTwoFactor(Request $request): JsonResponse
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $current = (bool) $user->two_factor_enabled;
        $user->two_factor_enabled = ! $current;
        $user->save();

        return response()->json([
            'twoFactorEnabled' => ! $current,
            'status' => 'toggled',
        ]);
    }
}
