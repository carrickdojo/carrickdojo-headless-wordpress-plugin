# AGENTS.md

Guidance for AI coding agents (and a handy summary for people) working on the Dojo Club WordPress plugin.

## What this is

Dojo Club is a WordPress plugin for CoderDojo clubs: sessions, anonymous polls, quizzes, RFCs, session projects, a lending library and ninja accounts. It is built and tested by CarrickDojo and works for any dojo. The plugin is the source of truth: it stores the data and enforces the rules. A separate front end (for CarrickDojo, the club site) displays it through the REST API. **It is used by children: privacy and attention to detail come first.**

## Working rules

- **One step at a time.** Make one small change, then check it works. No big scripts.
- Always say which folder a command runs in, with a one-line description of what it does.
- Don't assume tools or versions: check the docs and the plugin header for the versions in use.
- Keep defaults (names, labels, conventions) unless there is a reason to change them.
- Look at the evidence (the error, the log) before diagnosing, and say how confident you are.
- Follow how things are already done here before proposing a new approach.
- Optional extras are suggestions, never required steps.
- Instructions assume Linux and Firefox. Prefer open source.
- **Messages say what happened and what to do next.** Every notice, error and refusal shown to a person says what happened and what to do about it, in plain words, and names Live or Test data where it matters. "That cannot be done" is never enough. Messages hold no personal data.
- **Comment for beginners.** Every file starts with a short comment saying what it is for and where it fits. Every function and non-obvious block has a comment saying what it does and why, in plain words, with jargon explained. Explain regular expressions with an example of what matches. Update the comment when you change the code.
- **Never commit secrets** (the live and test secrets, passwords, keys). Secrets are stored only as hashes in WordPress options.
- **Nothing is built without an explicit yes** to a specific, plain-words proposal. Talking about the workflow, answering a question or saying "continue" is not a yes. If the webmaster asks a question, answer it first.
- **Agents read this repo but never commit or push.** The webmaster makes all commits. An agent delivers each approved change as a `git apply` patch, with the apply command (and the folder it runs from) and a one-line description. Never paste snippets or whole replacement files.
- **Check what has actually been pushed** (fetch `origin/dev`) before building on it. The webmaster may have changed things, such as the version number.
- Docs are the source of truth: a change that affects how the plugin works updates the docs in the same patch (`data.md`, `security.md`, `design.md`, `README.md`, and this file). There is no changelog file in this repo.
- Never put a secret, a code or a magic-login link in a chat, a log or a commit. If one is exposed, regenerate it.

## Handoff: where things stand (1 Dec 2026)

**Build phases** are listed with their status in section 13 of `docs/design.md`. Phases 1 (foundation) and 2 (sessions and access) are done and tested on the live site. Phase 3 (staff security) is under way: the second step for wp-admin is built and live-tested (authenticator-app codes, 8 recovery codes, a reset list). **Suggested next patches, each approved first:**
1. Guard rails: nobody changes their own roles; only the Champion or Safeguarding Officer grants registry access and the Champion and Safeguarding Officer roles; only the Champion, Safeguarding Officer or Webmaster creates mentor accounts.
2. wp-login protections: lockout for wrong passwords, strong passwords, a short idle timeout.
3. Removing roles when a mentor leaves (optionally when vetting lapses), and a second person confirming a second-step reset.
4. Then phase 4 (polls and personas). Section 7 of `docs/design.md` is the polls model.

Known limits and open items are in `docs/design.md` section 14 and in the "Not covered" notes of `docs/security.md`. Two worth knowing: the audit log's chain check reads the whole table (fine at club size, to be limited later), and the host's real cron is unconfirmed (WP-cron is off: use **Run cleanup now** on the Settings screen; Health warns if the cleanup is overdue).

### How a change travels

1. The agent fetches `origin/dev` and checks it matches what it thinks is pushed.
2. The agent proposes the next small step in plain words. The webmaster says yes.
3. The agent builds it and tests what it can, then delivers a patch. It says how sure it is, and what it could not test.
4. The webmaster runs `git apply <patch>` from the repo folder, commits, pushes and raises the version number himself (in the plugin header and in `VERSION` in `dojo-club.php`).
5. Build the zip (see Commands), upload it to the host, activate, then open **Dojo Club > Settings** and read the **Health** list: every row should say OK or INFO, and any WARN should be one you understand (the Health list explains each). A schema change runs by itself on the first page load.
6. Live-test the new feature, then report what happened. If it breaks, the host's panel can deactivate the plugin (the data stays; only deleting the plugin removes it).

