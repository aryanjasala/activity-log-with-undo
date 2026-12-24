<p align="center"><img src=".wordpress-org/icon-256x256.png" alt="" width="88"></p>

<h1 align="center">Activity Log with Undo</h1>

<p align="center">
  <a href="https://try.axlewp.com/activity-log-with-undo"><img src="https://img.shields.io/badge/Try%20in-WordPress%20Playground-3858e9?logo=wordpress&logoColor=white" alt="Try in WordPress Playground"></a>
  <a href="https://github.com/aryanjasala/activity-log-with-undo/releases/latest"><img src="https://img.shields.io/github/v/release/aryanjasala/activity-log-with-undo?label=release&color=2271b1" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.6%2B-3858e9?logo=wordpress&logoColor=white" alt="WordPress 6.6+">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white" alt="PHP 7.4+">
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue" alt="License: GPL-2.0-or-later"></a>
  <br>
  <a href="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/phpcs.yml"><img src="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/phpcs.yml/badge.svg" alt="PHPCS"></a>
  <a href="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/phpstan.yml"><img src="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/phpstan.yml/badge.svg" alt="PHPStan"></a>
  <a href="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/unit-tests.yml"><img src="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/unit-tests.yml/badge.svg" alt="Unit tests"></a>
  <a href="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/e2e-tests.yml"><img src="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/e2e-tests.yml/badge.svg" alt="E2E tests"></a>
  <a href="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/plugin-check.yml"><img src="https://github.com/aryanjasala/activity-log-with-undo/actions/workflows/plugin-check.yml/badge.svg" alt="Plugin Check"></a>
</p>

<p align="center">An activity log that can put things back. Every change it can reverse, from a setting to a whole menu, gets an Undo button.</p>

<p align="center">
  <img src=".github/media/demo.gif" alt="Changing the tagline and switching off a plugin, then undoing both from the activity log" width="880">
</p>

---

Activity logs tell you what changed. They do not help you put it back. Activity Log with Undo logs each change together with what it was before: settings, plugins, themes, users, posts, terms, menus and the Site Editor. Every change it can reverse gets an Undo button, and if something changed again since, it shows you the differences first.

> [!NOTE]
> Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

## Features

- Settings and widgets: the settings people change on purpose, with the old value written back on Undo. Other plugins' caches, indexes and counters stay out of the log
- Plugins and themes: activation, deactivation and theme switches undone. An update records the version it replaced; with Axle Smoke Test active and its saved copy still there, it gets an Undo that puts the old files back. Installs and deletions are logged with the reason they cannot be undone, and a deleted plugin or theme links to Leftovers ("See what it left")
- Users: roles, display name, email and website restored; a new user nobody has used yet can be removed
- Content: status changes, trash, edits through the matching revision, slug, parent, author, password, featured image, template, categories and tags, and sticky
- This post's activity, in the editor: a panel in the post sidebar lists the changes revisions do not keep (status, slug, author, template, featured image, terms, sticky, password) with who, when and Undo. It needs the right to edit that post, and the editor is refreshed after an undo so the next Save does not write the old value back
- Terms and menus: renamed or deleted terms rebuilt with their posts and meta, and whole menus put back as they were
- Other Axle plugins: merges and restores in Category & Tag Trash, Leftovers trash batches, Config Sync applies and Block Restore are logged when those plugins are active, so a roll back includes them. Undo is handed to the plugin that owns the change
- Site Editor: global styles, templates, template parts and navigation go back to the previous version
- **Changed since?** Undo stops and shows the differences; **Undo anyway** overwrites the later change
- **Roll back to a time**: pick 1 hour ago, this morning, yesterday, a time, or "just before this change". The preview lists every change since, newest first, grouped by area: will be undone, cannot be undone (with the reason), or clashes with a later change. One run puts it all back in small batches with progress, and one Redo undoes the roll back
- One save, one undo: changes from one request are a change set, the confirm names every change it puts back, and the undo is logged too, so it can be redone
- Core-style views (All, Settings, Plugins and themes, Users, Content, Other plugins), search with a "More filters" disclosure, Undo as a row action, bulk undo, a before/after diff with names people know, "Undo: changed Tagline" in the admin bar (visible on phones too), WP-CLI, and abilities for AI agents. With Axle Agent Approvals, an approved agent change says which agent and who approved it
- Only what you may see: entries about a post, term, user or setting you are not allowed to edit show as a hidden change, with no name or values, in the screen, the REST route, the abilities and WP-CLI, and you cannot undo them
- Alerts and a daily digest: rules by event, area, user or role, and "only outside working hours", with six starter rules (new administrator, plugin deactivated or deleted, theme switched, site address changed, anyone can register turned on, default role changed), off until you turn them on. Email and webhook (JSON or Slack format), right away or as a daily digest, one message for a bulk change, a Send a test button per rule. Each message names who, what, before and after and links to the entry; Undo stays on the site. Webhook URLs are never shown again or returned by abilities, and nobody is told about something they may not edit

