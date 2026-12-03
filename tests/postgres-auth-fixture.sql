-- A disposable PostgreSQL cluster supplies the same client roles and identity lookup
-- used by the migration. Hosted Supabase already supplies these objects.
BEGIN;
DO $$
BEGIN
  IF current_database() <> 'sts_role_test' OR to_regnamespace('auth') IS NOT NULL THEN
    RAISE EXCEPTION 'Use a new, disposable database named sts_role_test';
  END IF;
END;
$$;
CREATE ROLE anon;
CREATE ROLE authenticated;
CREATE SCHEMA auth;
CREATE TABLE auth.users (id uuid PRIMARY KEY);
CREATE FUNCTION auth.uid() RETURNS uuid LANGUAGE sql STABLE AS $$
  SELECT (nullif(current_setting('request.jwt.claims', true), '')::jsonb ->> 'sub')::uuid;
$$;
GRANT USAGE ON SCHEMA auth TO authenticated;
GRANT EXECUTE ON FUNCTION auth.uid() TO authenticated;

-- Exercise older projects which initially granted broad access to new relations.
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT ALL ON TABLES TO anon, authenticated;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT ALL ON SEQUENCES TO anon, authenticated;
COMMIT;
