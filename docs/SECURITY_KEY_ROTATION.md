# Security Key & Webhook Secret Rotation Runbook

- Rotate MFS webhook secrets (`BKASH_WEBHOOK_SECRET`, `NAGAD_WEBHOOK_SECRET`, `SSLCOMMERZ_STORE_PASSWORD`), RADIUS secrets, and API tokens at least every **90 days**.
- Mount secret files via `*_FILE` environment variables (`0400` permissions) in `/run/secrets/`.
- Restart `laravel_bss_oss` and queue workers, then run `php artisan config:clear && php artisan config:cache`.
