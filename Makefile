.PHONY: up down logs build-ui test audit seed doctor

up:
	bash scripts/vibe-deploy.sh

down:
	docker compose -f infra/docker-compose.yml down

logs:
	docker compose -f infra/docker-compose.yml logs -f --tail=100

build-ui:
	docker run --rm -v "$(PWD)/backend:/app" -w /app node:20-alpine sh -c "npm ci && npm run build"

test:
	docker exec -w /var/www/html laravel_bss_oss php artisan test

audit:
	docker exec -w /var/www/html laravel_bss_oss sh -c "./vendor/bin/pint --test && ./vendor/bin/phpstan analyse --memory-limit=1G"

seed:
	docker exec -w /var/www/html laravel_bss_oss php artisan db:seed --force

doctor:
	docker compose -f infra/docker-compose.yml ps
	docker exec -w /var/www/html laravel_bss_oss php artisan --version
	curl -sf http://127.0.0.1:8000/api/v1/health | jq . || echo "Health endpoint not responding"