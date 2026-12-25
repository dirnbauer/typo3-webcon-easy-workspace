..  _configuration-reference:

=======================
Configuration reference
=======================

Easy Workspace ships ``Configuration/user.tsconfig``. TYPO3 14 loads
this file automatically for active extensions, so no manual import is needed.

Override precedence is:

1. Page TSconfig on the current page.
2. User TSconfig on the backend user.
3. User TSconfig on backend user groups.
4. The shipped defaults.

Backend users also get personal Easy Workspace switches in TYPO3's
``User Settings`` module. The shipped TSconfig values define the defaults
for those personal switches until a user saves their profile. The
administrator master switch ``enabled = 0`` still disables the feature
for everyone.

The personal switches apply to both entry points: the top-right toolbar
dropdown and the Easy Workspace backend module below the TYPO3 Workspaces
publish module. One of them, ``Dropdown layout``, applies to the dropdown
only: each editor chooses one of three presentations of the same list (see
:ref:`toolbar-layouts`).

The toolbar badge has no options: it counts the pending changes of the
current page or news article (the whole workspace where there is no page)
and refreshes on saves, navigation and changes reported by other tabs of
the browser — never on a timer (see :ref:`badge`). The dropdown content
stays scoped to the current page or news article.

The module and toolbar share the same service layer and configuration flags.
The module is server-rendered with Fluid and TYPO3 submodule routes for the
publish overview, page-record inventory and diagnostics.
Submodule behaviour is still controlled by the same TSconfig keys. The
pending submodule is intentionally optimized as a dense Bootstrap 5 /
TYPO3 styleguide publish queue: related child records are optional detail
disclosures, while publish eligibility is still decided by the server-side
record collection. Submodule navigation uses TYPO3's native module selector
instead of custom in-page navigation. The doc-header preview-link button uses
the same ``enablePreviewLink`` flag as the toolbar dropdown.

..  _configuration-options:

Options
=======

All keys live below ``options.webcon_easy_workspace``.

..  confval:: enabled

    :type: bool
    :Default: 1

    Hides the toolbar item and makes AJAX endpoints return ``403``
    when disabled.

..  confval:: userEnabledDefault

    :type: bool
    :Default: 1

    Default for the personal ``Use Easy Workspace`` user setting.

..  confval:: layout

    :type: string
    :Default: clarity

    Default for the personal ``Dropdown layout`` user setting
    (``webconEasyWorkspaceLayout``): how the toolbar dropdown presents the
    same changes and actions. ``clarity`` ("Clear") explains what goes live,
    ``efficiency`` ("Efficient") is dense and has keyboard shortcuts,
    ``core`` ("TYPO3 Core") follows the backend's own lists. An editor's own
    choice wins — made in User Settings or in the dropdown's View menu,
    which writes the same setting; "Site default" (the setting's first
    choice, and what an editor who never chose one has) and an unknown value
    follow this default, then ``clarity``. See :ref:`toolbar-layouts`.

    ..  code-block:: typoscript

        options.webcon_easy_workspace.layout = core

..  confval:: showSubelementsInToolbar

    :type: bool
    :Default: 0

    Default for showing related child records and their visual status
    badges in the top-right toolbar.
    **Off** by default so the compact toolbar dropdown stays readable;
    editors who want subelement details visible there opt in through their
    User Settings or the dropdown's View menu ("Show related records"). Disabling this only hides the details and badges;
    publishing still includes the related records collected by the server.

..  confval:: showSubelementsInModule

    :type: bool
    :Default: 1

    Default for showing related child records and their visual status
    badges in the Easy Workspace backend module. Disabling this removes the
    related-record details from the dense publish queue; publishing still
    includes the related records collected by the server.

..  confval:: enableWorkspaceChip

    :type: bool
    :Default: 1

    Shows the active workspace name as a chip in the dropdown header.

..  confval:: enablePreviewLink

    :type: bool
    :Default: 1

    Shows the Preview split button in the dropdown footer (open the
    workspace preview or copy its link). The server endpoint also checks
    this flag. In the backend module the button is registered in the
    TYPO3 doc-header button bar and handled by the module JavaScript.

