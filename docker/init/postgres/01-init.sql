-- PostgreSQL initialisation (Lab 1)
--
-- Runs automatically via /docker-entrypoint-initdb.d on the FIRST start of the
-- container (i.e. when the postgres_data volume is empty). It is executed by psql
-- as the POSTGRES_USER, connected to POSTGRES_DB.
--
-- The `budget` database and `budget` user are created by the service's environment
-- variables (POSTGRES_DB / POSTGRES_USER / POSTGRES_PASSWORD), not here.
--
-- Rules for this file:
--   * structure only, no seed rows (state lives in events);
--   * every statement must be idempotent (IF NOT EXISTS ...), so running the
--     script again by hand never fails;
--   * no placeholder tables: each lab adds the structure it uses
--     (Lab 3 adds its projection table here).

-- Default schema the application works in (already exists; kept explicit and idempotent).
CREATE SCHEMA IF NOT EXISTS public;

-- Database for the test environment: Doctrine appends "_test" to the database name
-- when APP_ENV=test. Creating it here lets `bin/phpunit` run right after `docker compose up`.
-- CREATE DATABASE has no IF NOT EXISTS, so it is generated conditionally and run with \gexec.
SELECT 'CREATE DATABASE budget_test OWNER budget'
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'budget_test')\gexec
