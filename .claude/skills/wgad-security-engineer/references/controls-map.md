# WGAD Flow security controls map

Where each control lives. Verify a path still exists before citing it; update this file when a control moves.
Paths are relative to the repo root.

## Architecture in one paragraph

Laravel 12 API in `backend/`, React 19 + Vite SPA in `frontend/`. The SPA talks to `/api/*` with Sanctum's
cookie-based SPA session (`$middleware->statefulApi()` in `backend/bootstrap/app.php`) and CSRF via
`/sanctum/csrf-cookie`. A separate versioned REST API lives at `/api/v1/*` (`backend/routes/api_v1.php`) with JWT
(`php-open-source-saver/jwt-auth`, guard `auth:api`), its own policies in `backend/app/Policies/V1`, abilities in
`backend/app/Permissions/V1/Abilities`, and Scribe docs in `backend/public/docs`. Both APIs are intentional and graded;
do not merge them. Roles: `sender`, `scorer`, `admin` (middleware `role:`), plus `active` (approved, not disabled).

## Authentication and passwords (OWASP A07)

| Control | Location |
|---|---|
| Password rules `min(10)->letters()->mixedCase()->numbers()->symbols()->uncompromised()` | `backend/app/Providers/AppServiceProvider.php` (`Password::defaults`) |
| Used by register / reset / change password / v1 users | `RegisterUserRequest`, `Auth/NewPasswordController`, `Settings/PasswordController`, `Api/V1/BaseUserRequest` |
| `current_password` required to change password | `backend/app/Http/Controllers/Settings/PasswordController.php` |
| Password history: blocks current + last 5 (`User::PASSWORD_HISTORY`) | `backend/app/Rules/NotRecentlyUsedPassword.php`, `backend/app/Models/User.php` (saving hook) |
| Hashing (bcrypt) | `'password' => 'hashed'` cast in `User.php` |
| Live password checklist (UX only, mirrors server) | `frontend/src/lib/password-rules.ts`, `frontend/src/components/password-hint.tsx` |
| Session fixation: regenerate on login, regenerate token on logout | `backend/app/Http/Controllers/Auth/AuthenticatedSessionController.php` |
| Per-account lockout, admin-configurable in Admin → Settings → Login security (`login_lockout_enabled`, `login_max_attempts` 2–10 default 3, `login_lockout_minutes` 1–60 default 2; `App\Support\Settings`, changes audited as `settings_updated`). Turning it off releases current locks; the route `login` limiter stays on. N wrong passwords per account+IP → locked for the duration from the Nth failure, 429 + `Retry-After` + `retry_after`; failures show attempts left; `login_locked_out` audit | `backend/app/Http/Requests/Auth/LoginRequest.php` (shared by SPA and v1 login) |
| Separation of duties: administrators monitor and manage but never score. `scoring/*` API routes are `role:scorer` only; `ProposalPolicy::score`, `respond` and `transfer` exclude admins; admins keep `view`, `viewResults`, file downloads, `admin/proposals` (list, assign a scorer, status, archive, export); SPA hides the scoring pages for admins and "View scores" opens the read-only results page | `backend/routes/api.php`, `backend/app/Policies/ProposalPolicy.php`, `frontend/src/components/app-sidebar.tsx`, `frontend/src/routes.tsx`, `tests/Feature/AdminMonitoringOnlyTest.php` |
| Admin File Manager (`admin/files`, `admin/files/archive`): `role:admin`, read/download only; files stay with random names on the private disk and their storage paths never reach the browser (only names, sizes and the existing download routes, which still check `ProposalPolicy`); ZIPs are capped (`ProposalFileCatalog::MAX_ARCHIVE_FILES`/`_BYTES`), `throttle:exports`, sanitised entry names, temp file deleted after sending, `files_exported` audit | `backend/app/Services/Gad/ProposalFileCatalog.php`, `Http/Controllers/Admin/FileManagerController.php`, `frontend/src/pages/admin/files.tsx`, `tests/Feature/AdminFileManagerTest.php` |
| Lockout countdown + disabled Sign in button (UX only), kept per e-mail address: typing another address re-enables Sign in, so another account can sign in from the same browser (the server already locks per account+IP; `throttle:login` still caps 20/min per IP) | `frontend/src/pages/auth/login.tsx` |
| Two-factor sign-in by e-mail code (`two_factor_enabled` setting, off by default): 6-digit code, HMAC-stored in cache, 10 min, 5 tries, resend once a minute (max 5); SPA keeps the challenge id in the session (`/api/login/two-factor`, `/resend`), v1 returns 202 + `challenge_id` (`/api/v1/auth/login/verify`) so the API cannot skip it; `two_factor_sent` / `two_factor_failed` audits; `throttle:two-factor` 10/min per IP | `backend/app/Support/TwoFactorChallenge.php`, `Notifications/TwoFactorCodeNotification.php`, `Auth/AuthenticatedSessionController.php`, `Api/V1/AuthController.php`, `tests/Feature/Auth/TwoFactorAuthenticationTest.php` |
| One-time password onboarding: sign-up takes no password (random unusable hash, `must_change_password=true`); admin approval e-mails a 12-char one-time password valid 24 h (`OneTimePassword::issue`, audit `one_time_password_sent`/`_failed`); expired ones refused at login; `password.set` middleware (`EnsurePasswordIsSet`) answers 403 `password_change_required` on every route except `/api/user`, `/api/logout`, `PUT /api/password/first` (and v1 `auth/me|refresh|logout`); first password uses `Password::defaults()` + history (so the one-time password can't be reused); reset link and settings change also clear the flag; admin "Send one-time password" (`POST /api/admin/users/{user}/one-time-password`) | `backend/app/Support/OneTimePassword.php`, `Http/Middleware/EnsurePasswordIsSet.php`, `Auth/FirstPasswordController.php`, `Services/Gad/AccountChanges.php`, `frontend/src/pages/auth/set-password.tsx`, `tests/Feature/Auth/OneTimePasswordTest.php` |
| Sign in with Google (Socialite, `services.google`, hidden until GOOGLE_CLIENT_ID/_SECRET set): web routes `/auth/google/redirect|callback` (`throttle:login`, Vite proxies `/auth`), OAuth `state` checked against the session; only `email_verified` Google e-mails may match an account; first use links `google_id` (audit `google_linked`), a different Google id for a linked account is refused (`mismatch`); unknown e-mail → `/register/google` (name/e-mail from session, 15 min) → pending account with `google_id` and `must_change_password` (approval e-mails a one-time password to the Google-verified address; first sign-in by password or Google must set the user's own); inactive → `?google=pending`; success audits `user_login` "Signed in with Google" and skips e-mail 2FA (Google is the second factor) | `backend/app/Http/Controllers/Auth/GoogleSignInController.php`, `Http/Requests/Api/GoogleRegisterRequest.php`, `frontend/src/components/google-button.tsx`, `pages/auth/register-google.tsx`, `tests/Feature/Auth/GoogleSignInTest.php` |
| Password change signs out the account's other sessions (Sanctum `AuthenticateSession`) | `config/sanctum.php`; `AuthenticationTest::test_changing_the_password_signs_out_the_accounts_other_sessions` |
| Inactive/unapproved users are logged out | `backend/app/Http/Middleware/EnsureUserIsActive.php` (`active`) |

## Rate limiting (A04 / A07)

Named limiters in `AppServiceProvider::configureRateLimiting()`:

| Limiter | Limit | Applied to |
|---|---|---|
| `api` | 600/min per user, 300/min per IP for guests | every `/api/*` and `/api/v1/*` route (`throttleApi()`) |
| `login` | 20/min per IP **and** 10/min per account (any IP) | SPA and v1 login; plus LoginRequest's 3-try lockout per account+IP for 2 min |
| `auth-forms` | 30/min per IP, 5/min per e-mail+IP | register, forgot/reset password (SPA and v1 register) |
| `password-change` | 5/min per user | `PUT settings/password` (current-password guessing) |
| `uploads` | 10/min per user | SPA submit/revise; v1 proposal store/replace/update (both resources) |
| `ai` | 10/min per user | `scoring/{proposal}/ai/run` |
| `exports` | 10/min per user | `admin/proposals/export`, `admin/report` |
| `downloads` | 60/min per user | proposal file, graded workbook, revision file/graded |
| `pages` | 300/min per IP | SPA page routes in `routes/web.php` |

Every 429 is audited as `rate_limited` (`METHOD path`), at most once per IP+path per minute (`bootstrap/app.php`).
The SPA shows "Too many attempts. Please wait N seconds" from `Retry-After` (`frontend/src/lib/api.ts`; header exposed
in `config/cors.php`). `tests/Feature/RateLimitingTest.php` fails if any non-package route has no limiter.
Campus users share one public IP, so keep per-IP limits generous and add per-user/per-account limits instead of
tightening per-IP ones. App-level limits do not stop volumetric DDoS; that needs the web server or a CDN in front.

## Access control (A01)

| Control | Location |
|---|---|
| Proposal policy (SPA) | `backend/app/Policies/ProposalPolicy.php` |
| v1 policies (Proposal extends SPA one, User for admin `user:*` abilities) | `backend/app/Policies/V1/` |
| Role gate middleware | `backend/app/Http/Middleware/EnsureRole.php` (`role:sender`, `role:scorer,admin`, `role:admin`) |
| File view/download authorization | `backend/app/Http/Controllers/ProposalFileController.php` (`Gate::authorize('view'|'downloadGraded')`) |
| Every 403 logged as `access_denied` | `backend/bootstrap/app.php` (`withExceptions`) |
| Recycle Bin (admin only): model `deleted` events copy every deleted User/Proposal/Office into `deleted_records` (label, JSON snapshot without password/remember_token, deleted_by, deleted_at); restore = soft restore (users back as pending) or re-create the office with its old id (refused if code/name reused); `restored` events close entries restored elsewhere; audit `record_restored`. Bulk query-builder deletes bypass it (no model events). | `backend/app/Support/RecycleBin.php`, `Admin/RecycleBinController.php`, `AppServiceProvider`, `frontend/src/pages/admin/recycle-bin.tsx`, `tests/Feature/RecycleBinTest.php` |
| Admin user CRUD (`role:admin`): add (no password typed; active → one-time password e-mailed), edit name/e-mail (e-mail change clears `google_id`), delete is a SOFT delete (`users.deleted_at`, `SoftDeletes`): a deleted account cannot sign in by password, Google (`?google=removed`) or JWT, its name stays on proposals/revisions/audit logs (`belongsTo(...)->withTrashed()`), it is listed under Status → Deleted and restored as pending (`POST /api/admin/users/{user}/restore`, audit `user_restored`); never yourself, never a scorer still grading (`can_delete` in the list mirrors it); v1 API keeps its 409-if-proposals rule but also soft deletes; all through `AccountChanges` (scorer limit, no own role/status change, `user_created`/`user_updated`/`user_deleted` audits) | `backend/app/Http/Controllers/Admin/UserController.php`, `tests/Feature/AdminUserCrudTest.php` |

## Injection and XSS (A03)

- SQL: Eloquent / query builder. The few raw fragments (`orderByRaw`, `selectRaw`, `DB::raw`) in
  `Admin/ProposalController`, `Scorer/ScoringController`, `Services/Gad/ProposalStatistics` use constants or `?`
  bindings. Any new raw SQL must use bindings.
- XSS: the only `dangerouslySetInnerHTML` is `frontend/src/components/document-viewer.tsx`, fed by the allow-list
  sanitizer `frontend/src/lib/sanitize-html.ts` (drops script/style/svg/iframe/form..., http(s)/mailto links only,
  raster data-URI images only, prefixes ids against DOM clobbering). React escapes everything else.
- AI prompt injection: proposal text goes into `backend/app/Services/Gad/Ai/ScoringPrompt.php`. The model output is
  parsed and validated, and a human scorer must accept each suggestion. Never let model output trigger actions.

## Files and uploads (A04 / A08)

- Rules: `ProposalSubmission::fileRules()` = `file`, `mimes:docx`, `max:` `WGAD_MAX_UPLOAD_KB`, `new ValidDocx`
  (`backend/app/Rules/ValidDocx.php`).
- `ValidDocx` refuses (and writes `upload_rejected` to the audit log): non-zip content, macros/ActiveX, OLE objects,
  executables or scripts inside the package, remote template/object relationships, DOCTYPE/ENTITY declarations,
  path-traversal entry names, encrypted entries, more than 2000 entries and decompression bombs.
  Tests: `backend/tests/Feature/UploadSecurityTest.php`.
- `POST /api/sender/proposals/autofill` (`throttle:uploads`, sender only) reads title/office/budget from a picked file
  with the same rules; the file is not stored, and AI answers are validated like user input (`ProposalAutofill`).
- Stored on the `local` disk = `backend/storage/app/private` (not web-reachable); served only through the
  authorized controller above.

## Configuration, headers, transport (A05 / A02)

| Control | Location |
|---|---|
| Security headers (nosniff, X-Frame-Options SAMEORIGIN, Referrer-Policy, Permissions-Policy, COOP, HSTS on HTTPS) | `backend/app/Http/Middleware/SecurityHeaders.php` |
| Content-Security-Policy for the SPA page | `backend/app/Http/Controllers/SpaController.php` |
| CORS: explicit origins from `CORS_ALLOWED_ORIGINS`/`FRONTEND_URL`, `*` filtered out, credentials on | `backend/config/cors.php` |
| Production fail-safe: forces `app.debug=false`, logs critical, `URL::forceHttps()` | `AppServiceProvider::configureProductionSafety()` |
| Project folder denied to Apache (Laragon vhost points at repo root) | `.htaccess` (repo root); only `backend/public` is served |
| JSON errors on the API, uniform v1 error format | `backend/bootstrap/app.php`, `backend/app/Exceptions/ApiExceptionHandler.php` |

Local `.env` intentionally has `APP_ENV=local`, `APP_DEBUG=true`, `SESSION_ENCRYPT=false`. Production needs
`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, https URLs.

## Logging and monitoring (A09)

`backend/app/Support/Audit.php` writes `audit_logs` (user, action, proposal, details capped at 4000 chars, IP,
user agent, request_id). Admin view: `Admin/AuditLogController` (filter by request, CSV export with formula cells
neutralised via `App\Support\Csv`, export audited as `audit_logs_exported`). Never put passwords, tokens or proposal
text in `details`.

Request tracing: `App\Http\Middleware\AssignRequestId` (prepended globally) generates a UUID per request (a client's
`X-Request-Id` is never trusted), puts it in Laravel `Context` (so audit entries, error logs, server log lines and
queued jobs carry it) and returns it as `X-Request-Id` (exposed in `config/cors.php`). The SPA shows its first 8
characters as the "Reference" on any 5xx (`frontend/src/lib/api.ts`).

Error logs: `App\Support\ErrorRecorder` is registered with `$exceptions->report()` in `bootstrap/app.php`, so only
reportable errors (unhandled 500s, failed jobs) are saved to `error_logs`; 4xx never are. It stores the exception,
masked message (`password=`, `token:`, `api_key=`, `Bearer …` → `[hidden]`), SQL with placeholders only for
`QueryException` (no bound values), URL without query string, route, user, IP, request_id, and a 25-frame trace
without arguments. Request bodies are never stored. Repeats of an open error are one row with `occurrences`. A failure
to record never changes the response (recursion guard + try/catch). Admin page `Admin/ErrorLogController`
(`role:admin`): list, detail with the same request's audit entries, resolve/reopen audited as `error_resolved` /
`error_reopened`. Pruned daily (`model:prune` in `routes/console.php`): resolved after 90 days, quiet for 180 days.
Tests: `tests/Feature/ErrorLogTest.php`, `tests/Feature/AuditTrailTest.php`.

## Third parties and data privacy (A08 / RA 10173)

- AI provider from `WGAD_AI_PROVIDER`: `ollama` (local, proposal stays on the machine; current default on this laptop)
  or `claude` (proposal text sent to Anthropic). The privacy notice on register/submit must match the provider.
- Breach check for passwords: `uncompromised()` sends only the first 5 chars of the SHA-1 hash (k-anonymity).

## Existing security tests

`backend/tests/Feature/HttpHardeningTest.php`, `Auth/*`, `Settings/PasswordUpdateTest.php`, `Api/V1/*`,
`ProposalWorkflowTest.php`. Add new regression tests next to the closest existing one.
