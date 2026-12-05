..  _upgrading:

==============
Upgrading
==============

This extension targets TYPO3 14.3 LTS. The minimum Core version is now
14.3.6, the security and maintenance release of 11 August 2026. Earlier
TYPO3 major versions are not supported by this codebase.

Upgrading to 1.12.0
===================

Flush the caches after the update (labels and JavaScript changed). Nothing
to migrate; things to know:

- The dropdown names no translation copy in which nothing differs from live
  (companion kind ``identical``): the line "Translations unchanged: …", its
  chips and the copies count in the header sentence are gone. Such copies
  still go live, are sent to review and are discarded with their edit, on
  the server, as in 1.11. Translations that take over a shared value, move
  along or are deleted along are still named in one short line.
- ``/items`` rows carry ``changedFields`` (labels of the changed fields) and
  ``visibilityChanged``. Line two of a row says what changed in these words.
- The header has a **View** menu (layout, related records). It writes the
  existing User Settings ``webconEasyWorkspaceLayout`` and
  ``webconEasyWorkspaceShowSubelementsToolbar`` through Core's persistent
  storage. "Open module" moved from the header to the footer.
- Row actions use Core's icons (``actions-open``,
  ``actions-document-history-open``, ``actions-eye``, ``actions-delete``)
  and show on hover and keyboard focus (always on touch), in all layouts.
- Every layout asks before it discards copies left behind; "Clear" and
  "Efficient" discarded them without a question before.
- Removed: the "Clear" layout's explainer callout and its uc key
  ``webconEasyWorkspace.copiesNoteSeen`` (an editor's stored value is simply
  no longer read), the labels ``toolbar.companions.identical``,
  ``toolbar.explainer.*`` and ``discard.modal.companions.identical``, and the
  tokens ``--wew-shadow-ink``, ``--wew-shadow-card``,
  ``--wew-shadow-card-hover`` and ``--wew-shadow-soft``. A site stylesheet
  that used them falls back to no shadow.
- The module follows the same rule: a change's row names only translations
  that change along; identical copies are named once in the change's
  related-records view ("Workspace copies that go live with it"). The view
  data of a row carries ``companionLines`` and ``copyCodes`` instead of
  ``companionText``, ``companionLabelKey`` and ``companionFields``; a site
  that overrides ``RecordRow.html`` has to follow.
- One name for each thing: the module's badges say Changed and Deleted
  (labels ``state.modified``, ``state.delete``,
  ``history.action.modified``); German says
  "Verlauf" for history; the TYPO3 Core layout says "Unchanged copies" and
  its "draft" labels are gone (``toolbar.summary.drafts``,
  ``toolbar.cleanup.titleDrafts``, ``toolbar.cleanup.draftsShort`` → now
  ``toolbar.cleanup.sameAsLive``, ``toolbar.cleanup.draftsHelp``,
  ``toolbar.cleanup.editDraft``, ``toolbar.cleanup.successDrafts``,
  ``toolbar.cleanup.skippedDrafts``), as is ``toolbar.empty.changed``. Label
  overrides of those keys have nothing to override any more.
- A publish from the dropdown is busy and single until its answer; a failed
  request is checked against a fresh list. New labels
  ``toolbar.publishing.status``, ``toolbar.publishing.slow``,
  ``publish.failed.stillThere``.
- The label files keep the state on ``<segment state="final">`` (XLIFF
  2.0), not on ``<target>``. A translation or override file of your own in
  XLIFF 2.0 should do the same: TYPO3 14 skips segments in state
  ``initial`` or ``translated`` while ``requireApprovedLocalizations`` is on.
- The module's "Created" badge appears only on records new in the
  workspace.
- New JavaScript modules ``menu-cleanup.js`` and ``templates/view-menu.js``
  (import map, no build step).

Upgrading to 1.11.0
===================

