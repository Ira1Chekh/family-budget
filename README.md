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
| mongo    | `mongo:7.0.14`                | 27017     | `mongo:27017`    |
| postgres | `postgres:16.4-alpine`        | 5432      | `postgres:5432`  |
| kafka    | `confluentinc/cp-kafka:7.7.1` | 9094      | `kafka:9092`     |

PostgreSQL database, user and password are all `budget`.

On first start, PostgreSQL runs the scripts in `docker/init/postgres/`. They create the
`budget_test` database for tests. The scripts are idempotent, so running them again does nothing harmful.

## Configuration

Connection settings come from environment variables. The defaults in `.env` are for running on the host:

| Variable                  | Default                              |
|---------------------------|--------------------------------------|
| `MONGO_URI`               | `mongodb://localhost:27017/budget`   |
| `POSTGRES_URL`            | `postgresql://localhost:5432/budget` |
| `POSTGRES_USER`           | `budget`                             |
| `POSTGRES_PASSWORD`       | `budget`                             |
| `KAFKA_BOOTSTRAP_SERVERS` | `localhost:9094`                     |

The `app` container overrides these with Docker hostnames (`mongo`, `postgres`, `kafka:9092`).

## Running tests

```bash
docker compose exec app php bin/phpunit
```

This runs both the unit and the integration test suites.

## Reset all data

```bash
docker compose down -v && docker compose up -d
```

## CI

`.github/workflows/ci.yml` has two stages:

- **build**: builds the Docker image.
- **test**: starts the services, waits for them to be ready and runs all tests.
