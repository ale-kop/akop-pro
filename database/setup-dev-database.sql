-- Development database mirroring production's two-user model,
-- for the same reason as the test database (see README and setup-test-database.sql).
--
-- Without this, the developer browses using their own PostgreSQL account — a superuser
-- and owner of the tables — and PostgreSQL does not evaluate policies in these two cases.
-- RLS remains `ENABLE`, policies exist, but a cross-organization data leak appears
-- on screen as if it were the correct behavior.
--
--   akop_pro_super  owner of the database, tables, and SECURITY DEFINER functions.
--                   Runs migrations (`pgsql_migrations` connection). Ownership,
--                   not superuser status, bypasses RLS — hence why the role is
--                   NOSUPERUSER: less privilege, same effect. Equivalent to the
--                   production migration user.
--   akop_pro_rls    application user in the browser (`pgsql` connection, the
--                   default). Neither superuser nor owner: policies apply.
--
-- Run once as superuser:
--   composer dev:db
--
-- Idempotent and non-destructive: can be run again without losing data. Reapplies
-- ownership to existing objects, making it also suitable for adopting a database
-- created before this split.

DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'akop_pro_super') THEN
        CREATE ROLE akop_pro_super LOGIN PASSWORD 'akop_pro_super' NOSUPERUSER NOCREATEDB NOCREATEROLE;
    END IF;

    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'akop_pro_rls') THEN
        CREATE ROLE akop_pro_rls LOGIN PASSWORD 'akop_pro_rls' NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
    END IF;
END
$$;

ALTER DATABASE akop_pro OWNER TO akop_pro_super;

\connect akop_pro

-- On PG 15+ the public schema no longer grants CREATE to PUBLIC: the owner needs
-- the explicit permission for migrations to create tables.
ALTER SCHEMA public OWNER TO akop_pro_super;
GRANT ALL ON SCHEMA public TO akop_pro_super;
GRANT USAGE ON SCHEMA public TO akop_pro_rls;

GRANT CONNECT ON DATABASE akop_pro TO akop_pro_rls;

-- Adopts whatever already exists. In a database created before this split the
-- tables belong to another owner, and the owner bypasses RLS — without this, the
-- split would exist only in .env. The SECURITY DEFINER functions come along: they
-- run with the identity of whoever owns them, and that is how the webhook resolver
-- sees through the policy (see README).
DO $$
DECLARE
    obj record;
BEGIN
    FOR obj IN
        SELECT format('ALTER TABLE public.%I OWNER TO akop_pro_super', tablename) AS cmd
        FROM pg_tables WHERE schemaname = 'public' AND tableowner <> 'akop_pro_super'
        UNION ALL
        SELECT format('ALTER SEQUENCE public.%I OWNER TO akop_pro_super', sequencename)
        FROM pg_sequences WHERE schemaname = 'public' AND sequenceowner <> 'akop_pro_super'
        UNION ALL
        SELECT format('ALTER FUNCTION public.%I(%s) OWNER TO akop_pro_super',
                      p.proname, pg_get_function_identity_arguments(p.oid))
        FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE n.nspname = 'public' AND pg_get_userbyid(p.proowner) <> 'akop_pro_super'
    LOOP
        EXECUTE obj.cmd;
    END LOOP;
END
$$;

-- Tables that exist right now.
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO akop_pro_rls;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO akop_pro_rls;

-- A privilege in PostgreSQL is per object, not per name: every `migrate:fresh`
-- drops the tables and takes the GRANTs above with them. In the tests, what
-- reapplies them is the `RefreshesTenantDatabase` trait; here there is no trait at
-- all, so the default privilege is what keeps the arrangement standing without
-- rerunning this script — every new table created by akop_pro_super is born
-- accessible.
ALTER DEFAULT PRIVILEGES FOR ROLE akop_pro_super IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO akop_pro_rls;
ALTER DEFAULT PRIVILEGES FOR ROLE akop_pro_super IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO akop_pro_rls;

-- The akop_pro_dev role from the first version of this split is no longer used.
-- DROP OWNED comes first because a role cannot be dropped while a GRANT still
-- points at it — and it was granted privileges on every table.
DO $$
BEGIN
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'akop_pro_dev') THEN
        EXECUTE 'DROP OWNED BY akop_pro_dev';
        EXECUTE 'DROP ROLE akop_pro_dev';
    END IF;
END
$$;
