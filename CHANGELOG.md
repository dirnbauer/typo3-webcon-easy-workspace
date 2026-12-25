# Changelog

All notable changes to Easy Workspace are documented in this file.

## [Unreleased]

### Fixed

- **Drifted `l10n_mode = 'exclude'` and synchronized fields no longer eject untouched translations into the top-level "Translations" section.** When a live translation held a stale value on an excluded or non-custom `allowLanguageSynchronization` field (such as `backend_layout`, `layout`, `CType` or a theme preset), saving the default language caused TYPO3 Core's `DataMapProcessor` to copy the default language's current value into the translation even though the default language did not change that field. `CoreWorkspaceChanges` now records current synchronized value hashes and custom `l10n_state` fields so `CompanionClassifier::mirrors()` keeps untouched translations folded as companions while keeping independently edited `l10n_state = 'custom'` fields as standalone changes (even when their new value matches the owner's) and preventing drifted entries from folding into unchanged copies.
- **No misleading translation edit chips on pure `l10n_mode = 'exclude'` template/layout changes.** Companions whose only changes relative to live are read-only `l10n_mode = 'exclude'` fields (not editable on translations in FormEngine) now stay silent in the dropdown and backend module instead of rendering "Changes in the translations too" lines with edit chips, while still publishing, staging and discarding atomically with their owner. Visible `synced` notices remain for genuinely overridable `allowLanguageSynchronization` fields (such as `pages.starttime`).

### Added

- **Optional `EXT:autotranslate` (`thieleundklose/autotranslate: ^3.8`, suggest-only) integration** in both the toolbar dropdown (all three layouts) and the Easy Workspace backend module:
  - Two-step **Publish & translate**: publishing to Live always runs first (`/publish`), capturing pre-publish changed fields, per-child changed fields, site identity and live `sys_file_reference` snapshots under a short-lived user-bound server token, followed by per-language `/translate` calls in Live context with `EXT:autotranslate`'s DataHandler hook suspended, live progress feedback and one-click retry for partially failed languages (skipping records that already succeeded). `changed` mode strictly requires a valid snapshot token and never falls back to translating the whole page.
  - Compact **Also translate** toggle in the footer / publish bar with per-language status pills (`update`, `new`, draft-blocked) and mode choice (*Update changed & add missing* / *Only add missing*), dynamically updating the primary publish button label.
  - Standalone **Translate all languages** action in the dropdown's View menu, empty state and backend module header.
  - Full edge-case & security handling: delegates only pure text translation to vendor's `TranslationProviderFactory` (with optional glossary support) while routing every record localization, child sync, orphan deletion, slug update and text update through a single TYPO3 Core `DataHandler` choke point on live records (`t3ver_wsid = 0`) — avoiding `fieldsToCopy` overwrites (`hidden`, untouched `pi_flexform`), unrelated relation clobbering, and workspace-unrestricted SQL queries. Includes per-record site revalidation, preflight across parent, target translation, permitted children and target-side orphans (permissions, `editlock`, `autotranslate_exclude`, `non_exclude_fields`, file mounts and active drafts across all workspaces), page-before-content ordering with automatic parent-page creation (surfacing runtime errors for retry), free-mode guard, explicit non-excluded child localization & orphan preflight, non-clobbering propagation of replaced `uid_local`/`crop`/`autoplay`, `DataHandler::$errorLog` verification, read-only `sys_file_metadata` inheritance notes, standalone + snapshot `retryToken` completion tracking, and independent mutation tracking for page cache flush and `WorkspaceRevision::bump(0)`.
  - Configuration options `options.webcon_easy_workspace.enableAutotranslate` (default `1`), `autotranslateDefaultChecked` (default `0`), and personal User Setting `webconEasyWorkspaceAutotranslateDefault`, enforced server-side along with Live workspace, page/content and target language permissions.

## [1.12.1] — 2026-12-23

### Changed

- Address editors consistently in German workspace messages and use British English spelling in the English interface.

## [1.12.0] — 2026-12-09

The dropdown is easier to read and to use, with every feature kept, and it
no longer names translation copies in which nothing changed.

### Changed

- **Translations TYPO3 only copied are no longer listed.** Saving a
  default-language element makes TYPO3 version every translation; measured
  on TYPO3 14.3.12, nothing in those versions differs from live after a
  text edit or after hiding the element, while a shared field (start time),
  a move or a delete does reach the translations. The dropdown now names
  only the latter, in one short line ("Ändert sich auch in den
  Übersetzungen (Startzeit): ZH HU", "Übersetzungen werden mitverschoben",
  "Übersetzungen werden mitgelöscht"). An identical copy has no line, no
  chip, no count, and the discard confirmation does not mention it; the
  server still takes it along on publish, review and discard, as in 1.11
  (`DropdownTranslationCopiesTest`). The header sentence no longer counts
  copies left behind; the cleanup section counts them.
- **A row says what changed.** Line two starts with the changed fields'
  labels ("Überschrift, Text", three at most), or "Neu", "Verschoben",
  "Gelöscht", then "Verborgen" / "Wieder sichtbar", behind a dot in the
  change colour; then time, author, column and type. `/items` rows carry
  `changedFields` and `visibilityChanged`.
- **Row actions** use TYPO3 Core's icons (`actions-open`,
  `actions-document-history-open`, `actions-eye`, `actions-delete`), have a
  tooltip and an accessible name each, and appear on hover and keyboard
  focus with a mouse, always on touch — in all three layouts. The row
  checkbox is 18 px; the whole row still toggles it.
- **Header** of two lines: the workspace, its stage, a new **View** menu and
  refresh; one sentence with the numbers. **Footer**: select-all, then the
  quiet "Open module" (moved from the header) and "Vorschau", and the
  publish button with its number, always in view.
- **Every cleanup discard asks first**, in every layout (Core's
  confirmation; "Klar" and "Effizient" discarded without a question).
- **States**: "Auf dieser Seite gibt es nichts zu veröffentlichen" with the
  way to the module when other pages have changes, else "Alles auf dieser
  Seite ist live."; the error says what to do ("Erneut versuchen",
  "Modul öffnen"); loading keeps the height of three rows.
- **Screen readers** hear the selection count once a run of clicks settles
  and a changed number of changes after a refresh.
- **The module follows the same rule.** A change's row in the Easy
  Workspace module names only the translations that change along, one line
  per kind with the dropdown's words; identical copies are no line, no count
  and no checkbox. The change's expanded view (its related records) names
  them once: "Arbeitskopien, die mit dieser Änderung live gehen: DE, ZH,
  HU". Publishing, "Zur Prüfung markieren", "Auswahl freigeben und
  veröffentlichen" and discarding from the module take them along, as
  before. Before, a row with only identical copies showed the removed
  label's key.
- **A publish in progress is visible and single.** From the click until the
  answer the dropdown's publish button is busy and disabled ("Wird
  veröffentlicht …"), the selection cannot change, a second click starts
  nothing, and screen readers hear "3 Änderungen werden veröffentlicht …".
  After 8 s the footer says "Wird noch veröffentlicht. Bei viel Betrieb kann
  das einen Moment dauern." A refusal, or a request that failed, ends in a
  clear state: the list is fetched again and the notification names what
  went live and what is still in the workspace, with the reason in
  brackets. The module's publish form
  posts once and marks itself busy.