### The live site and the host

- WordPress is at `cms.carrickdojo.com` (headless; nobody visits it as a website). The club site is `club.carrickdojo.com`, on Vercel, and talks to the REST API with the live or test secret.
- The host is **Wasmer**, whose PHP is a **32-bit** build (see the rule above). Versions (check Health, they can change): WordPress 7.x, PHP 8.3, MySQL 8.4.
- **Errors:** a PHP fatal error shows only WordPress's "critical error" page. The real error is in the Wasmer panel's application logs (look for `PHP Fatal error`), and in the email to the site admin address. Read the log before diagnosing.
- **Signing in:** `wp-login.php` with a password and the second step is the only way into wp-admin. Wasmer's magic-login link is deliberately closed (see `docs/security.md`). To get back in after a lock-out, deactivate the plugin from the Wasmer panel, set a password, and reactivate.
- **Testing the API:** the curl line in `docs/security.md` (replace `SECRET`; never paste a real secret into a chat).

### Testing

There is **no automated test suite in the repo yet.** Features so far were checked with throwaway scripts and a pretend WordPress (not kept), then on the live site through the Health panel and by hand. The pure-logic files (`totp.php`, `words.php`) are written to run without WordPress, so tests for them are easy. *Suggested (optional):* add a `tests/` folder run by PHPUnit through Composer (dev only, never in the release zip), starting with the RFC 6238 codes listed in `docs/security.md`. A 64-bit test machine does not catch 32-bit problems: re-read the 32-bit rule before using numbers over about 2 billion.

### Decisions that can look odd

- No passkeys and no QR code for the second step, and **no outside code is bundled today**. Adding any third-party library needs the webmaster's approval first.
- No drafts for years or sessions: they are live as soon as they exist.
- Test data and live data are separate by scope everywhere, and a missing scope matches nothing.
- Nothing records who signed in with a session code, or when a code was used.

## Stack

WordPress 6.8+ and PHP 8.3+ (see the plugin header). Only WordPress core is needed: no other plugins. Namespace `DojoClub`, every PHP file starts with `declare(strict_types=1)`. Authored content (sessions, questionnaires, proposals, library items) uses post types. Live data uses custom tables prefixed `{wp_prefix}dojo_`. The REST API is `/json/dojo/v1/`, and every route needs the `X-Dojo-Secret` header: there are no public routes. See `docs/security.md`. Route names are in Irish, ASCII with fadas stripped: see section 16 of `docs/design.md`.

## Rules that must not be broken

- The plugin owns the rules: validation, timing, scoring, approvals and privacy are enforced here, never only in the front end.
- Every query for sessions, questionnaires, proposals and projects must be limited to the request's scope (live or test). Test data must never touch live data.
- Votes never contain a code or account. Code uses have no ID or timestamp. No timestamps on votes, loans, reviews or projects: session dates only.
- Never store real names, emails, addresses or dates of birth. Never log a code or a secret.
- **The host runs a 32-bit PHP** (Wasmer). Whole numbers stop at about 2 billion, and `pack()` formats `J`, `P`, `q` and `Q` are a fatal error there. Write 64-bit values as two 32-bit halves, and don't test only on a 64-bit machine: Health shows the word size.
- Fewer than 5 votes: show only the total.
- Free text is plain text only, length-limited, and approved by a mentor before anyone else sees it.
- Delete early: follow the retention table (section 8) in `docs/design.md`.

## Coding standard [decide]

WordPress coding standards or PSR-12, and tabs or spaces. The skeleton uses tabs. A linter and formatter to be chosen and added here.

## Commands

Run from the repo folder.

- Lint one PHP file for syntax errors: `php -l includes/rest.php`
- Build the zip to upload in WordPress (committed files only, inside a `dojo-club/` folder): `git archive --format=zip --prefix=dojo-club/ -o ~/Downloads/dojo-club.zip HEAD`

[decide] PHPUnit through Composer (dev only, not in the release zip).

## Branches [decide]

`main` is the released line (the Dojo Club rebuild; 0.4 is in the history). `dev` is where work continues. The old `dojo-club` and `dojo-club-1` branches are finished: ignore them.