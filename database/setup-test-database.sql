-- Test database mirroring production's two-user model (see README).
--
-- The key point is RLS: superusers and table owners bypass policies.
-- If the suite ran with the default user (superuser in dev), the policies
-- would exist but would never be evaluated, and a cross-organization data leak
-- would pass green. Therefore:
--
--   akop_pro_test_owner  owner of the database and tables. Runs migrations and
--                        owns the SECURITY DEFINER functions. Ownership bypasses
--                        RLS — mirroring the production migration superuser role.
--   akop_pro_test        application user during tests. Neither superuser nor
--                        owner of anything: RLS actually applies to it.
--
-- Run once as superuser:
--   psql -d postgres -f database/setup-test-database.sql

DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'akop_pro_test_owner') THEN
        CREATE ROLE akop_pro_test_owner LOGIN PASSWORD 'akop_pro_test' NOSUPERUSER NOCREATEDB NOCREATEROLE;
    END IF;

    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'akop_pro_test') THEN
        CREATE ROLE akop_pro_test LOGIN PASSWORD 'akop_pro_test' NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
    END IF;
END
$$;

-- CREATE DATABASE does not run inside a DO block or a transaction; the \gexec
-- below only fires when the SELECT returns a row, which makes it idempotent.
SELECT 'CREATE DATABASE akop_pro_testing OWNER akop_pro_test_owner'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'akop_pro_testing')
\gexec

GRANT CONNECT ON DATABASE akop_pro_testing TO akop_pro_test;

\connect akop_pro_testing

-- On PG 15+ the public schema no longer grants CREATE to PUBLIC: the owner needs
-- the explicit permission for migrations to create tables.
GRANT ALL ON SCHEMA public TO akop_pro_test_owner;
GRANT USAGE ON SCHEMA public TO akop_pro_test;

-- Every `migrate:fresh` recreates the tables, so a GRANT on the current tables is
-- worth nothing — the suite reapplies the grants after migrating (see
-- Tests\Concerns\RefreshesTenantDatabase). This here is only the safety net for
-- objects created outside it.
ALTER DEFAULT PRIVILEGES FOR ROLE akop_pro_test_owner IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO akop_pro_test;
ALTER DEFAULT PRIVILEGES FOR ROLE akop_pro_test_owner IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO akop_pro_test;
