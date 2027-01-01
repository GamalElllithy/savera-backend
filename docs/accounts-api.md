# SAVERA accounts API (accounts slice, 2027-01-01)

Customer + admin account backend on top of the checkout-wiring tree.
Session + CSRF, same domain, `web` middleware group (as before). Error
envelope unchanged: `{error:{code,message_ar,details}}`. No endpoint
returns a password, password hash, remember token, or reset token.

## Customer surface

| Route | Auth | Notes |
|---|---|---|
| `POST /api/v1/auth/register` | guest, throttle 10/min | role forced `customer`; client `role`/`disabled_at`/`email_verified_at` ignored |
| `POST /api/v1/auth/login` | guest, throttle 10/min | disabled account = same generic `401 INVALID_CREDENTIALS` |
| `POST /api/v1/auth/logout` | any | idempotent (guest/double logout = 200) |
| `POST /api/v1/auth/forgot-password` | guest, throttle 5/min | enumeration-safe: identical 200 for unknown/known/disabled |
| `POST /api/v1/auth/reset-password` | guest, throttle 10/min | broker token; generic `422 INVALID_RESET_TOKEN`; no auto-login |
| `GET /api/v1/account/me` | session | own account only — no `{id}` anywhere on the customer surface |
| `PATCH /api/v1/account/profile` | session, throttle 30/min | allowlist name/phone/email; email change needs `current_password` |
| `POST /api/v1/account/password` | session, throttle 10/min | `current_password` + `password` + `password_confirmation` |

Account shape (`data`): `id, name, email, phone, role,
email_verified_at, disabled_at`. `email_verified_at` is honest state
only — no verification flow ships in this slice, so it stays `null`
until a verification decision is made (open decision below); changing
email clears it rather than carrying the old address's timestamp over.

Rules that hold on every surface:

- **Email identity** is trim + lowercase, stored normalized, compared
  normalized (register/login/profile/forgot/reset/admin-create/console).
  Migration `2027_01_01_000014` adds `users.disabled_at` and a functional
  unique index on `LOWER(email)`. If legacy rows differ only by email
  case, the migration fails loudly for manual resolution — it never
  merges accounts silently.
- **Password policy** (when a password is *set*: register, change,
  reset, console create-admin): min 10, letters + numbers. Existing
  weaker passwords still log in. No compromised-password API check
  (external call — needs a host/client decision).
- **Phone** is stored E.164 (`PhoneNormalizer`) on register/profile.
- **Disabled accounts** (`disabled_at` set) cannot log in, cannot use a
  live session (`401 ACCOUNT_DISABLED` from the account middleware,
  session invalidated), and get no reset link. Orders/carts/history are
  untouched — disable is not deletion.
- **Remember-me** is not offered on the customer endpoint (no persistent
  cookie is issued silently). The admin UI keeps its own remember
  choice. Adding customer remember-me is a product decision.
- **Staff/admin logging in via the customer endpoint is allowed** (same
  user table, same session guard, pre-existing behaviour). It grants
  nothing by itself: admin API routes re-check
  `SaveraAdminPolicy::manageAccounts` per request (staff = 403), and
  the admin UI keeps its separate login + `EnsureSaveraAdmin` gate. A
  truly separate admin guard would be a host-level change — open
  decision, not silently half-built here.
- **Session invalidation:** password change regenerates the current
  session id and rotates `remember_token`; reset/disable rotate
  `remember_token`. Other sessions are deleted **only** when the host
  uses the database session driver (`sessions` table with `user_id`);
  file/cookie/array drivers cannot enumerate other sessions from here,
  so on those drivers other devices stay logged in until expiry or
  their next account request after a disable. Choose the database
  driver if hard session revocation is required.

## Admin surface (admin-only; guest 401, customer/staff 403)

| Route | Notes |
|---|---|
| `GET /api/v1/admin/accounts?role=&q=&per_page=` | paginated, `meta` included, per_page capped 100 |
| `POST /api/v1/admin/accounts` | create `staff`/`admin` **by invitation**: admin never sets/sees a password; account starts with an unguessable random hash and the invitee sets their own via the reset link. Response carries honest `reset_link_sent` |
| `POST /api/v1/admin/accounts/{id}/disable` | audited, idempotent; self-disable = `422 CANNOT_DISABLE_SELF`; last active admin = `422 LAST_ACTIVE_ADMIN` |
| `POST /api/v1/admin/accounts/{id}/reactivate` | audited, idempotent |
| `PATCH /api/v1/admin/accounts/{id}/role` | `customer|staff|admin`, audited; own role = `422 CANNOT_CHANGE_OWN_ROLE`; demoting last active admin refused |
| `POST /api/v1/admin/accounts/{id}/password-reset` | triggers broker link, audited, token never returned |

Audit actions (`audit_logs`, via `AuditLogger`): `account.email_changed`,
`account.password_changed`, `account.password_reset`,
`account.created_by_admin`, `account.disabled`, `account.reactivated`,
`account.role_changed`, `account.password_reset_requested_by_admin`,
`account.admin_created_console`. No passwords/tokens in audit payloads.

**First admin** is a console/host step, never a seeded/default
credential: `php artisan savera:create-admin --name=... --email=...`
(password prompted hidden, policy-checked, audited). Register the
command in the host app if command auto-discovery does not pick up
`app/Console/Commands`.

## Host requirements (not invented by this slice)

- Standard Laravel `password_reset_tokens` table and
  `config/auth.php` `passwords.users` broker settings (token expiry,
  throttle) — spec §4.1 already assumes the standard tables.
- A working **mail driver** + from-address for reset/invitation links
  (host `User::sendPasswordResetNotification`). Without mail, links do
  not arrive; `forgot-password` still answers enumeration-safe 200 and
  admin responses report `reset_link_sent: false`. No mail driver is
  chosen or faked here.
- Host `App\Models\User` uses `HasSaveraRole` (existing step) — this
  slice adds `isDisabled()` to the trait. `role`/`disabled_at` are
  force-filled by `AccountService`; keep them out of customer-facing
  mass assignment.
- Database session driver if hard other-session revocation is required
  (see above).

## Open decisions (lily/Jody/client)

1. **Email verification**: required before ordering, optional, or not
   at all? Needs mail + frontend routes; until decided,
   `email_verified_at` stays honest-null and nothing is gated on it.
2. **Account deletion / anonymization policy** (retention days, order
   history handling, Law 151/2020 route): deliberately **not**
   implemented — disable is the reversible stopgap. No destructive
   deletion ships without that policy.
3. **2FA for admin** (spec §7: "if the package supports it after
   checking"): no 2FA package exists in this tree or the admin UI
   package; adding one needs the licence/version check + host choice.
   Not implemented, not claimed.
4. **Separate admin guard** vs shared session (see customer surface).
5. **Customer remember-me** persistent cookies: yes/no + lifetime.
6. Compromised-password check (external API) yes/no.
