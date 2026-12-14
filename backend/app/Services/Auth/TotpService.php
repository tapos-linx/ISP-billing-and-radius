<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Support\Str;

/**
 * P1-02: Time-based One-Time Password (TOTP) generation and verification.
 *
 * Provides an RFC 6238-compatible time-bound OTP for self-care two-factor
 * verification. Secrets are held encrypted at rest on the user model and
 * verified with hash_equals() to resist timing attacks. No live SMS/OTP
 * gateway is involved; everything is local and mock-safe.
 */
class TotpService
{
    public const OTP_LENGTH = 6;

    public const TIME_STEP = 30;

    public const WINDOW = 1;

    public static function generateSecret(): string
    {
        return strtoupper(Str::random(20));
    }

    public static function generate(string $secret, ?int $time = null): string
    {
        $timeStep = $time ?? (int) floor(time() / self::TIME_STEP);
        $message = pack('N*', 0, $timeStep);
        $hash = hash_hmac('sha1', $message, $secret, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $binary = substr($hash, $offset, 4);
        $unpacked = unpack('N', $binary);
        $value = ($unpacked && isset($unpacked[1])) ? $unpacked[1] : 0;

        return str_pad((string) ($value % 10 ** self::OTP_LENGTH), self::OTP_LENGTH, '0', STR_PAD_LEFT);
    }

    public static function verify(string $secret, string $code, int $window = self::WINDOW): bool
    {
        if (! preg_match('/^[0-9]{'.self::OTP_LENGTH.'}$/', $code)) {
            return false;
        }

        $current = (int) floor(time() / self::TIME_STEP);
        for ($offset = -$window; $offset <= $window; $offset++) {
            if (hash_equals($code, self::generate($secret, $current + $offset))) {
                return true;
            }
        }

        return false;
    }
}