- **One name for each thing** in the dropdown and the module: "Geändert"
  / "Changed" (not "Modified"), "Gelöscht" / "Deleted" (not "Wird
  gelöscht" / "Will be deleted") in the module's badges ("Erstellt" stays:
  it reports the record's creation in its history, not a new record); "Verlauf" instead of "Historie";
  "Änderungen" instead of "Datensätze" in the selection texts; the
  dropdown's empty text in the module; "Unveränderte Kopien" in every
  layout and the module (TYPO3 Core no longer says "Entwürfe ohne
  Änderung"); one discard name and Core's delete icon in the module; one
  ellipsis style for texts in progress.
- **Calmer look**: no shadows of the extension's own (the scroll edges and
  the raised cards of "Klar" are gone; only Core's flyout shadow remains),
  no decorative rings in the empty state, a dropdown of 480 px whose footer wraps rather than clipping a long German publish label.

### Fixed

- **Label files TYPO3 reads by accident.** All 954 units of the four label
  files (477 German) carried `state="translated"` on `<target>`, where
  XLIFF 2.0 has no state; TYPO3 14.3's `XliffLoader` reads the state on
  `<segment>` and, with `requireApprovedLocalizations` (Core's default),
  skips `initial` and `translated`. The German backend showed German only
  because the attribute sat where Core does not look; any tool that moved
  it to its proper place would have hidden every German label. Every unit
  is `<segment state="final">` now; `LabelFilesTest` loads each file with
  Core's own loader and fails on a skipped or empty unit, a segment that is
  not reviewed/final, a missing target or a state on `<target>`. Checked in
  the lab with a German backend user: dropdown and module German
  throughout, "Sie" throughout.
- **"Erstellt" next to "Geändert".** The module's history badge "Created /
  Erstellt" showed on a record that exists live when its history began
  today (made today, then edited in the workspace). It now belongs to
  records new in the workspace only, and such a record always shows it.
- A long German publish label ("13 Änderungen veröffentlichen") was clipped
  at the footer's edge; the dropdown is 480 px and its footer wraps.
- A list asked for while a publish or discard runs no longer fails with
  Core's "Element … does not exist" (an HTML error instead of the list,
  seen on the lab when the dropdown refreshed during a discard): the scan
  reads the rows again (`CoreWorkspaceChangesConcurrentWriteTest`).

### Added

- **View** menu in the header: the layout ("Klar", "Effizient",
  "TYPO3 Core", each with a hint) and "Zugehörige Datensätze zeigen". It
  applies at once and stores the editor's User Settings
  (`webconEasyWorkspaceLayout`, `webconEasyWorkspaceShowSubelementsToolbar`)
  through Core's persistent storage; a WAI-ARIA menu button with arrow
  keys, Escape and Tab.
- `Tests/E2E/gallery.spec.js` captures every layout, scheme and state;
  `Tests/JavaScript/dropdown-features.test.js` checks every feature by its
  accessible name in each layout.

### Removed

- The "Klar" layout's explainer callout (it explained the unchanged copies,
  which are no longer named) and its uc key
  `webconEasyWorkspace.copiesNoteSeen`; the labels
  `toolbar.companions.identical`, `toolbar.explainer.*` and
  `discard.modal.companions.identical`, `toolbar.empty.changed` and the
  TYPO3 Core layout's "draft" labels (`toolbar.summary.drafts`,
  `toolbar.cleanup.titleDrafts`, `…draftsShort` (now `…sameAsLive`),
  `…draftsHelp`, `…editDraft`, `…successDrafts`, `…skippedDrafts`); the
  module rows' `companionText`, `companionLabelKey` and `companionFields`
  (now `companionLines` and `copyCodes`); the tokens `--wew-shadow-ink`,
  `--wew-shadow-card`, `--wew-shadow-card-hover`, `--wew-shadow-soft`.

## 1.11.2 — 2026-10-24

- Refresh the jsdom support dependencies and run JavaScript checks on Node 26.12.1 with npm 12.2.1.

## 1.11.1 — 2026-10-23

- Update Playwright to 1.64.1, jsdom to 30.1.3 and Vitest to 5.0.5.
- Initialize focus-test fixtures in an active workspace: jsdom now correctly prevents focus in the hidden Live-workspace toolbar.

## [1.11.0] — 2026-10-10

One edit reads as one change. The translation copies TYPO3 makes when a
default-language element is saved ride on that element's row, go live and
are discarded with it, and each editor picks one of three layouts for the
dropdown.

### Changed

- Editing a default-language element no longer reads as four changes on a
  site with three translations. Core's `DataMapProcessor` writes the
  fields translations share with their parent (`l10n_mode=exclude`) into
  every translation on every save, without comparing values, and
  DataHandler versions each of them with its file references; the dropdown
  counted every copy (badge 4, "4/4", "4 veröffentlichen" for one header
  edit). The server now classifies the workspace once per revision
  (`CompanionClassifier`): a translation version that mirrors its parent's
  version — identical, the same synced values, the same move or delete,
  its nested records included — becomes a companion of that edit. The
  badge, the header, select-all and the publish button count edits only;
  the companions show on the edited row as one line per kind
  ("Übersetzungen unverändert: DE ZH HU", "Gilt auch für die Übersetzungen
  (Startzeit): …", "Übersetzungen werden mitverschoben: …"), and a chip
  opens that translation for editing. A translation someone edited stays a
  change of its own.
- Publishing, requesting review, approving and discarding an edit take its
  companions along on the server, after checking them again on fresh rows
  (`CompanionResolver`); a translation edited in the meantime is left out
  and named in a notification. The client sends the edits it selected, as
  before, so the module and the Visual Editor's decline button take the
  companions along too. Discarding the English hero header on the lab
  removes its three copies and their file references: before, the copies
  stayed behind as orphans.
- What a version changes includes the relations it keeps in MM tables
  (categories, select and group fields with `MM`, in columns and
  FlexForms; `ManyToManyRelations`): one category swapped for another, or
  the same categories in another order, is an edit, never a copy for the
  cleanup or a companion taken along. A relation table that cannot be read
  counts as changed. The frontend's `SYS_LASTCHANGED` stamp, written into
  live page rows on every render, is no edit.
- Core lists the versions an editor may see; its publish and discard act on
  every version nested below a record. An entry with a nested version the
  editor's list leaves out (a file reference outside their file mounts,
  one whose file is missing) is never a copy or a companion, and before a
  write every record taken along is checked against what core will act on
  (`CoreWorkspaceChanges::descendants()`). A translation of a translation
  is taken along only together with the companion it was made from.
- Core's publish and stage change also start at a record's outermost
  parent. A row below a version the editor's list leaves out (a translated
  collection item below another editor's translated element, for an editor
  without access to content elements) is never a copy or a companion, and
  every record taken along is checked upwards too
  (`CoreWorkspaceChanges::parentVersions()`): publishing the default item
  no longer takes the other editor's element and its other items live.
