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

### `dojo_audit`: the audit log

See `security.md`.

## Keeping tables up to date

Tables are created and updated by `dbDelta` when the plugin is activated, or on the next page load after the plugin files are updated. `SCHEMA_VERSION` in `dojo-club.php` is raised whenever a table or role changes. `dbDelta` only adds, so removals are done by hand in `tables_install()`. Deleting the plugin drops all the tables.

**Version 4** (this change): sessions gain `is_oneoff` and lose `public_message`; the `draft` status goes (any existing drafts become `planned` for sessions, `active` for years); the default status of a session is `planned` and of a year is `active`.

## Checking that it worked: the Health panel

**Dojo Club > Settings** ends with a **Health** list (code: `includes/health.php`). It shows:

- the plugin, PHP and WordPress versions, and whether the schema is up to date;
- each table: exists or MISSING, whether its indexes and expected columns are present (and old columns gone), and its row count;
- the database server version, and whether `GET_LOCK` works (the audit log uses it);
- the REST prefix, pretty permalinks, and whether the live and test secrets are set;
- whether there is a persistent object cache, and whether WP-cron is switched off in favour of real cron.

It only reads, and shows no secrets or personal data. `FAIL` means something is broken, `WARN` means it works but needs attention.
