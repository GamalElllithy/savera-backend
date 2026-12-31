#!/usr/bin/env bash
# SAVERA CI scaffold: builds the Laravel app around the package and makes the
# scaffold runnable on MySQL 8. Lives in a script, not a YAML run: block, so a
# paste through a web editor cannot break its indentation.
set -euo pipefail

# --- scaffold Laravel and copy the package in (ends inside scaffold/) ---
composer create-project laravel/laravel scaffold --no-interaction --prefer-dist
cp scaffold/app/Http/Controllers/Controller.php /tmp/Controller.php.bak
cp -a app/. scaffold/app/
cp -a config/. scaffold/config/
cp -a database/. scaffold/database/
cp -a routes/. scaffold/routes/
cp -a tests/. scaffold/tests/
cp /tmp/Controller.php.bak scaffold/app/Http/Controllers/Controller.php
cp .env.example scaffold/.env
cd scaffold

# --- host User model: HasSaveraRole + role/phone fillable (README step 2) ---
# The scaffold stands in for the host app, so it must be set up the way the
# README tells a host app to be set up. Both halves matter: without the trait
# isAdmin() does not exist, and without role in $fillable a plain
# create(['role' => 'admin']) drops the role silently, the column default
# 'customer' wins, and every admin policy answers false.
cat > /tmp/patch-user.php <<'PHP'
<?php
$f = 'app/Models/User.php';
$s = file_get_contents($f);
if (! str_contains($s, 'HasSaveraRole')) {
    $s = str_replace(
        'use Illuminate\Foundation\Auth\User as Authenticatable;',
        "use App\Models\Concerns\HasSaveraRole;\nuse Illuminate\Foundation\Auth\User as Authenticatable;",
        $s
    );
    $s = preg_replace('/(class User extends Authenticatable\s*\{)/', '\1' . "\n    use HasSaveraRole;", $s, 1);
}
if (! str_contains($s, "'role'")) {
    $s = preg_replace('/protected \$fillable = \[/', "protected \$fillable = [\n        'role',\n        'phone',", $s, 1);
}
file_put_contents($f, $s);
PHP
php /tmp/patch-user.php
php -l app/Models/User.php
grep -q 'HasSaveraRole' app/Models/User.php || { echo "HasSaveraRole not applied to app/Models/User.php" >&2; exit 1; }
grep -q "'role'" app/Models/User.php || { echo "role missing from User \$fillable - README step 2 not applied" >&2; exit 1; }

# Fresh Laravel 11+ scaffold ships NO routes/api.php (install:api
# creates it). The old append created api.php holding only the
# require line with no <?php tag, so Laravel loaded it as plain
# text and savera-api.php never executed: api: registered, yet
# route:list --path=api/v1 = 0 (tests run #4, commit 107474e).
# savera-api.php defines prefix('v1') only and relies on the
# default api prefix from api routing, giving /api/v1/*.
if [ ! -f routes/api.php ]; then
  printf '%s\n' '<?php' '' "require __DIR__.'/savera-api.php';" > routes/api.php
elif ! grep -q "savera-api" routes/api.php; then
  printf '\n%s\n' "require __DIR__.'/savera-api.php';" >> routes/api.php
fi
head -n 1 routes/api.php | grep -qF '<?php' || { echo "routes/api.php does not start with <?php - require would not execute" >&2; exit 1; }
grep -q "savera-api" routes/api.php || { echo "savera-api require missing in routes/api.php" >&2; exit 1; }
php -l routes/api.php
# Laravel 11+ scaffold does not register api routing by default:
# bootstrap/app.php withRouting has no api: entry, so every
# /api/v1/* route 404s (run 52986206552: 37 failed, 35 of them
# 404). Register it, fail loudly if absent.
# Guard must match an ACTIVE api: line, not a commented one
# (some scaffold versions ship "// api: ..." commented out).
if ! grep -qE '^[[:space:]]*api:[[:space:]]*__DIR__' bootstrap/app.php; then
  sed -i "s|web: __DIR__.'/../routes/web.php',|web: __DIR__.'/../routes/web.php',\n        api: __DIR__.'/../routes/api.php',|" bootstrap/app.php
fi
grep -qE '^[[:space:]]*api:[[:space:]]*__DIR__' bootstrap/app.php || { echo "api routing not registered (active api: line missing) in bootstrap/app.php" >&2; exit 1; }
php -l bootstrap/app.php
php artisan key:generate --force

# back to the repository root for the scaffold-side patches
cd ..

# --- patch scaffold sessions CHECK for MySQL 8 (scaffold file, not SAVERA) ---
grep -rl "ck_sessions_expiry" scaffold/database/migrations/ || true
for f in $(grep -rl "ck_sessions_expiry" scaffold/database/migrations/ || true); do
  echo "Patching $f"
  sed -i "/ck_sessions_expiry/d" "$f"
  php -l "$f"
  if ! grep -q "expires_at" "$f"; then
    echo "expires_at column missing after patch in $f - sed removed the column line, not just the CHECK" >&2; exit 1
  fi
done
if grep -rn "ck_sessions_expiry" scaffold/database/migrations/; then
  echo "ck_sessions_expiry still present after patch" >&2; exit 1
fi
