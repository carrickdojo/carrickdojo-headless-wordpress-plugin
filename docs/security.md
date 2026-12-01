# Security

How the Dojo Club plugin keeps the club's WordPress closed, and how the club site talks to it. This is a club for children, so the default is: shut.

Code: `includes/secrets.php`, `includes/rest.php`, `includes/hardening.php`, `includes/roles.php`, `includes/audit.php`.

## The model

WordPress is **headless**: nobody visits it as a website. People use `wp-admin` to run the club, and the club site's server (on Vercel) talks to the plugin through the REST API. Everything else is closed.

## The secrets

There are two: **live** and **test**. The club site's server sends one in the `X-Dojo-Secret` header with every request.

- The secret that matched decides the **scope**: `live` or `test`. Test data must never touch live data, so every query is limited to the request's scope.
- A secret is 64 random letters and digits, made by **Dojo Club > Settings > Secrets** (Webmaster or Administrator).
- It is shown **once**, when made. Only its SHA-256 hash is stored (in the `dojo_club_secrets` option), so reading the database does not reveal it.
- Regenerating a secret stops the old one working at once. Then put the new one in the club site's settings.
- A wrong or missing secret gets a plain `401 Not allowed`, giving nothing away.
- Never commit a secret, paste it in a chat or log it. If one is exposed, regenerate it.

## The REST API

- Address: `https://<cms site>/json/dojo/v1/<route>`. The prefix is `json` (not WordPress's `wp-json`). It needs pretty permalinks (Settings > Permalinks: not "Plain"). Without them use `?rest_route=/dojo/v1/<route>`.
- **Every route needs the secret. There are no public routes.**
- Responses are sent `Cache-Control: private, no-store`.

| Route | What it does |
| --- | --- |
| `GET /dojo/v1/stadas` | Returns the plugin version, the club name and the scope of the secret used. For testing the connection. No personal data. |
| `GET /dojo/v1/seisiuin` | The sessions, oldest first, including cancelled ones (`status` says so) and one-offs (`oneoff: true`). Optional `?from=YYYY-MM-DD&to=YYYY-MM-DD`, for a calendar month. |
| `GET /dojo/v1/seisiuin/anocht` | Tonight's session (by the club's timezone), or `null`. |
| `GET /dojo/v1/seisiuin/YYYY-MM-DD` | One session by its date, or `404`. |
| `POST /dojo/v1/rochtain/isteach` | Sign in with a session code (`{"code": "RED-FOX"}`). Returns a token (shown once), the kind (`member`, `mentor`, `screen`) and the session. A wrong, expired or cancelled-session code gets `401`. Too many failures get `429`. |
| `POST /dojo/v1/rochtain/amach` | Sign out. Send the token in `X-Dojo-Token`. |
| `GET /dojo/v1/rochtain/mise` | Who the token says you are: kind, session, seconds left. `401` if the token is gone, expired, idle too long, or its session was cancelled. |

Test it (replace `SECRET`):

```
curl -s -H "X-Dojo-Secret: SECRET" https://cms.carrickdojo.com/json/dojo/v1/stadas
```

Expected: JSON with `"scope":"live"` or `"scope":"test"`. Without the header: `401`.

## What is closed

| Door | How it is closed |
| --- | --- |
| Public website (front page, posts, search) | Anyone not signed in gets a plain `404`. |
| WordPress's own REST routes (including the users list) | `401` for anyone not signed in. Only `/dojo/v1/` stays reachable, behind the secret. |
| XML-RPC | Switched off (`xmlrpc.php` answers `405`). |
| Sitemaps | Switched off (they list posts and authors). |
| Login page hints | The error never says whether the username or the password was wrong. |
| REST address advertising | Removed from page heads and headers. |

Security headers are added to every page and REST answer: `X-Content-Type-Options: nosniff`, `Referrer-Policy`, and a `Permissions-Policy` that switches off camera, microphone and location.

The headless theme must not be active: it would clash with these rules, and the plugin replaces its job.

## Session codes and tokens

- Session codes are kept only as a keyed hash (HMAC with the site's salt), so reading the database does not reveal them. They work on one session day only. See `data.md`.
- Sign-in tokens are random (256 bits) and kept only as a SHA-256 hash. They end with the session day, after an hour unused, or when the session is cancelled.
- **Guessing is limited**: 20 failed sign-ins in about 15 to 30 minutes lock sign-in for that scope (no IP address needed). Expiry is checked on every read, so privacy never depends on the cleanup job.
- Nothing records who signed in or when a code was used. The audit log records codes being made or deleted (counts only).

## Roles and permissions

Code checks **permissions**, never role names. For now there are five:

| Permission | Lets you | Held by |
| --- | --- | --- |
| `dojo_manage_settings` | Change the club settings | Champion, Webmaster |
| `dojo_manage_secrets` | Regenerate the live and test secrets | Webmaster |
| `dojo_view_audit` | Read the audit log | Champion, Safeguarding Officer |
| `dojo_manage_years` | Create (New Year), edit, end and delete dojo years | Champion, Webmaster |
| `dojo_manage_sessions` | Cancel, reinstate, move and edit sessions, and add one-off sessions | Champion, Webmaster, Technical Mentor, Mentor |

The built-in **Administrator** role gets all five, because WordPress cannot stop an administrator granting themselves anything. Roles: Champion, Safeguarding Officer, Technical Mentor, Mentor, Volunteer, Committee, Webmaster. One person can hold several. The Webmaster cannot read the audit log: the log is what keeps that role accountable.

Not built yet: the guard rails (nobody changes their own roles; only the Champion or Safeguarding Officer grants registry access), passkey two-factor, rate limiting.

## The audit log

A table (`{wp_prefix}dojo_audit`) records important actions: plugin activated, settings changed (which fields, never the values), secret regenerated (which scope, never the secret).

- Each entry has a **summary** that names a role, never a person, and a **private detail** naming the user.
- Entries are **chained**: each stores a hash of itself and the previous entry. If an entry is edited or removed, the chain breaks and **Dojo Club > Audit log** shows "Chain check FAILED" with the entry number. This makes tampering visible, not impossible.
- Never put a secret, code or password in an audit entry.

## Settings

**Dojo Club > Settings**: club name, session day, start and end time, timezone, venue, contact details, capacity (default 50) and ninjas per mentor (default 13). Other dojos meet at other times and places, so none of this is fixed in code. Times start empty. The lower of capacity and ratio always applies.

## Uninstall

Deleting the plugin removes its options, secrets, roles, tables (audit log, years, sessions, codes, tokens and failed sign-in counts) and the cleanup job. Deactivating keeps the data and only stops the cleanup job.
