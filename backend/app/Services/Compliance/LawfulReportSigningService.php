<?php

declare(strict_types=1);

namespace App\Services\Compliance;

use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * SPEC-05: Ed25519 detached signature & audit persistence for lawful BTRC reports.
 * Private keys are NEVER hardcoded, logged, persisted, or returned.
 */
final class LawfulReportSigningService
{
    /** @var list<string> */
    public const ALLOWED_REPORT_TYPES = [
        'lawful_ip_lookup',
        'btrc_dis_export',
        'vat_summary',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *   audit_id: string,
     *   tenant_id: int,
     *   report_type: string,
     *   row_count: int,
     *   payload_sha256: string,
     *   signature_ed25519: string,
     *   public_key_b64: string
     * }
     */
    public function signAndAudit(
        int $tenantId,
        string $reportType,
        array $payload,
        int $rowCount,
        ?string $secretKeyB64 = null,
        ?string $periodStart = null,
        ?string $periodEnd = null,
        ?int $generatedBy = null,
    ): array {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Signed report requires a valid positive tenant_id.');
        }

        if (! in_array($reportType, self::ALLOWED_REPORT_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported report_type '{$reportType}'.");
        }

        $configuredKey = $secretKeyB64 ?? (string) config('services.btrc.signing_secret_key', '');
        if (trim($configuredKey) === '') {
            throw new RuntimeException('BTRC Ed25519 signing secret key is not configured.');
        }

        $secretKey = base64_decode(trim($configuredKey), true);
        if ($secretKey === false || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Invalid Ed25519 secret key encoding or length.');
        }

        $publicKey = sodium_crypto_sign_publickey_from_secretkey($secretKey);
        $canonicalJson = self::canonicalJson($payload);
        $sha256 = hash('sha256', $canonicalJson);
        $signature = sodium_crypto_sign_detached($canonicalJson, $secretKey);

        $signatureB64 = base64_encode($signature);
        $publicKeyB64 = base64_encode($publicKey);
        $auditId = (string) Str::uuid();
        $now = Carbon::now();

        DB::transaction(function () use (
            $tenantId,
            $auditId,
            $reportType,
            $periodStart,
            $periodEnd,
            $rowCount,
            $sha256,
            $signatureB64,
            $publicKeyB64,
            $generatedBy,
            $now,
        ): void {
            PostgresTenantGuc::set($tenantId);

            DB::table('compliance_report_audits')->insert([
                'id' => $auditId,
                'tenant_id' => $tenantId,
                'report_type' => $reportType,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'row_count' => max(0, $rowCount),
                'payload_sha256' => $sha256,
                'signature_ed25519' => $signatureB64,
                'public_key_b64' => $publicKeyB64,
                'generated_by' => $generatedBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        return [
            'audit_id' => $auditId,
            'tenant_id' => $tenantId,
            'report_type' => $reportType,
            'row_count' => max(0, $rowCount),
            'payload_sha256' => $sha256,
            'signature_ed25519' => $signatureB64,
            'public_key_b64' => $publicKeyB64,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyPayload(array $payload, string $signatureB64, string $publicKeyB64): bool
    {
        $signature = base64_decode(trim($signatureB64), true);
        $publicKey = base64_decode(trim($publicKeyB64), true);

        if (
            $signature === false
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || $publicKey === false
            || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
        ) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, self::canonicalJson($payload), $publicKey);
    }

    /**
     * Deterministic canonical JSON encoding for reproducible SHA-256 + Ed25519 signing.
     *
     * @param  array<mixed>  $data
     */
    public static function canonicalJson(array $data): string
    {
        $sorted = self::sortRecursive($data);

        return json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function sortRecursive(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::sortRecursive($v);
            }
        }

        return $data;
    }
}
