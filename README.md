# Dojo Club

A WordPress plugin for running a CoderDojo club: sessions, polls, quizzes, personas, a library, members and more. It is built and tested by [CarrickDojo](https://carrickdojo.com) and works for any dojo.

It is the only addition to a default WordPress site. WordPress is **headless**: people use `wp-admin`, and the club site's server talks to the plugin through a secret-protected REST API at `/json/dojo/v1/`. There are no public routes.

**This is a club for children.** Privacy and care come first: collect little, delete early, never link a vote to a person.

## Status

Early development (`1.0.0-dev`). Built so far: club settings, the live and test secrets, a status route, hardening, roles and permissions, a tamper-evident audit log, a Health panel, dojo years (New Year, End Year) with their sessions and one-off sessions, read routes for sessions, session codes, code sign-in and a daily cleanup job, and a second step (authenticator-app codes and recovery codes) for signing in to wp-admin. Everything else is design.

## Docs

- [docs/design.md](docs/design.md): the full proposal: what the plugin will do, what is decided and what is open.
- [docs/security.md](docs/security.md): secrets, the REST API, what is closed, roles and the audit log.
- [docs/data.md](docs/data.md): the database tables and the live and test scope rule.
- [AGENTS.md](AGENTS.md): working rules and commands for people and AI agents.

## Install

Needs WordPress 6.8+ and PHP 8.3+. Build the zip (see `AGENTS.md`), upload it at Plugins > Add New > Upload Plugin, activate it, then open **Dojo Club > Settings** to generate the live and test secrets. The headless theme must not be active.

## Licence

GPL-2.0-or-later (see the plugin header). The `LICENSE` file is GPL-3.0.
