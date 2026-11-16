# WGAD Scoring System: Mindoro State University, Bongabong Campus

Gender and Development (GAD) evaluation of project proposals using the HGDG **Project Design** checklist.
Proponents submit proposals, the GAD office assigns an evaluator, AI suggests a score for every checklist item,
the evaluator decides each final score, and the proponent gets the total, the HGDG rating, the GAD budget
attribution and a filled-in copy of the Excel checklist. Returned proposals can be revised and evaluated again.

| Part | Technology | Folder |
|------|------------|--------|
| API | Laravel 12, Sanctum (cookie sessions), PHPUnit | `backend/` |
| Web app | React 19, TypeScript, Vite 6, Tailwind 4 | `frontend/` |
| Database | MySQL 8 / MariaDB (SQLite for tests) | |
| AI-assisted scoring | Claude (Anthropic API) or a local model through Ollama, optional | |

In production Laravel serves the built React app, so the app and the API share one address.

## The GAD flow

| # | Step | Who |
|---|------|-----|
| 1 | Register as **Proponent** or **GAD Scorer**, choose the college/office, accept the data privacy notice (RA 10173). The account starts inactive. | anyone |
| 2 | Approve the account (the number of active scorers is limited, see Settings). The user is notified. | admin |
| 3 | Submit a proposal: title, college/office, proposed budget (PHP) and the Word **.docx** file. A pending proposal can still be withdrawn. | proponent |
| 4 | Assign a scorer. The proposal moves to *Now Grading*, the scorer is notified and the AI starts scoring in the background. | admin |
| 5 | Read the document (rendered file, detected sections, numbered lines) and accept or override each AI suggestion. Every click autosaves. | scorer |
| 6 | Return the proposal: total out of 20, HGDG rating, GAD budget attribution and the graded `.xlsx` are fixed and the proponent is notified. | scorer |
| 7 | View the results (printable) and download the graded checklist. If needed, submit a **revision**: the evaluation is kept in the history and the revised document goes back to step 4. | proponent |
| 8 | Reopen, unassign or archive proposals; dashboard, printable report by period and college/office, CSV export, audit trail. | admin |

### Scoring rules

- Evaluators score the sub-items (3.1, 6.2, …) and the main items without sub-items, using the values allowed by
  the "(possible scores: …)" text of the template.
- A main item with sub-items scores the **sum of its sub-items**, capped at its maximum (2). Total = sum of the 10 main items (max 20).
- AI results are suggestions only. Nothing counts toward the total until the evaluator accepts or overrides it.

| Total | HGDG rating | GAD budget attribution |
|-------|-------------|------------------------|
| below 4 | GAD is invisible | 0% |
| 4 – 7.99 | Conditional Pass (promising GAD prospects) | 25% |
| 8 – 14.99 | Gender-Sensitive | 50% |
| 15 – 19.99 | Gender-Responsive | 75% |
| 20 | Gender-Responsive (fully) | 100% |

*GAD budget = proposed budget × attribution.* The bands live in `backend/config/wgad.php` (`budget_attribution`)
and can be adjusted if the GAD office uses a different table.

The checklist is loaded from the GAD office's GAD Score Form, `backend/resources/templates/GAD-Score-Form.xlsx`.
When a proposal is returned, the system fills in a copy of that form (project details, each score under No / Partly yes / Yes,
element scores, comments, total and interpretation) and writes the GAD comment, e.g. *"Proposed project is gender-sensitive
with 13.5 GAD Score (Project passes the GAD test)."*, after `Comment:` under the GAD reviewer in the proposal's .docx.
Admin → GAD Checklist → **Reload from Excel template** reads it again (saved scores are kept).

### Who can do what

| | Proponent | GAD Scorer | Admin |
|---|:-:|:-:|:-:|
| Submit, withdraw (pending) and revise (returned) own proposals | ✓ | | |
| See own results and graded checklists, including earlier revisions | ✓ | | ✓ |
| Score proposals assigned to them, run / accept AI suggestions | | ✓ | ✓ |
| Assign scorers, reopen, unassign, archive, export | | | ✓ |
| Approve accounts, change roles and offices | | | ✓ |
| Colleges & offices, checklist, settings, audit logs, reports | | | ✓ |

