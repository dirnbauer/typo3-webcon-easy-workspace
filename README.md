# Easy Workspace

## What it is

Easy Workspace adds a workspace publishing dropdown to the TYPO3 backend toolbar and a **Content → Easy Workspace** module. Editors see the pending changes of the page (or news article) they are working on, review diffs and history, and publish or discard selected records without leaving their context. Publishing, staging, discarding and rollback use TYPO3 Core APIs (DataHandler, RecordHistory).

The dropdown knows which language the editor is looking at: the edited elements the page shows in the current view come first; the translations follow folded (one click opens them), still selected and published together — the page only shows them after a language switch, and the dropdown says so. One edit counts as one change. When a default-language element is saved, TYPO3 also makes workspace versions of its translations; in most of them nothing differs from live, and the dropdown does not name those at all — they go live, to review and are discarded with the edit. Translations that do change along (a shared start time, a move, a delete) are named in one short line on the edit's row, and copies that belong to no edit can be cleaned up (after a confirmation). Each row says what changed in the editor's words ("Header, Text", "Moved", "Hidden"). Each editor picks the dropdown's layout in its **View** menu or in User Settings — "Clear", "Efficient" (with keyboard shortcuts) or "TYPO3 Core". The toolbar badge counts the edits of the page (or news article) the editor is on, collection items and file references included — not the whole workspace. It updates when something is saved in any frame or another tab of the browser, and when the editor moves to another page; it never polls, so changes made by other editors, the CLI or an MCP client appear at the next navigation or save. The dropdown header still names both ("N on this page · M elsewhere"). See [Documentation/Badge.rst](Documentation/Badge.rst) for how the counts are computed and refreshed.

## Requirements

- TYPO3 **14.3.6 or newer** on the 14.3 LTS line
- PHP **8.4 or 8.5**
- Core Backend, Fluid, Frontend and Workspaces extensions (installed by Composer)

Optional: `georgringer/news` for per-article publishing, `friendsoftypo3/visual-editor` for locating and discarding content elements in the preview, `thieleundklose/autotranslate` (`^3.8`) for two-step **Publish & translate** and **Translate all languages** directly from the toolbar dropdown and backend module.

## Install

The package is distributed through GitHub tags only (not on Packagist):

```bash
composer config repositories.webcon-easy-workspace vcs https://github.com/dirnbauer/typo3-webcon-easy-workspace.git
composer require webconsulting/webcon-easy-workspace:^1.11
vendor/bin/typo3 extension:setup
vendor/bin/typo3 cache:flush
```

Existing installations should read the [upgrade notes](Documentation/Upgrading.rst) — 1.4.0 renames the CSS files and requires PHP 8.4. The old `v14.0.x` tags no longer exist (they predate the renumbering to 1.x).

## Configure

`Configuration/user.tsconfig` is loaded automatically. Override any key below `options.webcon_easy_workspace` in user, group or page TSconfig:

```typoscript
options.webcon_easy_workspace {
    enablePreviewLink = 0
    enableRevert = 0
    approvalStageId = 1
    publishStageId = -10
}
```

Editors get personal switches (use the toolbar, show related records) in **User Settings**. The [configuration reference](Documentation/Configuration.rst) lists every option; feature flags are enforced server-side.

Toolbar and module draw only on TYPO3's backend tokens and Core markup (`.form-check`, cards, tables, flash messages), so they follow the backend theme and the light or dark colour scheme.

## Use

1. Switch to a custom workspace and open a page or news article.
2. Open **Workspace publish** in the toolbar. The header names the workspace and the stage and sums up the numbers ("N changes on this page · M more elsewhere in the workspace"); its **View** menu switches the layout and shows related records.
3. Tick the checkbox in front of a row — or click anywhere on the row — to select it for publishing. Line two of the row says what changed. Hover a row (or move to it with the keyboard) for its buttons: edit, changes and history, locate in the preview, discard (keyboard: arrow keys move, Space selects, Enter opens the editor, Right arrow and Tab reach the row's buttons).
4. **Publish N changes** publishes the selection (or **Publish & translate (N)** when optional `EXT:autotranslate` is installed and **Also translate** is ticked); beside it, **Preview** opens or copies a workspace preview link and **Open module** switches to the full review queue with request-review / approve-and-publish stages and **Translate all languages**.

The toolbar is hidden in Live. Related inline records and file references are published together with their parent even when their details are hidden. Discard only resolves drafts of the active workspace.

## Develop

```bash
composer install
composer test          # lint, cgl (dry run), PHPStan level 8, unit, functional (SQLite)
npm ci && npm test     # vitest for the toolbar JavaScript
npm run test:e2e       # Playwright, against a running installation (see Testing.rst)
composer cgl:fix       # apply the TYPO3 coding standards
```

The toolbar is a Lit element served through TYPO3's import map — there is no JavaScript build step. `vitest` aliases the import-map prefixes to the sources and to small mocks in `Tests/JavaScript/mocks`. Functional tests default to SQLite; CI runs them on MariaDB 10.11 with PHP 8.4 and 8.5. The Playwright scenario in `Tests/E2E` drives a running installation and is not part of `composer test`; its environment is documented in [Documentation/Testing.rst](Documentation/Testing.rst).

## Docs

- [Manual and architecture](Documentation/Index.rst)
- [Toolbar dropdown](Documentation/Toolbar.rst) · [Badge and refresh](Documentation/Badge.rst)
- [Configuration](Documentation/Configuration.rst) · [Upgrading](Documentation/Upgrading.rst)
- [Testing](Documentation/Testing.rst) · [Diagnostics](Documentation/Diagnostics.rst) · [Contributing](Documentation/Contributing.rst)
- [Changelog](CHANGELOG.md)

Report vulnerabilities through [private GitHub Security Advisories](https://github.com/dirnbauer/typo3-webcon-easy-workspace/security/advisories/new).

## Licence

[GNU General Public License, version 2 or later](LICENSE) (SPDX: `GPL-2.0-or-later`).

Copyright (C) 2026 webconsulting GmbH

This package contains no third-party material.
