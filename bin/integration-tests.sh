#!/usr/bin/env bash
# Runs the integration test suite against throwaway MongoDB (event store) and PostgreSQL (projection) containers,
# which are started before and removed after the run (Docker and `docker compose up` required).
set -euo pipefail

cd "$(dirname "$0")/.."

MONGO="budget-test-mongo-$$"
POSTGRES="budget-test-postgres-$$"
NETWORK="$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}}{{end}}' "$(docker compose ps -q app)")"

cleanup() {
    docker stop "$MONGO" "$POSTGRES" > /dev/null 2>&1 || true
}
trap cleanup EXIT

# Same replica-set image as docker compose, so tests run in the same mode as the app (transactions need it)
docker build -q -t family-budget-mongo-rs:7.0.14 docker/mongo > /dev/null
docker run -d --rm --name "$MONGO" --network "$NETWORK" family-budget-mongo-rs:7.0.14 > /dev/null
# The test env appends "_test" to the database name (doctrine.yaml dbname_suffix): URL says "budget", DB is budget_test
docker run -d --rm --name "$POSTGRES" --network "$NETWORK" \
    -e POSTGRES_DB=budget_test -e POSTGRES_USER=budget -e POSTGRES_PASSWORD=budget \
    postgres:16.4-alpine > /dev/null

# Healthy = replica set initiated and this node is the writable primary (see docker/mongo/Dockerfile)
until [ "$(docker inspect -f '{{.State.Health.Status}}' "$MONGO")" = healthy ]; do
    sleep 1
done
# -h forces a TCP check: the image's init phase answers on the unix socket before the real server is up
until docker exec "$POSTGRES" pg_isready -h 127.0.0.1 -U budget -d budget_test > /dev/null 2>&1; do
    sleep 1
done

ENV=(
    -e MONGO_URI="mongodb://$MONGO:27017/budget_test?directConnection=true"
    -e POSTGRES_URL="postgresql://$POSTGRES:5432/budget"
    -e POSTGRES_USER=budget
    -e POSTGRES_PASSWORD=budget
)

docker compose exec -T "${ENV[@]}" app php bin/console doctrine:migrations:migrate --env=test --no-interaction --allow-no-migration

docker compose exec -T "${ENV[@]}" app vendor/bin/phpunit --group integration "$@"
