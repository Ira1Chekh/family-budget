#!/usr/bin/env bash
# Runs the integration test suite against a throwaway MongoDB container,
# which is started before and removed after the run (Docker and `docker compose up` required).
set -euo pipefail

cd "$(dirname "$0")/.."

NAME="budget-test-mongo-$$"
NETWORK="$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}}{{end}}' "$(docker compose ps -q app)")"

docker run -d --rm --name "$NAME" --network "$NETWORK" mongo:7.0.14 > /dev/null
trap 'docker stop "$NAME" > /dev/null' EXIT

until docker exec "$NAME" mongosh --quiet --eval "db.adminCommand('ping')" > /dev/null 2>&1; do
    sleep 1
done

docker compose exec -T -e MONGO_URI="mongodb://$NAME:27017/budget_test" app \
    vendor/bin/phpunit --testsuite integration "$@"
