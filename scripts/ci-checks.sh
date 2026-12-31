#!/usr/bin/env bash
# SAVERA CI checks.
#
# These live in a plain shell script rather than inline in the workflow on
# purpose: a YAML `run: |` block is whitespace-sensitive, and pasting one
# through a web editor has twice collapsed the indentation, producing either a
# run with no jobs at all (53004356703, 53004911577, 53027016871) or a step that
# swallowed the next step. A script has no such constraint, and a one-line step
# cannot be silently mis-indented.
#
# Usage (from the repository root):
#   bash scripts/ci-checks.sh routes    # 15 api/v1 routes must be registered (GATES)
#   bash scripts/ci-checks.sh fillable  # role/phone fillable on the host User model (GATES)
#   bash scripts/ci-checks.sh session   # diagnostic only: prints auth/login middleware, never fails
set -euo pipefail

cd "$(dirname "$0")/../scaffold"

# 15 routes are defined in routes/savera-api.php (spec section 6).
EXPECTED_ROUTES=15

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
      head -c 1200 /tmp/savera-routes.json >&2; echo >&2
      cat routes/api.php >&2 || true
      exit 1
    fi
    ;;

  fillable)
    # README step 2: the host User model must accept role and phone through
    # mass assignment. Without them a plain create(['role' => 'admin']) drops
    # the role silently, the column default 'customer' wins and every admin
    # policy answers false (run 52997829964: ExtraCoverageTest
    # admin_staff_permission_split). Nothing is written to the database: this
    # only checks that fill() accepts the two attributes.
    out=$(php artisan tinker --execute='$u = new App\Models\User(["role" => "admin", "phone" => "01000000000"]); echo "role=".$u->role."|phone=".$u->phone;' 2>&1) || { echo "$out" >&2; echo "could not run the fillable check" >&2; exit 1; }
    echo "$out"
    case "$out" in
      *"role=admin|phone=01000000000"*) echo "role/phone fillable on the host User model: ok" ;;
      *) echo "role/phone are NOT fillable on the host User model - README step 2 is not applied, so create([role=>admin]) falls back to the DB default customer" >&2; exit 1 ;;
    esac
    ;;

  session)
    # Diagnostic only. route:list JSON carries the resolved middleware, but the
    # gate for session behaviour is the suite itself (CartTest, ApiContractTest,
    # ExtraCoverageTest all hit $request->session()). At 52997829964 those tests
    # passed with the web group applied, while this route:list grep still came
    # back empty, so a red X here was a false negative that hid the suite
    # (53027083257). It now prints what it sees and always exits 0.
    if ! php artisan route:list --path=api/v1/auth/login --json > /tmp/savera-login.json 2> /tmp/savera-login.err; then
      echo "DIAGNOSTIC: php artisan route:list for auth/login failed:" >&2
      cat /tmp/savera-login.err >&2 || true
      exit 0
    fi
    echo "DIAGNOSTIC: auth/login route:list JSON follows (first 1200 bytes)"
    head -c 1200 /tmp/savera-login.json; echo
    if grep -q 'StartSession' /tmp/savera-login.json; then
      echo "DIAGNOSTIC: StartSession present on auth/login"
    else
      echo "DIAGNOSTIC: StartSession not named in route:list JSON for auth/login - the suite's session tests are the real gate"
    fi
    exit 0
    ;;

  *)
    echo "usage: $0 routes|fillable|session" >&2
    exit 2
    ;;
esac