Every rule is enforced by the API (role middleware and `ProposalPolicy`), not only hidden in the interface.

## Quick start (development on Laragon)

Requirements: PHP 8.2+ with `zip`, `fileinfo`, `mbstring`, `pdo_mysql`; Composer 2; Node.js 20+ (22 recommended); MySQL 8.

```bash
# 1. API
cd backend
composer install
cp .env.example .env          # skip if .env exists
php artisan key:generate      # skip if APP_KEY is set
```

Create the database (HeidiSQL / phpMyAdmin):

```sql
CREATE DATABASE wgad_laravel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

```bash
php artisan migrate --seed    # tables, colleges/offices, default accounts, checklist

# 2. Web app
cd ../frontend
npm install
cp .env.example .env

# 3. Run everything: API on :8000, queue worker, Vite on :5173
cd ../backend
composer dev
```

Open **http://localhost:5173**. Vite forwards `/api` and `/sanctum` to the API, so the session cookie stays same-origin.

### Default accounts

| Role | Email | Password |
|------|-------|----------|
| Admin | admin@wgad.gov.ph | WgadAdmin2024! |
| GAD Scorer | scorer@wgad.gov.ph | WgadScorer2024! |
| Proponent | sender@wgad.gov.ph | WgadSender2024! |

**Change these passwords at first login** (Settings → Password) or deactivate the accounts you do not need.
Running the seeder again never overwrites existing accounts or offices.

### First things to set up (as admin)

1. **Colleges & Offices**: the seeded list is a starting point. Check every name and code against the campus
   organisational chart, then rename, add or deactivate units.
2. **Settings**: university, campus and GAD office names (used on the login page, reports and e-mails), the
   maximum number of active scorers, and whether AI-assisted scoring is on.
3. **GAD Checklist**: confirm the items and allowed scores match the template in use.

## Configuration

`backend/.env` (see `.env.example` for every key):

| Key | Purpose |
|-----|---------|
| `APP_URL`, `FRONTEND_URL` | Public address. Both are the same address in production. `FRONTEND_URL` is used in e-mail links. |
| `SANCTUM_STATEFUL_DOMAINS` | Host(s) the browser uses, e.g. `gad.minsu.edu.ph` (add `:port` when not 80/443). |
| `WGAD_AI_PROVIDER` | `claude` (Anthropic API, paid, needs `ANTHROPIC_API_KEY`) or `ollama` (local model, free, proposals stay on campus). See *AI provider* below. |
| `ANTHROPIC_API_KEY`, `WGAD_AI_*` | AI-assisted scoring. Without a provider, scoring is manual. |
| `WGAD_OLLAMA_URL`, `WGAD_OLLAMA_CONTEXT` | Ollama address and context window in tokens (default 8192). |
| `WGAD_OLLAMA_GPU_LAYERS` | `99` puts the whole model on the GPU. On a 4 GB card this was about 3x faster than Ollama's own placement, and kept the model out of system RAM. If the GPU is short of memory at that moment, the request falls back to Ollama's placement. |
| `WGAD_MAX_ACTIVE_SCORERS` | Default scorer limit (overridden by Admin → Settings). |
| `WGAD_MAX_UPLOAD_KB` | Largest upload (default 10 MB). PHP `upload_max_filesize` / `post_max_size` must be higher. |
| `WGAD_MAIL_NOTIFICATIONS` | `true` to also e-mail workflow notifications (needs `MAIL_*` and a queue worker). |
| `MAIL_*` | SMTP for password reset links (and notifications). |

### AI provider

| | `claude` | `ollama` |
|---|---|---|
| Cost | Paid per use (Anthropic credits) | Free |
| Where the proposal goes | Sent to Anthropic | Stays on the machine running Ollama |
| Suggestion quality | Best | Lower: a small model misjudges more items, so evaluators must check every suggestion |
| Needs | API key from platform.claude.com | Ollama, the model (`ollama pull qwen3:4b`, 2.5 GB) and a GPU with 4 GB or more |

Both use the same rubric and answer checks (`app/Services/Gad/Ai/ScoringPrompt.php`), and either way only the
evaluator's decisions count. With Ollama, a proposal longer than the context window is refused instead of being cut
(about 20,000 characters at the default 8192 tokens). The privacy notice on the submit form follows the provider.
After changing the provider, run `php artisan optimize` (production) and restart the queue worker.

## Deploying to production

**Hostinger web hosting with automatic deploys from GitHub** (merge to `main` → tests → live): follow
[deploy/README.md](deploy/README.md). The steps below are for a server you manage yourself.

1. **Server**: PHP 8.2+ (extensions above), MySQL 8 or MariaDB 10.6+, Apache (or Nginx), HTTPS certificate,
   Node.js 20+ only on the machine that builds the web app.
2. **API**:
   ```bash
   cd backend
   composer install --no-dev --optimize-autoloader
   cp .env.example .env    # then edit: APP_ENV=production, APP_DEBUG=false, https URLs, DB_*, MAIL_*,
                           # SESSION_SECURE_COOKIE=true, SESSION_ENCRYPT=true, LOG_STACK=daily, LOG_LEVEL=warning
   php artisan key:generate          # first install only
   php artisan migrate --force
   php artisan db:seed --force       # first install only
   ```
3. **Web app**: `cd frontend && npm ci && npm run build` writes the app to `backend/public/spa`.
4. **Web server**: point the document root at **`backend/public`** (Apache uses the included `.htaccess`; enable
   `mod_rewrite`). On Laragon, add a virtual host whose root is `C:\laragon\www\wgad-laravel\backend\public`.
   Serve it over HTTPS only.
5. **Cache the configuration** (repeat after every change to `.env`): `php artisan optimize`.
6. **Queue worker** (needed for AI scoring and e-mails), kept running by a service manager:
   ```bash
   php artisan queue:work --tries=1 --timeout=60
   ```
   Linux: a Supervisor program. Windows: a service (e.g. NSSM) or a Task Scheduler task started at boot.
   Keep `WGAD_AI_TIMEOUT` (50 s) below the worker `--timeout`.
7. **Scheduler** (housekeeping: expired password resets, failed jobs): run `php artisan schedule:run` every minute
   (cron `* * * * * php /path/to/backend/artisan schedule:run`, or a Windows Task Scheduler task).
8. **Backups**: back up the database daily (`mysqldump wgad_laravel > wgad-YYYYMMDD.sql`) **and**
   `backend/storage/app` (uploaded proposals and graded workbooks). Test a restore at least once.

**Updating:** pull the new code, then
`composer install --no-dev --optimize-autoloader && php artisan migrate --force`,
`cd ../frontend && npm ci && npm run build`, `php artisan optimize` and `php artisan queue:restart`.

### Production checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, HTTPS, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`
- [ ] Default account passwords changed; colleges/offices and settings reviewed
- [ ] Queue worker and scheduler running; mail configured (password reset links)
- [ ] Database and `storage/app` backups scheduled and restore tested
- [ ] `.env` readable only by the web server user; never committed

