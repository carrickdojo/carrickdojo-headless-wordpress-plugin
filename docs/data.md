# Data

The plugin's database tables, and the rules every table follows. Code: `includes/tables.php`, `includes/scope.php`, `includes/audit.php`. The rules behind them are in section 15 of `design.md`.

Table names start with WordPress's prefix (usually `wp_`), then `dojo_`.

## Scope: live and test

Every club-data row has a `scope`: `live` or `test`. The secret the club site sends decides the scope of a request (see `security.md`), so test data can never touch live data.

- Every query on a scoped table adds `scope_where()` to its `WHERE`. With no scope set it matches nothing, so a forgotten scope returns no rows, never the wrong ones.
- Saving a row uses `scope_require()`, which stops with an error if no scope is set.
- In wp-admin, the screen sets the scope (a "test" choice on forms), not a secret.
- There is no separate "test" flag: the scope is the flag. The same date or name can exist once live and once test.

## Tables

### `dojo_years`: a dojo year, such as `2026-27`

| Column | Meaning |
| --- | --- |
| `id` | Row number |
| `scope` | `live` or `test` |
| `name` | For example `2026-27`. Unique per scope. |
| `starts_on`, `ends_on` | First and last day of the year |
| `halves` | The halves of the year, as JSON text (display and generation only) |
| `breaks` | School holidays and closures, as JSON text (used to generate sessions) |
| `status` | `active`, or `archived` once the year is ended |

### `dojo_sessions`: one club session

| Column | Meaning |
| --- | --- |
| `id` | Row number |
| `scope` | `live` or `test` |
| `year_id` | The dojo year it belongs to |
| `session_on` | The date. Unique per scope, so generating a year twice can't create duplicates. |
| `start_time`, `end_time` | `HH:MM`. Empty means "use the club settings". |
| `venue_name` | Empty means "use the club settings" |
| `status` | `planned`, `cancelled` or `changed` (moved). There are no drafts. |
| `topic` | Optional |
| `is_oneoff` | 1 for a session added by hand (see below), 0 for a regular one |

### How years and sessions work

Code: `includes/years.php` (logic), `includes/admin-years.php` and `includes/admin-sessions.php` (screens), `includes/rest-sessions.php` (API).

1. **New Year** (Champion, Webmaster): enter a name, the dates, two halves and the breaks (date ranges), then **Create year and sessions**. A **Live / Test** switch at the top chooses the scope. The year and its sessions are created together, as `planned`:
   - **Every club weekday** (set on the Settings page) between the year's dates, skipping the breaks; or
   - **Take the dates from an earlier year**: each regular session of that year (not one-offs, not cancelled ones) moved forward 52 weeks (364 days), so the weekday stays the same. Dates that fall in the new year's breaks or outside the new year are left out. A link on the screen also fills in the form from an earlier year, with its dates, halves and breaks moved forward.
   - Creating is safe to repeat: a date that already has a session in that scope is left alone.
2. **Failed saves keep what you typed.** If the form is refused, it is shown again filled in, with the reason. (The values are kept for ten minutes, for you only, then forgotten.)
3. **Editing a year** (the Edit button on End Year) changes only the year's name, dates, halves and breaks. It never adds or removes sessions, and the new dates must still contain all its sessions.
4. **End Year** (Champion, Webmaster): **End year** archives a year. It is refused while the year has future sessions that are not cancelled: cancel them first. An ended year no longer takes one-off sessions. **Delete** removes a year **and all its sessions**, for a year created by mistake. You must type the year's name. (Once attendance or polls hang off sessions, deleting will be refused for a year that has any.)
5. **Sessions screen** (Champion, Webmaster, Technical Mentor, Mentor):
   - It shows the year's sessions with their effective time and venue, the next session, and filters: upcoming, past or all dates, and regular or one-off.
   - **Edit** a session's topic, times and venue. The fields start with the club's defaults. A value equal to the default is saved as empty, meaning "use the club settings", so a later change on the Settings page still reaches the session.
   - **Cancel**, **reinstate** and **move** one session (a moved session becomes `changed`). Tick several sessions and use **Cancel ticked** or **Reinstate ticked** to do many at once. A session in the wrong state is skipped. One audit entry covers the whole batch.
   - **Add one-off session**: any date inside an **active** year, with optional topic, times and venue, and a **Real / Test** choice. The choice is the scope: a Test session needs an active Test year, and is only seen with the test secret. One-offs are flagged and never copied into the next year.
6. **API:** the club site reads sessions through `GET /dojo/v1/seisiuin` (see `security.md`) and draws them as a calendar. Cancelled sessions are included with `status: "cancelled"`, so the calendar can show them. Each session says `oneoff`. A blank time or venue falls back to the club settings. There is no public message.
7. Every change is written to the audit log by kind and date (never anything personal).
8. **Creating a Test year from a Live year.** With Test data showing, New Year can also take its dates from a **Live** year (and the "fill in the form" link offers the latest Live year when Test has none). Dates are only ever copied from Live into Test, never the other way, and only dates are read.

### Session codes and sign-in

Code: `includes/words.php`, `codes.php`, `access.php`, `rest-access.php`, `admin-codes.php`.

