..  _testing:

=========================
Testing and health checks
=========================

Automated checks
================

``composer test`` runs PHP lint, the coding-guideline dry run
(``composer cgl``), PHPStan at level 8 with ``phpVersion: 80400``, unit
tests and functional DataHandler tests. The functional suite defaults to
SQLite; ``typo3DatabaseDriver`` and the other framework database variables
select MariaDB/MySQL instead. CI runs the PHP job on 8.4 and 8.5 with a
MariaDB 10.11 service and a separate JavaScript job.

Run one suite with ``composer test:unit`` or ``composer test:functional``.
The badge counter tests load a tiny fixture extension
(``Tests/Functional/Fixtures/Extensions/news_stub``) that provides a
workspace-aware ``tx_news_domain_model_news`` table, so EXT:news is not a
dev dependency.

``Tests/Functional/Fixtures/Extensions/inline_stub`` shapes ``tt_content``
like a Content Blocks installation: 26 inline fields into two workspace-aware
collection tables, one CType with a ``columnsOverrides`` entry.
``PendingItemsServicePageSnapshotTest`` compares every list, group, count and
probe of ``PageInlineScenario.csv`` against a recorded snapshot — record a
new one only for an intended change (``EASYWS_UPDATE_SNAPSHOT=1``).
``WorkspacesModuleParityTest`` checks the toolbar against the Workspaces
module on the same data: the whole-workspace count against the module's
grid total, and a page's items against the module's rows for that page.
``WorkspaceRevisionTest`` pins when the stamp moves and how long the cached
page count lives. ``CoreWorkspaceChangesMountedWorkspaceTest`` covers a
workspace with mount points: the drafts on every level below a mount, and a
mount point without a page, which is logged and left out.

JavaScript
----------

..  code-block:: bash

    npm ci
    npm test

