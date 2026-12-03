#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
psql_args=(-X -v ON_ERROR_STOP=1 -d sts_role_test)
psql "${psql_args[@]}" -f tests/postgres-auth-fixture.sql
for migration in supabase/migrations/*.sql; do
  psql "${psql_args[@]}" -f "$migration"
done
psql "${psql_args[@]}" -f tests/postgres-role-access.sql
echo 'PostgreSQL role visibility and review queue checks passed.'