## Install

1. Download `activity-log-with-undo.zip` from the [latest release](https://github.com/aryanjasala/activity-log-with-undo/releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the zip and activate it.

Or with WP-CLI:

```sh
wp plugin install https://github.com/aryanjasala/activity-log-with-undo/releases/latest/download/activity-log-with-undo.zip --activate
```

Needs WordPress 6.6+ and PHP 7.4+. To try it first, [try.axlewp.com/activity-log-with-undo](https://try.axlewp.com/activity-log-with-undo) opens a private WordPress in your browser with the latest release and some demo content. Nothing to install.

## Quick look

Every change shows up in **Tools > Activity Log** with who made it and how. From the command line:

```sh
wp activity-log-with-undo list --since="1 day ago" --undoable
wp activity-log-with-undo undo 42
# Changed again since? Look first, then:
wp activity-log-with-undo show 42
wp activity-log-with-undo undo 42 --force
# Put the site back to 2 pm, after a look at the preview:
wp activity-log-with-undo rollback --to="2026-11-13 14:00" --dry-run
wp activity-log-with-undo rollback --to="2026-11-13 14:00"
# Or only what one person changed since then:
wp activity-log-with-undo rollback --to="2026-11-13 14:00" --by=editor --dry-run
# Hear about the changes that matter:
wp activity-log-with-undo alerts add "Plugin removed" --starter=plugin-removed --enable
wp activity-log-with-undo alerts test <id>
```

## Screenshots

<table>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-1.png" alt="Tools > Activity Log: views, search and every change with who made it, how, and an Undo link"><br><sub>Tools > Activity Log: views, search and every change with who made it, how, and an Undo link</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-2.png" alt="One change with its before and after values side by side"><br><sub>One change with its before and after values side by side</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-3.png" alt="A change that was changed again since: the differences, and Undo anyway"><br><sub>A change that was changed again since: the differences, and Undo anyway</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-4.png" alt="The settings: what to log, how long to keep it, and IP addresses"><br><sub>The settings: what to log, how long to keep it, and IP addresses</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-5.png" alt="Undo asks first, in place, and says what else it puts back"><br><sub>Undo asks first, in place, and says what else it puts back</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-6.png" alt="Roll back: everything that changed since a moment, before anything happens"><br><sub>Roll back: everything that changed since a moment, before anything happens</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-7.png" alt="Alerts: rules and starter rules"><br><sub>Alerts: rules and starter rules</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-8.png" alt="The admin bar says what it will undo"><br><sub>The admin bar says what it will undo</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-9.png" alt="Activity on this post, in the editor sidebar"><br><sub>Activity on this post, in the editor sidebar</sub></td>
  </tr>
</table>

## Documentation

| Doc | What it covers |
| --- | --- |
| [Reference](docs/REFERENCE.md) | What each recorder logs and undoes, rolling back to a time, alerts, hooks, abilities, WP-CLI, data and privacy |
| [Development](docs/DEVELOPMENT.md) | Local setup, commands and tests |
| [Contributing](docs/CONTRIBUTING.md) | Pull requests, required checks and PR titles |
| [Releasing](docs/RELEASING.md) | How merged pull requests become releases |
| [Security](docs/SECURITY.md) | Reporting a vulnerability |
| [readme.txt](readme.txt) | What WordPress.org shows, with the FAQ and changelog |

## Project structure

```
activity-log-with-undo.php   plugin header and PSR-4 autoloader
src/
├── Plugin.php              creates the services
├── Schema.php              the log table (dbDelta)
├── Store.php               reads and writes entries, cached
├── Logger.php              turns a change into an entry, change sets
├── Undoer.php              conflict check, undo, redo
├── Rollback.php            plan, run and cancel a roll back to a moment
├── Access.php              per-object check: who may see and undo an entry
├── Recorders/              options, plugins, themes, users, posts, terms, menus, Site Editor
├── Integrations/           Category & Tag Trash
├── Alerts/                 rules, matching, messages, delivery, digest
├── Admin/                  Tools > Activity Log, diff view, admin bar
├── Rest/UndoController.php undo without a page load
├── Abilities.php           list-activity, get-entry, undo-change
├── Retention.php           daily clean-up
├── Privacy.php             export, erase, policy text
├── Health/SiteHealth.php   Site Health test
└── Cli/Command.php         wp activity-log-with-undo
assets/                     screen script and styles
tests/
├── Unit/                   PHPUnit
└── e2e/                    Playwright specs and the Docker site
.wordpress-org/             screenshots
docs/                       reference, development, contributing, releasing
```

## More free plugins

Small plugins that each fill one gap in WordPress, all free with no pro version. Try them all together at [demo.axlewp.com](https://demo.axlewp.com/).

| | Plugin | What it does |
| --- | --- | --- |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-page-template-usage/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Page Template Usage](https://github.com/aryanjasala/axle-page-template-usage) | See which template every page uses, and fix the pages on a missing template |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-staging-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Staging Guard](https://github.com/aryanjasala/axle-staging-guard) | Stops staging copies from emailing real people or getting indexed, and can block live API calls |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-category-tag-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Category & Tag Trash](https://github.com/aryanjasala/axle-category-tag-trash) | A trash for categories, tags and custom terms, with undo and full restore |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-read-only-mode/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Read-Only Mode](https://github.com/aryanjasala/axle-read-only-mode) | Read-only mode for WordPress during migrations and deploys |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-block-restore/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Block Restore](https://github.com/aryanjasala/axle-block-restore) | Restore a single block from an old revision, not the whole post |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-agent-approvals/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Agent Approvals](https://github.com/aryanjasala/axle-agent-approvals) | Hold risky AI agent calls for approval, preview what they change, and roll back a session |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-ai-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle AI Guard](https://github.com/aryanjasala/axle-ai-guard) | See and control every AI call your plugins make: cost, data sent, budgets and a kill switch |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-config-sync/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Config Sync](https://github.com/aryanjasala/axle-config-sync) | Keep settings in git, diff them against the live site, apply with a preview and undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-leftovers/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Leftovers](https://github.com/aryanjasala/axle-leftovers) | Find what deleted plugins and themes left behind, see who owns it and why, and clean it up with undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-license-tracker/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle License Tracker](https://github.com/aryanjasala/axle-license-tracker) | See which premium plugins are licensed, which lapsed and stopped getting updates, and what renews when |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-review/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Review](https://github.com/aryanjasala/axle-review) | Share drafts through private links, collect outside feedback as block Notes, and know when an approval is out of date |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-runtime-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Runtime Doctor](https://github.com/aryanjasala/axle-runtime-doctor) | Check OPcache coverage, the object cache, PHP support and limits, cron and more, with the fix for your host |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-sessions/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Sessions](https://github.com/aryanjasala/axle-sessions) | See every device signed in, sign out one, and limit sessions per role |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-smoke-test/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Smoke Test](https://github.com/aryanjasala/axle-smoke-test) | Check key pages after every update or deploy, see what broke and roll it back |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Trash](https://github.com/aryanjasala/axle-trash) | Templates, patterns, navigation menus, fonts and deleted users go to a trash first, with their original ID |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Doctor](https://github.com/aryanjasala/block-doctor) | Scan the site for broken blocks and fix them in bulk, with undo. See which posts use each block before you switch a plugin off |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-theme-ops/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Theme Ops](https://github.com/aryanjasala/block-theme-ops) | Find Site Editor changes that override your theme files, merge a theme update into them, reset them, send them to Git, move them to another site or lock them |
| <img src="https://raw.githubusercontent.com/aryanjasala/role-right-sizer/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Role Right-Sizer](https://github.com/aryanjasala/role-right-sizer) | Recommends the smallest role each user needs, from what they actually do |
| <img src="https://raw.githubusercontent.com/aryanjasala/update-rehearsal/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Update Rehearsal](https://github.com/aryanjasala/update-rehearsal) | Try plugin, theme, core and PHP updates, a new plugin, or life without one, on a disposable copy of your site in WordPress Playground first |

## License

Copyright Aryan Jasala. Licensed under [GPL-2.0-or-later](LICENSE.md).
