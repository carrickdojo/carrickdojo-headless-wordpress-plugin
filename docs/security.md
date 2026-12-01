# Security

How the Dojo Club plugin keeps the club's WordPress closed, and how the club site talks to it. This is a club for children, so the default is: shut.

Code: `includes/secrets.php`, `includes/rest.php`, `includes/hardening.php`, `includes/roles.php`, `includes/audit.php`, and for the staff second step `includes/totp.php`, `includes/second-step.php`, `includes/second-step-login.php`, `includes/admin-second-step.php`.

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
| WordPress's own REST routes (including the users list) | `401` (`dojo_rest_closed`) for anyone not signed in. Only `/dojo/v1/` stays reachable, behind the secret. This also closes Wasmer's magic-login route (`/wasmer/v1/magiclogin`, reached as `/?rest_route=/wasmer/v1/magiclogin`), on purpose: it would skip the second step. Sign in at `wp-login.php` only. |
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

## The second step (signing in to wp-admin)

After the password, a person with a second step also gives a 6-digit code from an authenticator app (TOTP, RFC 6238: SHA-1, 6 digits, 30 seconds), or one recovery code. It is a box on the login page, "Second step code": people without a second step leave it empty. Code: `totp.php` (the arithmetic), `second-step.php` (the rules and storage), `second-step-login.php` (the login page), `admin-second-step.php` (the screen).

