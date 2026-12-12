# shares's tasks. Needs personal-hub running beside it (../personal-hub, or PLATFORM_DIR).
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)
PLATFORM_DIR ?= ../personal-hub
RUN := docker compose run --rm --no-TTY

.PHONY: setup up down logs test lint deploy

setup: ## Create .env, shares's database and broker user (in the running platform)
	PLATFORM_DIR=$(PLATFORM_DIR) bin/setup

up: setup ## Build and start shares next to the platform, then compose the gateways' schemas
	docker compose up -d --build --wait shares shares-migrate shares-worker
	$(MAKE) -C $(PLATFORM_DIR) compose-schema

down: ## Stop shares (its data stays in the platform's database)
	docker compose down

logs:
	docker compose logs -f

test: ## PHPUnit on its own (compose.test.yaml: a PostgreSQL and a stand-in files service; no platform needed)
	docker compose -f compose.test.yaml build -q shares-test
	docker compose -f compose.test.yaml run --rm --no-TTY shares-test sh -c 'composer install -q --no-progress && bin/console doctrine:migrations:migrate -q --no-interaction && vendor/bin/phpunit'; \
	status=$$?; docker compose -f compose.test.yaml down -v >/dev/null 2>&1; exit $$status

lint: ## PHPStan
	docker compose -f compose.test.yaml build -q shares-test
	docker compose -f compose.test.yaml run --rm --no-TTY --no-deps shares-test sh -c 'composer install -q --no-progress && vendor/bin/phpstan analyse --no-progress --memory-limit=512M'

deploy: ## Deploy the latest main commit to the server once its image is on Docker Hub
	PLATFORM_DIR=$(PLATFORM_DIR) bin/deploy
