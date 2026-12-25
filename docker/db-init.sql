-- PostgreSQL does not apply row-level security to superusers.
-- So the app must use an ordinary user that only owns this database.
CREATE ROLE padanbank LOGIN PASSWORD 'padanbank' NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB;
CREATE DATABASE padanbank OWNER padanbank;
