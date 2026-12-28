-- Run as the superuser: by init/01-roles.sql, and by infra/add-audit-role.sh on a database that was made before this role.
-- It may run again, and then only sets the password.
-- medova_audit copies the audit and looks for unusual access. It owns nothing and reads no table: each migration gives it
-- single functions that medova_app does not have, because whoever takes over the application must not read the audit.
SELECT 'CREATE ROLE medova_audit' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'medova_audit') \gexec
ALTER ROLE medova_audit LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB PASSWORD :'audit_password';

GRANT CONNECT ON DATABASE medova, medova_test TO medova_audit;
\connect medova
GRANT USAGE ON SCHEMA app TO medova_audit;
\connect medova_test
GRANT USAGE ON SCHEMA app TO medova_audit;