- **Who and where.** Anyone signed in can set it up at **Users > Second step** (**Profile > Second step** for people who can't manage users). The four roles (Safeguarding Officer, Champion, Webmaster, Technical Mentor) are **warned** with a notice and a Health row until they have one. Nobody is blocked yet. Someone already signed in is not interrupted: the code is asked for at the next sign-in.
- **Set-up.** The screen shows the secret as text and as an `otpauth://` link. There is **no QR code**: drawing one needs an outside library, which is more code to trust. The second step turns on only after the first code from the app is entered correctly, which proves the app and the site agree.
- **Check a code.** On the screen, a box that says whether the app is working, and whether the phone's clock is about 30 seconds fast or slow. It signs nothing in and does not use the code up.
- **The secret is encrypted, not hashed**, because the site must read it back to work out the code. It uses libsodium's `secretbox`, with a key made from the WordPress salts (`AUTH_KEY` and `AUTH_SALT` in `wp-config.php`, which are not in the database) and the person's user number. Reading only the database reveals nothing. It lives in user meta (see `data.md`).
- **Salts.** If the salts are changed, every stored secret becomes unreadable. The sign-in says so and asks for a recovery code. Recovery codes are hashed without the salt, so they still work. The person then sets up again, or someone resets theirs. Health warns if the salts are not set properly and shows how many secrets can't be read. Don't change the salts without telling the staff.
- **Codes.** One step either side of "now" is accepted (clock drift). A code can't be used twice: the last accepted step is kept, and an older or equal one is refused. 5 wrong codes in a row pause **app codes** for that account for 15 minutes. Recovery codes still work during a pause. The code is only checked **after the password is right**, so a stranger can't use this to lock someone out.
- **Recovery codes.** 8, each 12 letters and digits (about 59 bits), shown **once** on a printable page and stored only as SHA-256 hashes. Each works once and is removed. Making new codes, and turning the second step off, both need a current app code or recovery code. Using one at sign-in leaves a one-time notice with how many are left.
- **Side doors.** XML-RPC is closed (`hardening.php`). Hosting magic-login links are closed too (see "What is closed"). **Application passwords** (a sign-in to the REST API that would skip the second step) are off for the four roles and for anyone with a second step on. The club site does not use them: it uses the `X-Dojo-Secret` header.
- **Reset.** A lost phone with no recovery codes: someone holding `dojo_reset_second_step` resets it from the list on the Second step screen. **Never your own** (use Turn off, which asks for a code). It is written to the audit log. *Later:* a second person confirms.
- **If the only person who can reset is locked out**, the host-level fallback is to delete that person's rows `dojo_totp_%` from the `usermeta` table: with WP-CLI (run from the WordPress folder that holds `wp-config.php`): `wp user meta delete <user> dojo_totp_secret`, or with the host's database tool: `DELETE FROM wp_usermeta WHERE user_id = <number> AND meta_key LIKE 'dojo_totp_%';` (the table prefix may differ). Which of these the host offers is not confirmed.
- **32-bit PHP.** The host (Wasmer) runs a 32-bit PHP: whole numbers stop at about 2 billion and `pack()` formats `J`, `P`, `q`, `Q` are an error. `totp.php` writes the step as two 32-bit halves. Health shows the word size.
- **Errors fail closed.** If an unexpected PHP error happens while checking a code, the error class and message go to the server's error log (never a code or secret), nothing is changed, and the person sees a clear message instead of a blank "critical error" page. At sign-in they are not let in.
- **Not covered.** A fake login page can relay a code (this is the known weakness of app codes, which passkeys would resist). The Check a code and sign-in counters can be raced by two requests at the same instant, which allows at most a few extra guesses at a 6-digit code.
- **Testing.** The arithmetic was checked against the RFC 6238 published test codes (the secret `12345678901234567890`, with six-digit codes `287082` at time 59, `081804` at 1111111109, `050471` at 1111111111, `005924` at 1234567890, `279037` at 2000000000 and `353130` at 20000000000). The rules (replay, pause, recovery codes, salt change, reset, login) were checked with a throwaway script and a pretend WordPress that is **not kept in the repo**. A real test suite is an open suggestion (see `AGENTS.md`).

## Roles and permissions

Code checks **permissions**, never role names. For now there are six:

| Permission | Lets you | Held by |
| --- | --- | --- |
| `dojo_manage_settings` | Change the club settings | Champion, Webmaster |
| `dojo_manage_secrets` | Regenerate the live and test secrets | Webmaster |
| `dojo_view_audit` | Read the audit log | Champion, Safeguarding Officer |
| `dojo_manage_years` | Create (New Year), edit, end and delete dojo years | Champion, Webmaster |
| `dojo_manage_sessions` | Cancel, reinstate, move and edit sessions, and add one-off sessions | Champion, Webmaster, Technical Mentor, Mentor |
| `dojo_reset_second_step` | Reset another person's second step (never your own) | Champion, Safeguarding Officer, Webmaster, Technical Mentor |

The built-in **Administrator** role gets all six, because WordPress cannot stop an administrator granting themselves anything. Roles: Champion, Safeguarding Officer, Technical Mentor, Mentor, Volunteer, Committee, Webmaster. One person can hold several. The Webmaster cannot read the audit log: the log is what keeps that role accountable.

Not built yet: the guard rails (nobody changes their own roles; only the Champion or Safeguarding Officer grants registry access), wp-login protections (lockout for wrong passwords, strong passwords, idle timeout), a second person confirming a second-step reset, and rate limiting.

## The audit log

A table (`{wp_prefix}dojo_audit`) records important actions: plugin activated, settings changed (which fields, never the values), secret regenerated (which scope, never the secret), years created, updated, ended and deleted, sessions added, updated, moved, cancelled and reinstated (including bulk), codes made and deleted (counts only), the cleanup job, and the second-step events below.

- Each entry has a **summary** that names a role, never a person, and a **private detail** naming the user.
- Entries are **chained**: each stores a hash of itself and the previous entry. If an entry is edited or removed, the chain breaks and **Dojo Club > Audit log** shows "Chain check FAILED" with the entry number. This makes tampering visible, not impossible.
- Second-step events are logged (turned on, turned off, new recovery codes, a recovery code used to sign in, a reset, and the moment a pause starts after too many wrong codes). Never every wrong try, so the log can't be flooded.
- Never put a secret, code or password in an audit entry.

## Settings

**Dojo Club > Settings**: club name, session day, start and end time, timezone, venue, contact details, capacity (default 50) and ninjas per mentor (default 13). Other dojos meet at other times and places, so none of this is fixed in code. Times start empty. The lower of capacity and ratio always applies.

## Uninstall

Deleting the plugin removes its options, secrets, roles, tables (audit log, years, sessions, codes, tokens and failed sign-in counts), every person's second-step data in user meta, and the cleanup job. Deactivating keeps the data and only stops the cleanup job.
