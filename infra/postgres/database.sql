-- Applied by init/01-roles.sql to each database, connected as the superuser.
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', current_database()) \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO medova_app', current_database()) \gexec

REVOKE ALL ON SCHEMA public FROM PUBLIC;
CREATE SCHEMA app AUTHORIZATION medova_owner;
GRANT USAGE ON SCHEMA app TO medova_app;

-- PostgreSQL lets everyone execute new functions. Here each migration grants what is needed.
-- Tables and sequences already grant nothing by default.
ALTER DEFAULT PRIVILEGES FOR ROLE medova_owner REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;

-- Large objects sit outside every schema and row policy, and everyone may create them.
-- The write functions need an existing object; lo_import and lo_export are already superuser only.
REVOKE EXECUTE ON FUNCTION lo_create(oid), lo_creat(integer), lo_from_bytea(oid, bytea) FROM PUBLIC;

-- For app.wal_archiving(): the names of the files that wait for the archive, and nothing in them.
GRANT EXECUTE ON FUNCTION pg_ls_archive_statusdir() TO medova_owner;
