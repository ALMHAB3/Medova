-- Runs once, as the superuser, when the data volume is empty.
-- medova_owner owns the databases and runs migrations.
-- medova_app runs the application, owns nothing and cannot bypass row-level security.
-- medova_audit only copies and watches the audit (audit-role.sql).
\set ON_ERROR_STOP on
\getenv owner_password MEDOVA_OWNER_PASSWORD
\getenv app_password MEDOVA_APP_PASSWORD
\getenv audit_password MEDOVA_AUDIT_PASSWORD

CREATE ROLE medova_owner LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB PASSWORD :'owner_password';
CREATE ROLE medova_app LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB PASSWORD :'app_password';

-- PostgreSQL lets everyone connect to these two. No application role needs them.
REVOKE ALL ON DATABASE postgres FROM PUBLIC;
REVOKE ALL ON DATABASE template1 FROM PUBLIC;

CREATE DATABASE medova OWNER medova_owner;
CREATE DATABASE medova_test OWNER medova_owner;

\connect medova
\i /usr/local/share/medova/database.sql
\connect medova_test
\i /usr/local/share/medova/database.sql

\i /usr/local/share/medova/audit-role.sql
