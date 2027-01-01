# Family Budget

Symfony 7.4 (PHP 8.3) app backed by MongoDB, PostgreSQL and Kafka (KRaft mode).

## Requirements

- Docker with Docker Compose v2
- Git

PHP and Composer are not needed on the host: everything runs in containers.

## Installation

```bash
git clone <repository-url> family-budget
cd family-budget
docker compose up -d --build
docker compose exec app composer install
```

Wait until every service shows `healthy`:

```bash
docker compose ps
```

Check the app:

```bash
curl http://localhost:8000/health
# {"status":"UP"}
```

## Services

| Service  | Image                         | Host port | Inside Docker    |
|----------|-------------------------------|-----------|------------------|
| app      | built from `docker/Dockerfile` | 8000      | `app:8000`       |
| mongo    | `mongo:7.0.14` as replica set `rs0`, built from `docker/mongo/Dockerfile` | 27017     | `mongo:27017`    |
| postgres | `postgres:16.4-alpine`        | 5432      | `postgres:5432`  |
| kafka    | `confluentinc/cp-kafka:7.7.1` | 9094      | `kafka:9092`     |

PostgreSQL database, user and password are all `budget`.

MongoDB runs as a single-node replica set without authentication, because multi-document transactions
(used by the category name guard) are not available on a standalone server. Its health check initiates the
set on first start. Clients connect with `directConnection=true`, so the advertised member address
(`localhost:27017`) does not need to match the hostname they use (`mongo`, `localhost` or a test container name).

On first start, PostgreSQL runs the scripts in `docker/init/postgres/`. They create the
`budget_test` database for tests. The scripts are idempotent, so running them again does nothing harmful.

## Configuration

Connection settings come from environment variables. The defaults in `.env` are for running on the host:

| Variable                  | Default                              |
|---------------------------|--------------------------------------|
| `MONGO_URI`               | `mongodb://localhost:27017/budget?directConnection=true` |
| `POSTGRES_URL`            | `postgresql://localhost:5432/budget` |
| `POSTGRES_USER`           | `budget`                             |
| `POSTGRES_PASSWORD`       | `budget`                             |
| `KAFKA_BOOTSTRAP_SERVERS` | `localhost:9094`                     |

The `app` container overrides these with Docker hostnames (`mongo`, `postgres`, `kafka:9092`).

## Business rules

- **No budget defined**: a category without a budget for the current period is unlimited. The transaction is accepted and the account is debited, no budget movement is recorded, and the response has no `budgetSpent`.
- **Duplicate budget**: a repeated `POST /budgets` for the same category and period returns `409 Conflict`; the stored limit is not changed.
- **Closing a period**: `POST /budgets/close-period` with `{"period": "YYYY-MM"}` closes every category budget of the period and carries each positive leftover over to the next period. It always returns `200` with an `outcome`: `closed`, `already closed` or `nothing to close`. A repeated call carries nothing over twice.
- **Period boundary**: a budget is identified by (category, period) and never becomes the budget of another period. The next period is a new aggregate, opened at the base limit by the application service (`CloseBudgetPeriodService`), so chained closes do not compound.

## Running tests

The services must be running (`docker compose up -d`). These commands do not touch your development data:

```bash
# Unit tests: no database
docker compose exec app php bin/phpunit --exclude-group integration

# Integration tests: throwaway MongoDB and PostgreSQL containers, migrated before the run and removed after it
bin/integration-tests.sh
```

Extra arguments of the script go to PHPUnit, for example a single file or test:

```bash
bin/integration-tests.sh tests/Integration/AccountControllerTest.php
bin/integration-tests.sh --filter testUnknownAccountReturns404Json
```

> **Do not run `php bin/phpunit` without `--exclude-group integration` in the `app` container.** The integration
> tests then write to the development MongoDB (`budget`) and to `budget_test` in PostgreSQL. `--testsuite unit` alone
> is not enough: some tests in `tests/CategoryBudgets` also use the databases.

## Reset all data

```bash
docker compose down -v && docker compose up -d
```

## CI

`.github/workflows/ci.yml` has two stages:

- **build**: builds the Docker image.
- **test**: starts the services, waits for them to be ready and runs all tests.
