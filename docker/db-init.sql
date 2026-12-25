-- PostgreSQL tak mengenakan row-level security pada superuser.
-- Jadi aplikasi mesti guna pengguna biasa yang hanya memiliki database ini.
CREATE ROLE padanbank LOGIN PASSWORD 'padanbank' NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB;
CREATE DATABASE padanbank OWNER padanbank;
