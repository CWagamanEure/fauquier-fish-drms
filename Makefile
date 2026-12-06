.DEFAULT_GOAL := help
.PHONY: help dev stop logs status migrate seed-demo db-shell test-auth hooks test-gate test-donors test-users test-donations test-hours test-comms test-campaigns test-outreach test-exports test-treasurer test-reports test-imports test-bulk test-deploy test-deploy-docker

help:
	@echo "make dev        Build and start the Docker app and database, then apply migrations"
	@echo "make stop       Stop services, preserving database data"
	@echo "make logs       Follow service logs (Ctrl-C to exit)"
	@echo "make status     Show service status and ports"
	@echo "make migrate    Apply pending sql/migrations/*.sql to the local database (safe to repeat)"
	@echo "make seed-demo  Load or reset the optional FISH demo data from sql/seed/demo_fish.sql"
	@echo "make db-shell   Open a mariadb shell in the db container"
	@echo "make test-auth  Run the login/logout integration tests against the local stack"
	@echo "make test-donors Run the donor page integration tests (needs make seed-demo)"
	@echo "make test-users Run the Manage Users page integration tests (needs make seed-demo)"
	@echo "make test-donations Run the donation page integration tests (needs make seed-demo)"
	@echo "make test-hours  Run the volunteer hours page integration tests (needs make seed-demo)"
	@echo "make test-comms  Run the one-on-one communications integration tests (needs make seed-demo)"
	@echo "make test-campaigns Run the campaign page integration tests (needs make seed-demo)"
	@echo "make test-outreach Run the outreach integration tests"
	@echo "make test-exports Run the Data & Imports CSV export integration tests (needs make seed-demo)"
	@echo "make test-treasurer Run the Treasurer page integration tests (needs make seed-demo)"
	@echo "make test-reports   Run the Reports page and dashboard chart integration tests"
	@echo "make test-imports   Run the import review integration tests"
	@echo "make test-bulk     Run the bulk import integration tests"
	@echo "make hooks      Point git at .githooks (pre-push review gate); make dev does this too"
	@echo "make test-gate  Test the pre-push review gate in a temporary repository"
	@echo "make test-deploy Test the SiteGround deploy script and filter (needs GNU rsync 3; no network)"
	@echo "make test-deploy-docker Same test in a throwaway container, for Macs (openrsync is refused)"

# Never overwrite existing local credentials or database seed settings.
.env:
	cp .env.example .env

dev: .env hooks
	docker compose up -d --build --wait --wait-timeout 180
	@$(MAKE) --no-print-directory migrate
	@echo "Default URLs: app http://localhost:8080 | phpMyAdmin http://localhost:8081"
	@echo "If you changed ports in .env, run make status to see them."

stop:
	docker compose stop

logs:
	docker compose logs --tail=100 -f

status:
	docker compose ps

# Schema changes live in sql/migrations and are applied by scripts/db-migrate.sh.
# The compose seed file only runs on first volume init, so migrations are what keep an
# existing local database current. Both targets are safe to run repeatedly.
migrate: .env
	@docker compose up -d --wait --wait-timeout 180 db
	@scripts/db-migrate.sh

seed-demo: migrate
	@scripts/db-sql.sh < sql/seed/demo_fish.sql
	@echo "Demo data loaded (re-running resets the demo rows to their canonical values)."

db-shell:
	docker compose exec db sh -c 'MYSQL_PWD="$$MARIADB_PASSWORD" exec mariadb -u"$$MARIADB_USER" "$$MARIADB_DATABASE"'

test-auth:
	docker compose exec -T web python tests/auth_integration.py

# Review gate: git refuses to push a feature branch without a review-swarm approval record.
hooks:
	@git config core.hooksPath .githooks && echo "git hooks: .githooks (pre-push review gate active)"

test-gate:
	@tests/review_gate.sh

# SiteGround deploy (docs/deploy-siteground.md). The test never touches the network.
test-deploy:
	@tests/deploy/deploy_test.sh

test-deploy-docker:
	docker run --rm -v "$(CURDIR)":/repo:ro -w /repo alpine:3.20 sh -c 'apk add --no-cache -q bash git rsync && bash tests/deploy/deploy_test.sh'

test-donors:
	docker compose exec -T web python tests/donors_integration.py

test-users:
	docker compose exec -T -e USERS_TIMING_STRICT web python tests/users_integration.py

test-donations:
	docker compose exec -T -e DONATIONS_TIMING_STRICT web python tests/donations_integration.py

test-hours:
	docker compose exec -T web python tests/volunteer_hours_integration.py

test-comms:
	docker compose exec -T web python tests/communications_integration.py

test-campaigns:
	docker compose exec -T web python tests/campaigns_integration.py

test-outreach:
	docker compose exec -T web python tests/outreach_integration.py

test-exports:
	docker compose exec -T web python tests/exports_integration.py

test-treasurer:
	docker compose exec -T web python tests/treasurer_integration.py

test-reports:
	docker compose exec -T web python tests/reports_integration.py

test-imports:
	docker compose exec -T web python tests/imports_integration.py

test-bulk:
	docker compose exec -T web python tests/bulk_imports_integration.py
