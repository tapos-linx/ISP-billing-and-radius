<?php

declare(strict_types=1);

$readSecret = static function (string $key, string $default = ''): string {
    $fileVar = $_ENV[$key.'_FILE'] ?? getenv($key.'_FILE');
    if (is_string($fileVar) && $fileVar !== '' && is_file($fileVar) && is_readable($fileVar)) {
        $content = file_get_contents($fileVar);
        if ($content !== false) {
            return trim($content);
        }
    }
    $envVal = $_ENV[$key] ?? getenv($key);

    return is_string($envVal) ? trim($envVal) : $default;
};

return [
    'bkash' => ['webhook_secret' => $readSecret('BKASH_WEBHOOK_SECRET')],
    'nagad' => ['webhook_secret' => $readSecret('NAGAD_WEBHOOK_SECRET')],
    'sslcommerz' => ['store_password' => $readSecret('SSLCOMMERZ_STORE_PASSWORD')],
];
