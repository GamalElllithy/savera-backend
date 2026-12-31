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

# --- host User model: HasSaveraRole + role/phone fillable (README step 2) ---
# The scaffold stands in for the host app, so it must be set up the way README
# step 2 tells a host app to be set up: without role in $fillable a plain
# create(['role' => 'admin']) drops the role silently, the column default
# 'customer' wins and every admin policy answers false (52997829964).
#
# v8 note: in v7 the fillable edit was a regex on the property declaration and
# it silently did not match (run 63fe6de: lint ok, then "role missing from User
# $fillable"). The guard caught it, but a regex that misses silently is the wrong
# tool here. This version uses strpos on the literal declaration and PRINTS what
# it found, and dumps the model if the anchor is missing, so the next log names
# the shape instead of leaving us to guess.
echo "CHECKPOINT: patch host User model"
cat > /tmp/patch-user.php <<'PHP'
<?php
$f = 'app/Models/User.php';
$s = file_get_contents($f);
if ($s === false) {
    fwrite(STDERR, 'cannot read ' . $f . PHP_EOL);
    exit(1);
}

if (! str_contains($s, 'HasSaveraRole')) {
    $s = str_replace(
        'use Illuminate\Foundation\Auth\User as Authenticatable;',
        'use App\Models\Concerns\HasSaveraRole;' . PHP_EOL . 'use Illuminate\Foundation\Auth\User as Authenticatable;',
        $s
    );
    $classPos = strpos($s, 'class User extends Authenticatable');
    if ($classPos !== false) {
        $bracePos = strpos($s, '{', $classPos);
        if ($bracePos !== false) {
            $s = substr_replace($s, PHP_EOL . '    use HasSaveraRole;', $bracePos + 1, 0);
        }
    }
}

$needle = 'protected $fillable = [';
$p = strpos($s, $needle);
fwrite(STDERR, 'FILLABLE ANCHOR: ' . ($p === false ? 'NOT FOUND' : 'found at byte ' . $p) . PHP_EOL);
if ($p !== false && strpos($s, "'role'") === false) {
    $insert = $needle . PHP_EOL . "        'role'," . PHP_EOL . "        'phone',";
    $s = substr_replace($s, $insert, $p, strlen($needle));
}

file_put_contents($f, $s);

if (strpos($s, 'HasSaveraRole') === false || strpos($s, "'role'") === false) {
    fwrite(STDERR, 'User model still missing the trait or role after patching. First 45 lines:' . PHP_EOL);
    fwrite(STDERR, implode(PHP_EOL, array_slice(explode(PHP_EOL, $s), 0, 45)) . PHP_EOL);
    exit(1);
}
fwrite(STDERR, 'User model patched: HasSaveraRole present, role/phone in fillable' . PHP_EOL);
PHP
php /tmp/patch-user.php
echo "CHECKPOINT: lint patched User model"
php -l app/Models/User.php
echo "CHECKPOINT: assert trait and fillable are in place"
grep -q 'HasSaveraRole' app/Models/User.php || { echo "HasSaveraRole not applied to app/Models/User.php" >&2; exit 1; }
grep -q "'role'" app/Models/User.php || { echo "role missing from User fillable - README step 2 not applied" >&2; sed -n '/fillable/,/];/p' app/Models/User.php >&2; exit 1; }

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
