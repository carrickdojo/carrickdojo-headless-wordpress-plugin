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
| `status` | `draft`, `active` or `archived` |

### `dojo_sessions`: one club session

| Column | Meaning |
| --- | --- |
| `id` | Row number |
| `scope` | `live` or `test` |
| `year_id` | The dojo year it belongs to |
| `session_on` | The date. Unique per scope, so generating a year twice can't create duplicates. |
| `start_time`, `end_time` | `HH:MM`. Empty means "use the club settings". |
| `venue_name` | Empty means "use the club settings" |
| `status` | `draft`, `planned`, `cancelled` or `changed` |
| `topic` | Optional |
| `public_message` | Optional, shown to the public through the club site |

### How years and sessions work

Code: `includes/years.php` (logic), `includes/admin-years.php` and `includes/admin-sessions.php` (screens), `includes/rest-sessions.php` (API).

1. **Dojo Year screen** (Champion, Webmaster): create a year with a name, dates, two halves and breaks (date ranges). A **Live / Test** switch at the top chooses the scope.
2. **Generate** creates one **draft** session for every club weekday (set on the Settings page) between the year's dates, skipping the breaks. It is safe to run again: a date that already has a session in that scope is left alone.
3. **Confirm** turns the year's drafts into **planned** sessions and the year into **active**.
4. **Copy** makes a new draft year from an old one, with every date moved 52 weeks (364 days) later so the weekday stays the same. No sessions are copied: click Generate on the new year.
5. **Sessions screen** (Champion, Webmaster, Technical Mentor, Mentor): edit topic, public message, times and venue (empty means "use the club settings"); **cancel** a planned or changed session with a public message; **reinstate** a cancelled one; **move** a session to another date in the same year (it becomes `changed`); **delete** a draft. A confirmed session can only be cancelled, never deleted.
6. **API:** the club site reads sessions through `GET /dojo/v1/seisiuin` (see `security.md`). Drafts are never returned. A blank time or venue falls back to the club settings.
7. Every change is written to the audit log by kind and date (never anything personal).

### `dojo_audit`: the audit log

See `security.md`.

## Keeping tables up to date

Tables are created and updated by `dbDelta` when the plugin is activated, or on the next page load after the plugin files are updated. `SCHEMA_VERSION` in `dojo-club.php` is raised whenever a table or role changes. Deleting the plugin drops all the tables.

## Checking that it worked: the Health panel

**Dojo Club > Settings** ends with a **Health** list (code: `includes/health.php`). It shows:

- the plugin, PHP and WordPress versions, and whether the schema is up to date;
- each table: exists or MISSING, whether its indexes are present, and its row count;
- the database server version, and whether `GET_LOCK` works (the audit log uses it);
- the REST prefix, pretty permalinks, and whether the live and test secrets are set;
- whether there is a persistent object cache, and whether WP-cron is switched off in favour of real cron.

It only reads, and shows no secrets or personal data. `FAIL` means something is broken, `WARN` means it works but needs attention.
