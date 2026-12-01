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
- **Agents may read this repo but must not commit.** The webmaster makes all commits. [decide]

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