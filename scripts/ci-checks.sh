#!/usr/bin/env bash
# SAVERA CI checks.
#
# These live in a plain shell script rather than inline in the workflow on
# purpose: a YAML `run: |` block is whitespace-sensitive, and pasting one
# through a web editor has twice collapsed the indentation, producing either a
# run with no jobs at all (53004356703, 53004911577) or a step that swallowed
# the next step. A script has no such constraint, and a one-line step cannot be
# silently mis-indented.
#
# Usage (from the repository root):
#   bash scripts/ci-checks.sh routes    # 15 api/v1 routes must be registered
#   bash scripts/ci-checks.sh session   # StartSession must be on auth/login
set -euo pipefail

cd "$(dirname "$0")/../scaffold"

# 15 routes are defined in routes/savera-api.php (spec section 6).
EXPECTED_ROUTES=15

fail() { echo "$*" >&2; exit 1; }

case "${1:-}" in
  routes)
    if ! php artisan route:list --path=api/v1 --json > /tmp/savera-routes.json 2> /tmp/savera-routes.err; then
      echo "php artisan route:list failed:" >&2
      cat /tmp/savera-routes.err >&2 || true
      exit 1
    fi
    # route:list --json emits one "uri" key per registered route.
    count=$(grep -o '"uri"' /tmp/savera-routes.json | wc -l | tr -d ' ')
    echo "api/v1 routes registered: $count (expected $EXPECTED_ROUTES)"
    if [ "$count" -lt "$EXPECTED_ROUTES" ]; then
      echo "Fewer than $EXPECTED_ROUTES api/v1 routes registered - dumping for diagnosis" >&2
      head -c 400 /tmp/savera-routes.json >&2; echo >&2
      cat routes/api.php >&2 || true
      exit 1
    fi
    ;;

  session)
    if ! php artisan route:list --path=api/v1/auth/login --json > /tmp/savera-login.json 2> /tmp/savera-login.err; then
      echo "php artisan route:list for auth/login failed:" >&2
      cat /tmp/savera-login.err >&2 || true
      exit 1
    fi
    login_count=$(grep -o '"uri"' /tmp/savera-login.json | wc -l | tr -d ' ')
    [ "$login_count" -ge 1 ] || fail "auth/login route is not registered"
    if grep -q 'StartSession' /tmp/savera-login.json; then
      echo "StartSession on auth/login ok"
    else
      echo "auth/login is registered but has no StartSession in its middleware" >&2
      head -c 400 /tmp/savera-login.json >&2; echo >&2
      exit 1
    fi
    ;;

  *)
    echo "usage: $0 routes|session" >&2
    exit 2
    ;;
esac