- A discard stays Core's discard, as in the Workspaces module — and the
  confirmation now says what it takes along. Core points the translations
  it moves or deletes along with an element at the element's version, and
  its discard removes every translation pointing at it: a translator's edit
  made after the move or deletion goes too (one made before keeps its
  pointer at the live element and stays). Before, the confirmation did not
  mention it. The classification now names every translation Core's discard
  of an entry reaches through such a pointer — at the entry's version, a
  version nested below it, or one discarded in turn — that is no companion
  of the entry: an entry's `dependents` carry `edited` (`false` for a new
  translation, as before for a new element's new translations). Every
  discard confirmation (the dropdown in all three layouts, the Visual
  Editor's decline button, the module) names them: "Neue Übersetzungen
  dieses Elements werden ebenfalls entfernt: …" and "TYPO3 verwirft dabei
  auch diese Übersetzungen, samt ihren eigenen Änderungen: …"
  (`discard.modal.dependentEdits`). The discard response adds
  `dependentsDiscarded`, and the success message says how many went along
  (`discard.success.dependents`). `companionsDiscarded` counts the copies
  core removed along with the change as well.
- "Approve and publish" works out the companions once, before the stage
  change; the checks before a write read their rows in batches.
- The badge payload counts edits: `changedCount`, `byTable` and `byState`
  (now with deleted and moved), `contextCount` and `records`, from which the
  Visual Editor draws its decline buttons. `versionCount` carries the
  Workspaces module's row count, `copyCount` and `copies` the cleanup's
  records. The caches of the scan, the counts and the page summary carry a
  new version, so entries of 1.10 are ignored.
- `/items` rows carry `role`, `companions`, `dependents`, `copyGroup` and
  `latestChangeUserUid`; the response carries `userUid` ("von Ihnen" for
  the editor's own edits) and short language codes with their `hreflang`.
- Every row has the same anatomy: the title on line one, line two starting
  with the change badge (one column to scan), then type · column · time ·
  author. The meta line shows whole parts only and never ends in a word
  cut short; the header summary spans the full width and keeps a number on
  the line of its noun.
- The row's checkbox is its keyboard stop, groups and sections are headings
  with nested lists, the summary describes the dialog instead of being a
  live region, and a status region announces silent outcomes.
- The module's checkboxes are on edits only; an edit's row names its
  companions ("Übersetzungen unverändert: DE, ZH, HU"), and a copy carries an
  "Unveränderte Kopie" badge.
- A Core modal opened from the dropdown reopens it when it closes. Core's
  plain record form (from the history's "Edit", or for a record without the
  contextual form) reports no save, so the list is fetched again whenever it
  closes; "open in full form" in the contextual sheet leaves the dropdown
  closed and focus in the form. A decline in the Visual Editor arms no focus
  request for a later open, and an open of the editor's own drops any left.
  While an action's request runs, focus waits on the control that started
  it and stays there when it fails; after a save from a translation chip it
  moves to the translation's own row, and when a list removes the focused
  control it moves to the stop now at its place. Translation chips keep
  their element across renders.

### Added

- Three layouts for the dropdown, chosen per editor in User Settings →
  Easy Workspace → "Darstellung der Veröffentlichungsliste"
  (`webconEasyWorkspaceLayout`; its first choice "Standard der Website"
  follows `options.webcon_easy_workspace.layout`, `clarity`). Data, counts and
  actions are shared; each layout is its own stylesheet scoped to
  `data-wew-layout`.
  - **Klar** (`clarity`, default): every edit a card with a bar in its
    change colour and its translations as the card's foot; selected cards
    stand raised. A callout explains once why TYPO3 made the copies;
    "Verstanden" hides it for good (Core's persistent storage, uc key
    `webconEasyWorkspace.copiesNoteSeen`).
  - **Effizient** (`efficiency`): a dense mail-client list with hover
    actions, locate on the type icon, muted unselected rows and keyboard
    shortcuts named in the footer — Entf discards (with confirmation),
    Strg/⌘+Enter publishes, A selects or clears all.
  - **TYPO3 Core** (`core`): Core's list idiom with hairlines, two-line
    titles and the change badges in one column; "Entwürfe ohne Änderung"
    can be discarded per element, both discards confirmed in Core's
    dialog.
- An "Unveränderte Kopien" section lists versions that change nothing and
  belong to no edit (a save without changes, an edit discarded in the
  Workspaces module), one line per element with its languages. "Kopien
  verwerfen" discards them through the new `discard-copies` route, which
  checks every record again and keeps one edited meanwhile, and one with
  `dependents` (Core's discard would take other translations along, and
  the cleanup asks no question); it honours `enableRevert`.
- Section headings for the other languages carry a checkbox that selects
  or clears all their edits.

### Removed

- The folded "Ohne inhaltliche Änderung" section of 1.10 and the
  "Unverändert" badge: an unchanged translation is no row any more. Its
  classes (`.wew-section--toggle`, `.wew-section--unchanged`,
  `.wew-row--no-content-change`) and six labels are gone.

## [1.10.1] — 2026-09-27

In a workspace with mount points, the dropdown lists the drafts on the pages
below the mounts again, and a mount point without a page no longer breaks it.

### Fixed

- In a workspace with mount points, the drafts on the pages below a mount
  are listed. Such a workspace's mounts are the editor's (an
  administrator's too), and core selects the whole workspace below the
  mounts only, as many levels deep as it is asked to. The toolbar asked for
  no level, so it found the drafts on the mount pages alone: since 1.9.0 a
  page below a mount read "0 changes on this page · N more elsewhere in the
  workspace" although it had drafts, and since 1.8.0 the workspace total
  missed them. `CoreWorkspaceChanges` now asks for every level (999), as
  core's actions for the entire workspace do. Lab, Staging (six mounts,
  175 pages below them): the scan finds 10 versions instead of 5 and takes
  about 670 instead of 170 ms, still once per editor and revision; a
  workspace without mount points is scanned as before.
- A workspace mount point without a page (deleted since the workspace was
  set up) no longer fails the dropdown with "Could not load pending
  changes" in the Development context, where core's "Undefined array key"
  in `WorkspaceService::getTreeUids()` is an exception. The mount point is
  logged as a warning that names the workspace and the page, and the
  changes below the other mount points are listed, one core scan per mount
  point until the workspace record is corrected. Other errors still fail
  the request.

## [1.10.0] — 2026-09-26

The dropdown shows the edited content elements first; translations and the
versions TYPO3 only made along with an edit start folded.

### Changed

- The page group lists the rows of the current view whose content someone
  edited first. Two sections follow folded and open with a click: "Without
  content change" (versions of this view TYPO3 only made along with an
  edit) and the other languages, called "Translations" in a view of the
  default language and "Other languages" otherwise, with a count such as
  "4 of 7 changed". Within each language the edited rows come first. Folded
  rows stay selected and publish and discard with the rest, as before;
  another page, news article or workspace starts folded again.
- The dropdown may use the viewport's height below the top bar (was 64 vh,
  at most 560 px), so an opened list rarely needs a scroll box of its own.
- The page group's count is the number of edited rows; its hover title says
  "N of M changed".

### Fixed

