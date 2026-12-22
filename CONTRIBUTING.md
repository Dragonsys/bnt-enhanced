# Contributing to BlackNova Traders Enhanced

Thank you for helping. Bug reports and feature ideas are just as welcome as code. This page explains how to write an
issue that can be acted on quickly; for code changes, see [Pull requests](#pull-requests) at the end.

## Before you open an issue

Start by searching the [open and closed issues](https://github.com/Dragonsys/bnt-enhanced/issues?q=is%3Aissue) for the
same bug or idea. If you find it, add what you know as a comment (or a 👍 reaction to show you want it too) instead of
opening a new one.

It is also worth checking the docs. The [Player Guide](docs/PLAYER_GUIDE.md), [Admin Guide](docs/ADMIN_GUIDE.md) and
[API documentation](docs/API_DOCUMENTATION.md) describe how the game is meant to work, and many rules can be changed in
Admin → Game Settings, so something that looks like a bug may be a setting on that server.

Keep each issue to one topic. Two bugs, or a bug and an idea, belong in two issues, so each can be fixed, discussed and
closed on its own. Security problems are never public; see [Security problems](#security-problems) below.

## A good bug report

A bug is anything the game does that it shouldn't, or doesn't do that the docs say it should.

Give it a title that says what goes wrong and where, in a few words. "Trade route stops after the first leg when the
port is full" helps; "Trade routes broken" doesn't.

In the report, please include:

1. The version, from the page footer or Admin → Dashboard (for example `3.2.0`), and whether it is a release or a
   development copy.
2. Where it happened: the page (its address, such as `/upgrades`), or the API endpoint and method
   (`POST /api/v1/game/repair/armour`).
3. What you did, step by step, from a state someone else can reach: "Docked at the sector 1 starbase with 50,000
   credits, Armor level 3, 100 armour points; typed 20 and pressed Buy armour."
4. What you expected, and why (a line from the docs or the page helps).
5. What happened instead: the exact message on the page, or the API's JSON response with its `error.code`.
6. Evidence, such as a screenshot and, for server errors, the lines from the PHP error log around that time. Remove
   passwords, API tokens, email addresses and anything from `config/local.php` before you post.
7. How often it happens: every time, sometimes, or once. If it depends on a round mode or a setting, say which.

If you run the server, add your PHP and PostgreSQL versions, and say whether all updates in Admin → Database are
applied (many new features wait for their database update and say so until it is applied).

## A good feature request

A feature request describes a change to how the game plays or is run. The more of these questions it answers, the
sooner it can be planned:

1. What problem does it solve, or what play does it add? Say what is missing or awkward today, and who it is for:
   players, admins, API players, or NPCs. Start from the situation ("Big ships get towed out of sector 1 while I'm
   still buying upgrades"), not only the solution.
2. How would it work for a player? Say where it appears (which page, which button, the API), what it costs (turns,
   credits, goods), and what they see when it works and when it is refused.
3. How would it work for an admin? Should it have an on/off switch or settings in Admin → Game Settings, and what
   should the defaults be? A new feature is usually off or harmless by default, so existing games play the same until
   the admin turns it on.
4. How could it be abused, and what limits does it need? Think of multiple accounts, scripts and farming, and of
   cooldowns, caps, Federation space or starbase rules, and protection for new players.
5. What does it touch? Combat, trade, planets, NPCs, the map, round modes, the API. Say if it should work differently
   in some round modes (Blind Navigation, Citadel Control, Ironman and others).
6. Are there examples? Other games that do something similar, and what you liked or didn't like about them.
7. Which parts are must-have and which are nice-to-have? That way a first version can ship sooner.

A big idea is easier to build in steps, so describe the first step that would already be useful, and list the rest as
later steps.

## Security problems

Do not describe a security problem (a way to read other players' data, take over an account, gain credits or turns
through the server, or run code on it) in a public issue, a comment or a pull request.

Report it privately with **Report a vulnerability** on the repository's
[Security tab](https://github.com/Dragonsys/bnt-enhanced/security). Include the version, the page or endpoint, and the
steps to reproduce. It is fixed in a release before the details are made public.

## After you file

Your issue gets labels (`bug`, `enhancement`, an `area:`), a type, and a milestone, which is the release it is planned
for. Questions about it are asked in its comments, so keep an eye on your GitHub notifications. The `needs decision`
label means the idea needs a choice about how it should work before anyone builds it, and your view in the comments
helps.

An issue is closed when the fix or feature is merged, with a comment saying which pull request and release it is in. It
may also be closed as a duplicate, as not planned, or when it can't be reproduced, and it can be reopened when there is
new information.

## Pull requests

Code, docs and test contributions are welcome. Read [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) first; in short:

1. Open or pick an issue first, so the design can be agreed before you write the code.
2. Fork the repository and branch from `dev` (not `main`, which only gets releases).
3. Add tests for new rules, and a migration plus a `database/schema.sql` change for database changes.
4. Update the docs the change affects and add a [CHANGELOG](docs/CHANGELOG.md) entry under the right heading.
5. Run `php tests/run.php`, open the pull request into `dev`, and say `Closes #<issue>` in its description. The
   checks (lint, static analysis, tests, SonarQube Cloud) must pass.

The code is AGPL-3.0-or-later; contributions are accepted under the same licence.