..  confval:: enableThumbnails

    :type: bool
    :Default: 1

    Enables TYPO3-processed preview thumbnails for image-bearing
    ``pages``, ``tt_content`` and ``tx_news_domain_model_news`` rows, as
    well as changed image file references listed below parent rows.

..  confval:: enableTypeLabels

    :type: bool
    :Default: 1

    Shows the second metadata line with table and type labels.

..  confval:: enableHiddenBadge

    :type: bool
    :Default: 1

    Shows the hidden-state badge and thumbnail stripe.

..  confval:: showHidden

    :type: bool
    :Default: 1

    Includes hidden records in the server response. When set to ``0``,
    hidden records are filtered before the JSON payload is returned.

..  confval:: maxItems

    :type: int
    :Default: 200

    Maximum number of rows returned for one dropdown request.

..  confval:: enableNewsBundles

    :type: bool
    :Default: 1

    When EXT:news is installed, enables client-side detection of a single
    news article on its detail view (Visual Editor / preview page or edit
    form). The toolbar then calls ``forNews`` instead of ``forPage``.
    Server-side collection never scans news off pages or folders. Set to
    ``0`` to disable automatic toolbar news detection. Explicit PHP, module
    or AJAX ``newsUid`` requests still address that article.

..  confval:: enableHoverHighlight

    :type: bool
    :Default: 1

    Shows the "show in preview" row action for content elements and
    enables iframe highlighting.

..  confval:: enableRevert

    :type: bool
    :Default: 1

    Shows the per-row discard button. The discard endpoint returns
    ``403`` when this flag is disabled.

..  confval:: enableAutotranslate

    :type: bool
    :Default: 1

    Enables the optional ``EXT:autotranslate`` ("Publish & translate" and
    "Translate all languages") integration when
    ``thieleundklose/autotranslate`` is installed and configured for the
    active site. Set to ``0`` to hide the translation controls and make
    the ``/translate`` AJAX endpoint return ``403``.

..  confval:: autotranslateDefaultChecked

    :type: bool
    :Default: 0

    Default state of the **Also translate** checkbox in the dropdown footer
    and backend module publish bar. Kept **off** by default so editors
    always opt in explicitly before triggering external translation API
    calls. Teams that want it pre-checked can enable it via TSconfig, and
    individual editors can override the default in **User Settings → Easy
    Workspace → Tick "Also translate" by default**
    (``webconEasyWorkspaceAutotranslateDefault``).

..  confval:: approvalStageId

    :type: int
    :Default: 1

    Custom workspace stage used by Request review in the backend module.
    Set this to a stage that exists in the target workspace.

..  confval:: publishStageId

    :type: int
    :Default: -10

    Stage applied by Approve and publish before publishing. The default is
    TYPO3's ready-to-publish stage. Core still checks the actor's permissions.

..  _configuration-example:

Example
=======

Disable preview links and discard for a junior editor group:

..  code-block:: typoscript
    :caption: Backend user group TSconfig

    options.webcon_easy_workspace {
        enablePreviewLink = 0
        enableRevert = 0
    }

..  _configuration-server-enforcement:

Server-side enforcement
=======================

The controller re-reads configuration for every request. Feature flags
are not only client-side UI toggles: ``enabled``, ``enablePreviewLink``,
``enableRevert`` and ``enableAutotranslate`` are enforced by the matching
backend endpoints. The ``/translate`` endpoint additionally checks Live
workspace edit access, page/content/table modification permissions and
per-language access for every requested target language.

The personal ``Use Easy Workspace`` switch is folded into the effective
``enabled`` state. The related-record visibility switches are presentation
settings only: disabling them hides nested child rows in the chosen UI, but
does not remove those related records from the server-side publish payload.

Backend AJAX URLs are generated by TYPO3's route ``UriBuilder`` and
exposed through ``TYPO3.settings.ajaxUrls``. Non-public routes therefore
carry TYPO3 route tokens, and state-changing routes are restricted to
``POST`` in ``Configuration/Backend/AjaxRoutes.php``.

The stale workspace dependency guard is always active when the extension is
loaded. It is not a user-facing TSconfig option because it only filters
``sys_refindex`` references whose source or target record no longer exists.
Valid workspace dependencies are still handled by TYPO3 Core.
