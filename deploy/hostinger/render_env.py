"""Build the server's .env from deploy/env.production.example and the values in the environment.

    APP_DOMAIN=example.com DB_PASSWORD=... python3 render_env.py deploy/env.production.example > .env.next

__DOMAIN__ becomes APP_DOMAIN. Every KEY=... line whose KEY is set (and not empty) in the environment gets that
value; the rest keep the template's value. Runs on the GitHub runner, where the values come from repository secrets.
"""

import os
import re
import sys

ALLOWED = {
    "DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD",
    "WGAD_AI_API_KEY", "WGAD_AI_MODEL", "WGAD_MAIL_NOTIFICATIONS",
    "MAIL_MAILER", "MAIL_HOST", "MAIL_PORT", "MAIL_USERNAME", "MAIL_PASSWORD", "MAIL_ENCRYPTION", "MAIL_FROM_ADDRESS",
    "GOOGLE_CLIENT_ID", "GOOGLE_CLIENT_SECRET",
}


def quote(value: str) -> str:
    """A .env value that phpdotenv reads back exactly: single quotes are literal (no escapes, no ${} expansion)."""
    if "\n" in value or "\r" in value:
        raise SystemExit("a secret contains a line break; remove it")
    if "'" not in value:
        return f"'{value}'"
    escaped = value.replace("\\", "\\\\").replace('"', '\\"').replace("$", "\\$")
    return f'"{escaped}"'


def main() -> None:
    domain = os.environ.get("APP_DOMAIN", "").strip().lower()
    if not re.fullmatch(r"[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+", domain):
        raise SystemExit("APP_DOMAIN must be a plain domain such as wgadflow.com (no https://, no slash)")

    out = []
    with open(sys.argv[1], encoding="utf-8") as template:
        for line in template.read().splitlines():
            line = line.replace("__DOMAIN__", domain)
            match = re.match(r"^([A-Z0-9_]+)=", line)
            if match and match.group(1) in ALLOWED:
                value = os.environ.get(match.group(1), "")
                if value != "":
                    line = f"{match.group(1)}={quote(value)}"
            out.append(line)

    # Mail goes out over SMTP as soon as a mail server is configured.
    if os.environ.get("MAIL_HOST") and not os.environ.get("MAIL_MAILER"):
        out = ["MAIL_MAILER=smtp" if l.startswith("MAIL_MAILER=") else l for l in out]

    for key in ("DB_DATABASE", "DB_USERNAME", "DB_PASSWORD"):
        if not os.environ.get(key):
            raise SystemExit(f"the {key} secret is missing")

    sys.stdout.write("\n".join(out) + "\n")


if __name__ == "__main__":
    main()
