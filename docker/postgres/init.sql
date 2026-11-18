-- Runs once, when the Postgres data volume is first created.
-- The main database (hr) is created by POSTGRES_DB; this adds the test database.
CREATE DATABASE hr_test OWNER hr;
