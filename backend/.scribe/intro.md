# Introduction

REST API (version 1) of the WGAD Flow GAD proposal scoring system: proposals, proponents and accounts.

<aside>
    <strong>Base URL</strong>: <code>http://127.0.0.1:8000</code>
</aside>

Every URL starts with `/api/v1`. Send `Accept: application/json` on every request.

**Authentication.** Log in with `POST /api/v1/auth/login` and send the returned `access_token` as `Authorization: Bearer <token>`. The token holds your abilities (for example `proposal:own:update`), so log in again after your role changes.

**Lists** are paginated (15 per page, `?page=2`), can be filtered (`?status=finished&title=*women*`), sorted (`?sort=-submittedAt`) and can include related data (`?include=proponent,office`).

**Documents** are Word `.docx` files sent as multipart form data (fields such as `data[attributes][title]` plus `file`). PHP only reads uploads from POST, so replace and update a document with `POST` and the field `_method=PUT` or `_method=PATCH`.

**Errors** always have the same shape: `{"errors": [{"status": 422, "message": "...", "source": "data.attributes.title"}]}`.

