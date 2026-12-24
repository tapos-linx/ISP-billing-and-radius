# Local Secrets

This directory holds local secret values for Docker Compose and CI. Secret
values must never be committed to Git.

## Setup

Create each local runtime file from its matching `.example` file and replace
`CHANGE_ME_LOCAL_ONLY` with a real local value:

- `secrets/db_password.txt`
- `secrets/redis_password.txt`
- `secrets/radius_secret.txt`
- `secrets/rabbitmq_password.txt`
- `secrets/bkash_secret.txt`
- `secrets/nagad_secret.txt`

The `*.txt` files are ignored by `.gitignore`. Only `README.md` and the
`*.txt.example` placeholders are tracked. CI generates ephemeral non-production
values for its test jobs, so no real secrets are needed in CI.
