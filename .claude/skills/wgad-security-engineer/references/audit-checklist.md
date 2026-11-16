# Audit checklist (OWASP Top 10 2021 + ITP 314)

Run from the repo root unless noted. Each check: what to look for, how to find it, what "pass" means.
Record evidence (command output, file:line) for every item you mark pass or fail.

## Quick inventory

```bash
cd backend
php artisan route:list --except-vendor -v        # every route with its middleware
php artisan route:list --path=api/v1 -v
composer audit                                    # known-vulnerable PHP packages
cd ../frontend && npm audit --omit=dev            # known-vulnerable JS packages (runtime only)
```

## A01 Broken access control (IDOR, privilege escalation)

- Every route except login/register/forgot/reset/csrf/up is under `auth:sanctum`/`auth:api` and `active`.
  Pass: no authenticated-only route appears without them in `route:list -v`.
- Every controller action that takes `{proposal}`, `{user}`, `{office}` or similar authorizes that record.
  Find: `grep -rn "function .*(Proposal \$proposal" backend/app/Http/Controllers` and confirm `authorize`/`Gate::` in each.
- Role escalation: users cannot set their own `role`, `is_active`, `approved_at` (check `$fillable`, FormRequests,
  `ProfileUpdateRequest`). Register may only pick roles offered by the server, never `admin`.
- Test pattern: sender B → GET/PUT/DELETE sender A's proposal = 403 and an `access_denied` audit row.

## A02 Cryptographic failures

- Passwords hashed (`'hashed'` cast); no `md5`/`sha1` for secrets: `grep -rniE "md5\(|sha1\(" backend/app`.
- `APP_KEY`, `JWT_SECRET` set and not committed: `git log -p --all -S "APP_KEY=base64" -- '*.env*'` should only show `.env.example` placeholders.
- Production: HTTPS forced, HSTS, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`.

## A03 Injection and XSS

- Raw SQL: `grep -rnE "DB::(raw|select|statement)|whereRaw|orderByRaw|selectRaw|havingRaw" backend/app`.
  Pass: no user input concatenated; values passed as `?` bindings.
- XSS: `grep -rn "dangerouslySetInnerHTML\|innerHTML\s*=" frontend/src`. Pass: only `document-viewer.tsx`, fed by `sanitizeHtml`.
- Blade/email templates: `grep -rn "{!!" backend/resources` and justify each.
- Command/shell: `grep -rnE "exec\(|shell_exec|system\(|passthru|proc_open|Process::" backend/app`.
- Prompt injection: model output never changes state without a human accept; parsed output is validated.

## A04 Insecure design

- Rate limits on login, auth forms, uploads, AI, exports (see controls map).
- Business rules enforced on the server (status transitions, scorer assignment limits, who may revise).
- Uploads: `.docx` only, size capped, `ValidDocx`, private disk, served through an authorized controller.

## A05 Security misconfiguration (ITP 314 items)

- `APP_DEBUG=false` and `APP_ENV=production` in production; fail-safe in `AppServiceProvider`.
- `.env` not reachable: with the app running, `curl -s -o /dev/null -w "%{http_code}" http://wgad-laravel.test/backend/.env` = 403.
- Web root = `backend/public`.
- CORS: `allowed_origins` has no `*` while `supports_credentials` is true.
- DB user is not `root` with an empty password in production.
- Headers present: `curl -sI http://127.0.0.1:8000/up` shows `X-Content-Type-Options`, `X-Frame-Options`,
  `Referrer-Policy`, `Permissions-Policy`; the SPA page has a `Content-Security-Policy`.
- Directory listing off (`Options -Indexes`).

## A06 Vulnerable and outdated components

`composer audit`, `npm audit --omit=dev`. Report package, advisory, severity, fixed version. Upgrade only with the
user's approval and run the full test suite after.

## A07 Identification and authentication failures

- Password rules, history, breach check (controls map).
- Session regenerated on login; token regenerated on logout; inactive users kicked out.
- Login errors do not reveal whether the e-mail exists; password reset response is identical for unknown e-mails.
- Lockout after repeated failures, logged as `login_locked_out`.
- SPA keeps no auth token in `localStorage`/`sessionStorage`:
  `grep -rn "localStorage\|sessionStorage" frontend/src` (sidebar and appearance preferences are fine).
- JWT (v1): short TTL, refresh/invalidate on logout, abilities checked per action.

## A08 Software and data integrity failures

- Mass assignment: `grep -rn "\$request->all()\|->fill(\$request" backend/app` should be empty; models use `$fillable`.
- Queue jobs re-check authorization and record state rather than trusting the payload.
- No `unserialize()` on user data: `grep -rn "unserialize(" backend/app`.

## A09 Security logging and monitoring failures

- Logged: login, lockout, logout, access_denied, role/approval changes, proposal submit/score/reopen/archive, settings changes.
- Not logged: passwords, tokens, API keys, full proposal text.
- Admin can view and filter audit logs; logs rotate (`LOG_STACK=daily` in production).

## A10 Server-side request forgery

- Outbound calls only to configured hosts (`WGAD_OLLAMA_URL`, Anthropic API, haveibeenpwned range API, SMTP).
- No user-supplied URL is fetched by the server: `grep -rnE "Http::(get|post)|file_get_contents\(|curl_init" backend/app`.
- Links inside uploaded documents are rendered, never fetched by the server.

## Data privacy (RA 10173)

- Consent checkbox on register; privacy notice matches the active AI provider.
- Users see only what their role needs (senders see their own proposals; scorers see assigned ones).
- Backups and exports contain personal data: document who can download them.