## Security

- **Access control**: role middleware on every route group plus `ProposalPolicy` for each proposal (view, score,
  withdraw, revise, download). Self-registration cannot create admins; accounts need approval; deactivated
  users are signed out on their next request; admins cannot change their own role or status.
- **Sessions**: Sanctum cookie sessions with CSRF protection; changing a password signs out the account's other sessions.
- **Passwords**: in production at least 10 characters with upper- and lower-case letters, a number and a symbol.
- **Rate limits**: every API route; stricter limits on login (per account), registration, password reset, uploads and AI runs.
- **Headers**: `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, HSTS on HTTPS,
  and a Content Security Policy on the app page.
- **Files**: uploads are checked to be real `.docx` packages (not renamed files), size-limited, stored under random
  names in `storage/app/private`, and only served through authorised routes. The in-browser document preview is
  sanitised (no scripts, unsafe links or styles).
- **Exports**: CSV cells that start with `=`, `+`, `-` or `@` are neutralised (spreadsheet formula injection).
- **AI**: the proposal is treated as untrusted input in the prompt; only the evaluator's decisions count; admins
  can switch AI off; the privacy notice tells proponents whether their text goes to an outside AI service (Claude)
  or stays on the university's server (Ollama).
- **Accountability**: logins, failed logins, submissions, assignments, scoring, returns, revisions, exports,
  account, office and settings changes are written to the audit trail (Admin → Audit Logs, printable).

## Quality assurance

```bash
# API: 88 feature/unit tests (in-memory SQLite) and code style
cd backend && php artisan test && vendor/bin/pint --test && composer audit

