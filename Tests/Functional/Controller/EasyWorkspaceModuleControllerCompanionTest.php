<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\WebconEasyWorkspace\Controller\Backend\EasyWorkspaceModuleController;
use Webconsulting\WebconEasyWorkspace\Tests\Functional\Service\TranslationCompanionScenario;

/**
 * The module lists a change once and its checkbox publishes its
 * translation copies along. Since 1.12 a copy in which nothing differs from
 * live is no line on the row (the change's expanded view names it once);
 * translations that change along are named on the row. An unchanged copy
 * left behind by no edit is listed for what it is, without a checkbox.
 */
final class EasyWorkspaceModuleControllerCompanionTest extends FunctionalTestCase
{
    use TranslationCompanionScenario;

    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'webconsulting/webcon-easy-workspace',
        __DIR__ . '/../Fixtures/Extensions/inline_stub',
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompanionScenario();
    }

    /**
     * @param array<string, int|string> $query
     * @param array<string, mixed>|null $body
     */
    private function request(string $moduleIdentifier, array $query, ?array $body = null): ServerRequestInterface
    {
        $module = $this->get(ModuleProvider::class)->getModule($moduleIdentifier, $GLOBALS['BE_USER']);
        self::assertNotNull($module);
        $uri = 'https://typo3-testing.local' . $module->getPath() . '?' . http_build_query($query);
        $request = new ServerRequest($uri, $body === null ? 'GET' : 'POST')
            ->withQueryParams($query)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('backend.user', $GLOBALS['BE_USER'])
            ->withAttribute('module', $module)
            ->withAttribute('route', $this->get(Router::class)->getRoute($moduleIdentifier));
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $request;
    }

    private function render(string $moduleIdentifier): string
    {
        $response = $this->get(EasyWorkspaceModuleController::class)->handleRequest($this->request($moduleIdentifier, ['id' => 2]));
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    #[Test]
    public function aChangeIsListedOnceAndItsUnchangedCopiesOnlyInItsExpandedView(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);

        $html = $this->render('webcon_easy_workspace_pending');

        self::assertSame(1, substr_count($html, 'data-wew-row-check=""'), 'the copies are no selection of their own');
        self::assertStringNotContainsString('data-wew-companions=""', $html, 'no line on the row');
        self::assertStringNotContainsString('Translations unchanged', $html);
        // The expanded view of the change (its related records) names them once.
        self::assertMatchesRegularExpression('/<details[^>]*data-wew-related-changes="".*?data-wew-copies-along="">\s*Workspace copies that go live with it: DE, ZH, HU\s*</s', $html);
        self::assertMatchesRegularExpression('/data-wew-publishbar-summary="">\s*1 change selected for approval\s*</', $html);
        self::assertStringNotContainsString('Held', $html, 'the German copy is no row of its own');
    }

    #[Test]
    public function translationsThatChangeAlongAreNamedOnTheRow(): void
    {
        // pages.starttime uses allowLanguageSynchronization (editable on translations).
        $this->editInWorkspace(['pages' => [2 => ['starttime' => 1767225600]]]);

        $html = $this->render('webcon_easy_workspace_pending');

        self::assertMatchesRegularExpression('/data-wew-companions="" data-wew-companion-kind="synced">\s*Changes in the translations too \(Publish Date\):\s*DE, ZH, HU\s*</s', $html);
        self::assertStringNotContainsString('data-wew-copies-along', $html);
    }

    #[Test]
    public function excludeOnlyTemplateChangesStaySilentOnTheRowAndPublishAtomically(): void
    {
        $this->editInWorkspace(['pages' => [2 => ['backend_layout' => 'pagets__campaign']]]);

        $html = $this->render('webcon_easy_workspace_pending');

        self::assertSame(1, substr_count($html, 'data-wew-row-check=""'));
        self::assertStringNotContainsString('data-wew-companions=""', $html, 'exclude-only changes show no translation-edited line');

        $response = $this->get(EasyWorkspaceModuleController::class)->handleRequest($this->request(
            'webcon_easy_workspace_pending',
            ['id' => 2],
            ['_action' => 'approve-publish', 'selections' => ['pages:' . $this->versionOf('pages', 2)]],
        ));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([], $this->workspaceRows());
        self::assertSame('pagets__campaign', $this->liveRow('pages', 3)['backend_layout']);
    }

    #[Test]
    public function requestingAReviewFromTheModuleTakesTheUnlistedCopiesAlong(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);

        $response = $this->get(EasyWorkspaceModuleController::class)->handleRequest($this->request(
            'webcon_easy_workspace_pending',
            ['id' => 2],
            ['_action' => 'request-review', 'selections' => ['tt_content:' . $this->versionOf('tt_content', 100)]],
        ));

        self::assertSame(303, $response->getStatusCode());
        foreach ([100, 101, 102, 103] as $liveUid) {
            self::assertSame(1, (int)$this->liveRow('tt_content', $this->versionOf('tt_content', $liveUid))['t3ver_stage'], 'stage of ' . $liveUid);
        }
    }

    #[Test]
    public function theRecordsSectionDoesNotListACopyAgainAsAChange(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);

        $html = $this->render('webcon_easy_workspace_records');

        // The page's elements in every language are listed; the copies of
        // the hero's translations are live rows there, never changed ones.
        self::assertStringContainsString('Hero (edited)', $html);
        self::assertStringContainsString('Zweites', $html);
        self::assertSame(1, substr_count($html, 'wew-record-row--changed'));
    }

    #[Test]
    public function anUnchangedCopyIsListedWithoutACheckboxAndNotCounted(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero']]]);
        $this->editInWorkspace(['tt_content' => [110 => ['header' => 'Second (edited)']]]);

        $html = $this->render('webcon_easy_workspace_pending');

        self::assertSame(1, substr_count($html, 'data-wew-row-check=""'), 'only the change can be selected');
        self::assertSame(1, substr_count($html, 'data-wew-copy-badge=""'));
        self::assertMatchesRegularExpression('/data-wew-publishbar-summary="">\s*1 change selected for approval\s*</', $html);
    }

    #[Test]
    public function theDiscardOfAMoveNamesTheTranslatorsEditCoreTakesAlong(): void
    {
        $this->editInWorkspace([], ['tt_content' => [110 => ['move' => -120]]]);
        $this->editInWorkspace(['tt_content' => [111 => ['header' => 'Zweites (Übersetzer)']]]);
        $moved = $this->versionOf('tt_content', 110);

        $html = $this->render('webcon_easy_workspace_pending');

        self::assertMatchesRegularExpression(
            '/data-wew-workspace-uid="' . $moved . '"[^>]*data-wew-dependents=""[^>]*data-wew-dependent-edits="German"/s',
            $html,
        );
        // The German edit's own discard takes nothing along.
        self::assertMatchesRegularExpression(
            '/data-wew-workspace-uid="' . $this->versionOf('tt_content', 111) . '"[^>]*data-wew-dependents=""[^>]*data-wew-dependent-edits=""/s',
            $html,
        );
        self::assertStringContainsString('discard.modal.dependentEdits', $html, 'the confirm\'s label is in the module\'s label map');
    }

    #[Test]
    public function theDiscardOfANewElementNamesItsNewTranslation(): void
    {
        $this->editInWorkspace(['tt_content' => ['NEW1' => ['pid' => 2, 'CType' => 'text', 'header' => 'Brand new', 'colPos' => 0]]]);
        $new = 0;
        foreach ($this->workspaceRows() as $row) {
            $new = max($new, (int)explode(':', $row)[1]);
        }
        $this->editInWorkspace([], ['tt_content' => [$new => ['localize' => 1]]]);

        $html = $this->render('webcon_easy_workspace_pending');

        self::assertMatchesRegularExpression(
            '/data-wew-workspace-uid="' . $new . '"[^>]*data-wew-dependents="German"[^>]*data-wew-dependent-edits=""/s',
            $html,
        );
    }

    #[Test]
    public function theChangesCheckboxPublishesItsCopiesAlong(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);

        $response = $this->get(EasyWorkspaceModuleController::class)->handleRequest($this->request(
            'webcon_easy_workspace_pending',
            ['id' => 2],
            ['_action' => 'approve-publish', 'selections' => ['tt_content:' . $this->versionOf('tt_content', 100)]],
        ));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([], $this->workspaceRows());
        self::assertSame('Hero (edited)', $this->liveRow('tt_content', 100)['header']);
    }

    /**
     * The `<tr>` of the row whose title is `$title`.
     */
    private static function rowOf(string $html, string $title): string
    {
        foreach (preg_split('/(?=<tr class="wew-record-row)/', $html) ?: [] as $chunk) {
            if (str_starts_with($chunk, '<tr class="wew-record-row') && str_contains($chunk, 'title="' . $title . '"')) {
                return substr($chunk, 0, (int)strpos($chunk, '</tr>'));
            }
        }
        self::fail('No row titled "' . $title . '"');
    }

    /**
     * @return list<string> The badge texts of a row.
     */
    private static function badgesOf(string $row): array
    {
        preg_match_all('/<span class="badge badge-[a-z]+">\s*([^<]+?)\s*</', $row, $matches);

        return $matches[1];
    }

    #[Test]
    public function aRecordThatExistsLiveGetsNoCreatedBadge(): void
    {
        // Made live today through DataHandler, so its history starts with
        // "created" — then edited in the workspace.
        $user = $GLOBALS['BE_USER'];
        $user->setWorkspace(0);
        $this->get(\TYPO3\CMS\Core\Context\Context::class)->setAspect('workspace', new \TYPO3\CMS\Core\Context\WorkspaceAspect(0));
        $this->editInWorkspace(['tt_content' => ['NEW1' => ['pid' => 2, 'CType' => 'text', 'header' => 'Made live today', 'colPos' => 0]]]);
        $user->setWorkspace(1);
        $this->get(\TYPO3\CMS\Core\Context\Context::class)->setAspect('workspace', new \TYPO3\CMS\Core\Context\WorkspaceAspect(1));
        $liveUid = (int)$this->get(\TYPO3\CMS\Core\Database\ConnectionPool::class)->getConnectionForTable('tt_content')
            ->select(['uid'], 'tt_content', ['header' => 'Made live today', 't3ver_wsid' => 0])->fetchOne();
        $this->editInWorkspace(['tt_content' => [$liveUid => ['header' => 'Made live today, edited']]]);

        $badges = self::badgesOf(self::rowOf($this->render('webcon_easy_workspace_pending'), 'Made live today, edited'));

        self::assertContains('Changed', $badges);
        self::assertNotContains('Created', $badges);
    }

    #[Test]
    public function aRecordNewInTheWorkspaceGetsTheCreatedBadge(): void
    {
        $this->editInWorkspace(['tt_content' => ['NEW1' => ['pid' => 2, 'CType' => 'text', 'header' => 'Brand new', 'colPos' => 0]]]);

        $badges = self::badgesOf(self::rowOf($this->render('webcon_easy_workspace_pending'), 'Brand new'));

        self::assertSame('Created', $badges[0] ?? null);
    }
}
