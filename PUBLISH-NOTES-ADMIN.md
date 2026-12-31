# Publish notes — SAVERA admin (owner approved push 2026-12-31)
Source: Wally package Brand seq 545 (fixed; supersedes seq 541), 38,443 bytes,
sha256 97fcb50f4f2cc79f2406179baa27c0e5138af4aab37438e2722784a7b26b73e9.
Jody second static review seq 547: 3 blockers closed in code, 17 tests defined, 0 run.
No .env / secrets in package (scanned). Files are at repo-root paths for
GamalElllithy/savera-backend main (app/, routes/, database/, resources/, public/, tests/).

CI wiring required for the 17 tests to actually run (current tests.yml copies only
app/config/database/routes/tests into the Laravel scaffold):
1. Also copy resources/ and public/ into scaffold (admin Blade views + lang + css/js).
2. Require routes/savera-admin.php from scaffold routes/web.php.
3. Register middleware alias savera.admin => App\Http\Middleware\EnsureSaveraAdmin
   in scaffold bootstrap/app.php.
Without 2/3 admin routes 404 / alias unknown — wiring failure, not code failure.
