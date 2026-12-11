-- Creates the owner and application roles (if missing) and one database.
-- Run as a PostgreSQL superuser through database/bootstrap/setup.sh, never from the app.
--
-- pharmica_owner owns the schema and every table and runs migrations (TEN-1, ENG-5).
-- pharmica_app is what the application connects as: it owns nothing, is not a
-- superuser and has no BYPASSRLS, so row-level security always applies (TEN-1).
--
-- psql variables: db, recreate (true/false), owner_password, app_password.

\set ON_ERROR_STOP on

SELECT 'CREATE ROLE pharmica_owner LOGIN'
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pharmica_owner') \gexec
SELECT 'CREATE ROLE pharmica_app LOGIN'
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pharmica_app') \gexec

ALTER ROLE pharmica_owner LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'owner_password';
ALTER ROLE pharmica_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT PASSWORD :'app_password';

\if :recreate
DROP DATABASE IF EXISTS :"db" WITH (FORCE);
\endif

SELECT format('CREATE DATABASE %I OWNER pharmica_owner', :'db')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'db') \gexec

REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"db" TO pharmica_app;

\connect :"db"

-- The owner holds the schema; the app role may only use objects it is granted.
ALTER SCHEMA public OWNER TO pharmica_owner;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO pharmica_app;

-- New functions are not executable by everyone; migrations grant EXECUTE explicitly.
ALTER DEFAULT PRIVILEGES FOR ROLE pharmica_owner REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