Flush the caches after the update: the cached scans, counts and page
summaries changed their shape (their cache identifiers carry a new version,
so stale entries are ignored either way). On a lab with linked clones, also
clear OPcache. Nothing to migrate; things to know:

- The badge, the header and the publish button count **edits**. The
  translation copies TYPO3 makes along with an edit of the default
  language ride on that edit's row as companions and no longer count: one
  edited element reads as 1 where 1.10 said 4 (see :ref:`toolbar-copies`).
- Publishing, requesting review, approving and discarding an edit take its
  companions along on the server, after checking them again on fresh rows.
  The Easy Workspace module does the same for its checkboxes. A
  translation someone edited is never added to a write.
- A discard stays Core's discard: discarding a moved, deleted or new
  element removes the translations that point at its version, a
  translator's later edit included, as in the Workspaces module. The list
  names them (``dependents`` with ``edited``), every discard confirmation
  says which go, and the discard response counts them
  (``dependentsDiscarded``; see :ref:`toolbar-dependents`).
- Versions that change nothing and belong to no edit are listed in an
  "Unchanged copies" section with a "Discard copies" button (new route
  ``webcon_easy_workspace_discard_copies``, ``POST``, honours
  ``enableRevert``).
- The badge payload's ``changedCount`` and ``byTable`` count edits;
  ``versionCount`` carries the number of rows the Workspaces module lists,
  ``copyCount`` and ``copies`` the cleanup's records. ``records`` lists
  edits only, so the Visual Editor's decline buttons no longer appear on
  translation copies.
- ``/items`` rows carry ``role`` (``change`` or ``copy``), ``companions``,
  ``dependents``, ``copyGroup`` and ``latestChangeUserUid``; the response
  carries ``userUid``, its languages ``code`` and ``hreflang``.
  ``contentChanged`` keeps its meaning.
