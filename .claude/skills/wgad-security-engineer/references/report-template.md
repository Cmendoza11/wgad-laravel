# Security report template

Use this shape. Drop sections that do not apply; never invent findings to fill them.

```markdown
# WGAD Flow Security Review: <scope>

**Date:** YYYY-MM-DD · **Commit:** <short sha> · **Reviewer:** Claude (AI-assisted), reviewed by <student name>
**Scope:** <diff / feature / endpoints / full application>  ·  **Environment:** local (Laragon), APP_ENV=<value>

## Summary
<2-4 sentences: overall posture, number of findings by severity, most important action.>

| Severity | Count |
|---|---|
| Critical | 0 |
| High | 0 |
| Medium | 0 |
| Low | 0 |
| Info | 0 |

## Findings

### WGAD-SEC-001: <short title>
- **Severity:** High · **OWASP:** A01 Broken Access Control · **Status:** Open | Fixed in <sha>
- **Location:** `backend/app/Http/Controllers/...php:42`
- **Evidence:** <code excerpt or request/response with status code>
- **Impact / scenario:** <who can do what to whom>
- **Fix:** <what changed or should change>
- **Verification:** `php artisan test --filter=<TestName>` → passes; request now returns 403.

## Controls verified
| Control (ITP 314 / OWASP) | Evidence | Result |
|---|---|---|
| Strong password rules | `AppServiceProvider.php:51`, `PasswordUpdateTest` | Pass |
| ... | ... | ... |

## Commands run
<command → short real output, including failures>

## Not covered / limitations
<what was not tested and why, e.g. production server config, HTTPS certificate, load testing>
```

## Severity guide

- **Critical:** unauthenticated access to data or accounts, remote code execution, leaked secrets.
- **High:** a logged-in user can read/change other users' proposals or escalate role; stored XSS.
- **Medium:** missing rate limit on an abusable endpoint, sensitive data in logs, weak production config.
- **Low:** missing header, verbose error in non-production, minor information disclosure.
- **Info:** hardening suggestion with no current exploit path.
