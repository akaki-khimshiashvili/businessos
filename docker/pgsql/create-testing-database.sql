SELECT 'CREATE DATABASE businessos_testing'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'businessos_testing')\gexec

\c businessos
CREATE EXTENSION IF NOT EXISTS pg_trgm;
\c businessos_testing
CREATE EXTENSION IF NOT EXISTS pg_trgm;