1. **Codes screen** (Champion, Webmaster, Technical Mentor, Mentor): lists the next 12 sessions that are still on, with how many codes each has. **Make codes and print** makes new codes (members, mentors, screens; the starting numbers are the club capacity, enough mentors for the ratio, and one screen) and answers with a **printable page, once**. The codes are not stored in readable form, so that page cannot be shown again. Making more does not stop earlier codes. **Delete codes** stops every code of that session (and any tokens made from them) at once.
2. **The codes:** members `COLOUR-ANIMAL` (for example `RED-FOX`, from 24 colours and 64 animals), mentors and screens four different words (from 128 words). The lists are in `words.php`. A code works on its session's day only (midnight to midnight, club timezone), and only for a session that is planned or changed.
3. **Signing in:** `POST /dojo/v1/rochtain/isteach` with `{"code": "..."}`. The code is tidied (capitals, hyphens), hashed and looked up, and must be inside its day. On success the plugin makes a random token, keeps only its hash, and returns the token once. A wrong code, an expired code and a code for a cancelled session all get the same answer.
4. **The token** travels in the `X-Dojo-Token` header. `GET rochtain/mise` says what it is (kind, session, seconds left). `POST rochtain/amach` signs out. It stops working at the end of the session day, if it is left unused for an hour, or if the session is cancelled.
5. **The lock on guessing:** failed sign-ins are counted per scope in 15-minute windows. At 20 failures in the current and previous window, **no sign-in is tried** (HTTP 429, `Retry-After`) until the count falls. This needs no IP address. The price: someone who fails on purpose can stop sign-ins for a while, but cannot get in. Member codes are short (24 x 64 = 1,536 possible, about 50 valid a night), so the lock is what protects them, and a member code only opens one night's low-privilege access.
6. **The cleanup job** (`includes/cleanup.php`) runs once a day and deletes expired codes, expired or idle tokens, and old failure counts. It also runs from **Run cleanup now** on the Settings page. **Privacy never depends on it:** every read checks the times (`code_lookup()`, `token_find()`), so an expired code or token is refused even if it is still in the table. It is safe to run twice or to skip a day. WordPress's own scheduler only fires when someone visits the site, so the host should call `wp-cron.php` on a real schedule. The Health panel warns if the job is overdue.
7. The audit log records codes made or deleted (how many, which session date), never a code, and never a sign-in.

### `dojo_codes`: session codes

| Column | Meaning |
| --- | --- |
| `id` | Row number |
| `scope` | `live` or `test` |
| `session_id` | The session the code is for |
| `kind` | `member`, `mentor` or `screen` |
| `code_hash` | A **keyed hash** (HMAC-SHA-256 with the site's secret salt) of the code. The code itself is never stored. Unique per scope. |
| `valid_from`, `valid_until` | The start and end of the session's day in the club's timezone, written in UTC |

Indexes: `scope_hash` (unique), `session_id`, `valid_until`. Nothing records who holds a code or when it was used.

### `dojo_tokens`: sign-in tokens

| Column | Meaning |
| --- | --- |
| `id`, `scope` | Row number, `live` or `test` |
| `session_id`, `kind` | The session and kind of the code that was used |
| `token_hash` | SHA-256 of the random token. The token is shown once, to the club site. Unique. |
| `valid_until` | The end of the session day (the code's own end) |
| `idle_until` | Moves forward each time the token is used; past it, an unused token stops working |

Indexes: `token_hash` (unique), `valid_until`.

### `dojo_attempts`: failed sign-ins

One row per scope and 15-minute window, holding only a **number** (`failures`). No address, no code. Index: `scope_bucket` (unique), so the count goes up in one atomic step.

### `dojo_audit`: the audit log

See `security.md`.

## Second step: user meta (no table)

The staff second step keeps its data in WordPress user meta, one set per person, so there is no table. The secret and the waiting secret are encrypted; recovery codes are hashes. See `security.md`.

| Meta key | Holds |
| --- | --- |
| `dojo_totp_secret` | The secret, encrypted. Present only while the second step is on. |
| `dojo_totp_pending` | A new secret during set-up, encrypted, until the first code is confirmed. |
| `dojo_totp_last` | The last code step accepted (a number), so a code can't be used twice. |
| `dojo_totp_lock` | Wrong-code count and when the pause ends. |
| `dojo_totp_recovery` | The recovery codes, as hashes. A used code is removed. |
| `dojo_totp_notice` | Set when a recovery code signed the person in, shown once. |

Turning off, a reset and uninstalling delete all of them.

## Keeping tables up to date

Tables are created and updated by `dbDelta` when the plugin is activated, or on the next page load after the plugin files are updated. `SCHEMA_VERSION` in `dojo-club.php` is raised whenever a table or role changes. `dbDelta` only adds, so removals are done by hand in `tables_install()`. Deleting the plugin drops all the tables.

**Version 6**: no table changes. The roles gain the permission `dojo_reset_second_step`.

**Version 5**: adds `dojo_codes`, `dojo_tokens` and `dojo_attempts`.

**Version 4**: sessions gain `is_oneoff` and lose `public_message`; the `draft` status goes (any existing drafts become `planned` for sessions, `active` for years); the default status of a session is `planned` and of a year is `active`.

## Checking that it worked: the Health panel

**Dojo Club > Settings** ends with a **Health** list (code: `includes/health.php`). It shows:

- the plugin, PHP and WordPress versions, and whether the schema is up to date;
- each table: exists or MISSING, whether its indexes and expected columns are present (and old columns gone), and its row count;
- the database server version, and whether `GET_LOCK` works (the audit log uses it);
- the PHP word size (32-bit or 64-bit: see `AGENTS.md`), the REST prefix, pretty permalinks, and whether the live and test secrets are set;
- the cleanup job: scheduled, when it last ran and what it removed, and a warning if it is overdue;
- the second step: libsodium available, the WordPress salts set properly in `wp-config.php`, and how many of the four roles have set one up (numbers only, never names);
- whether there is a persistent object cache, and whether WP-cron is switched off in favour of real cron.

It only reads, and shows no secrets or personal data. `FAIL` means something is broken, `WARN` means it works but needs attention.