``vitest`` (jsdom) aliases the ``@webconsulting/webcon-easy-workspace/``
and ``@typo3/*`` import-map prefixes to the sources and to mocks in
``Tests/JavaScript/mocks``. The suite pins the ``BadgeSync`` trigger matrix
(which signals ask the server and which — focus, visibility, time — never
do), navigation settling, debounce and single-flight follow-ups, payload
sharing between tabs, list-instead-of-badge while the dropdown is open, DOM
badge rendering, and a scripted five-minute Visual Editor session
(``editing-session.test.js``: 13 requests; 1.7.2 made 98). It also covers
the selection/grouping helpers. The
runtime still uses TYPO3's import map; ``npm`` is a dev-only dependency.

..  _testing-browser:

Browser scenario
================

``Tests/E2E`` holds a Playwright scenario that drives a **running** TYPO3
installation. It is not part of ``composer test`` and CI does not run it:
it needs an instance, a workspace and a content element to edit.

..  code-block:: bash

    npm ci
    npx playwright install chromium
    WEW_E2E_BASE_URL=https://example.ddev.site \
    WEW_E2E_PASSWORD='…' \
    WEW_E2E_WORKSPACE_ID=4 \
    WEW_E2E_PAGE_UID=103 \
    WEW_E2E_CONTENT_UID=1387 \
    npm run test:e2e

..  list-table::
    :header-rows: 1

    * - Variable
      - Meaning
    * - ``WEW_E2E_BASE_URL``
      - Instance root, e.g. ``https://example.ddev.site`` (default
        ``https://localhost``)
    * - ``WEW_E2E_USERNAME`` / ``WEW_E2E_PASSWORD``
      - Backend account, admin (default user ``admin``). Required.
    * - ``WEW_E2E_WORKSPACE_ID``
      - Workspace the scenario works in. Required.
    * - ``WEW_E2E_PAGE_UID`` / ``WEW_E2E_CONTENT_UID``
      - A page and one of its content elements. Required. Both stay
        untouched: every version the run creates is discarded again.
    * - ``WEW_E2E_TRANSLATION_UID``
      - A translation of ``WEW_E2E_CONTENT_UID`` in another site language.
        Optional; with it, the translation-copy cases run (the copies ride
        on the edited row, a translator's edit stays a change of its own,
        discarding takes the copies along). Every version is discarded
        again.
    * - ``WEW_E2E_RECORDS_MODULE``
      - Module used as the iframe host, default
        ``/typo3/module/content/records?id=<page>``. Point it elsewhere when
        a third-party extension breaks that module.
    * - ``WEW_E2E_ALLOW_PUBLISH``
      - ``1`` also runs the publish case. It writes to **Live**; off by
        default.
    * - ``WEW_E2E_EXTERNAL_CMD``
      - Shell command for the "another actor" case (receives ``WEW_UID`` and
        ``WEW_HEADER``), e.g. a CLI or MCP write. Without it the change is
        made through Core's DataHandler route from a detached fetch.
    * - ``WEW_E2E_BROWSER``
      - ``chromium`` (default), ``webkit`` or ``firefox``.
    * - ``WEW_E2E_STATE``
      - Cached session file, default ``.Build/playwright/state.json``. Core
        rate-limits logins, so the session is reused for 30 minutes.

``badge.spec.js`` is one reproduction per stale-count report: the count
rendered into the markup, a FormEngine save inside the module iframe (and
the same count in a second tab), the dashboard/Records/file list, module
navigation without a page reload, switching to Live and back, a change made
by another actor (no request while idle, picked up at the next navigation),
an event a module raises only inside its own frame, and — opt-in —
publishing from the dropdown.

``dropdown.spec.js`` covers the dropdown itself: light and dark scheme,
keyboard navigation, accessible names, the dialog/live-region roles, the
loading, empty and error states, the translation copies (unchanged ones
are not named but discarded along, a shared start time is named with
editable chips, the cleanup asks first) and the View menu (the layout
switches and survives a reload). It writes the screenshots to
``Build/Reports/screenshots`` (``WEW_E2E_SHOT_DIR``).

``gallery.spec.js`` (opt-in, ``WEW_E2E_GALLERY=1``) only looks: every layout
in the light and the dark scheme for whatever the test page holds, named by
``WEW_E2E_GALLERY_STATE`` (``one``, ``dozen``, ``empty``; ``empty`` also
captures loading and error, ``dozen`` a hovered row and the open View
menu). ``WEW_E2E_LAYOUTS`` limits the layouts. The documentation's
screenshots come from it.

``Tests/JavaScript/dropdown-features.test.js`` checks in jsdom that every
feature of the dropdown is reachable by its accessible name in each of the
three layouts, that no unchanged translation copy is named, and the View
menu, the cleanup confirmation and the announcements.

The event-driven cases allow 15 seconds; there is no poll that could make
them pass by accident. The idle check watches for ``WEW_E2E_IDLE_MS``
(default 20 s). Run them against an instance that answers in a second or
two; a saturated PHP-FPM pool makes them flaky for reasons that have nothing
to do with the badge.

What the scenario cannot check: the Visual Editor and news integrations
(they need their own records), publishing and discarding through Core's own
Workspaces module, and live content after a real publish. Do those by hand
on a disposable instance, and inspect console and server logs while you do.

Health checks
=============

Easy Workspace includes **Health checks** at the bottom of the
**Checks and diagnostics** backend submodule. They use the same scanner as the
diagnostics table, but present the result like a TYPO3 Reports screen: grouped
checks, status badges and suggested next steps.

Use it as a fast health check before trusting a workspace publish queue:

1. Switch the backend to the target workspace.
2. Open **Content > Easy Workspace > Checks and diagnostics**.
3. Review groups with warning, error, info or notice state.
4. Use the diagnostics tables above the reports for exact SQL and affected
   records when a database check fails.

Report groups
=============

Database integrity checks
    Runs automatic checks for invalid live version fields, unsupported
    ``t3ver_state`` values, workspace rows without live identity, orphan
    workspace versions and duplicate workspace versions.

Inline child publishing checks
    Highlights the class of failures where a parent content element appears
    publishable but generated hidden child rows, such as Content Blocks
    collection tables, remain pending or lose their parent relation.

Seed fixture coverage
    Lists the deliberately broken states covered by
    ``webcon-easy-workspace:seed-diagnostics``. The optional
    ``article_grid_items`` fixture reports whether that demo table is installed.

Manual-only checks
    Lists real workspace risks that cannot be proven from database metadata,
    for example overwritten FAL files, folder-based file collection drift,
    external cache/index drift and editor intent conflicts.

Local failure fixture
=====================

The workspace checks are most useful together with the seed command in
disposable local data:

..  code-block:: bash

    vendor/bin/typo3 webcon-easy-workspace:seed-diagnostics
    vendor/bin/typo3 webcon-easy-workspace:seed-diagnostics --execute --page=1 --workspace=1

After seeding, the workspace checks should move from green checks to grouped
warnings/errors for the seeded failure classes. The diagnostics tables should
show the same affected rows with inspection SQL. Clean the seed rows after the
test or restore the database snapshot.

Repair rule
===========

The workspace checks are intentionally read-only. They should tell editors and
integrators **what failed and what to do next**, but repairs should still use
TYPO3 APIs such as ``DataHandler`` whenever possible. Direct SQL updates are
only appropriate for controlled repair scripts after the row identity and
editorial intent are known.