- Each editor can pick the dropdown's layout in User Settings (new setting
  ``webconEasyWorkspaceLayout``, default from
  ``options.webcon_easy_workspace.layout``, ``clarity``). The toolbar loads
  three more stylesheets, ``Css/layouts/*.css``.
- The folded "Without content change" section of 1.10 is gone, and with it
  ``.wew-section--toggle``, ``.wew-section--unchanged``,
  ``.wew-row--no-content-change`` and the labels
  ``toolbar.summary.unchanged``, ``toolbar.section.unchanged``,
  ``toolbar.section.unchangedHint``, ``toolbar.row.unchanged``,
  ``toolbar.row.unchangedTitle`` and ``toolbar.languages.changedCount``.
  A site stylesheet or label override that targeted them has nothing to
  target any more.

Upgrading to 1.10.0
===================

Flush the caches after the update (a service gained a dependency). Nothing
to migrate; things to know:

- ``/items`` rows and their ``childChanges`` carry ``contentChanged``,
  false for a version identical to its live record (see
  :ref:`toolbar-unchanged`). A client that ignores the key sees the
  previous behaviour.
- The other-languages header is a button now. ``.wew-section--other`` is
  gone; the folded sections are ``.wew-section--toggle`` list items
  (``.wew-section--other-languages``, ``.wew-section--unchanged``) holding a
  ``.wew-section__toggle`` button.
- The dropdown's maximum height is the viewport below the top bar.

Upgrading to 1.9.0
==================

Flush the caches after the update (new services). Nothing to migrate;
things to know:

- The dropdown lists the changes of other languages apart from the ones
  the editor's module shows (see :ref:`toolbar-languages`). ``/items`` takes
  a ``module`` parameter and returns ``languages`` and ``viewLanguages``; it
  no longer returns ``itemGroups`` / ``changedItemGroups`` and its items
  carry ``languageUid`` and ``parent`` but no ``changeRecords`` or
  ``changeBadges``. The module's payloads are unchanged apart from the two
  new item keys.
- Core's version selection runs once per editor and workspace revision; the
  rows and each page's nested tree are cached in ``webcon_easy_workspace``
  next to the counts.
- The toolbar's change-type pills, icon buttons and empty-state art are
  replaced by Core's ``.badge``, ``.btn-borderless`` and icons; a site
  stylesheet that targeted ``.wew-pill`` or ``.wew-iconbtn`` has nothing to
  target any more.

Upgrading to 1.8.0
==================

Flush the caches after the update. Nothing to migrate; what editors see
changes to match the Workspaces module:

- Changed collection items and file references of unchanged elements are
  rows of their own, and they count.
- Versions identical to the live record are listed.
- The counts depend on the editor's table and page permissions, as the
  module's do.

Upgrading to 1.7.3
==================

Flush the caches after the update (new ``ext_localconf.php``, new services).
Nothing to migrate; things to know:

- The badge no longer polls and ignores focus and tab visibility: changes
  made by other editors, the CLI or an MCP client appear at the next
  navigation or save in an open backend (see :ref:`badge`).
- A DataHandler hook (``processDatamapClass`` / ``processCmdmapClass``, key
  ``webcon_easy_workspace``) keeps a revision per workspace in
  ``sys_registry`` (namespace ``webcon_easy_workspace``).
- New cache ``webcon_easy_workspace`` (``SimpleFileBackend`` in
  ``var/cache/data``, group ``system``). Override it in
  ``$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']``
  like any other cache.
- The badge payload has ``records``; the ``/items`` response has ``badge``.
  Clients that read these endpoints themselves can ignore both.

Upgrading to 1.7.2
==================

No migration. The decline button in the Visual Editor now appears for
editors in a workspace; it had never loaded (see the changelog).

Upgrading to 1.7.1
==================

No migration. The copy of the Workspace ChatOps extension that sat in
``Extensions/webcon_workspace_chatops`` was removed. It was never installed
by Composer (the package only loaded its classes for its own tests) and has
been superseded by the separate ``webconsulting/webcon-mcp-chat-bridge``
extension. Installations that registered that folder by hand as a local path
repository must switch to the chat bridge.

Upgrading to 1.7
================

No migration. Things to know if you override the toolbar's markup or styles:

- The row and select-all checkboxes are wrapped in Core's ``.form-check``
  (``span.form-check.wew-row__check-wrap`` and
  ``div.form-check.wew-menu__selectall``). Core defines the checkbox tokens
  on that wrapper; without it the boxes rendered invisible.
  ``.wew-menu__selectall-check``, ``.wew-menu__selectall-label`` and
  ``.wew-sr-only`` are gone (the hint uses Core's ``.visually-hidden``).
- The action buttons of the active row are tabbable
  (``tabindex="0"``), the others stay ``-1``.
- The module no longer flushes the flash message queue itself; Core's
  ``Module`` layout renders publish, review and discard messages. The
  ``FlashMessage`` partial was removed.
- ``IFRAME_HIGHLIGHT_STYLE`` left ``menu-constants.js``; the preview
  outline is built by ``highlightStyle()`` in ``menu-preview-locate.js``
  from the backend's tokens.

The Git tags ``v14.0.0``–``v14.0.2`` were deleted from both remotes, and
the GitHub release of 14.0.0 with them: 14.0.0 was the first release
before the version line was renumbered to 1.x, and 14.0.1/14.0.2 pointed
at the commits of 1.3.5 and 1.3.6. Composer no longer offers 14.0.2 as the
"latest" version; a constraint on ``^14.0`` no longer resolves, use
``^1.7``.

Upgrading to 1.6
================

No migration. The toolbar badge now counts the **current page or news
article** instead of the whole workspace (:ref:`badge`); 1.4.0 had moved it
the other way, and editors read it as "what is pending here". The
whole-workspace number is still in the dropdown header
("N on this page · M elsewhere") and still in the payload as
``changedCount`` — the badge reads the new ``contextCount`` and falls back
to ``changedCount`` where no page can be resolved. Integrations that read
``changedCount`` keep working unchanged.

The dropdown is narrower (440 px, min-width 320 px) and denser, its header
no longer renders the extension tile, and the row actions are permanent
instead of hover-revealed (no ``opacity`` transition on
``.wew-row__actions``). Site stylesheets that positioned the dropdown by
its old 540 px width or restyled ``.wew-menu__brand`` need adapting.

Two behaviours change because a v14 trap was fixed (see the changelog):
``/has-changes`` answered ``false`` for every context and now answers
truthfully, and discarded (soft-deleted) drafts no longer count as pending.
Integrations that worked around the first by ignoring ``hasChanges`` can
stop doing so.

Upgrading to 1.5
================

No migration. 1.5.0 fixes the remaining cases in which the badge went
stale (:ref:`badge`) and adds a browser scenario (:ref:`testing-browser`).

One thing to know if you style the toolbar item: it now carries
``webcon-easy-workspace-toolbar--live`` (``display: none``) while the user
is in Live, and the badge ships ``data-wew-count`` and
``data-wew-workspace``. Overrides that assumed an always-visible item or an
always-empty badge in the server markup need adapting.

Upgrading to 1.4
================

1.4.0 requires **PHP 8.4 or 8.5**. Update the constraint to ``^1.4``.

**Breaking: CSS files renamed.** ``Resources/Public/Css/easy-workspace.css``
was replaced by ``tokens.css``, ``toolbar-menu.css``, ``module.css`` and
``diff.css``; the dropdown markup and its ``.wew-*`` class names changed
with the redesign. Site stylesheets that referenced the old file or its
selectors must be adapted; theming now works through the ``--wew-*`` tokens
(see :ref:`toolbar-styling`).

The toolbar badge counts the whole active workspace instead of the current
page (:ref:`badge`). ``/badge`` and ``/has-changes`` return the new payload;
integrations that read ``changedCount`` keep working, ``pageUid``/``newsUid``
are no longer echoed. Publish and discard responses gained a ``badge`` key.

JavaScript: ``menu-backend-save-sync.js`` became ``menu-decline-sync.js``,
``menu-badge.js`` owns the badge, templates live in
``Resources/Public/JavaScript/templates/``. Flush caches and reload open
backend tabs after the update so the import map picks up the new modules.

Updating an existing TYPO3 14.3 project
======================================

Back up the installation, then update the extension and Core together:

..  code-block:: bash

    composer update webconsulting/webcon-easy-workspace 'typo3/cms-*' --with-all-dependencies
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush

Reload open backend tabs after flushing caches. The toolbar now loads
``components/wew-toolbar-menu.js`` directly through TYPO3's import map.
Custom overrides must stop referring to the removed
``easy-workspace-menu-element*.js`` wrappers or the old Fluid toolbar
renderer/templates. The active backend module templates remain available.

No extension database schema or data migration is required for this cleanup.
The unused session change-stamp hook was removed; toolbar refresh continues
through Core events and does not need session data to be migrated. The badge
JSON no longer contains the unused ``revision``, ``changedAt`` or
``changedWorkspaceId`` bookkeeping fields.

Behavior corrections
====================

Discard now rejects Live mode and foreign-workspace rows, even for
administrators. Live UIDs from preview controls resolve only inside the
active workspace. Repeated discards remain harmless. Integrations must
select the intended workspace before calling mutation services; stale user
record fields or a different Context aspect no longer select a workspace.

From TYPO3 12 or 13
==================

Upgrade the host installation through TYPO3's supported major-version steps
and execute its schema updates and upgrade wizards before installing this
v14-only extension. There are no v12/v13 compatibility branches here.

Verification
============

Run ``composer test`` and ``composer audit`` in the extension checkout.
In the host project, check the toolbar and all Easy Workspace sections,
publish/discard sample drafts, and confirm the resulting live content.
Test news and Visual Editor flows when those optional extensions are installed.
