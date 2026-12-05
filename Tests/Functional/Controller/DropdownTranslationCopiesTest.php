<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\WebconEasyWorkspace\Controller\Backend\EasyWorkspaceAjaxController;
use Webconsulting\WebconEasyWorkspace\Service\PublishSelectedService;
use Webconsulting\WebconEasyWorkspace\Tests\Functional\Service\TranslationCompanionScenario;
use Webconsulting\WebconEasyWorkspace\Utility\Value;

/**
 * 1.12, the owner's rule for the dropdown: a translation copy in which
 * nothing differs from live is no change an editor made or needs to read.
 * The dropdown names no such copy (no line, no chip, no count — the client
 * leaves out companions of kind "identical", see menu-toolbar-helpers.js
 * companionGroups()), but the server still takes it along: it goes live, is
 * sent to review and is discarded together with its parent. A translation
 * that really differs (a synchronized value, a move, a delete, a
 * translator's edit) is still on the list. The row says what changed in
 * field labels (`changedFields`) and whether it was hidden or shown
 * (`visibilityChanged`).
 *
 * The scenario is TYPO3's own behaviour, measured on the lab (TYPO3
 * 14.3.12, 2026-12-05): a text edit of a default-language element versions
 * every translation unchanged; a shared field (start time) reaches them;
 * a move or delete takes them along; hiding versions them unchanged.
 */