# Web app: types, lint, formatting, production build, dependency audit
cd frontend && npm run types && npx eslint . && npm run format:check && npm run build && npm audit
```

GitHub Actions (`.github/workflows`) run all of the above on every push and pull request to `main` and `develop`.

## Code map

| Area | Location |
|------|----------|
| API routes (role groups, rate limits) | `backend/routes/api.php` |
| App page fallback (serves `public/spa`) | `backend/routes/web.php`, `app/Http/Controllers/SpaController.php` |
| Access rules | `backend/app/Policies/ProposalPolicy.php`, `app/Http/Middleware/EnsureRole.php` |
| Scoring rules, HGDG rating, budget attribution | `backend/app/Services/Gad/ScoreCalculator.php`, `app/Enums/GadRating.php` |
| Save scores, return, graded workbook | `backend/app/Services/Gad/ProposalGrader.php`, `ChecklistTemplate.php` |
| Revisions | `backend/app/Services/Gad/ProposalReviser.php` |
| Dashboard / report figures | `backend/app/Services/Gad/ProposalStatistics.php` |
| AI-assisted scoring | `backend/app/Services/Gad/Ai/`, `app/Jobs/ScoreCriterion.php` |
| Settings (admin-editable) | `backend/app/Support/Settings.php` |
| Audit trail | `backend/app/Support/Audit.php` |
| Security headers, rate limits, password policy | `backend/app/Http/Middleware/SecurityHeaders.php`, `app/Providers/AppServiceProvider.php` |
| MySQL reporting views, trigger, stored procedure | `backend/database/migrations/*reporting_views*` |
| React pages | `frontend/src/pages/{auth,sender,scoring,admin,settings}` |
| API client, forms, document sanitiser | `frontend/src/lib/api.ts`, `src/hooks/`, `src/lib/sanitize-html.ts` |

## Troubleshooting

| Symptom | Fix |
|---------|-----|
| Logged out right after logging in, or 419 errors | The browser's host must be in `SANCTUM_STATEFUL_DOMAINS`; use one address consistently. |
| Blank page at the site root | Run `npm run build` in `frontend/` and check that `backend/public/spa/index.html` exists. |
| "AI scoring is not configured" | Set `ANTHROPIC_API_KEY` (or `WGAD_AI_PROVIDER=ollama`), keep `WGAD_AI_ENABLED=true`, then `php artisan optimize`. |
| "Could not reach the local AI (Ollama)" | Start Ollama (it runs in the system tray on Windows), then press **Resume**. |
| Local AI is slow (more than 20 s per item) or the laptop freezes | Set `WGAD_OLLAMA_GPU_LAYERS=99` and close programs that use graphics memory (browsers, Teams). `ollama ps` should show the model 100% on the GPU. |
| "The local AI model … is not installed" / "ran out of memory" | `ollama pull <model>`; close other programs or lower `WGAD_OLLAMA_CONTEXT`. |
| AI run shows "paused" / stops responding | The queue worker is not running. Start it, then press **Resume**. |
| Upload rejected as too large | Raise `upload_max_filesize` and `post_max_size` in `php.ini` above `WGAD_MAX_UPLOAD_KB`. |
| Password reset e-mail never arrives | Configure `MAIL_*` (with `MAIL_MAILER=log` the link is written to `storage/logs`). |
