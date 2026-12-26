-- Runs once, as the superuser, when the data volume is empty.
-- medova_owner owns the databases and runs migrations.
-- medova_app runs the application, owns nothing and cannot bypass row-level security.
\set ON_ERROR_STOP on
\getenv owner_password MEDOVA_OWNER_PASSWORD
\getenv app_password MEDOVA_APP_PASSWORD

CREATE ROLE medova_owner LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB PASSWORD :'owner_password';
CREATE ROLE medova_app LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB PASSWORD :'app_password';

CREATE DATABASE medova OWNER medova_owner;
CREATE DATABASE medova_test OWNER medova_owner;

\connect medova
\i /usr/local/share/medova/database.sql
\connect medova_test
\i /usr/local/share/medova/database.sql