final class DropdownTranslationCopiesTest extends FunctionalTestCase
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

    private function user(): BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'];
        self::assertInstanceOf(BackendUserAuthentication::class, $user);

        return $user;
    }

    /**
     * @param array<string, string|int> $query
     */
    private function request(string $method = 'GET', array $query = [], string $jsonBody = ''): ServerRequest
    {
        $request = new ServerRequest('https://typo3-testing.local/typo3/ajax/webcon-easy-workspace', $method)
            ->withAttribute('backend.user', $this->user())
            ->withQueryParams($query);
        if ($jsonBody !== '') {
            $stream = new Stream('php://temp', 'rw');
            $stream->write($jsonBody);
            $stream->rewind();
            $request = $request->withHeader('Content-Type', 'application/json')->withBody($stream);
        }

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());

        return Value::stringKeyArray(json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    private function controller(): EasyWorkspaceAjaxController
    {
        return $this->get(EasyWorkspaceAjaxController::class);
    }

    /**
     * @return array<int, array<string, mixed>> workspaceUid => toolbar row
     */
    private function rows(): array
    {
        $payload = self::json($this->controller()->itemsAction($this->request(query: ['pageUid' => 2, 'module' => 'web_layout'])));
        $rows = [];
        foreach (is_array($payload['items']) ? $payload['items'] : [] as $item) {
            $item = Value::stringKeyArray($item);
            $rows[Value::int($item['workspaceUid'])] = $item;
        }

        return $rows;
    }

    /**
     * The kinds of a row's companions the dropdown names (identical copies are left out).
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function namedKinds(array $row): array
    {
        $kinds = [];
        foreach (is_array($row['companions'] ?? null) ? $row['companions'] : [] as $companion) {
            $kind = Value::string(Value::stringKeyArray($companion)['kind'] ?? '');
            if ($kind !== 'identical') {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    #[Test]
    public function aTextEditListsOneRowThatSaysWhatChangedAndNamesNoTranslation(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);

        $rows = $this->rows();

        self::assertCount(1, $rows, 'one edit, one row: the three translation copies are no rows');
        $hero = $rows[$this->versionOf('tt_content', 100)];
        self::assertSame(['Header'], $hero['changedFields']);
        self::assertFalse($hero['visibilityChanged']);
        // The copies are in the payload for the server's round trip and the
        // module, all identical: the dropdown names none of them.
        self::assertCount(3, is_array($hero['companions']) ? $hero['companions'] : []);
        self::assertSame([], self::namedKinds($hero));
    }

    #[Test]
    public function theUnlistedCopiesGoLiveWithTheirParent(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);
        $hero = $this->versionOf('tt_content', 100);

        // What the dropdown sends: the row it lists, nothing of the copies.
        $result = self::json($this->controller()->publishAction($this->request('POST', jsonBody: (string)json_encode([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $hero], ['table' => 'sys_file_reference', 'workspaceUid' => $this->versionOf('sys_file_reference', 200)]],
            'pageUid' => 2,
        ]))));

        self::assertTrue($result['success']);
        self::assertSame(3, $result['companions']);
        self::assertSame([], $this->workspaceRows(), 'no copy is left behind in the workspace');
        self::assertSame('Hero (edited)', $this->liveRow('tt_content', 100)['header']);
        self::assertSame('Held', $this->liveRow('tt_content', 101)['header'], 'the published translation is as it was');
    }

    #[Test]
    public function theUnlistedCopiesAreSentToReviewWithTheirParent(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);

        $result = $this->get(PublishSelectedService::class)->requestReview([['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)]], $this->user());

        self::assertTrue($result['success'], implode(' / ', $result['errors']));
        foreach ([100, 101, 102, 103] as $liveUid) {
            self::assertSame(1, Value::int($this->liveRow('tt_content', $this->versionOf('tt_content', $liveUid))['t3ver_stage']), 'stage of ' . $liveUid);
        }
    }

    #[Test]
    public function theUnlistedCopiesAreDiscardedWithTheirParent(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);

        $result = self::json($this->controller()->discardAction($this->request('POST', jsonBody: (string)json_encode([
            'table' => 'tt_content',
            'workspaceUid' => $this->versionOf('tt_content', 100),
            'pageUid' => 2,
        ]))));

        self::assertTrue($result['success']);
        self::assertSame(3, $result['companionsDiscarded']);
        self::assertSame([], $this->workspaceRows());
    }

    #[Test]
    public function aSharedValueThatReachesTheTranslationsIsNamed(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['starttime' => 1767225600]]]);

        $hero = $this->rows()[$this->versionOf('tt_content', 100)];

        self::assertSame(['Publish Date'], $hero['changedFields']);
        self::assertSame(['synced', 'synced', 'synced'], self::namedKinds($hero));
    }

    #[Test]
    public function aMoveAndADeleteNameTheTranslationsTheyTakeAlong(): void
    {
        $this->editInWorkspace([], ['tt_content' => [100 => ['move' => -120]]]);
        $moved = $this->rows()[$this->versionOf('tt_content', 100)];
        self::assertSame(['moved', 'moved', 'moved'], self::namedKinds($moved));
        self::assertSame([], $moved['changedFields'], 'the page and the position are the move, no field an editor changed');

        $this->editInWorkspace([], ['tt_content' => [110 => ['delete' => 1]]]);
        $deleted = $this->rows()[$this->versionOf('tt_content', 110)];
        self::assertContains('deleted', self::namedKinds($deleted));
    }

    #[Test]
    public function hidingSaysHiddenAndNamesNoTranslation(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['hidden' => 1]]]);

        $hero = $this->rows()[$this->versionOf('tt_content', 100)];

        self::assertTrue($hero['visibilityChanged']);
        self::assertTrue($hero['isHidden']);
        self::assertSame([], $hero['changedFields']);
        self::assertSame([], self::namedKinds($hero), 'the translations stay as they are: TYPO3 versions them unchanged');
    }

    #[Test]
    public function aTranslatorsEditIsARowOfItsOwn(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);
        $this->editInWorkspace(['tt_content' => [101 => ['header' => 'Held (bearbeitet)']]]);

        $rows = $this->rows();
        $german = $rows[$this->versionOf('tt_content', 101)] ?? null;

        self::assertIsArray($german);
        self::assertSame('change', $german['role']);
        self::assertSame(['Header'], $german['changedFields']);
        self::assertSame([], self::namedKinds($rows[$this->versionOf('tt_content', 100)]));
    }
}
