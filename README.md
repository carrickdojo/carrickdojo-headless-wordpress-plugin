# Dojo Club

A WordPress plugin for running a CoderDojo club: sessions, polls, quizzes, personas, a library, members and more. It is built and tested by [CarrickDojo](https://carrickdojo.com) and works for any dojo.

It is the only addition to a default WordPress site. WordPress is **headless**: people use `wp-admin`, and the club site's server talks to the plugin through a secret-protected REST API at `/json/dojo/v1/`. There are no public routes.

**This is a club for children.** Privacy and care come first: collect little, delete early, never link a vote to a person.

## Status

Early development (the version is in the plugin header). Phases 1 and 2 are done and phase 3 (staff security) is under way: see the phase list in section 13 of `docs/design.md`. Built so far: club settings, the live and test secrets, a status route, hardening, roles and permissions, a tamper-evident audit log, a Health panel, dojo years (New Year, End Year) with their sessions and one-off sessions, read routes for sessions, session codes, code sign-in and a daily cleanup job, and a second step (authenticator-app codes and recovery codes) for signing in to wp-admin. Everything else is design.

## Docs

- [docs/design.md](docs/design.md): the full proposal: what the plugin will do, what is decided and what is open.
- [docs/security.md](docs/security.md): secrets, the REST API, what is closed, roles and the audit log.
- [docs/data.md](docs/data.md): the database tables and the live and test scope rule.
- [AGENTS.md](AGENTS.md): working rules, commands, and the **handoff**: where the build is, how a change travels to the live site, and the host's quirks. Start here if you are picking this up.

## Install

> **Before you install or activate: make sure you know the administrator password.** The plugin closes hosting "magic login" links (for example Wasmer's), so `wp-login.php` with a password becomes the only way into `wp-admin`. If you only ever used the magic link, set a password first (Users > Profile). Also have a second administrator account ready, and know how to deactivate a plugin from your host's panel (the way back in if anything goes wrong). When you set up a second step, save the recovery codes straight away.

Needs WordPress 6.8+ and PHP 8.3+. Build the zip (see `AGENTS.md`), upload it at Plugins > Add New > Upload Plugin, activate it, then open **Dojo Club > Settings** to generate the live and test secrets. The headless theme must not be active.

## Licence

GPL-2.0-or-later (see the plugin header). The `LICENSE` file is GPL-3.0.
