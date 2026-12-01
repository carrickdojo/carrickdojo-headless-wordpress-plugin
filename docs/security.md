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

Deleting the plugin removes its options, secrets, roles and the audit table. Deactivating keeps them.
