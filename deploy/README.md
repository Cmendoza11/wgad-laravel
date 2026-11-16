# Deploying WGAD Flow to Hostinger (GitHub auto-deploy)

The live site updates itself from GitHub. Nobody uploads files by hand:

```
feature branch ──pull request──> tests + lint run on GitHub (validation)
                                   │ merge
                                   ▼
main ──> "tests" workflow ──passes──> "deploy" workflow ──SSH──> Hostinger
                                        builds the React app and the PHP packages,
                                        uploads them, runs the migrations, goes live
```

- `.github/workflows/tests.yml` and `lint.yml`: run on every pull request and every push to `main`.
- `.github/workflows/deploy.yml`: runs only after `tests` passes on `main` (or by hand: Actions → deploy → Run workflow).
- `deploy/hostinger/release.sh`: what the workflow runs on the server. Each deploy goes to its own folder and the
  site switches over only when everything worked; the last 3 releases are kept.
- Settings live in **GitHub secrets**, not in a file on the server: the workflow writes the server's `.env` from
  `deploy/env.production.example` and the secrets on every deploy.

## 1. Buy the hosting (Hostinger Web Hosting, Premium)

1. hostinger.com → Web Hosting → **Premium** → choose the billing period (1 month is possible; it costs more per
   month than the long plans) → pay.
2. hPanel → **Billing** → turn **auto-renewal off** if the site should only run for that period.
3. Create the website (hPanel → Websites → Add website). Use your domain, or the free temporary
   `*.hostingersite.com` address. Write the address down: it is the `APP_DOMAIN` below.
4. hPanel → **Security → SSL**: make sure the address has an SSL certificate (sign-in only works over HTTPS).

## 2. Prepare the hosting account (hPanel)

1. **Advanced → PHP Configuration**: PHP **8.3**. Under PHP extensions keep `intl`, `zip`, `gd`, `fileinfo`,
   `pdo_mysql` and `sodium` on.
2. **Databases → MySQL Databases**: create a database and a user with a long random password. Write down the full
   names (they start with your account id, e.g. `u123456789_wgad`).
3. **Advanced → SSH Access**: enable SSH. Write down the **IP**, **port** (usually `65002`) and **username**.

## 3. A deploy key for GitHub

On your laptop (PowerShell), make a key used only for deploying:

```powershell
ssh-keygen -t ed25519 -C "wgad-github-deploy" -f "$HOME\.ssh\wgad_deploy" -N '""'
Get-Content "$HOME\.ssh\wgad_deploy.pub"
```

hPanel → Advanced → SSH Access → **SSH keys** → add the `.pub` text shown. The other file (`wgad_deploy`, no
extension) is the private key: it goes only into GitHub (next step), never into the repository or a chat.

## 4. Secrets and variables on GitHub

Repository → Settings → Secrets and variables → Actions. Or with the GitHub CLI, from the project folder (each
`gh secret set NAME` asks for the value, so it does not end up in your shell history):

| Name | Kind | Value |
|---|---|---|
| `APP_DOMAIN` | **variable** | the site address, e.g. `wgadflow.hostingersite.com` (no `https://`) |
| `SSH_HOST_FINGERPRINT` | **variable** | hPanel → SSH Access → "Host key fingerprint (ED25519)", e.g. `SHA256:…`: the deploy refuses any other server |
| `SSH_HOST` | secret | SSH IP from hPanel |
| `SSH_PORT` | secret | SSH port from hPanel (usually `65002`) |
| `SSH_USER` | secret | SSH username from hPanel |
| `SSH_PRIVATE_KEY` | secret | contents of `~/.ssh/wgad_deploy` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | secret | from step 2.2 |
| `DB_HOST` | secret, optional | only if hPanel shows a host other than `localhost` |
| `WGAD_AI_API_KEY` | secret, optional | Gemini key for the WGAD Assistant |
| `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | secret, optional | e-mail for password resets and codes (Hostinger e-mail: `smtp.hostinger.com`) |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | secret, optional | Sign in with Google |

```powershell
gh variable set APP_DOMAIN
gh secret set SSH_HOST
gh secret set SSH_PORT
gh secret set SSH_USER
Get-Content "$HOME\.ssh\wgad_deploy" -Raw | gh secret set SSH_PRIVATE_KEY
gh secret set DB_DATABASE
gh secret set DB_USERNAME
gh secret set DB_PASSWORD
gh secret set WGAD_AI_API_KEY
```

## 5. First deploy

GitHub → **Actions → deploy → Run workflow** (branch `main`). The log ends with the site's health check and the
cron line for the next step. The first deploy also:

- creates the tables and the GAD checklist, and the starting accounts with **random passwords that must be changed
  at the first sign-in**. Read them once: `ssh -p <port> <user>@<ip> "cat ~/wgad/shared/initial-accounts.txt"`
- points `public_html` at the app (Hostinger's default page is kept as `public_html.bak-…`).

## 6. Cron job (once)

hPanel → Advanced → **Cron Jobs** → Custom → every minute, the command printed at the end of the deploy log, like:

```
/opt/alt/php83/usr/bin/php /home/u123456789/wgad/current/artisan schedule:run
```

It runs the WGAD Assistant's queue (AI scoring starts within about a minute) and the daily housekeeping.

## Everyday work

1. Work on a feature branch, push it, open a pull request to `main`.
2. Wait for **tests** and **linter** to pass on the pull request; review.
3. Merge. `tests` runs on `main`, then `deploy` puts it live. The Actions tab shows every deploy.

Changing a setting (e.g. the Gemini key): update the GitHub secret, then Actions → deploy → Run workflow.
Undoing a bad change: revert the commit on `main` (a pull request with `git revert`); the revert deploys like any change.

## When the hosting period ends

Export the database first if you need the data: hPanel → Databases → phpMyAdmin → Export. Uploaded proposals and
graded files are in `~/wgad/shared/storage/app` (hPanel → File Manager → compress → download).
