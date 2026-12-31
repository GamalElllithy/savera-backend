#!/usr/bin/env bash
# SAVERA CI scaffold: builds the Laravel app around the package and makes the
# scaffold runnable on MySQL 8. Lives in a script, not a YAML run: block, so a
# paste through a web editor cannot break its indentation.
set -euxo pipefail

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

# --- host User model: written out in full (README step 2) -------------------
# v7 and v9 both tried to EDIT the scaffold's User model (a regex, then strpos)
# and both failed at the same step, so this version stops patching: it writes
# the model the README tells a host app to have. Nothing to anchor on, nothing
# to miss. role and phone are fillable because without them a plain
# create(['role' => 'admin']) drops the role silently, the column default
# 'customer' wins and every admin policy answers false (52997829964).
echo "::notice::CHECKPOINT scaffold created; writing host User model"
cat > app/Models/User.php <<'PHP'
<?php

namespace App\Models;

use App\Models\Concerns\HasSaveraRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, HasSaveraRole, Notifiable;

    protected $fillable = [
        'role',
        'phone',
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
PHP
echo "CHECKPOINT: lint written User model"
php -l app/Models/User.php || { echo "::error::app/Models/User.php does not lint after being written"; exit 1; }
grep -q 'HasSaveraRole' app/Models/User.php || { echo "::error::HasSaveraRole missing from the written User model"; exit 1; }
grep -q "'role'" app/Models/User.php || { echo "::error::role missing from the written User model"; exit 1; }
echo "::notice::CHECKPOINT User model written with HasSaveraRole and role/phone fillable"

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
head -n 1 routes/api.php | grep -qF '<?php' || { echo "::error::routes/api.php does not start with <?php - require would not execute"; exit 1; }
grep -q "savera-api" routes/api.php || { echo "::error::savera-api require missing in routes/api.php"; exit 1; }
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
grep -qE '^[[:space:]]*api:[[:space:]]*__DIR__' bootstrap/app.php || { echo "::error::api routing not registered (active api: line missing) in bootstrap/app.php"; exit 1; }
php -l bootstrap/app.php
php artisan key:generate --force
echo "::notice::CHECKPOINT scaffold key generated, api routing registered"

# back to the repository root for the scaffold-side patches
cd ..

# --- patch scaffold sessions CHECK for MySQL 8 (scaffold file, not SAVERA) ---
grep -rl "ck_sessions_expiry" scaffold/database/migrations/ || true
for f in $(grep -rl "ck_sessions_expiry" scaffold/database/migrations/ || true); do
  echo "Patching $f"
  sed -i "/ck_sessions_expiry/d" "$f"
  php -l "$f"
  if ! grep -q "expires_at" "$f"; then
    echo "::error::expires_at column missing after patch in $f - sed removed the column line, not just the CHECK"; exit 1
  fi
done
if grep -rn "ck_sessions_expiry" scaffold/database/migrations/; then
  echo "::error::ck_sessions_expiry still present after patch"; exit 1
fi

# SAVERA admin CI wiring (PUBLISH-NOTES-ADMIN.md)
mkdir -p scaffold/resources scaffold/public
if [ -d resources ]; then cp -a resources/. scaffold/resources/; fi
if [ -d public ]; then cp -a public/. scaffold/public/; fi
grep -q "savera-admin.php" scaffold/routes/web.php || printf "\nrequire __DIR__.'/savera-admin.php';\n" >> scaffold/routes/web.php
python3 - <<'PY'
import pathlib, re
p = pathlib.Path('scaffold/bootstrap/app.php')
s = p.read_text()
if 'savera.admin' not in s:
    alias = "        $middleware->alias(['savera.admin' => \\App\\Http\\Middleware\\EnsureSaveraAdmin::class]);\n"
    pat = r"(->withMiddleware\(function \(Middleware \$middleware\)(?:\s*:\s*void)?\s*\{\n)"
    s2, n = re.subn(pat, lambda m: m.group(1) + alias, s, count=1)
    assert n == 1, 'withMiddleware block not found'
    p.write_text(s2)
PY
