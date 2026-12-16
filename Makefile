# shares's tasks. `make test` and `make lint` run on their own; `make dev` puts this checkout's
# build into personal-hub's running platform (../personal-hub, or PLATFORM_DIR).
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)
PLATFORM_DIR ?= ../personal-hub
IMAGE := tkotosz/personal-hub-shares
# This repository's release: personal-hub's compose.yaml pins tkotosz/personal-hub-shares:<VERSION>
# (a release: bump it, tag vVERSION, push; the image workflow publishes it).
VERSION := 0.1.3
PLATFORM := docker compose --project-directory $(PLATFORM_DIR) -f $(PLATFORM_DIR)/compose.yaml
CONTAINERS := shares-migrate shares shares-worker

.PHONY: image dev dev-stop test lint

image: ## Build the release image locally, as the image workflow publishes it ($(IMAGE):$(VERSION))
	docker build -q --target prod -t $(IMAGE):$(VERSION) .

dev: ## Run this checkout's build in personal-hub's running platform instead of the pinned image
	docker build -q --target prod -t $(IMAGE):dev .
	$(PLATFORM) -f $(CURDIR)/compose.platform-dev.yaml up -d --wait $(CONTAINERS)
	$(MAKE) -C $(PLATFORM_DIR) compose-schema

dev-stop: ## Back to the pinned image in personal-hub's platform
	$(PLATFORM) up -d --wait $(CONTAINERS)
	$(MAKE) -C $(PLATFORM_DIR) compose-schema

test: ## PHPUnit on its own (compose.test.yaml: a PostgreSQL and a stand-in files service; no platform needed)
	docker compose -f compose.test.yaml build -q shares-test
	docker compose -f compose.test.yaml run --rm --no-TTY shares-test sh -c 'composer install -q --no-progress && bin/console doctrine:migrations:migrate -q --no-interaction && vendor/bin/phpunit'; \
	status=$$?; docker compose -f compose.test.yaml down -v >/dev/null 2>&1; exit $$status

lint: ## PHPStan
	docker compose -f compose.test.yaml build -q shares-test
	docker compose -f compose.test.yaml run --rm --no-TTY --no-deps shares-test sh -c 'composer install -q --no-progress && vendor/bin/phpstan analyse --no-progress --memory-limit=512M'
