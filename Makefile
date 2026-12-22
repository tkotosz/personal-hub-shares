# The tasks of shares. They need only Docker.
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

.PHONY: test lint

test: ## PHPUnit on its own (compose.test.yaml: a PostgreSQL and a stand-in files service; no platform needed)
	docker compose -f compose.test.yaml build -q shares-test
	docker compose -f compose.test.yaml run --rm --no-TTY shares-test sh -c 'composer install -q --no-progress && bin/console doctrine:migrations:migrate -q --no-interaction && vendor/bin/phpunit'; \
	status=$$?; docker compose -f compose.test.yaml down -v >/dev/null 2>&1; exit $$status

lint: ## PHPStan
	docker compose -f compose.test.yaml build -q shares-test
	docker compose -f compose.test.yaml run --rm --no-TTY --no-deps shares-test sh -c 'composer install -q --no-progress && vendor/bin/phpstan analyse --no-progress --memory-limit=512M'