- A translation nobody edited no longer reads as "Changed". Editing an
  element in a workspace makes TYPO3 version its translations and its
  collection items along with it, as copies of the live rows; the list
  showed each copy as an edit of its own. Rows now carry `contentChanged`
  (in `/items`, on rows and related changes): a version identical to its
  live record gets a neutral "Unchanged" badge and a quieter title, the
  header counts it apart ("7 changes on this page · 3 without a content
  change"), and related changes name only the records that changed.
  ContentChangeDetector compares every column except the ones TYPO3
  maintains itself, empty values loosely; it runs inside the cached core
  scan, once per workspace revision, 500 versions per round trip.

## [1.9.2] — 2026-09-26

A batch discard that includes dependent records works in the Development
context again.

### Fixed

- Discarding a selection that holds records together with records that
  depend on them no longer fails in the Development context, in this
  module's batch actions and in Core's Workspaces module alike. TYPO3 v14's
  workspaces CommandMap rebuilds such a batch and gives each record an
  empty `version` command next to its `discard`; the workspaces hook then
  reads a missing `action` ("Undefined array key "action"", an exception
  in Development). The new DiscardDependencyCommandHook, registered after
  Core's, drops the empty commands, so the discards run as they already do
  in Production. BatchDiscardTest pins the Core behaviour: when it starts
  to fail, Core handles the map itself and the hook can go.

## [1.9.1] — 2026-09-26

A more compact dropdown: the same information in about half the height.

### Changed

- The header takes two lines: workspace icon, name, stage and two icon
  buttons (open the module, refresh), then the numbers. The "Workspace"
  eyebrow is gone, and "Open module" moved from its own footer row into
  the header.
- The footer is one row: select-all shows `selected/total` (the full
  sentence is its accessible name and hover title), then Preview and
  Publish.
- Rows are tighter (22px icons, one ellipsised meta line), a page group's
  title and path share one line, and the language headers are single lines.
  The other-languages hint is one short line ("Not shown in German ·
  published with the rest"); the full explanation is on hover and read to
  screen readers.
- With "Show subelement details in the toolbar menu" on, a row names its
  related changes on one line instead of one line per record; the full list
  with each change type is on hover.

## [1.9.0] — 2026-09-25

The dropdown tells the changes of the language the editor is looking at
from the ones of other languages, reads as one page instead of a stack of
chips, and asks the server a lot less.

### Added

- **Languages.** Every row carries its language. The list is split into the
  rows the page shows in the editor's current view — the languages selected
  in the page module or the Visual Editor, read from core's module data —
  and, set apart under their language, the rows the page only shows after
  a language switch. Those stay selected and publish with the rest; the
  section says why they are not to be seen. In a module without a language
  (a record list) every row is listed, the rows of other languages with a
  flag chip. `/items` takes `module` (the identifier of the module in the
  content frame) and returns `languages` (the site's) and `viewLanguages`.
- A collection item or file reference listed on its own names the element
  it belongs to ("in …"), from core's reference index.

### Changed

- **Header.** The workspace name is the title, one sentence sums up the
  numbers ("3 changes on this page · 12 more elsewhere in the workspace"),
  the stage is a labelled badge.
- **Rows.** Change types are core badges (as in the module), actions are
  core's borderless buttons, the empty and error states use core icons; no
  own pills, frames, mask gradients or shimmer.
- The type line of a Content Blocks collection row shows the table's title
  instead of the raw type value.
- `/items` returns the items once, in what the dropdown renders; the
  module's groups and the per-record change lists with their URLs stay with
  the module (a page of five changes: 8 KB instead of 50 KB).

### Performance

- **One core scan per revision.** `WorkspaceService::selectVersionsInWorkspace()`
  runs for the whole workspace once per editor and revision; the workspace
  total, a page's count and a page's list are taken from that scan (a page's
  rows are the subset core selects for the page: the page the version lives
  on, the page record and its translations, root-level records of tables
  that ignore the root-level restriction). A page's nested tree is cached
  as well. Lab, page with 10 changes in four languages: badge after a write
  1,801 → 1,332 queries (about 550 → 450 ms), list on open 1,044 → 280
  queries (286 → 130 ms); a cached badge stays at 6 queries.
- The list's per-row history reads the change log once without formatting
  or diffing every field of every entry (`RecordHistoryTimelineService::summary()`),
  and backend user names are read once per request.

## [1.8.0] — 2026-09-25

Easy Workspace now shows the Workspaces module's data instead of collecting
its own. The two disagreed: a change that only touched a collection item or
a file reference of an unchanged element — a new picture in a Desiderio
feature item, say — was missing from the workspace count, so the header chip
said "nothing pending" on every other page while the change waited to be
published.

### Changed

- **Changes come from core.** `WorkspaceService::selectVersionsInWorkspace()`
  finds the workspace's versions with the editor's table and page
  permissions, and `CollectionService` nests the records that depend on
  another one below it — the Workspaces module's own code path
  (`CoreWorkspaceChanges`). The badge, the dropdown and the module list the
  module's rows; the header's total is the module's count.
  `WorkspacesModuleParityTest` checks both against the module's grid.
- A changed collection item or file reference of an **unchanged** element is
  a row of its own, as in the module, instead of being shown under its
  element. A changed element still carries its changed children.
- A version whose fields equal the live record's is listed, as in the
  module. It used to be hidden as "no editor-visible change".
- Records stored on the page that are neither pages nor content elements
  (a news record in a page, for instance) are listed for that page.
- A move is listed on the page the record was moved to.
- Publish, discard, diff and history accept every workspace-aware table; the
  editor's rights are checked by DataHandler and core.
- The whole-workspace count and the page summary are cached per editor,
  because core's list depends on the editor's permissions.

### Removed

- The own collection and counting: `InlineChildResolver`,
  `WorkspaceVersionPresence`, the page and news scopes, the standalone-row
  lookups, `WorkspaceVersionConstraint` and the per-table count queries
  (3,400 lines).

### Performance

Core asks every workspace-aware table, and a Content Blocks installation has
hundreds. On the lab (Desiderio home page) an uncached badge takes 150 to
460 ms and the list 180 to 250 ms, against about 30 ms with 1.7.3's own
queries; a cached badge takes 3 to 9 ms. The cache is valid until the next
DataHandler write in the workspace.

## [1.7.3] — 2026-09-24

Editing in the Visual Editor was slow on production because of this
extension: every badge request of a Content Blocks page took 2.3 s of server
time, and while an editor worked the toolbar sent one every three to four
seconds per open tab — enough to keep one of six PHP workers busy for good.

### Fixed

- **A page count cost 15,000 queries.** Content Blocks defines every
  collection field as a base `tt_content` column, so each element carries a
  few hundred inline fields whatever its CType, and each of them was asked
  for changed children, per element — 15,393 queries and 2.3 s for the badge
  of a 40-element page without a single change; the list (`/items`) cost the
  same. The collection now resolves the field configuration once per type,
  fetches the children of all elements with one query per relation, skips
  every table that holds no row of the workspace (one `UNION ALL` finds
  those), overlays only rows that have a version, and does not build items
  for rows that cannot be listed. On that page: badge 30 queries and ~30 ms
  (6 ms from the cache), list ~35 ms. Results are unchanged — a new snapshot
  test pins every list, group and count of a scenario with edits,
  new/delete/move placeholders, translations, hidden elements, discarded
  drafts, collection children and file references to what 1.7.2 returned,
  and a comparison of 115 payloads (2,628 rows) from the production copy
  found no difference.
- `TcaUtility::table()` copied the whole `$GLOBALS['TCA']` on every call and
  `hasColumn()` all columns of the table; on a Content Blocks site that was
  most of the remaining PHP time. Both look the entry up directly.
- The whole-workspace count scanned `tt_content` (80 ms on 940 columns): no
  index starts with `t3ver_wsid`. The workspace condition is now phrased for
  Core's `(t3ver_oid, t3ver_wsid)` index (0.4 ms); IN lists stay below
  MySQL's `eq_range_index_dive_limit` for the same reason.
- The badge stamp did not move when a collection item, a file reference or
  file metadata was edited, so other tabs were not told and an open list did
  not refresh. A DataHandler hook now moves a per-workspace revision (in
  `sys_registry`) after every write to a workspace-aware table, and the stamp
  includes it.

### Changed

- **The badge no longer polls.** It asks the server when something was saved
  (Core DataHandler, page-tree and workspace events, a FormEngine save, a
  Visual Editor save, a module finishing to load), when the editor moves to
  another page or news article, and when another tab of the browser reports
  a change — never on a timer, on focus or on tab visibility. Changes made by
  other editors, the CLI or an MCP client appear at the next navigation or
  save in the open backend, not by themselves.
- One request at a time: every trigger goes through the debounce, at most
  one request is in flight per tab, and signals arriving meanwhile become a
  single follow-up — a Visual Editor save (several signals) costs one
  request. A scripted five-minute editing session now makes 13 requests;
  1.7.2 made 98.
- While the dropdown is open, a refresh fetches the list instead of
  `/badge`; the `/items` response now carries the same `badge` block, so
  list and count come from one request. The list is no longer fetched in the
  background on every navigation.
- The badge payload has `records` — the changed rows of the page — and the
  Visual Editor's decline buttons are drawn from it instead of from the list.
- A tab that noticed a change hands its answer to the other tabs over the
  `BroadcastChannel`; a tab on the same page applies it without asking the
  server. The Visual Editor preview script and the backend module no longer
  post to the channel themselves (each made every open tab ask the server);
  the preview bridges VE's `ve_saveEnded`, which VE sends only into its
  preview frames, as one message to the toolbar of its own tab.
- The page count is cached per page under the workspace stamp (cache
  `webcon_easy_workspace`, file backend, group `system`), so module switches
  and returning to a page cost a cache read.

### Added

- `Tests/Functional/Fixtures/Extensions/inline_stub` (a Content Blocks-shaped
  `tt_content` with 26 inline fields), `PendingItemsServicePageSnapshotTest`,
  `PageCollectionCostTest` (query counts through a Doctrine driver
  middleware), `WorkspaceRevisionTest`; vitest for the trigger matrix and the
  five-minute session.

## [1.7.2] — 2026-09-23

### Fixed

- The Visual Editor's decline button never loaded: its middleware read the
  backend user from a `backend.user` request attribute, which TYPO3 never
  sets. It now asks `BackendAccessGuard`, which falls back to
  `$GLOBALS['BE_USER']`, where the frontend authenticator puts the user.
  New functional tests build the request as TYPO3 does (no attribute) and
  cover workspace, live, no edit mode and no backend user.

## [1.7.1] — 2026-09-23

### Removed

- The embedded copy of the Workspace ChatOps extension (`Extensions/webcon_workspace_chatops`) and its unit test. It was a June 2026 snapshot that Composer never installed; the extension lives on as the separate `webconsulting/webcon-mcp-chat-bridge` package. The three later changes made to the copy here (input normalization with the `Value` utility, the 14.3.6 constraint, `#[\Override]` attributes) were handed over to that repository on the branch `import-from-easy-workspace`, with their history, before the removal.
- The copy's entries in `composer.json` (`autoload-dev`, `lint`), `phpstan.neon` and `.php-cs-fixer.dist.php`.

## [1.7.0] — 2026-09-23

### Fixed

- **The selection checkboxes in the toolbar dropdown were invisible.** Core's `.form-check-input` takes its box, border and check mark from tokens that only a `.form-check` wrapper defines; the dropdown used the input bare, so rows and "Select all" showed an empty gap. Both now use Core's `.form-check` markup.
- The dropdown's error state painted its message in the danger *badge* text colour — white on the light surface. It uses `--typo3-text-color-danger`.
- The row actions (changes, discard, show in preview) could not be reached without a mouse: they had `tabindex="-1"` and no key led to them. The active row's buttons now join the tab order, and ArrowRight/ArrowLeft step into and out of them.
- The module's selection summary reached the page as raw ICU (`{count, plural, …}`) until the script replaced it; the template passed a positional argument where the message needs `count`.
- Publish, review and discard messages in the module are rendered by Core's `Module` layout again (with icons and Core's markup), instead of being flushed by the controller and redrawn as bare Bootstrap alerts.

### Changed

- A selected row keeps only a light tint; with every changed row preselected, the old full tint turned the list into one coloured block. Without anything to select, the footer hides "Select all" and "Publish N" instead of showing them disabled.
- No hard-coded colour is left: `tokens.css` lost its hex fallbacks, and the outline, confirmation flash and discard tag drawn into preview frames use the backend's primary, success and danger colours, resolved in the toolbar's document and handed over as computed values.
- German labels say "Workspace" throughout (seven still said "Arbeitsbereich").
- PHP 8.4 idioms: typed class constants, `new Foo()->bar()`, `array_any()`, first-class callables, and `#[\Override]` on every implementing/overriding method (PHPStan now enforces it). The module's three sections are a `ModuleSection` enum instead of a string list, a map and two `match` blocks.
- Development: vitest 5, jsdom 30, Playwright 1.63, PHPStan ^2.2, testing-framework ^9.7; CI uses actions/checkout and setup-node v7 and Node 24; `.gitattributes` keeps development files out of the Composer archive.

### Added

- Functional test for the module controller (rendered through `ModuleTemplate`: heading, checkboxes, flash messages, formatted summary, records section) and JavaScript tests for the keyboard handling and the footer and row templates.

### Removed

- The Git tags `v14.0.0`–`v14.0.2` and the GitHub release "Easy Workspace 14.0.0". They predate the renumbering to 1.x and made Composer report 14.0.2 as the newest version.

## [1.6.1] — 2026-09-19

### Fixed

- Resolving a record's type label no longer goes through `BackendUtility::getLabelFromItemlist()`, deprecated for removal in TYPO3 v15. The functional suite fails on deprecations, and 1.6.0's new tests were the first to cover that code path, so the release tag went out red. The call is now `SchemaLabelResolver->getLabelForFieldValue()`, injected rather than fetched statically. Core's method was a thin forwarder to exactly that call, so behaviour is unchanged except that the record row is passed along, which lets an itemsProcFunc-driven type field resolve where the forwarder's empty default could not.

**Use 1.6.1, not 1.6.0** — same features, green gates.

## [1.6.0] — 2026-09-19

### Fixed

- **Workspace probes and soft-delete filters were dead code on TYPO3 v14.** `t3ver_wsid`, `t3ver_oid`, `deleted` and `tstamp` are no longer TCA `columns` in v14 — they are schema capabilities — so every guard written as `TcaUtility::hasColumn($table, 't3ver_wsid')` evaluated to false forever. Consequences: `/has-changes` reported "no changes" for every page and every news article; standalone `sys_file_metadata` drafts were never listed; and each `deleted = 0` constraint that sat behind the same check was silently dropped, so discarded (soft-deleted) drafts counted as pending. A new `RecordSchemaInspector` answers these questions through `TcaSchemaFactory`, and `WorkspaceRecordQuery`, `InlineChildResolver` and `WorkspaceDiagnosticsService` use it. `Tests/Functional/Service/RecordSchemaInspectorTest` pins the trap so the old form cannot come back.
- A news article's content elements no longer claim a backend layout column. They are addressed through `tx_news_related_news`, not through a layout, so their `colPos` is a leftover — it produced a meaningless "Column 0" in the meta line and split one article's elements into per-column groups.

### Added

- `Tests/Functional/Service/PendingItemsServiceNewsTest` covers a news article with several content elements end to end: all of them are listed (changed and, in All mode, unchanged), all reach the publish selection, the count matches, discarded drafts are excluded, and an article without content elements still lists its own record. The `news_stub` test extension gained the real `content_elements` inline relation so the relation is actually exercised.

### Changed

- The toolbar badge counts the current page or news article instead of the whole workspace. Editors read the badge as "what is pending here", so a workspace-wide number made every page look busy. The server now returns both counts (`contextCount` next to `changedCount`); the dropdown header keeps naming both as "N on this page · M elsewhere", and the badge falls back to the workspace total only where no page can be resolved at all (a module outside the Web group). `publish` and `discard` post their page/news context so the badge they echo back is already scoped.
- The dropdown is smaller: 440 px instead of 540 px wide (min-width 320 px), max-height 62 vh, tighter header, rows, footer and empty state, and the decorative extension tile in the header is gone. The toolbar icon — two offset squares with an arrow, for "a workspace version being pushed to Live" — now carries its own tooltip, so it no longer has to be guessed.
- Row actions (edit, changes, discard, show in preview) are always visible and drawn as buttons with a border. They used to fade in on hover, which hid from an editor what a row can do until they pointed at it.
- The selection checkbox in front of a row is bigger, uses the backend's accent colour and has a real hit area, and clicking anywhere on a row that is not a button toggles it.

## [1.5.0] — 2026-09-19

### Fixed

- The badge is right after a FormEngine save inside the module iframe. A classic save posts the whole form in the iframe, so Core emits neither a DataHandler event nor a `BroadcastChannel` message — the count stayed stale until the next poll (up to 45 s). `BadgeSync` now also listens for `typo3-module-loaded`, which every module and every iframe reload raises in the top document.
- The badge is right after an action inside a Core module that dispatches its events on its own `document` (for example publishing or discarding in the Workspaces module). `BadgeSync` attaches the same listeners inside the module iframe and re-attaches them on every module load.
- The badge no longer blinks to empty on every backend page load, and a failing `/badge` request can no longer blank it or hide the toolbar item: the count is rendered into the toolbar markup by the server (`data-wew-count`, `data-wew-workspace`) and `BadgeSync.seed()` adopts it before the first request.
- A change one tab noticed is announced to the others. Only the extension's own publish and discard posted on the `BroadcastChannel`, so a save Core announces locally left every other tab waiting for its 45 s poll. A tab that already holds the new stamp ignores the message, so it cannot bounce back and forth.
- In Live the toolbar item is no longer briefly visible before the script runs — the server ships `webcon-easy-workspace-toolbar--live` (`display: none`), and `BadgeSync` keeps it in sync with the `hidden` property.

### Added

- `Tests/E2E` — a Playwright scenario against a running installation, one reproduction per stale-count report: markup count, FormEngine save in the module iframe (and in a second tab), dashboard/Records/file list, module navigation without a page reload, Live and back, a change by another actor, discarding in Core's Workspaces module and, opt-in, publishing from the dropdown. `dropdown.spec.js` covers light/dark, keyboard navigation, accessible names and the loading/empty/error states, and writes the screenshots. Environment variables are documented in `Documentation/Testing.rst`; `npm run test:e2e`.
- `Tests/Functional/Backend/EasyWorkspaceToolbarItemTest` for the server-rendered count, plus vitest coverage for the seed, the module-load trigger and the in-frame listeners.

### Changed

- PHPStan configuration moved to `phpstan.neon` in the repository root and gained `phpstan/phpstan-phpunit`. `composer phpstan` needs no `--configuration`.

## [1.4.0] — 2026-09-12

### Fixed

- The toolbar badge now always shows the right number. Its count comes from one place — `WorkspaceChangeCounter` runs a single `COUNT(*)`/`MAX(tstamp)` aggregate per counted table for the user's active workspace — instead of being written by both the list refresh and the badge request. Outside page/news contexts (dashboard, list, file and records modules, other tabs) the badge no longer drops to 0: it counts the whole workspace, like the Workspaces module.
- Saves are picked up from every source: Core DataHandler broadcasts on the top frame, FormEngine save messages, Visual Editor saves (the preview script announces them on a `BroadcastChannel`), the backend module frame, other browser tabs, and — for CLI, MCP and other users' edits — a jittered 45 s poll while the tab is visible (paused when hidden, backing off to 5 min after three consecutive errors). Iframe enumeration at bind time is gone.
- List and badge refreshes no longer race: a request-id guard drops stale responses, every trigger goes through one 120 ms debounce, and the server `stamp` decides whether an open dropdown re-fetches its list.
- The toolbar item is hidden only when the server reports workspace `0`, not when the config attribute fails to parse.
- `/badge` and `/has-changes` no longer materialise the pending-items collection just to count.

### Added

- `Classes/Service/WorkspaceChangeCounter` and the `WorkspaceChangeCount` DTO (`total`, `byTable`, `byState`, `stamp`); `/badge`, `/has-changes` and the `badge` block of publish/discard responses share the payload `{context, workspaceId, workspaceTitle, changedCount, byTable, byState, latestChangeAt, stamp}`.
- Redesigned toolbar dropdown: workspace, stage and count chips ("N on this page · M elsewhere"), refresh button, page group header with icon and rootline path, rows with record icon, change-type pill, author and relative time, hover actions (edit, changes, discard, preview), sticky footer with select-all, `Publish N`, a Preview split button (open / copy link) and an "Open module" link. Empty, loading-skeleton and error states; `role="dialog"`, `role="list"`, roving tabindex (Arrow keys), Space selects, Enter edits, Escape closes; badge pulse on increment, row enter/exit transitions, `prefers-reduced-motion` honoured; dark mode through TYPO3 backend tokens.
- Icon set in the TYPO3 v14 line-art style: `wew-toolbar`, `wew-module`, `wew-change-new|changed|deleted|moved`, `wew-publish`, `wew-discard`, `wew-diff`, `wew-preview`, plus a redrawn `Extension.svg`.
- JavaScript unit tests with vitest (`npm test`), a `.php-cs-fixer.dist.php` with the TYPO3 ruleset, and a single CI workflow (lint, cgl, PHPStan level 8, unit, functional on MariaDB 10.11, vitest).
- Manual pages `Documentation/Badge.rst` and `Documentation/Toolbar.rst`.

### Changed

- **Breaking: CSS files renamed.** `Resources/Public/Css/easy-workspace.css` was replaced by `tokens.css`, `toolbar-menu.css`, `module.css` and `diff.css`. Custom overrides that referenced the old file or its `.wew-list__*` / `.wew-menu__*` class names must be updated.
- **Breaking: PHP 8.4 or newer is required** (`"php": "^8.4"`).
- The JavaScript module `menu-backend-save-sync.js` was renamed to `menu-decline-sync.js`; the new `menu-badge.js` owns the badge. Lit templates live in `Resources/Public/JavaScript/templates/`.
- PHPStan runs at level 8 with `phpVersion: 80400`; the CI matrix covers PHP 8.4 and 8.5.
- The toolbar badge label reads "N pending workspace changes" (no longer "… on this page").

### Notes

- Git tags `v14.0.0`–`v14.0.2` predate `v1.3.9` and are invisible to a `^1.x` constraint; use `^1.4` to receive this release.

### Also in this release (unreleased since 1.3.9)

#### Fixed

- Discard resolves live record IDs only within the acting user's active workspace and rejects foreign-workspace drafts, including for administrators. Live mode cannot discard workspace changes.
- DataHandler edits from command-line or ChatOps users no longer require an initialized browser session.
- Internal JavaScript imports now use TYPO3's import map, so cache invalidation covers every toolbar module.
- The toolbar badge follows Core's module-loaded event after backend publishing and navigation, replacing fragile iframe-load and URL tracking.
- Restored readable module introductions in the dark backend theme, an accessible toolbar name with an empty queue, and removed duplicate module overview descriptions.

#### Changed

- Raised the minimum TYPO3 version to 14.3.6 for both Easy Workspace and the optional ChatOps package.
- Removed the unused Fluid toolbar renderer and templates, versioned JavaScript entry wrappers, session change-stamp hook, duplicate test runner, unused UI state and obsolete CSS.
- Replaced outdated architecture and audit notes with current installation, configuration, contributor and upgrade documentation.
- Added functional regressions for workspace isolation, live-ID discard, table permissions and edits without a browser session.

## [1.3.9] — 2026-06-29

### Fixed

- Kept preview discard tags inside the visible iframe viewport when the target content element is near the top edge.
- Preserved preview context when locating or discarding content elements, avoiding toolbar overlap and unnecessary smooth scrolling.

### Changed

- Clarified primary page and news records in the toolbar as page properties and news articles.
- Added a short primary-record intent hint and adjusted the toolbar hierarchy styling so child content elements read as belonging to the page or article.

## [1.3.8] — 2026-06-27

### Changed

- Removed the last stale wording from the versioned JavaScript entrypoint.

## [1.3.7] — 2026-06-27

### Changed

- Removed the toolbar filter tabs ("To publish" / "All on page") and language scope controls ("Current" / "All languages"). The toolbar now shows publishable workspace changes directly.
- Removed the related toolbar TSconfig options, labels, Fluid partials, CSS, and Lit state/persistence code.

## [1.3.2] — 2026-06-18

### Fixed

- The backend no longer crashes with *"Typed property
  `EasyWorkspaceToolbarItem::$request` must not be accessed before
  initialization"* when rendering the topbar. TYPO3's
  `BackendController::getToolbarItems()` calls every toolbar item's
  `checkAccess()` (inside `array_filter`) *before* it calls `setRequest()`
  (inside the surrounding `array_map`), so `$this->request` is never
  initialized at access-check time. `checkAccess()`/`userCanUseWorkspaces()`
  now resolve the backend user through `BackendAccessGuard` with no request
  argument, falling back to the `BE_USER` global exactly as the guard is
  documented to do for toolbar rendering — mirroring how every core toolbar
  item performs its access check. The request-dependent render methods
  (`getItem()`, `getDropDown()`) are unchanged; they run after `setRequest()`.

## [1.3.1] — 2026-06-16

### Fixed

- The per-element "decline workspace change" button no longer fails to load.
  `VisualEditorDeclineButtonMiddleware` registered the frontend module as
  `@webconsulting/webcon-easy-workspace/visual-editor-decline-button` without
  the `.js` extension, so the importmap resolved it to a URL that returned
  **404** and the discard button silently never appeared in the Visual Editor.
  Added the missing `.js` (matching every other module load in the extension).

## [1.3.0] — 2026-06-15

### Fixed

- The toolbar badge (and toolbar visibility) now update without a full page reload after content is added to the workspace. The toolbar listened for `typo3:pagetree:refresh` / `workspace:changed` / `workspaces:refresh` but not for `typo3:datahandler:process` — TYPO3's canonical "content changed" signal, fired by `ajax-data-handler.js` and re-dispatched across frames on the top document by `BroadcastService` — so add/hide/delete/move operations left the count stale. Adding that one event to the existing listener fixes it event-driven, with no polling. A single cheap safety net remains: the badge refreshes when the backend tab regains visibility (catches changes made in another tab or any signal missed while hidden).
- The toolbar item is now rendered as a hidden marker for any user who can use workspaces, even while they are in Live (`checkAccess()` no longer requires an active non-live workspace). This keeps the element in the DOM so it can be revealed and filled the moment the user enters or populates a workspace, instead of only appearing after a topbar re-render or full reload. Users with no workspace access still get nothing.
- `WorkspaceChangeInvalidationHook::processCmdmap_postProcess()` no longer fatals when DataHandler invokes it with `$pasteUpdate = false` (which core passes for every non-paste command, i.e. every publish and discard). Caught by the new functional test suite.
- After a discard ("Diese Änderung verwerfen"), edit-save, or history rollback, the Visual Editor preview no longer reloads back to the page header. The affected content element is re-centered in the viewport with a brief green confirmation flash; if it was removed (a new record discarded, a pending delete cancelled) the prior scroll position is restored instead of snapping to the top.
- The toolbar "show" button now reliably reveals a content element's Visual Editor icon bar: the `ve-drag-handle` toolbar is forced visible in the element's shadow root (synthetic mouse events do not trigger its CSS `:hover`), and restored on mouse-out.

### Added

- PHPUnit test infrastructure via `typo3/testing-framework` (`Build/phpunit/`, `Tests/Unit/`, `Tests/Functional/`): 50 unit tests covering `Value`, `PublishSelectionNormalizer`, `WorkspaceTablePolicy`, `BackendAccessGuard` and `ConfigurationProvider`, plus 6 functional tests running real DataHandler publish/discard round-trips (including permission-denial and foreign-workspace rejection) against sqlite.
- `Build/Scripts/runTests.sh` now supports `-s unit|functional|lint|phpstan|ci` and `-p <php-version>`; `composer test` runs the full chain.
- The CI matrix (PHP 8.2–8.5) executes lint, PHPStan, unit and functional suites as separate steps.

### Security

- All toolbar AJAX read endpoints (`items`, `has-changes`, `badge`, `diff`, `preview-link`) now verify backend page-show access (`readPageAccess`) for the requested page or news storage page before returning workspace data.
- The diff endpoint additionally restricts workspace rows to the user's active workspace (admins may inspect any workspace).
- History rollback now requires `tables_modify` permission and page access for the affected record, and failures are logged.
- Publish/discard run pre-flight permission checks (`tables_modify`, workspace membership) and pass the acting backend user to DataHandler explicitly; DataHandler remains the enforcement layer.
- The "Tests & diagnostics" module section (schema scan details, repair SQL) is now admin-only, both via module registration (`access: admin`) and a controller-side section guard.

### Changed

- The pending-items mode (`changed`/`all`) and toolbar context (`none`/`page`/`news`) are now native backed enums (`Enum\PendingItemsMode`, `Enum\ToolbarContext`) instead of loose string constants; all service signatures are type-safe and the AJAX wire format is unchanged. `PendingItemsService` lost ~70 lines of duplicated empty-payload/context plumbing in the process.
- The Visual Editor decline button builds its icon with `createElement` instead of `innerHTML`.
- Removed 10 orphaned labels (each from both `locallang.xlf` and `de.locallang.xlf`) that were no longer referenced by any template, service or JS module.
- New `Security\BackendAccessGuard` centralizes backend-user resolution (PSR-7 `backend.user` attribute first, `BE_USER` global only as fallback) and shared permission checks; scattered `$GLOBALS['BE_USER']`/`$GLOBALS['LANG']` access across controllers, services, middleware and the toolbar item was removed.
- `LocalizationService::resolveLabel()` replaces four copy-pasted per-service `getLanguageService()` helpers.
- `PublishSelectedService` validates workspace membership and resolves live uids in one query per table (previously one query per record) and derives workspace/soft-delete columns from the TCA schema (`TcaSchemaFactory`) instead of live database schema introspection.
- `WorkspaceTablePolicy::isAllowed()` results are memoized per request.
- Fluid templates render timestamps with Fluid 5.3 ICU patterns (`f:format.date pattern="…"`, request-locale aware) instead of pre-formatted PHP strings.
- Duplicated history-tab and rollback-button wiring in the backend module JS now reuses the shared implementations from `menu-modals.js`.
- The Visual Editor decline button label is localized (served via inline labels from the middleware) instead of hardcoded English.

### Accessibility

- Diff trigger buttons expose an `aria-label`; the module placeholder announces itself via `role="status"`.

## [1.2.9] - 2026-06-08

### Fixed

- Discard target resolution now checks TYPO3 workspace system fields (`t3ver_*`) against the database schema instead of normal TCA columns. This avoids falsely rejecting valid workspace rows such as `tt_content` with "record does not belong to the active workspace".

## [1.2.8] - 2026-06-08

### Fixed

- Discard now treats TYPO3 DataHandler as the source of truth for resolved workspace rows instead of failing on a preflight workspace-access check. Live UIDs are resolved by unique workspace overlay, and the service verifies that the workspace row was actually removed before reporting success.

## [1.2.7] - 2026-06-08

### Fixed

- Discard no longer rejects admin users before TYPO3 DataHandler runs when the AJAX bootstrap cannot resolve the workspace through Core's internal `checkWorkspace()` helper. The temporary DataHandler workspace state now carries the matching workspace record and is restored after the command.

## [1.2.6] - 2026-06-08

### Fixed

- Discard is now idempotent for stale toolbar requests: if the workspace row was already removed or the live record no longer has an accessible workspace overlay, the endpoint returns success instead of a misleading workspace mismatch error.

## [1.2.5] - 2026-06-08

### Fixed

- Discard now resolves posted live record UIDs to their unique accessible workspace overlay when the backend request has no reliable active workspace state.

## [1.2.4] - 2026-06-08

### Fixed

- Discard now resolves the target workspace from the workspace record itself and runs TYPO3 DataHandler inside that workspace context, so valid rows such as `tt_content#26304` are no longer rejected when request workspace state is stale or incomplete.

## [1.2.3] - 2026-06-08

### Fixed

- Discard and publish actions now resolve the active workspace from the backend user before running DataHandler commands, avoiding false "record does not belong to the active workspace" errors when Context and backend-user workspace state diverge.
- Discard confirmation and preview copy now explains the actual workspace outcome for modified, new, delete-placeholder, and move-placeholder records.

## [1.2.2] - 2026-06-08

### Fixed

- Toolbar footer now uses short action labels for all and partial selection states, avoiding truncated German helper text beside the publish button.

## [1.2.1] - 2026-06-08

### Fixed

- Toolbar dropdown selection now preserves explicit user choices across AJAX refreshes and badge polling. Choosing "Alle abwählen" no longer reselects all changed records after the next refresh.

## [1.1.1] - 2026-06-07

### Fixed

- Visual Editor saves now refresh the Easy Workspace toolbar reliably: resolve page context from backend module iframe URLs (`?id=`), force-refresh after `ve_saveEnded`, accept same-origin save signals when iframe discovery is briefly stale, and stop attaching save listeners inside the preview iframe (avoids interfering with Visual Editor postMessage).
- News context detection scans only Visual Editor / preview iframes, not every backend iframe (FormEngine modals no longer steal scope).

### Changed

- **Toolbar UI:** The dropdown menu is now a Lit component (`components/wew-toolbar-menu.js`, Visual Editor style) with light DOM so existing CSS keeps working. AJAX returns JSON item data only; labels still come from PHP via the `config` attribute.
- **Distribution:** GitHub/VCS install only; removed Packagist-oriented install instructions from README and manual. Package is not published on Packagist.

## [1.1.0] - 2026-06-06

### Changed

- News is scoped to a single article on its **detail view** (Visual Editor / preview page, or FormEngine edit form): the news record plus linked content elements, instead of scanning every news record on the selected page or folder. Driven by `tx_news_pi1[news]` in the preview iframe and the news edit-form URL; gated by `enableNewsBundles`.
- **Refactor:** Extracted `PublishSelectionNormalizer`, `ModuleSectionViewDataFactory`, and `EasyWorkspaceModuleDocHeaderBuilder`; added `PendingItemsService` context dispatchers (`toolbarCollectionForContext`, `hasChangesForContext`, `listForContext`). `EasyWorkspaceModuleController` reduced from ~736 to ~456 lines.
- **Documentation:** Rewrote `README.md` and the TYPO3 manual for the Fluid toolbar + glue JS architecture; added `Documentation/Contributing.rst` with layer model, thermo-nuclear review outcome, measured file-size inventory, watch list, and PR blocker checklist; removed screenshot assets and `Documentation/Screenshots.rst`.
- **Security:** Removed standalone `SECURITY.md`; security reporting and audit summary now live in the README and manual.

### Fixed

- Toolbar dropdown was rendered behind the module content iframe after switching into a workspace without reloading. The menu is now (re)converted to a native top-layer popover when its toolbar item is injected by a topbar re-render.

### Security (audit 2026-06-03)

- **Verified:** Table allow-list (`WorkspaceTablePolicy`), active-workspace checks before publish/discard cmdmaps, `enabled` / `enableRevert` / `enablePreviewLink` server-side gates, parameterized SQL, generic AJAX error messages, TYPO3 v14 `discard` command, stale workspace dependency listener, POST-only mutating routes, backend authentication and route tokens on all endpoints.
- **Accepted backend scope:** `items` / `hasChanges` / `diff` do not call `readPageAccess()` explicitly; TYPO3 backend session and record-level APIs still apply. Optional hardening: add page/news access checks before listing or diffing if your site requires stricter IDOR prevention than Core defaults.
- **Report vulnerabilities:** [GitHub Security Advisories](https://github.com/dirnbauer/typo3-webcon-easy-workspace/security/advisories/new) (private) — not public issues.

## [14.0.0] - 2026-05-24

### Added

- First stable TYPO3 14.3+ release of Easy Workspace.
- Backend toolbar dropdown and server-rendered Easy Workspace module for page-scoped workspace publishing.
- Publishing support for page records, content elements, inline child records, file references, file metadata, and optional EXT:news bundles.
- Checks and diagnostics submodule for workspace integrity issues and manual release risks.
- English and German XLIFF 2.0 labels for backend UI, diagnostics, and health-check output.

### Changed

- Composer metadata is the release source of truth for TYPO3 14.3+ classic-mode compatibility.
- Installation documentation now targets the tagged `^14.0` release.

### Security

- Publishing and discard actions use TYPO3 backend routes, route tokens, and TYPO3 DataHandler commands.
- Workspace dependency handling ignores stale references only after verifying missing source or target records.
