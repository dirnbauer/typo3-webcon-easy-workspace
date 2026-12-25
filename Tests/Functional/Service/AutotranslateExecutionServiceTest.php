<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Backend\History\RecordHistoryRollback;
use TYPO3\CMS\Backend\Routing\UriBuilder as BackendUriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Workspaces\Preview\PreviewUriBuilder;
use TYPO3\CMS\Workspaces\Service\StagesService;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\WebconEasyWorkspace\Configuration\ConfigurationProvider;
use Webconsulting\WebconEasyWorkspace\Controller\Backend\EasyWorkspaceAjaxController;
use Webconsulting\WebconEasyWorkspace\Security\BackendAccessGuard;
use Webconsulting\WebconEasyWorkspace\Service\Autotranslate\AutotranslateAvailabilityService;
use Webconsulting\WebconEasyWorkspace\Service\Autotranslate\AutotranslateExecutionService;
use Webconsulting\WebconEasyWorkspace\Service\Autotranslate\PrePublishTranslationSnapshotService;
use Webconsulting\WebconEasyWorkspace\Service\Autotranslate\RecordFieldTranslator;
use Webconsulting\WebconEasyWorkspace\Service\ContextChangeSummary;
use Webconsulting\WebconEasyWorkspace\Service\ContextRecordResolver;
use Webconsulting\WebconEasyWorkspace\Service\LanguageContext;
use Webconsulting\WebconEasyWorkspace\Service\LocalizationService;
use Webconsulting\WebconEasyWorkspace\Service\PendingItems\CompanionResolver;
use Webconsulting\WebconEasyWorkspace\Service\PendingItems\PendingItemsCollector;
use Webconsulting\WebconEasyWorkspace\Service\PendingItems\WorkspaceRecordQuery;
use Webconsulting\WebconEasyWorkspace\Service\PendingItemsService;
use Webconsulting\WebconEasyWorkspace\Service\PublishSelectedService;
use Webconsulting\WebconEasyWorkspace\Service\RecordDiffService;
use Webconsulting\WebconEasyWorkspace\Service\RecordHistoryTimelineService;
use Webconsulting\WebconEasyWorkspace\Service\RecordSchemaInspector;
use Webconsulting\WebconEasyWorkspace\Service\WorkspaceChangeCounter;
use Webconsulting\WebconEasyWorkspace\Service\WorkspaceRevision;
use Webconsulting\WebconEasyWorkspace\Tests\Functional\Fixtures\FakeAutotranslateGateway;
use Webconsulting\WebconEasyWorkspace\Utility\PublishSelectionNormalizer;
use Webconsulting\WebconEasyWorkspace\Utility\Value;
use Webconsulting\WebconEasyWorkspace\Utility\WorkspaceTablePolicy;

final class AutotranslateExecutionServiceTest extends FunctionalTestCase
{
    use TranslationCompanionScenario;

    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'webconsulting/webcon-easy-workspace',
        __DIR__ . '/../Fixtures/Extensions/inline_stub',
    ];

    private FakeAutotranslateGateway $gateway;
    private AutotranslateAvailabilityService $availabilityService;
    private PrePublishTranslationSnapshotService $snapshotService;
    private AutotranslateExecutionService $executionService;
    private EasyWorkspaceAjaxController $controller;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompanionScenario();
        $this->writeAutotranslateSite();
        $this->seedExtraFiles();

        $this->gateway = new FakeAutotranslateGateway();
        $this->availabilityService = new AutotranslateAvailabilityService(
            $this->gateway,
            $this->get(SiteFinder::class),
            $this->get(ConnectionPool::class),
            $this->get(TcaSchemaFactory::class),
            $this->get(BackendAccessGuard::class),
            $this->get(WorkspaceTablePolicy::class),
            $this->get(RecordSchemaInspector::class),
        );
        $this->snapshotService = new PrePublishTranslationSnapshotService(
            $this->gateway,
            $this->availabilityService,
            $this->get(CompanionResolver::class),
            $this->get(ConnectionPool::class),
            $this->get(TcaSchemaFactory::class),
            $this->get(RecordSchemaInspector::class),
            $this->get(CacheManager::class)->getCache('webcon_easy_workspace'),
        );
        $this->executionService = new AutotranslateExecutionService(
            $this->gateway,
            $this->availabilityService,
            $this->snapshotService,
            new RecordFieldTranslator($this->gateway),
            $this->get(ConnectionPool::class),
            $this->get(TcaSchemaFactory::class),
            $this->get(RecordSchemaInspector::class),
            $this->get(ResourceFactory::class),
            $this->get(Context::class),
            $this->get(WorkspaceRevision::class),
            $this->get(LocalizationService::class),
            new NullLogger(),
        );
        $this->controller = new EasyWorkspaceAjaxController(
            $this->get(PendingItemsService::class),
            $this->get(PublishSelectedService::class),
            $this->get(PreviewUriBuilder::class),
            $this->get(ConfigurationProvider::class),
            $this->get(RecordDiffService::class),
            $this->get(ViewFactoryInterface::class),
            $this->get(BackendUriBuilder::class),
            $this->get(RecordHistoryTimelineService::class),
            $this->get(RecordHistoryRollback::class),
            $this->get(LocalizationService::class),
            $this->get(WorkspaceTablePolicy::class),
            $this->get(PublishSelectionNormalizer::class),
            $this->get(BackendAccessGuard::class),
            $this->get(WorkspaceChangeCounter::class),
            $this->get(WorkspaceRecordQuery::class),
            $this->get(ContextRecordResolver::class),
            $this->get(ContextChangeSummary::class),
            $this->get(StagesService::class),
            $this->get(LanguageContext::class),
            new NullLogger(),
            $this->get(PendingItemsCollector::class),
            $this->availabilityService,
            $this->snapshotService,
            $this->executionService,
        );
    }

    private function writeAutotranslateSite(): void
    {
        $path = Environment::getConfigPath() . '/sites/companions';
        GeneralUtility::mkdir_deep($path);
        file_put_contents($path . '/config.yaml', Yaml::dump([
            'rootPageId' => 1,
            'base' => 'https://companions.test/',
            'deeplAuthKey' => 'secret-test-key',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'flag' => 'us'],
                ['languageId' => 1, 'title' => 'German', 'locale' => 'de_AT.UTF-8', 'base' => '/de/', 'flag' => 'de', 'deeplTargetLang' => 'DE'],
                ['languageId' => 2, 'title' => 'Chinese', 'locale' => 'zh_CN.UTF-8', 'base' => '/zh/', 'flag' => 'cn', 'deeplTargetLang' => 'ZH-HANS'],
                ['languageId' => 3, 'title' => 'Hungarian', 'locale' => 'hu_HU.UTF-8', 'base' => '/hu/', 'flag' => 'hu', 'deeplTargetLang' => 'HU'],
            ],
        ]));
        $this->get(CacheManager::class)->getCache('core')->remove('sites-configuration');
    }

    private function seedExtraFiles(): void
    {
        file_put_contents(Environment::getPublicPath() . '/fileadmin/second.jpg', 'jpeg2');
        file_put_contents(Environment::getPublicPath() . '/fileadmin/third.jpg', 'jpeg3');
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('sys_file')->insert('sys_file', [
            'uid' => 2, 'pid' => 0, 'storage' => 1, 'identifier' => '/second.jpg',
            'name' => 'second.jpg', 'type' => 2, 'mime_type' => 'image/jpeg', 'size' => 100, 'missing' => 0,
        ]);
        $pool->getConnectionForTable('sys_file')->insert('sys_file', [
            'uid' => 3, 'pid' => 0, 'storage' => 1, 'identifier' => '/third.jpg',
            'name' => 'third.jpg', 'type' => 2, 'mime_type' => 'image/jpeg', 'size' => 100, 'missing' => 0,
        ]);
        foreach ([1, 2, 3] as $fileUid) {
            $pool->getConnectionForTable('sys_file_metadata')->insert('sys_file_metadata', [
                'uid' => 500 + $fileUid,
                'pid' => 0,
                'file' => $fileUid,
                'title' => 'File ' . $fileUid . ' title',
                'alternative' => 'File ' . $fileUid . ' alt',
                'sys_language_uid' => 0,
                'l10n_parent' => 0,
                't3ver_wsid' => 0,
            ]);
        }
    }

    private function user(): BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'];
        self::assertInstanceOf(BackendUserAuthentication::class, $user);

        return $user;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postRequest(array $body): ServerRequest
    {
        $stream = new Stream('php://temp', 'rw');
        $stream->write((string)json_encode($body, JSON_THROW_ON_ERROR));
        $stream->rewind();

        return new ServerRequest('https://typo3-testing.local/typo3/ajax/webcon-easy-workspace', 'POST')
            ->withAttribute('backend.user', $this->user())
            ->withHeader('Content-Type', 'application/json')
            ->withBody($stream);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(ResponseInterface $response, int $expectedStatus = 200): array
    {
        self::assertSame($expectedStatus, $response->getStatusCode(), (string)$response->getBody());

        return Value::stringKeyArray(json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function liveFileRefsFor(int $ttContentUid, int $langId): array
    {
        $qb = $this->get(ConnectionPool::class)->getQueryBuilderForTable('sys_file_reference');
        $qb->getRestrictions()->removeAll();

        return array_map(
            Value::stringKeyArray(...),
            $qb->select('*')
                ->from('sys_file_reference')
                ->where(
                    $qb->expr()->eq('tablenames', $qb->createNamedParameter('tt_content')),
                    $qb->expr()->eq('uid_foreign', $qb->createNamedParameter($ttContentUid, Connection::PARAM_INT)),
                    $qb->expr()->eq('fieldname', $qb->createNamedParameter('image')),
                    $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($langId, Connection::PARAM_INT)),
                    $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                    $qb->expr()->eq('deleted', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                )
                ->orderBy('sorting_foreign', 'ASC')
                ->addOrderBy('uid', 'ASC')
                ->executeQuery()
                ->fetchAllAssociative(),
        );
    }

    #[Test]
    public function twoStepPublishAndTranslatePreservesManualEditsOnChangedModeAndRestoresWorkspace(): void
    {
        $pool = $this->get(ConnectionPool::class);
        // Set live bodytext on default (100) and a manual translation on DE (101).
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['bodytext' => 'Default body'], ['uid' => 100]);
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['bodytext' => 'Manueller deutscher Text'], ['uid' => 101]);

        // Edit ONLY header on default 100 in workspace 1.
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'New Hero Headline']]]);

        // Step 1: Publish via AJAX controller.
        $publishResult = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)],
                ['table' => 'sys_file_reference', 'workspaceUid' => $this->versionOf('sys_file_reference', 200)],
            ],
            'pageUid' => 2,
        ])));

        self::assertTrue($publishResult['success']);
        $translatable = Value::stringKeyArray($publishResult['publishedTranslatable'] ?? null);
        $token = Value::string($translatable['token'] ?? null);
        self::assertNotSame('', $token);
        self::assertSame('New Hero Headline', $this->liveRow('tt_content', 100)['header']);

        // Step 2: Translate DE (existing) via AJAX controller in 'changed' mode.
        $translateResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $token,
        ])));

        self::assertTrue($translateResult['ok']);
        self::assertFalse($translateResult['partial']);
        self::assertCount(1, $this->gateway->calls);
        self::assertTrue($this->gateway->calls[0]['hookSuspended'], 'EXT:autotranslate hook must be suspended');
        self::assertSame(0, $this->gateway->calls[0]['workspace'], 'translation must run in Live workspace (0)');
        self::assertSame(['New Hero Headline'], $this->gateway->calls[0]['texts']);

        // DE header was updated while untouched manual German bodytext was preserved!
        self::assertSame('[L1] New Hero Headline', $this->liveRow('tt_content', 101)['header']);
        self::assertSame('Manueller deutscher Text', $this->liveRow('tt_content', 101)['bodytext']);

        // Acting user and Context workspace are cleanly restored to workspace 1.
        self::assertSame(1, $this->user()->workspace);
        self::assertSame(1, $this->get(Context::class)->getPropertyFromAspect('workspace', 'id'));
    }

    #[Test]
    public function missingOnlyModeSkipsExistingTranslationsAndCreatesMissingOnes(): void
    {
        // tt_content:120 has DE (121) but NO ZH (2) or HU (3).
        $this->editInWorkspace(['tt_content' => [120 => ['header' => 'Third updated']]]);
        $publishResult = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 120)]],
            'pageUid' => 2,
        ])));
        $token = Value::string(Value::stringKeyArray($publishResult['publishedTranslatable'] ?? null)['token'] ?? null);

        $result = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1, 2],
            'mode' => 'missing',
            'token' => $token,
        ])));

        self::assertTrue($result['ok']);
        // DE existed -> skipped without calling provider; ZH missing -> localized & translated!
        self::assertCount(1, $this->gateway->calls);
        self::assertSame(2, $this->gateway->calls[0]['targetLanguageId']);
        self::assertSame(['Third updated'], $this->gateway->calls[0]['texts']);
        self::assertSame('Drittes', $this->liveRow('tt_content', 121)['header'], 'existing DE untouched');

        $zhUid = $this->availabilityService->findLiveTranslationUid('tt_content', 120, 2);
        self::assertGreaterThan(0, $zhUid);
        self::assertSame('[L2] Third updated', $this->liveRow('tt_content', $zhUid)['header']);
    }

    #[Test]
    public function translatesParentPageInCreateOnlyModeBeforeContentWhenMissing(): void
    {
        // Page 6 has NO translations in any language. Add a live default tt_content on page 6.
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 600,
            'pid' => 6,
            'CType' => 'text',
            'header' => 'Content on untranslated page',
            'colPos' => 0,
            'sorting' => 256,
            'sys_language_uid' => 0,
            'l18n_parent' => 0,
            't3ver_wsid' => 0,
            'deleted' => 0,
        ]);

        $result = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 6,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 600]],
        ])));

        self::assertTrue($result['ok']);
        self::assertCount(2, $this->gateway->calls);
        // First provider call MUST be parent pages:6 title, second call tt_content:600 header!
        self::assertSame(['Second page'], $this->gateway->calls[0]['texts']);
        self::assertSame(['Content on untranslated page'], $this->gateway->calls[1]['texts']);

        $translatedPageUid = $this->availabilityService->findLiveTranslationUid('pages', 6, 1);
        self::assertGreaterThan(0, $translatedPageUid);
        self::assertSame('[L1] Second page', $this->liveRow('pages', $translatedPageUid)['title']);
        self::assertStringContainsString('l1-second-page', Value::string($this->liveRow('pages', $translatedPageUid)['slug'] ?? null));
        self::assertGreaterThan(0, $this->availabilityService->findLiveTranslationUid('tt_content', 600, 1));
    }

    #[Test]
    public function standaloneTranslateAllProcessesPagesBeforeContent(): void
    {
        $result = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
        ])));

        self::assertTrue($result['ok']);
        self::assertGreaterThan(1, count($this->gateway->calls));
        self::assertSame(['Translated page'], $this->gateway->calls[0]['texts'], 'pages must be processed before tt_content');
        self::assertSame(['Hero'], $this->gateway->calls[1]['texts']);
    }

    #[Test]
    public function skipsFreeModeLanguageAndActiveWorkspaceDrafts(): void
    {
        $pool = $this->get(ConnectionPool::class);
        // Put a live page translation for page 6 in ZH (2), plus a free-mode tt_content in ZH,
        // plus a default tt_content:610 on page 6.
        $pool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 62, 'pid' => 1, 'title' => '第二页', 'slug' => '/di-er-ye', 'doktype' => 1,
            'sys_language_uid' => 2, 'l10n_parent' => 6, 'l10n_source' => 6, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 610, 'pid' => 6, 'CType' => 'text', 'header' => 'Connected candidate',
            'colPos' => 0, 'sorting' => 256, 'sys_language_uid' => 0, 'l18n_parent' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 612, 'pid' => 6, 'CType' => 'text', 'header' => 'Free mode ZH',
            'colPos' => 0, 'sorting' => 256, 'sys_language_uid' => 2, 'l18n_parent' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);

        // Also create a foreign workspace draft for tt_content:101 (DE) on page 2.
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'pid' => 2, 'CType' => 'text', 'header' => 'Held (Draft WS2)',
            'sys_language_uid' => 1, 'l18n_parent' => 100, 't3ver_oid' => 101, 't3ver_wsid' => 2, 'deleted' => 0,
        ]);

        // 1. Free-mode guard on page 6 in ZH (2)
        $freeModeResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 6,
            'languages' => [2],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 610]],
        ])));
        self::assertTrue($freeModeResult['ok']);
        self::assertSame([], $freeModeResult['translated']);
        self::assertCount(1, $freeModeResult['skipped']);
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('tt_content', 610, 2), 'must not create duplicate connected translation');

        // 2. Active workspace draft guard on page 2 (DE skipped, ZH succeeds!)
        $draftResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1, 2],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));
        self::assertTrue($draftResult['ok']);
        self::assertSame([2], array_column(is_array($draftResult['translated']) ? $draftResult['translated'] : [], 'languageUid'));
        self::assertSame([1], array_column(is_array($draftResult['skipped']) ? $draftResult['skipped'] : [], 'languageUid'));
        self::assertSame('Held', $this->liveRow('tt_content', 101)['header'], 'DE live row untouched due to active draft');
    }

    #[Test]
    public function linkedFilesAddRemoveReorderAndPreserveLocalizedReplacements(): void
    {
        $pool = $this->get(ConnectionPool::class);

        // --- A. REPLACE uid_local + crop: DE matches default (must update), ZH is localized (must stay untouched!) ---
        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', [
            'uid_local' => 2,
            'crop' => '{"default":{"cropArea":{"x":0.1}}}',
        ], ['uid' => 202]);

        // Edit default sys_file_reference:200 via parent tt_content:100 (as FormEngine does)
        // to replace file 1 -> 3, update crop, and update alternative text.
        $this->editInWorkspace([
            'tt_content' => [
                100 => ['image' => '200'],
            ],
            'sys_file_reference' => [
                200 => [
                    'uid_local' => 'sys_file_3',
                    'crop' => '{"default":{"cropArea":{"x":0.25}}}',
                    'alternative' => 'New hero alt',
                ],
            ],
        ]);
        $publishReplace = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)],
                ['table' => 'sys_file_reference', 'workspaceUid' => $this->versionOf('sys_file_reference', 200)],
            ],
            'pageUid' => 2,
        ])));
        $replaceToken = Value::string(Value::stringKeyArray($publishReplace['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $replaceToken);

        $replaceResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1, 2],
            'mode' => 'changed',
            'token' => $replaceToken,
        ])));
        self::assertTrue($replaceResult['ok']);

        // DE (201) matched pre-publish default -> updated to file 3 & new crop!
        $deRef = $this->liveRow('sys_file_reference', 201);
        self::assertSame(3, Value::int($deRef['uid_local']));
        self::assertSame('{"default":{"cropArea":{"x":0.25}}}', Value::string($deRef['crop']));
        self::assertSame('[L1] New hero alt', Value::string($deRef['alternative']));

        // ZH (202) had an intentionally localized file -> NOT clobbered!
        $zhRef = $this->liveRow('sys_file_reference', 202);
        self::assertSame(2, Value::int($zhRef['uid_local']), 'intentionally localized file must be preserved');
        self::assertSame('{"default":{"cropArea":{"x":0.1}}}', Value::string($zhRef['crop']), 'intentionally localized crop must be preserved');

        // --- B. ADD a second file to default tt_content:100 in workspace -> localize adds DE ref ---
        $this->editInWorkspace([
            'sys_file_reference' => [
                'NEW_REF' => [
                    'pid' => 2,
                    'uid_local' => 2,
                    'uid_foreign' => 100,
                    'tablenames' => 'tt_content',
                    'fieldname' => 'image',
                    'sorting_foreign' => 2,
                    'alternative' => 'Second image alt',
                ],
            ],
            'tt_content' => [
                100 => ['image' => '200,NEW_REF'],
            ],
        ]);
        $publishAdd = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)],
            ],
            'pageUid' => 2,
        ])));
        $addToken = Value::string(Value::stringKeyArray($publishAdd['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $addToken);

        $addResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $addToken,
        ])));
        self::assertTrue($addResult['ok']);

        $defaultAfterAdd = $this->liveFileRefsFor(100, 0);
        $deAfterAdd = $this->liveFileRefsFor(101, 1);
        self::assertCount(2, $defaultAfterAdd);
        self::assertCount(2, $deAfterAdd, 'inlineLocalizeSynchronize(localize) created translated file reference');

        // --- C. REMOVE first file on default while preserving a DE-only (l10n_parent=0) file ---
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 299,
            'pid' => 2,
            'uid_local' => 1,
            'uid_foreign' => 101,
            'tablenames' => 'tt_content',
            'fieldname' => 'image',
            'sorting_foreign' => 99,
            'sys_language_uid' => 1,
            'l10n_parent' => 0,
            'deleted' => 0,
            'hidden' => 0,
            't3ver_oid' => 0,
            't3ver_wsid' => 0,
        ]);
        $secondDefaultUid = Value::int($defaultAfterAdd[1]['uid']);
        $this->editInWorkspace([
            'tt_content' => [100 => ['image' => (string)$secondDefaultUid]],
        ], [
            'sys_file_reference' => [200 => ['delete' => 1]],
        ]);
        $publishRemove = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)],
            ],
            'pageUid' => 2,
        ])));
        $removeToken = Value::string(Value::stringKeyArray($publishRemove['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $removeToken);

        $removeResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $removeToken,
        ])));
        self::assertTrue($removeResult['ok']);

        $deAfterRemove = $this->liveFileRefsFor(101, 1);
        $deParentOrigins = array_map(static fn(array $r): int => Value::int($r['l10n_parent']), $deAfterRemove);
        self::assertNotContains(200, $deParentOrigins, 'removed default ref must be synchronized out of DE');
        self::assertContains($secondDefaultUid, $deParentOrigins, 'surviving connected ref stays in DE');
        self::assertContains(0, $deParentOrigins, 'DE-only file reference (l10n_parent=0) must be preserved');
    }

    #[Test]
    public function reportsInheritedFileMetadataNoteWhenTranslatedRefHasNullTextFields(): void
    {
        // Ensure sys_file_reference:200 & 201 inherit alternative/title/description (NULL)
        // from sys_file_metadata:501 which has NO DE translation.
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', [
            'alternative' => null,
            'title' => null,
            'description' => null,
        ], ['uid' => 200]);
        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', [
            'alternative' => null,
            'title' => null,
            'description' => null,
        ], ['uid' => 201]);

        $result = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));

        self::assertTrue($result['ok']);
        self::assertNotEmpty($result['notes'], 'expected informational note for unlocalized inherited sys_file_metadata');
    }

    #[Test]
    public function partialFailureReportsFailedLanguageRestoresWorkspaceAndAllowsRetryWithSameToken(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Retryable Hero']]]);
        $publishResult = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)],
                ['table' => 'sys_file_reference', 'workspaceUid' => $this->versionOf('sys_file_reference', 200)],
            ],
            'pageUid' => 2,
        ])));
        $token = Value::string(Value::stringKeyArray($publishResult['publishedTranslatable'] ?? null)['token'] ?? null);

        // Simulate DeepL timeout on HU (3) while DE (1) succeeds.
        $this->gateway->throwForLanguage = [3 => 'DeepL API timeout'];

        $firstTry = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1, 3],
            'mode' => 'changed',
            'token' => $token,
        ])));

        self::assertFalse($firstTry['ok']);
        self::assertTrue($firstTry['partial']);
        self::assertSame([1], array_column(is_array($firstTry['translated']) ? $firstTry['translated'] : [], 'languageUid'));
        self::assertSame([3], array_column(is_array($firstTry['failed']) ? $firstTry['failed'] : [], 'languageUid'));
        self::assertSame(1, $this->user()->workspace, 'workspace restored even after exception');
        self::assertSame(1, $this->get(Context::class)->getPropertyFromAspect('workspace', 'id'));

        // Retry ONLY HU (3) with the exact same token once DeepL recovers.
        $this->gateway->throwForLanguage = [];
        $retry = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [3],
            'mode' => 'changed',
            'token' => $token,
        ])));

        self::assertTrue($retry['ok']);
        self::assertSame([3], array_column(is_array($retry['translated']) ? $retry['translated'] : [], 'languageUid'));
        self::assertSame('[L3] Retryable Hero', $this->liveRow('tt_content', 103)['header']);
    }

    #[Test]
    public function enforcesPermissionsAndTokenOwnershipServerSide(): void
    {
        // 1. Invalid token -> 400
        self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => '00000000000000000000000000000000',
        ])), 400);

        // 2. Switched off user (user 4: enabled = 0) -> 403
        $user4 = $this->setUpBackendUser(4);
        $user4->setWorkspace(1);
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect(1));
        self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
        ])), 403);

        // 3. Non-admin without Live edit access (user 5) -> 403
        $user5 = $this->setUpBackendUser(5);
        $user5->setWorkspace(1);
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect(1));
        self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
        ])), 403);

        // 4. Non-admin with Live access + ONLY DE allowed requesting ZH (2) -> 403
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('be_groups')->insert('be_groups', [
            'uid' => 11, 'pid' => 0, 'title' => 'DE Only',
            'tables_select' => 'pages,tt_content,sys_file_reference',
            'tables_modify' => 'pages,tt_content,sys_file_reference',
            'allowed_languages' => '0,1', 'db_mountpoints' => '1', 'workspace_perms' => 1, 'pagetypes_select' => '1',
        ]);
        $pool->getConnectionForTable('be_users')->insert('be_users', [
            'uid' => 11, 'pid' => 0, 'username' => 'de-only', 'password' => '', 'admin' => 0, 'usergroup' => '11', 'workspace_perms' => 1,
        ]);
        $pool->getConnectionForTable('pages')->update('pages', ['perms_everybody' => 31], ['uid' => 2]);
        $user11 = $this->setUpBackendUser(11);
        $user11->setWorkspace(1);
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect(1));
        self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [2],
            'mode' => 'all',
        ])), 403);

        // 5. enableAutotranslate = 0 via TSconfig -> 403
        $pool->getConnectionForTable('be_users')->insert('be_users', [
            'uid' => 12, 'pid' => 0, 'username' => 'no-autotranslate', 'password' => '', 'admin' => 1,
            'TSconfig' => 'options.webcon_easy_workspace.enableAutotranslate = 0',
        ]);
        $user12 = $this->setUpBackendUser(12);
        $user12->setWorkspace(1);
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect(1));
        self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
        ])), 403);
    }

    #[Test]
    public function changedModeRequiresValidSnapshotAndNeverExpandsToWholePage(): void
    {
        // P1 #5: Calling `mode = 'changed'` without a token MUST return 400 and never translate the whole page.
        $missingToken = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
        ])), 400);

        self::assertFalse($missingToken['ok']);
        self::assertNotSame('', Value::string($missingToken['error'] ?? null));
        self::assertSame([], $this->gateway->calls);
    }

    #[Test]
    public function revalidatesRecordSiteIdentityAndBlocksCrossSiteSnapshots(): void
    {
        // P1 #1: Create a second unconfigured site rooted at page 20.
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 20, 'pid' => 0, 'title' => 'Other Site Root', 'slug' => '/', 'doktype' => 1,
            'sys_language_uid' => 0, 'l10n_parent' => 0, 'l10n_source' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $otherSitePath = Environment::getConfigPath() . '/sites/other-unconfigured';
        GeneralUtility::mkdir_deep($otherSitePath);
        file_put_contents($otherSitePath . '/config.yaml', Yaml::dump([
            'rootPageId' => 20,
            'base' => 'https://other.test/',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'flag' => 'us'],
                ['languageId' => 1, 'title' => 'German', 'locale' => 'de_AT.UTF-8', 'base' => '/de/', 'flag' => 'de', 'deeplTargetLang' => 'DE'],
            ],
        ]));
        $this->get(CacheManager::class)->getCache('core')->remove('sites-configuration');

        // Edit & publish tt_content:110 on site A (page 2).
        $this->editInWorkspace(['tt_content' => [110 => ['header' => 'Cross-site probe']]]);
        $publishResult = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 110)]],
            'pageUid' => 2,
        ])));
        $token = Value::string(Value::stringKeyArray($publishResult['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $token);

        // Move tt_content:110 to unconfigured site B (pid = 20) after publish!
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['pid' => 20], ['uid' => 110]);

        // Step 2 must detect that live record 110 now belongs to site B and skip it cleanly!
        $result = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $token,
        ])));

        self::assertTrue($result['ok']);
        self::assertSame([], $result['translated']);
        self::assertCount(1, $result['skipped']);
        self::assertSame([], $this->gateway->calls);

        // Attempting to replay site A's token against page 6 (same site, different page) -> 403!
        self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 6,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $token,
        ])), 403);
    }

    #[Test]
    public function preflightsTargetEditlockChildDraftsAndChildPermissionsBeforeTranslating(): void
    {
        $pool = $this->get(ConnectionPool::class);

        // 1. Child sys_file_reference:201 (DE) has an active draft in workspace 2 while parent tt_content:101 has none.
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'pid' => 2, 'uid_local' => 1, 'uid_foreign' => 101, 'tablenames' => 'tt_content', 'fieldname' => 'image',
            'sys_language_uid' => 1, 'l10n_parent' => 200, 't3ver_oid' => 201, 't3ver_wsid' => 2, 'deleted' => 0,
        ]);

        $childDraftResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));
        self::assertTrue($childDraftResult['ok']);
        self::assertSame([], $childDraftResult['translated']);
        self::assertCount(1, $childDraftResult['skipped']);
        self::assertSame([], $this->gateway->calls, 'child workspace draft must abort parent translation');

        // Clean up child draft.
        $pool->getConnectionForTable('sys_file_reference')->delete('sys_file_reference', ['t3ver_wsid' => 2]);

        // 2. Non-admin DE editor: target translation tt_content:111 has editlock=1,
        // and user lacks tables_modify on sys_file_reference for tt_content:100.
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['editlock' => 1], ['uid' => 111]);
        $pool->getConnectionForTable('pages')->update('pages', ['perms_everybody' => 31], ['uid' => 1]);
        $pool->getConnectionForTable('pages')->update('pages', ['perms_everybody' => 31], ['uid' => 2]);
        $pool->getConnectionForTable('be_groups')->insert('be_groups', [
            'uid' => 20, 'pid' => 0, 'title' => 'Restricted DE Editor',
            'tables_select' => 'pages,tt_content,sys_file_reference',
            'tables_modify' => 'pages,tt_content', // intentionally missing sys_file_reference!
            'allowed_languages' => '0,1', 'db_mountpoints' => '1', 'workspace_perms' => 1,
            'pagetypes_select' => '1',
            'non_exclude_fields' => 'pages:title,pages:subtitle,pages:description,tt_content:header,tt_content:subheader,tt_content:bodytext',
        ]);
        $pool->getConnectionForTable('be_users')->insert('be_users', [
            'uid' => 20, 'pid' => 0, 'username' => 'restricted-de', 'password' => '', 'admin' => 0, 'usergroup' => '20', 'workspace_perms' => 1,
        ]);
        $restrictedUser = $this->setUpBackendUser(20);
        $restrictedUser->setWorkspace(1);
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect(1));

        // Editlock on target tt_content:111 blocks translation for non-admin!
        $editlockResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 110]],
        ])));
        self::assertTrue($editlockResult['ok']);
        self::assertSame([], $editlockResult['translated']);
        self::assertCount(1, $editlockResult['skipped']);
        self::assertSame([], $this->gateway->calls);

        // Missing tables_modify on child sys_file_reference blocks translating tt_content:100!
        $noChildPermResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));
        self::assertTrue($noChildPermResult['ok']);
        self::assertSame([], $noChildPermResult['translated']);
        self::assertCount(1, $noChildPermResult['skipped']);
        self::assertSame([], $this->gateway->calls);
    }

    #[Test]
    public function changedModePreservesUntouchedSiblingCaptionsAndSkipsVendorOnPureFileReorder(): void
    {
        $pool = $this->get(ConnectionPool::class);
        // Seed a second image on tt_content:100 (default 250, DE 251) with custom manual German captions on BOTH files.
        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', [
            'alternative' => 'First EN alt',
            'title' => 'First EN title',
            'sorting_foreign' => 1,
        ], ['uid' => 200]);
        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', [
            'alternative' => 'Manueller DE Alt 1',
            'title' => 'Manueller DE Titel 1',
            'sorting_foreign' => 1,
        ], ['uid' => 201]);
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 250, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 100, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Second EN alt', 'title' => 'Second EN title', 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 251, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 1, 'l10n_parent' => 250,
            'alternative' => 'Manueller DE Alt 2', 'title' => 'Manueller DE Titel 2', 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 100]);
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 101]);

        // 1. Pure reorder (250 before 200) without editing any text field!
        $this->editInWorkspace([
            'tt_content' => [100 => ['image' => '250,200']],
        ]);
        $publishReorder = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)]],
            'pageUid' => 2,
        ])));
        $reorderToken = Value::string(Value::stringKeyArray($publishReorder['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $reorderToken);

        $reorderResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $reorderToken,
        ])));

        self::assertTrue($reorderResult['ok']);
        self::assertCount(1, $reorderResult['translated']);
        // Pure reorder synced order via Core DataHandler without calling vendor Translator at all!
        self::assertSame([], $this->gateway->calls);
        self::assertSame('Manueller DE Alt 1', $this->liveRow('sys_file_reference', 201)['alternative']);
        self::assertSame('Manueller DE Titel 1', $this->liveRow('sys_file_reference', 201)['title']);
        self::assertSame('Manueller DE Alt 2', $this->liveRow('sys_file_reference', 251)['alternative']);
        self::assertSame('Manueller DE Titel 2', $this->liveRow('sys_file_reference', 251)['title']);

        // 2. Edit ONLY `alternative` on file 200 -> translates ONLY 200.alternative, preserving 200.title and all of 251!
        $this->editInWorkspace([
            'tt_content' => [100 => ['image' => '250,200']],
            'sys_file_reference' => [200 => ['alternative' => 'Updated EN alt 1']],
        ]);
        $publishAlt = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)],
                ['table' => 'sys_file_reference', 'workspaceUid' => $this->versionOf('sys_file_reference', 200)],
            ],
            'pageUid' => 2,
        ])));
        $altToken = Value::string(Value::stringKeyArray($publishAlt['publishedTranslatable'] ?? null)['token'] ?? null);

        $altResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $altToken,
        ])));
        self::assertTrue($altResult['ok']);
        self::assertCount(1, $this->gateway->calls);
        self::assertSame(['Updated EN alt 1'], $this->gateway->calls[0]['texts']);

        self::assertSame('[L1] Updated EN alt 1', $this->liveRow('sys_file_reference', 201)['alternative']);
        self::assertSame('Manueller DE Titel 1', $this->liveRow('sys_file_reference', 201)['title'], 'untouched title on edited file preserved');
        self::assertSame('Manueller DE Alt 2', $this->liveRow('sys_file_reference', 251)['alternative'], 'untouched sibling file preserved');
        self::assertSame('Manueller DE Titel 2', $this->liveRow('sys_file_reference', 251)['title'], 'untouched sibling title preserved');
    }

    #[Test]
    public function bumpsRevisionOnPartialFailureAndSkipsAlreadyCompletedRecordsOnRetry(): void
    {
        // P2 #5 & #6: Publish 2 edited records (tt_content:100 and tt_content:110).
        // First run succeeds on 100 and throws on 110 -> revision STILL bumps;
        // Retry with same token ONLY translates 110 and does NOT repeat 100!
        $this->editInWorkspace([
            'tt_content' => [
                100 => ['header' => 'First partial record'],
                110 => ['header' => 'Second partial record'],
            ],
        ]);
        $publishResult = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)],
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 110)],
                ['table' => 'sys_file_reference', 'workspaceUid' => $this->versionOf('sys_file_reference', 200)],
            ],
            'pageUid' => 2,
        ])));
        $token = Value::string(Value::stringKeyArray($publishResult['publishedTranslatable'] ?? null)['token'] ?? null);

        $revisionBefore = $this->get(WorkspaceRevision::class)->current(0);
        $this->gateway->throwForTextContaining = ['Second partial record' => 'Transient provider timeout'];

        $firstRun = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $token,
        ])));

        self::assertFalse($firstRun['ok']);
        self::assertTrue($firstRun['partial']);
        self::assertSame($token, $firstRun['retryToken'] ?? null);
        self::assertNotSame($revisionBefore, $this->get(WorkspaceRevision::class)->current(0), 'live revision bumped despite partial failure');
        self::assertSame([['First partial record'], ['Second partial record']], array_column($this->gateway->calls, 'texts'));

        // Retry with the exact same token after error clears: 100 MUST be skipped, only 110 runs!
        $this->gateway->throwForTextContaining = [];
        $this->gateway->calls = [];

        $retryRun = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $token,
        ])));

        self::assertTrue($retryRun['ok']);
        self::assertSame([['Second partial record']], array_column($this->gateway->calls, 'texts'), 'already-succeeded tt_content:100 must not be repeated on retry');
        self::assertSame('[L1] Second partial record', $this->liveRow('tt_content', 111)['header']);
    }

    #[Test]
    public function standaloneRunIssuesRetryTokenThatSkipsSucceededRecordsAndCannotBeUsedForChangedMode(): void
    {
        // P2 #6: Standalone `all` run with NO incoming token fails on tt_content:110 ("Second").
        $this->gateway->throwForTextContaining = ['Second' => 'DeepL 503'];

        $firstRun = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [
                ['table' => 'tt_content', 'uid' => 100],
                ['table' => 'tt_content', 'uid' => 110],
            ],
        ])));

        self::assertFalse($firstRun['ok']);
        self::assertTrue($firstRun['partial']);
        $retryToken = Value::string($firstRun['retryToken'] ?? null);
        self::assertNotSame('', $retryToken, 'standalone partial failure must issue a retryToken');
        self::assertSame('[L1] Hero', $this->liveRow('tt_content', 101)['header']);

        // Retry token MUST NOT be accepted as a pre-publish snapshot in `changed` mode (HTTP 400)!
        self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $retryToken,
        ])), 400);

        // Retrying `all` with retryToken skips already-completed tt_content:100 and translates ONLY 110!
        $this->gateway->throwForTextContaining = [];
        $this->gateway->calls = [];

        $retryRun = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'token' => $retryToken,
        ])));

        self::assertTrue($retryRun['ok']);
        self::assertSame([['Second']], array_column($this->gateway->calls, 'texts'));
        self::assertSame('[L1] Second', $this->liveRow('tt_content', 111)['header']);
    }

    #[Test]
    public function parentPageProviderExceptionSurfacesAsFailureNotSilentSkip(): void
    {
        // P2 #7: Page 6 has no DE translation. Provider fails on parent page title ("Second page").
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 605, 'pid' => 6, 'CType' => 'text', 'header' => 'Child content on page 6',
            'colPos' => 0, 'sorting' => 256, 'sys_language_uid' => 0, 'l18n_parent' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);

        $this->gateway->throwForTextContaining = ['Second page' => 'DeepL quota exceeded'];

        $result = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 6,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 605]],
        ])));

        self::assertFalse($result['ok'], 'parent-page provider exception must return ok=false');
        self::assertCount(1, $result['failed']);
        self::assertStringContainsString('DeepL quota exceeded', Value::string(Value::stringKeyArray($result['failed'][0])['error'] ?? null));
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('pages', 6, 1), 'no half-created page localization left behind');
    }

    #[Test]
    public function excludedDefaultChildrenAreNeverLocalizedAndDraftedOrExcludedOrphansAreNeverDeleted(): void
    {
        // P1 #3: Add autotranslate_exclude column if not yet present (idempotent on MariaDB & SQLite).
        $this->ensureAutotranslateExcludeColumn('sys_file_reference');
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference');

        // A. Excluded default child (260, autotranslate_exclude=1) on tt_content:100 MUST NOT be localized into DE!
        $conn->insert('sys_file_reference', [
            'uid' => 260, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 100, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Excluded EN image', 'autotranslate_exclude' => 1, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        // B. Orphaned DE child 271 (points to deleted default 270) with an active workspace draft in WS 2!
        $conn->insert('sys_file_reference', [
            'uid' => 271, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 3, 'sys_language_uid' => 1, 'l10n_parent' => 270,
            'alternative' => 'Drafted DE orphan', 'autotranslate_exclude' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $conn->insert('sys_file_reference', [
            'uid' => 279, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 3, 'sys_language_uid' => 1, 'l10n_parent' => 270,
            'alternative' => 'Drafted DE orphan (WS2)', 't3ver_oid' => 271, 't3ver_wsid' => 2, 'deleted' => 0,
        ]);
        // C. Orphaned DE child 272 (points to deleted default 275) with autotranslate_exclude = 1!
        $conn->insert('sys_file_reference', [
            'uid' => 272, 'pid' => 2, 'uid_local' => 3, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 4, 'sys_language_uid' => 1, 'l10n_parent' => 275,
            'alternative' => 'Excluded DE orphan', 'autotranslate_exclude' => 1, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        // D. Normal permitted orphan DE child 273 (points to deleted default 276) -> SHOULD be deleted!
        $conn->insert('sys_file_reference', [
            'uid' => 273, 'pid' => 2, 'uid_local' => 3, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 5, 'sys_language_uid' => 1, 'l10n_parent' => 276,
            'alternative' => 'Removable DE orphan', 'autotranslate_exclude' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        // E. Unpublished default-language workspace child 290 (t3ver_wsid=1) -> MUST be ignored!
        $conn->insert('sys_file_reference', [
            'uid' => 290, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 100, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 6, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Unpublished WS default child', 'autotranslate_exclude' => 0, 't3ver_oid' => 0, 't3ver_wsid' => 1, 't3ver_state' => 1, 'deleted' => 0,
        ]);

        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 100]);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->update('tt_content', ['image' => 4], ['uid' => 101]);

        $result = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));

        self::assertTrue($result['ok']);
        self::assertNotSame([], $result['skipped'], 'skip reason must be reported when retained protected rows block relation mutation');
        // (a) Excluded default child 260 MUST NOT be localized into DE!
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('sys_file_reference', 260, 1), 'excluded default child must never be localized');
        // (b) Drafted orphan 271 & excluded orphan 272 MUST stay live (deleted = 0)!
        self::assertSame(0, Value::int($this->liveRow('sys_file_reference', 271)['deleted']), 'drafted orphan must NOT be deleted');
        self::assertSame(0, Value::int($this->liveRow('sys_file_reference', 272)['deleted']), 'excluded orphan must NOT be deleted');
        // (c) Loop 5 P2 #4: Because retained rows 271 & 272 fail preflight, relation preflight fails closed
        //     BEFORE deleting orphan 273 so parent count (4) never goes stale!
        self::assertSame(0, Value::int($this->liveRow('sys_file_reference', 273)['deleted']), 'orphan deletion must fail closed when retained rows fail preflight');
        self::assertSame(4, Value::int($this->liveRow('tt_content', 101)['image']), 'parent count must remain consistent when relation mutation fails closed');
        // (d) Unpublished workspace child 290 was NEVER localized!
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('sys_file_reference', 290, 1), 'unpublished workspace child must never be localized');

        // Once the blocking protected orphans (271 & 272) are resolved, preflight passes,
        // permitted orphan 273 IS cleanly deleted, AND parent image count updates accurately to 1!
        $conn->delete('sys_file_reference', ['uid' => 279]);
        $conn->delete('sys_file_reference', ['uid' => 271]);
        $conn->delete('sys_file_reference', ['uid' => 272]);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 101]);

        $cleanResult = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));
        self::assertTrue($cleanResult['ok']);
        self::assertSame(1, Value::int($this->liveRow('sys_file_reference', 273)['deleted']), 'permitted orphan should be deleted once retained rows pass preflight');
        self::assertSame(1, Value::int($this->liveRow('tt_content', 101)['image']), 'parent count must update to 1 after permitted orphan deletion');
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('sys_file_reference', 260, 1), 'excluded default child still never localized');
    }

    #[Test]
    public function missingModeRetryResumesIncompleteLocalizationAfterChildProviderFailure(): void
    {
        // P1 #1: Remove pre-seeded ZH translation of tt_content:100 (102 + 202) so ZH is genuinely missing,
        // then simulate a child provider failure AFTER parent `localize` succeeded in `missing` mode.
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('sys_file_reference')->delete('sys_file_reference', ['uid' => 202]);
        $pool->getConnectionForTable('tt_content')->delete('tt_content', ['uid' => 102]);
        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', ['alternative' => 'Retryable Hero Alt'], ['uid' => 200]);

        $this->gateway->throwForTextContaining = ['Retryable Hero Alt' => 'Provider timeout on caption'];
        $first = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [2],
            'mode' => 'missing',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));

        self::assertFalse($first['ok'], 'child provider failure must return ok=false');
        self::assertCount(1, $first['failed']);
        $retryToken = Value::string($first['retryToken'] ?? null);
        self::assertNotSame('', $retryToken, 'failed missing-mode run must issue a retryToken');

        // Localization shell already exists live in ZH (lang=2), with untranslated child caption!
        $zhParentUid = $this->availabilityService->findLiveTranslationUid('tt_content', 100, 2);
        self::assertGreaterThan(0, $zhParentUid);
        $zhChildUid = $this->availabilityService->findLiveTranslationUid('sys_file_reference', 200, 2);
        self::assertGreaterThan(0, $zhChildUid);
        $untranslatedAlt = Value::string($this->liveRow('sys_file_reference', $zhChildUid)['alternative'] ?? null);
        self::assertStringContainsString('Retryable Hero Alt', $untranslatedAlt);
        self::assertNotSame('[L2] Retryable Hero Alt', $untranslatedAlt);

        // Clear the failure and retry in `missing` mode with the retryToken!
        $this->gateway->throwForTextContaining = [];
        $retry = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [2],
            'mode' => 'missing',
            'token' => $retryToken,
        ])));

        self::assertTrue($retry['ok'], 'retry in missing mode must resume and complete the incomplete localization');
        self::assertCount(1, $retry['translated']);
        self::assertSame([], $retry['skipped'], 'incomplete localization must NOT be skipped as already existing');
        self::assertSame('[L2] Retryable Hero Alt', $this->liveRow('sys_file_reference', $zhChildUid)['alternative']);
    }

    #[Test]
    public function relationRewritePreflightsRetainedProtectedRowsAndNeverTouchesTheirSortingOrTstamp(): void
    {
        // P1 #2: Add a new unlocalized default child (265) alongside a drafted orphan (271) on DE parent 101.
        // Core's RelationHandler::writeForeignField() would touch sorting_foreign & tstamp on 271 if
        // inlineLocalizeSynchronize ran — verify fail-closed preflight leaves 271 completely untouched!
        $this->ensureAutotranslateExcludeColumn('sys_file_reference');
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference');

        $pinnedTstamp = 1234567890;
        $conn->insert('sys_file_reference', [
            'uid' => 265, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 100, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'New EN image', 'autotranslate_exclude' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        // Drafted orphan on DE parent 101 with pinned sorting_foreign=77 & tstamp=1234567890.
        $conn->insert('sys_file_reference', [
            'uid' => 271, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 77, 'tstamp' => $pinnedTstamp,
            'sys_language_uid' => 1, 'l10n_parent' => 270, 'alternative' => 'Drafted DE orphan',
            'autotranslate_exclude' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $conn->insert('sys_file_reference', [
            'uid' => 279, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 77, 'tstamp' => $pinnedTstamp,
            'sys_language_uid' => 1, 'l10n_parent' => 270, 'alternative' => 'Drafted DE orphan WS2',
            't3ver_oid' => 271, 't3ver_wsid' => 2, 'deleted' => 0,
        ]);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 100]);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 101]);

        $resDraft = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));

        self::assertTrue($resDraft['ok']);
        self::assertNotSame([], $resDraft['skipped'], 'skip reason must be reported when relation rewrite is blocked by protected row');
        $row271 = $this->liveRow('sys_file_reference', 271);
        self::assertSame(0, Value::int($row271['deleted']));
        self::assertSame(77, Value::int($row271['sorting_foreign']), 'drafted orphan sorting_foreign must NOT be rewritten');
        self::assertSame($pinnedTstamp, Value::int($row271['tstamp']), 'drafted orphan tstamp must NOT be rewritten');
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('sys_file_reference', 265, 1), 'addition must fail closed when retained row is drafted');

        // Now remove the drafted orphan and test an excluded orphan (272, autotranslate_exclude=1)!
        $conn->delete('sys_file_reference', ['uid' => 279]);
        $conn->delete('sys_file_reference', ['uid' => 271]);
        $conn->insert('sys_file_reference', [
            'uid' => 272, 'pid' => 2, 'uid_local' => 3, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 88, 'tstamp' => $pinnedTstamp,
            'sys_language_uid' => 1, 'l10n_parent' => 275, 'alternative' => 'Excluded DE orphan',
            'autotranslate_exclude' => 1, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);

        $resExcluded = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));

        self::assertTrue($resExcluded['ok']);
        self::assertNotSame([], $resExcluded['skipped']);
        $row272 = $this->liveRow('sys_file_reference', 272);
        self::assertSame(0, Value::int($row272['deleted']));
        self::assertSame(88, Value::int($row272['sorting_foreign']), 'excluded orphan sorting_foreign must NOT be rewritten');
        self::assertSame($pinnedTstamp, Value::int($row272['tstamp']), 'excluded orphan tstamp must NOT be rewritten');
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('sys_file_reference', 265, 1), 'addition must fail closed when retained row is excluded');
    }

    #[Test]
    public function childLookupsAreScopedToLocalizedParentAndNeverTouchForeignParentChildren(): void
    {
        // P1 #3: Attach a translated sys_file_reference with the SAME l10n_parent=200 to ANOTHER parent (111),
        // while DE parent 101 does NOT own it (remove 201). Verify translating tt_content:100 NEVER overwrites
        // or deletes foreign parent 111's row!
        $this->ensureAutotranslateExcludeColumn('sys_file_reference');
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference');
        $conn->delete('sys_file_reference', ['uid' => 201]);
        $conn->delete('sys_file_reference', ['uid' => 202]);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->delete('tt_content', ['uid' => 102]);
        $conn->update('sys_file_reference', ['alternative' => 'Updated EN Hero Alt'], ['uid' => 200]);
        $conn->insert('sys_file_reference', [
            'uid' => 288, 'pid' => 2, 'uid_local' => 1, 'uid_foreign' => 111, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 1, 'sys_language_uid' => 1, 'l10n_parent' => 200,
            'alternative' => 'Foreign parent DE alt', 'autotranslate_exclude' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        // Also seed a translation with the same l10n_parent=200 on the SAME parent (101) but a DIFFERENT column (`assets`)!
        $conn->insert('sys_file_reference', [
            'uid' => 287, 'pid' => 2, 'uid_local' => 1, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'assets', 'sorting_foreign' => 1, 'sys_language_uid' => 1, 'l10n_parent' => 200,
            'alternative' => 'Other column DE alt', 'autotranslate_exclude' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        // Also seed an excluded default child (260) on 100 with a ZH translation (289) attached to ANOTHER parent!
        $conn->insert('sys_file_reference', [
            'uid' => 260, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 100, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Excluded EN image', 'autotranslate_exclude' => 1, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $conn->insert('sys_file_reference', [
            'uid' => 289, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 111, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 2, 'l10n_parent' => 260,
            'alternative' => 'Foreign parent ZH alt', 'autotranslate_exclude' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 100]);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->update('tt_content', ['image' => 0, 'assets' => 1], ['uid' => 101]);

        $this->gateway->fileReferenceColumns['tt_content'] = ['image'];
        $resDe = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));
        self::assertTrue($resDe['ok']);
        $foreignDe = $this->liveRow('sys_file_reference', 288);
        self::assertSame(0, Value::int($foreignDe['deleted']));
        self::assertSame('Foreign parent DE alt', $foreignDe['alternative'], 'child attached to another parent must NEVER be overwritten');
        $otherColDe = $this->liveRow('sys_file_reference', 287);
        self::assertSame(0, Value::int($otherColDe['deleted']));
        self::assertSame('Other column DE alt', $otherColDe['alternative'], 'child attached to another column must NEVER be overwritten');

        // Replacing uid_local on 200 in `changed` mode must ALSO never mutate 288 on foreign parent 111 or 287 on `assets`!
        $this->editInWorkspace([
            'tt_content' => [100 => ['header' => 'Hero with swapped file']],
            'sys_file_reference' => [200 => ['uid_local' => 'sys_file_2']],
        ]);
        $pubReplace = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)]],
            'pageUid' => 2,
        ])));
        $replaceTok = Value::string(Value::stringKeyArray($pubReplace['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $replaceTok);
        $resReplace = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $replaceTok,
        ])));
        self::assertTrue($resReplace['ok']);
        self::assertSame(1, Value::int($this->liveRow('sys_file_reference', 288)['uid_local']), 'foreign parent child uid_local must NEVER be overwritten');
        self::assertSame(1, Value::int($this->liveRow('sys_file_reference', 287)['uid_local']), 'other column child uid_local must NEVER be overwritten');

        // Attempting new ZH localization when foreign parent 111 holds a ZH row for excluded child 260:
        // must NEVER delete or overwrite foreign parent 111's row 289!
        $this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [2],
            'mode' => 'missing',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ]));
        $foreignZh = $this->liveRow('sys_file_reference', 289);
        self::assertSame(0, Value::int($foreignZh['deleted']), 'excluded-child cleanup on new localization must NEVER delete a row attached to another parent');
        self::assertSame('Foreign parent ZH alt', $foreignZh['alternative']);
    }

    #[Test]
    public function deletionOnlySyncUpdatesParentRelationCountForBothPartialAndFinalRemoval(): void
    {
        // P2 #4: Start with 2 connected images (200/201 and 250/251) on tt_content:100 / DE 101.
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 250, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 100, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Second EN alt', 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 251, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 1, 'l10n_parent' => 250,
            'alternative' => 'Second DE alt', 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 100]);
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 101]);

        // Part 1: Delete 1 of 2 images on default (250), publish, translate in `changed` mode (pure deletion!).
        $this->editInWorkspace([
            'tt_content' => [100 => ['image' => '200']],
        ], [
            'sys_file_reference' => [250 => ['delete' => 1]],
        ]);
        $pub1 = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)]],
            'pageUid' => 2,
        ])));
        $tok1 = Value::string(Value::stringKeyArray($pub1['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $tok1);

        $res1 = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $tok1,
        ])));
        self::assertTrue($res1['ok']);
        self::assertSame(1, Value::int($this->liveRow('sys_file_reference', 251)['deleted']));
        self::assertSame(0, Value::int($this->liveRow('sys_file_reference', 201)['deleted']));
        self::assertSame(1, Value::int($this->liveRow('tt_content', 101)['image']), 'parent image count must decrement to 1 after removing 1 of 2 images');

        // Part 2: Delete the FINAL remaining image on default (200), publish, translate in `changed` mode!
        $this->editInWorkspace([
            'tt_content' => [100 => ['image' => '']],
        ], [
            'sys_file_reference' => [200 => ['delete' => 1]],
        ]);
        $pub2 = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)]],
            'pageUid' => 2,
        ])));
        $tok2 = Value::string(Value::stringKeyArray($pub2['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $tok2);

        $res2 = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $tok2,
        ])));
        self::assertTrue($res2['ok']);
        self::assertSame(1, Value::int($this->liveRow('sys_file_reference', 201)['deleted']));
        self::assertSame(0, Value::int($this->liveRow('tt_content', 101)['image']), 'parent image count must drop to 0 after removing the final image');

        // Part 3: Standalone orphan deletion (orphan 276 still live on DE parent 101 when translateAction runs).
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 276, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 101, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 1, 'sys_language_uid' => 1, 'l10n_parent' => 9999,
            'alternative' => 'Live DE orphan', 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['image' => 1], ['uid' => 101]);

        $res3 = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'all',
            'records' => [['table' => 'tt_content', 'uid' => 100]],
        ])));
        self::assertTrue($res3['ok']);
        self::assertSame(1, Value::int($this->liveRow('sys_file_reference', 276)['deleted']));
        self::assertSame(0, Value::int($this->liveRow('tt_content', 101)['image']), 'deletion-only orphan cleanup must recalculate parent count to 0');
    }

    #[Test]
    public function flexFormTranslationMergesTextLeavesIntoExistingTargetXmlPreservingSettings(): void
    {
        // P2 #5: Register a FlexForm DS with translatable text/richtext fields + non-translatable select/check/link settings
        // and verify target-specific settings survive a FlexForm translation while missing sheets are created!
        $dsXml = <<<'XML'
<T3DataStructure>
    <sheets>
        <sDEF>
            <ROOT>
                <sheetTitle>General</sheetTitle>
                <type>array</type>
                <el>
                    <settings.heading>
                        <config>
                            <type>input</type>
                        </config>
                    </settings.heading>
                    <settings.intro>
                        <config>
                            <type>text</type>
                            <enableRichtext>1</enableRichtext>
                        </config>
                    </settings.intro>
                    <settings.theme>
                        <config>
                            <type>select</type>
                            <renderType>selectSingle</renderType>
                            <items>
                                <numIndex index="0"><label>Light</label><value>light</value></numIndex>
                                <numIndex index="1"><label>Dark</label><value>dark</value></numIndex>
                            </items>
                        </config>
                    </settings.theme>
                    <settings.showCta>
                        <config>
                            <type>check</type>
                        </config>
                    </settings.showCta>
                    <settings.ctaLink>
                        <config>
                            <type>input</type>
                            <renderType>inputLink</renderType>
                        </config>
                    </settings.ctaLink>
                </el>
            </ROOT>
        </sDEF>
        <sExtra>
            <ROOT>
                <sheetTitle>Extra</sheetTitle>
                <type>array</type>
                <el>
                    <settings.extraLabel>
                        <config>
                            <type>input</type>
                        </config>
                    </settings.extraLabel>
                </el>
            </ROOT>
        </sExtra>
    </sheets>
</T3DataStructure>
XML;
        $previousDs = $GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds'] ?? null;
        $GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds'] = $dsXml;

        try {
            $sourceFlex = <<<'XML'
<?xml version="1.0" encoding="utf-8" standalone="yes" ?>
<T3FlexForms>
    <data>
        <sheet index="sDEF">
            <language index="lDEF">
                <field index="settings.heading">
                    <value index="vDEF">English Heading</value>
                </field>
                <field index="settings.intro">
                    <value index="vDEF">&lt;p&gt;Hello &amp; World&lt;/p&gt;</value>
                </field>
                <field index="settings.theme">
                    <value index="vDEF">light</value>
                </field>
                <field index="settings.showCta">
                    <value index="vDEF">1</value>
                </field>
                <field index="settings.ctaLink">
                    <value index="vDEF">t3://page?uid=1</value>
                </field>
            </language>
        </sheet>
        <sheet index="sExtra">
            <language index="lDEF">
                <field index="settings.extraLabel">
                    <value index="vDEF">New Sheet Label</value>
                </field>
            </language>
        </sheet>
    </data>
</T3FlexForms>
XML;
            $targetFlex = <<<'XML'
<?xml version="1.0" encoding="utf-8" standalone="yes" ?>
<T3FlexForms>
    <data>
        <sheet index="sDEF">
            <language index="lDEF">
                <field index="settings.heading">
                    <value index="vDEF">Alter DE Titel</value>
                </field>
                <field index="settings.intro">
                    <value index="vDEF">&lt;p&gt;Alt&lt;/p&gt;</value>
                </field>
                <field index="settings.theme">
                    <value index="vDEF">dark</value>
                </field>
                <field index="settings.showCta">
                    <value index="vDEF">0</value>
                </field>
                <field index="settings.ctaLink">
                    <value index="vDEF">t3://page?uid=99</value>
                </field>
            </language>
        </sheet>
    </data>
</T3FlexForms>
XML;
            $conn = $this->get(ConnectionPool::class)->getConnectionForTable('tt_content');
            $conn->update('tt_content', ['pi_flexform' => $sourceFlex], ['uid' => 110]);
            $conn->update('tt_content', ['pi_flexform' => $targetFlex], ['uid' => 111]);
            $this->gateway->textfields['tt_content'] = ['header', 'subheader', 'bodytext', 'pi_flexform'];

            $result = self::json($this->controller->translateAction($this->postRequest([
                'pageUid' => 2,
                'languages' => [1],
                'mode' => 'all',
                'records' => [['table' => 'tt_content', 'uid' => 110]],
            ])));

            self::assertTrue($result['ok']);
            $updatedXml = Value::string($this->liveRow('tt_content', 111)['pi_flexform'] ?? null);
            $parsed = GeneralUtility::xml2array($updatedXml);
            self::assertIsArray($parsed);
            $sDef = Value::stringKeyArray(Value::stringKeyArray(Value::stringKeyArray($parsed['data'] ?? null)['sDEF'] ?? null)['lDEF'] ?? null);
            $sExtra = Value::stringKeyArray(Value::stringKeyArray(Value::stringKeyArray($parsed['data'] ?? null)['sExtra'] ?? null)['lDEF'] ?? null);

            // Translatable leaves were updated & missing sheet created:
            self::assertSame('[L1] English Heading', Value::string(Value::stringKeyArray($sDef['settings.heading'] ?? null)['vDEF'] ?? null));
            self::assertSame('[L1] <p>Hello & World</p>', Value::string(Value::stringKeyArray($sDef['settings.intro'] ?? null)['vDEF'] ?? null));
            self::assertSame('[L1] New Sheet Label', Value::string(Value::stringKeyArray($sExtra['settings.extraLabel'] ?? null)['vDEF'] ?? null));
            // Target-specific non-text settings MUST be preserved verbatim:
            self::assertSame('dark', Value::string(Value::stringKeyArray($sDef['settings.theme'] ?? null)['vDEF'] ?? null), 'target FlexForm select setting must be preserved');
            self::assertSame('0', Value::string(Value::stringKeyArray($sDef['settings.showCta'] ?? null)['vDEF'] ?? null), 'target FlexForm checkbox setting must be preserved');
            self::assertSame('t3://page?uid=99', Value::string(Value::stringKeyArray($sDef['settings.ctaLink'] ?? null)['vDEF'] ?? null), 'target FlexForm link setting must be preserved');
        } finally {
            if ($previousDs === null) {
                unset($GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds']);
            } else {
                $GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds'] = $previousDs;
            }
        }
    }

    #[Test]
    public function changedModeRetryResumesIncompleteCreationWithAllParentAndChildFields(): void
    {
        // Loop 5 P1 #1: Remove ZH translation (102/202) of tt_content:100, edit ONLY `header` in workspace,
        // publish (`changedFields = ['header']`, `fileColumns = []`), fail on child caption during initial
        // `changed`-mode creation, then retry in `changed` mode -> child caption MUST be translated!
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('sys_file_reference')->delete('sys_file_reference', ['uid' => 202]);
        $pool->getConnectionForTable('tt_content')->delete('tt_content', ['uid' => 102]);
        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', ['alternative' => 'Changed Creation Child Alt'], ['uid' => 200]);

        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Edited EN Header']]]);
        $publish = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)]],
            'pageUid' => 2,
        ])));
        $token = Value::string(Value::stringKeyArray($publish['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $token);

        $this->gateway->throwForTextContaining = ['Changed Creation Child Alt' => 'Transient child timeout'];
        $first = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [2],
            'mode' => 'changed',
            'token' => $token,
        ])));
        self::assertFalse($first['ok']);
        $zhChildUid = $this->availabilityService->findLiveTranslationUid('sys_file_reference', 200, 2);
        self::assertGreaterThan(0, $zhChildUid);
        self::assertNotSame('[L2] Changed Creation Child Alt', $this->liveRow('sys_file_reference', $zhChildUid)['alternative']);

        // Clear error and retry in `changed` mode with the same snapshot token!
        $this->gateway->throwForTextContaining = [];
        $retry = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [2],
            'mode' => 'changed',
            'token' => $token,
        ])));
        self::assertTrue($retry['ok']);
        self::assertSame('[L2] Changed Creation Child Alt', $this->liveRow('sys_file_reference', $zhChildUid)['alternative'], 'changed-mode retry must finish translating child fields of an incomplete creation');
    }

    #[Test]
    public function newlyLocalizedChildOnExistingParentPersistsIncompleteStateAcrossRetry(): void
    {
        // Loop 5 P1 #2: Existing DE parent 101 receives a newly localized child (265) via `changed` mode
        // while `childChangedFields[265]` is empty `[]` (265 already existed unlocalized on EN 100 while
        // parent `image` order changed). Provider fails on 265's caption; retrying `changed` mode MUST
        // STILL translate all configured fields of 265 because it was persisted in `incomplete`!
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 265, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 100, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 2, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Persisted Incomplete Child Alt', 'title' => 'Persisted Incomplete Child Title',
            't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('tt_content')->update('tt_content', ['image' => 2], ['uid' => 100]);

        // Reorder images on EN 100 (without editing 265's fields -> snapshot sets childChangedFields[265] = []!).
        $this->editInWorkspace(['tt_content' => [100 => ['image' => '265,200']]]);
        $publish = self::json($this->controller->publishAction($this->postRequest([
            'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)]],
            'pageUid' => 2,
        ])));
        $token = Value::string(Value::stringKeyArray($publish['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $token);

        $this->gateway->throwForTextContaining = ['Persisted Incomplete Child Alt' => 'Provider timeout on new child'];
        $first = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $token,
        ])));
        self::assertFalse($first['ok']);
        $deChildUid = $this->availabilityService->findLiveTranslationUid('sys_file_reference', 265, 1);
        self::assertGreaterThan(0, $deChildUid, 'child 265 was localized before provider failed');
        self::assertNotSame('[L1] Persisted Incomplete Child Alt', $this->liveRow('sys_file_reference', $deChildUid)['alternative']);

        // Retry in `changed` mode with provider recovered -> 265 MUST be translated from persisted incomplete state!
        $this->gateway->throwForTextContaining = [];
        $retry = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $token,
        ])));
        self::assertTrue($retry['ok']);
        self::assertSame('[L1] Persisted Incomplete Child Alt', $this->liveRow('sys_file_reference', $deChildUid)['alternative']);
        self::assertSame('[L1] Persisted Incomplete Child Title', $this->liveRow('sys_file_reference', $deChildUid)['title']);
    }

    #[Test]
    public function ensureParentPageTranslatedAppliesChildSafeguardsAndNeverMasksPageChildFailures(): void
    {
        // Loop 5 P1 #3: On untranslated page 6, attach a translatable `pages.media` child (610),
        // an excluded `pages.media` child (615, autotranslate_exclude=1), and a content element (600).
        $pool = $this->get(ConnectionPool::class);
        $this->ensureAutotranslateExcludeColumn('sys_file_reference');
        $sfrConn = $pool->getConnectionForTable('sys_file_reference');
        $sfrConn->insert('sys_file_reference', [
            'uid' => 610, 'pid' => 6, 'uid_local' => 1, 'uid_foreign' => 6, 'tablenames' => 'pages',
            'fieldname' => 'media', 'sorting_foreign' => 1, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Page 6 Media Alt', 'autotranslate_exclude' => 0, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $sfrConn->insert('sys_file_reference', [
            'uid' => 615, 'pid' => 6, 'uid_local' => 2, 'uid_foreign' => 6, 'tablenames' => 'pages',
            'fieldname' => 'media', 'sorting_foreign' => 2, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Excluded Page 6 Media', 'autotranslate_exclude' => 1, 't3ver_wsid' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('pages')->update('pages', ['media' => 2], ['uid' => 6]);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 600, 'pid' => 6, 'CType' => 'text', 'header' => 'Page 6 Element',
            'colPos' => 0, 'sorting' => 256, 'sys_language_uid' => 0, 'l18n_parent' => 0, 'l10n_source' => 0,
            't3ver_wsid' => 0, 'deleted' => 0,
        ]);

        // Scenario A: Implicit parent-page creation (only tt_content:600 requested) into DE (lang=1)
        // when `pages.media` child 610 throws on Run 1.
        $this->gateway->throwForTextContaining = ['Page 6 Media Alt' => 'Page media timeout'];
        $runA1 = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 6,
            'languages' => [1],
            'mode' => 'missing',
            'records' => [['table' => 'tt_content', 'uid' => 600]],
        ])));
        self::assertFalse($runA1['ok'], 'implicit parent page child failure must fail loudly');
        $retryTokenA = Value::string($runA1['retryToken'] ?? null);
        self::assertNotSame('', $retryTokenA);
        // Excluded pages.media child 615 was cleaned up on the new DE page localization!
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('sys_file_reference', 615, 1), 'excluded page media child must NOT remain localized');

        // Retry Scenario A with provider recovered: resumes pages:6 media child AND translates tt_content:600!
        $this->gateway->throwForTextContaining = [];
        $runA2 = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 6,
            'languages' => [1],
            'mode' => 'missing',
            'token' => $retryTokenA,
        ])));
        self::assertTrue($runA2['ok']);
        $dePageMediaUid = $this->availabilityService->findLiveTranslationUid('sys_file_reference', 610, 1);
        self::assertGreaterThan(0, $dePageMediaUid);
        self::assertSame('[L1] Page 6 Media Alt', $this->liveRow('sys_file_reference', $dePageMediaUid)['alternative']);
        $deContentUid = $this->availabilityService->findLiveTranslationUid('tt_content', 600, 1);
        self::assertGreaterThan(0, $deContentUid);
        self::assertSame('[L1] Page 6 Element', $this->liveRow('tt_content', $deContentUid)['header']);

        // Scenario B: BOTH pages:6 and tt_content:600 in work items into ZH (lang=2) when pages:6 fails
        // on its media child 610. Translating tt_content:600 must NEVER clear pages:6:2's incomplete marker!
        $this->gateway->throwForTextContaining = ['Page 6 Media Alt' => 'ZH page media timeout'];
        $runB1 = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 6,
            'languages' => [2],
            'mode' => 'missing',
            'records' => [
                ['table' => 'pages', 'uid' => 6],
                ['table' => 'tt_content', 'uid' => 600],
            ],
        ])));
        self::assertFalse($runB1['ok'], 'pages:6 child failure must not be masked by tt_content:600');
        self::assertTrue($runB1['partial']);
        $retryTokenB = Value::string($runB1['retryToken'] ?? null);
        self::assertNotSame('', $retryTokenB);
        $zhPageMediaUid = $this->availabilityService->findLiveTranslationUid('sys_file_reference', 610, 2);
        self::assertGreaterThan(0, $zhPageMediaUid);
        self::assertNotSame('[L2] Page 6 Media Alt', $this->liveRow('sys_file_reference', $zhPageMediaUid)['alternative']);

        // Retry Scenario B in `missing` mode: pages:6 resumes and finishes translating its ZH media child!
        $this->gateway->throwForTextContaining = [];
        $runB2 = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 6,
            'languages' => [2],
            'mode' => 'missing',
            'token' => $retryTokenB,
        ])));
        self::assertTrue($runB2['ok']);
        self::assertSame('[L2] Page 6 Media Alt', $this->liveRow('sys_file_reference', $zhPageMediaUid)['alternative'], 'pages:6 incomplete marker must survive tt_content processing and resume on missing-mode retry');
    }

    #[Test]
    public function flexFormTranslationKeysFieldsByStructuralPathPreventingCrossSheetAndSectionCollisions(): void
    {
        // Loop 5 P2 #5: Two sheets AND two section container types share identical leaf names (`settings.shared`,
        // `settings.link`, `mode`), where one path is `input` (translatable) and the colliding path is `select`/`inputLink`!
        $dsXml = <<<'XML'
<T3DataStructure>
    <sheets>
        <sDEF>
            <ROOT>
                <sheetTitle>General</sheetTitle>
                <type>array</type>
                <el>
                    <settings.shared>
                        <config>
                            <type>input</type>
                        </config>
                    </settings.shared>
                    <settings.link>
                        <config>
                            <type>input</type>
                        </config>
                    </settings.link>
                    <settings.items>
                        <type>array</type>
                        <section>1</section>
                        <el>
                            <card>
                                <type>array</type>
                                <el>
                                    <mode>
                                        <config>
                                            <type>select</type>
                                            <renderType>selectSingle</renderType>
                                            <items>
                                                <numIndex index="0"><label>Compact</label><value>compact</value></numIndex>
                                                <numIndex index="1"><label>Wide</label><value>wide</value></numIndex>
                                            </items>
                                        </config>
                                    </mode>
                                </el>
                            </card>
                            <banner>
                                <type>array</type>
                                <el>
                                    <mode>
                                        <config>
                                            <type>input</type>
                                        </config>
                                    </mode>
                                </el>
                            </banner>
                        </el>
                    </settings.items>
                </el>
            </ROOT>
        </sDEF>
        <sAdvanced>
            <ROOT>
                <sheetTitle>Advanced</sheetTitle>
                <type>array</type>
                <el>
                    <settings.shared>
                        <config>
                            <type>select</type>
                            <renderType>selectSingle</renderType>
                            <items>
                                <numIndex index="0"><label>Light</label><value>light-mode</value></numIndex>
                                <numIndex index="1"><label>Dark</label><value>dark-mode</value></numIndex>
                            </items>
                        </config>
                    </settings.shared>
                    <settings.link>
                        <config>
                            <type>input</type>
                            <renderType>inputLink</renderType>
                        </config>
                    </settings.link>
                </el>
            </ROOT>
        </sAdvanced>
    </sheets>
</T3DataStructure>
XML;
        $previousDs = $GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds'] ?? null;
        $GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds'] = $dsXml;

        try {
            /** @var \TYPO3\CMS\Core\Configuration\FlexForm\FlexFormTools $flexTools */
            $flexTools = $this->get(\TYPO3\CMS\Core\Configuration\FlexForm\FlexFormTools::class);
            $sourceFlex = $flexTools->flexArray2Xml([
                'data' => [
                    'sDEF' => [
                        'lDEF' => [
                            'settings.shared' => ['vDEF' => 'General Shared Text'],
                            'settings.link' => ['vDEF' => 'Link Label'],
                            'settings.items' => [
                                'el' => [
                                    // Numeric section keys serialize as <section index="1"><itemType index="...">
                                    '1' => [
                                        'card' => [
                                            'el' => [
                                                'mode' => ['vDEF' => 'compact'],
                                            ],
                                            '_TOGGLE' => '0',
                                        ],
                                    ],
                                    '2' => [
                                        'banner' => [
                                            'el' => [
                                                'mode' => ['vDEF' => 'Numeric Banner Copy'],
                                            ],
                                            '_TOGGLE' => '0',
                                        ],
                                    ],
                                    // Non-numeric key serializes as <field index="item3"><value index="banner">
                                    'item3' => [
                                        'banner' => [
                                            'el' => [
                                                'mode' => ['vDEF' => 'Banner Mode Copy'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'sAdvanced' => [
                        'lDEF' => [
                            'settings.shared' => ['vDEF' => 'dark-mode'],
                            'settings.link' => ['vDEF' => 't3://page?uid=42'],
                        ],
                    ],
                ],
            ]);
            self::assertStringContainsString('<section index="1">', $sourceFlex);
            self::assertStringContainsString('<itemType index="banner">', $sourceFlex);

            $conn = $this->get(ConnectionPool::class)->getConnectionForTable('tt_content');
            $conn->update('tt_content', ['pi_flexform' => $sourceFlex], ['uid' => 110]);
            $conn->update('tt_content', ['pi_flexform' => $sourceFlex], ['uid' => 111]);
            $this->gateway->textfields['tt_content'] = ['header', 'subheader', 'bodytext', 'pi_flexform'];

            $result = self::json($this->controller->translateAction($this->postRequest([
                'pageUid' => 2,
                'languages' => [1],
                'mode' => 'all',
                'records' => [['table' => 'tt_content', 'uid' => 110]],
            ])));

            self::assertTrue($result['ok']);
            $updatedXml = Value::string($this->liveRow('tt_content', 111)['pi_flexform'] ?? null);
            $parsed = GeneralUtility::xml2array($updatedXml);
            self::assertIsArray($parsed);

            $sDef = Value::stringKeyArray(Value::stringKeyArray(Value::stringKeyArray($parsed['data'] ?? null)['sDEF'] ?? null)['lDEF'] ?? null);
            $sAdv = Value::stringKeyArray(Value::stringKeyArray(Value::stringKeyArray($parsed['data'] ?? null)['sAdvanced'] ?? null)['lDEF'] ?? null);
            $itemsEl = Value::stringKeyArray($sDef['settings.items'] ?? null)['el'] ?? null;
            self::assertIsArray($itemsEl);
            $cardEl = Value::stringKeyArray(Value::stringKeyArray(Value::stringKeyArray($itemsEl[1] ?? null)['card'] ?? null)['el'] ?? null);
            $numericBannerEl = Value::stringKeyArray(Value::stringKeyArray(Value::stringKeyArray($itemsEl[2] ?? null)['banner'] ?? null)['el'] ?? null);
            $bannerEl = Value::stringKeyArray(Value::stringKeyArray(Value::stringKeyArray($itemsEl['item3'] ?? null)['banner'] ?? null)['el'] ?? null);

            // Text paths translated (including Core-serialized numeric <section><itemType> AND alphanumeric <field><value>):
            self::assertSame('[L1] General Shared Text', Value::string(Value::stringKeyArray($sDef['settings.shared'] ?? null)['vDEF'] ?? null));
            self::assertSame('[L1] Link Label', Value::string(Value::stringKeyArray($sDef['settings.link'] ?? null)['vDEF'] ?? null));
            self::assertSame('[L1] Numeric Banner Copy', Value::string(Value::stringKeyArray($numericBannerEl['mode'] ?? null)['vDEF'] ?? null));
            self::assertSame('[L1] Banner Mode Copy', Value::string(Value::stringKeyArray($bannerEl['mode'] ?? null)['vDEF'] ?? null));
            // Colliding select/link paths MUST NOT be translated:
            self::assertSame('dark-mode', Value::string(Value::stringKeyArray($sAdv['settings.shared'] ?? null)['vDEF'] ?? null), 'select sharing leaf name across sheets must NOT be translated');
            self::assertSame('t3://page?uid=42', Value::string(Value::stringKeyArray($sAdv['settings.link'] ?? null)['vDEF'] ?? null), 'inputLink sharing leaf name across sheets must NOT be translated');
            self::assertSame('compact', Value::string(Value::stringKeyArray($cardEl['mode'] ?? null)['vDEF'] ?? null), 'select sharing leaf name across numeric section container types must NOT be translated');
        } finally {
            if ($previousDs === null) {
                unset($GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds']);
            } else {
                $GLOBALS['TCA']['tt_content']['columns']['pi_flexform']['config']['ds'] = $previousDs;
            }
        }
    }

    #[Test]
    public function ensureParentPageTranslatedSkipsExcludedSourcePage(): void
    {
        $this->ensureAutotranslateExcludeColumn('pages');
        $pagesConn = $this->get(ConnectionPool::class)->getConnectionForTable('pages');
        $pagesConn->insert('pages', [
            'uid' => 7,
            'pid' => 1,
            'title' => 'Excluded Parent Page',
            'slug' => '/excluded-parent',
            'sys_language_uid' => 0,
            'l10n_parent' => 0,
            't3ver_wsid' => 0,
            'deleted' => 0,
            'hidden' => 0,
            'autotranslate_exclude' => 1,
        ]);
        $contentConn = $this->get(ConnectionPool::class)->getConnectionForTable('tt_content');
        $contentConn->insert('tt_content', [
            'uid' => 700,
            'pid' => 7,
            'CType' => 'text',
            'header' => 'Content On Excluded Page',
            'bodytext' => 'Body On Excluded Page',
            'sys_language_uid' => 0,
            'l18n_parent' => 0,
            't3ver_wsid' => 0,
            'deleted' => 0,
            'hidden' => 0,
        ]);

        $res = self::json($this->controller->translateAction($this->postRequest([
            'pageUid' => 7,
            'languages' => [1],
            'mode' => 'missing',
            'records' => [['table' => 'tt_content', 'uid' => 700]],
        ])));

        self::assertTrue($res['ok']);
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('pages', 7, 1), 'Excluded source page must NEVER be localized automatically');
        self::assertSame(0, $this->availabilityService->findLiveTranslationUid('tt_content', 700, 1));
        $skippedList = $res['skipped'] ?? [];
        self::assertIsArray($skippedList);
        $langRes = Value::stringKeyArray($skippedList[0] ?? null);
        $rawReasons = $langRes['reasons'] ?? [];
        $reasons = is_array($rawReasons) ? array_map(static fn(mixed $r): string => Value::string($r), $rawReasons) : [];
        self::assertNotSame([], array_filter($reasons, static fn(string $r): bool => str_contains($r, 'excluded from automatic translation')));
    }

    #[Test]
    public function partialDataHandlerLocalizationFailurePersistsIncompleteMarkersForParentAndChild(): void
    {
        $contentConn = $this->get(ConnectionPool::class)->getConnectionForTable('tt_content');
        $refConn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference');
        $contentConn->insert('tt_content', [
            'uid' => 710,
            'pid' => 2,
            'CType' => 'text',
            'header' => 'Partial Parent Failure',
            'bodytext' => 'Body To Complete On Retry',
            'sys_language_uid' => 0,
            'l18n_parent' => 0,
            't3ver_wsid' => 0,
            'deleted' => 0,
            'hidden' => 0,
        ]);

        // Hook simulates DataHandler failing AFTER partially creating the localized record.
        $hookClass = new class {
            public static bool $failNextLocalize = false;
            public static bool $failNextInlineSync = false;

            /** @param mixed $id @param mixed $value */
            public function processCmdmap_postProcess(string $command, string $table, mixed $id, mixed $value, \TYPO3\CMS\Core\DataHandling\DataHandler $dataHandler): void
            {
                if (self::$failNextLocalize && $command === 'localize' && $table === 'tt_content' && (int)$id === 710) {
                    self::$failNextLocalize = false;
                    $dataHandler->log($table, (int)$id, 0, null, 1, 'Simulated post-localize DataHandler error');
                }
                if (self::$failNextInlineSync && $command === 'inlineLocalizeSynchronize' && $table === 'tt_content') {
                    self::$failNextInlineSync = false;
                    $dataHandler->log($table, (int)$id, 0, null, 1, 'Simulated post-inline-sync DataHandler error');
                }
            }
        };
        $hookKey = 'wew_partial_dh_failure_test';
        $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass'][$hookKey] = $hookClass::class;

        try {
            // Scenario A: Parent localization creates the DE target row, then DataHandler reports an error.
            $hookClass::$failNextLocalize = true;
            $runA1 = self::json($this->controller->translateAction($this->postRequest([
                'pageUid' => 2,
                'languages' => [1],
                'mode' => 'missing',
                'records' => [['table' => 'tt_content', 'uid' => 710]],
            ])));
            self::assertFalse($runA1['ok']);
            $retryTokenA = Value::string($runA1['retryToken'] ?? null);
            self::assertNotSame('', $retryTokenA);
            $deParentUid = $this->availabilityService->findLiveTranslationUid('tt_content', 710, 1);
            self::assertGreaterThan(0, $deParentUid, 'Target parent row was created before DataHandler error');
            self::assertNotSame('[L1] Partial Parent Failure', $this->liveRow('tt_content', $deParentUid)['header']);

            // Retry in missing mode MUST resume because incomplete marker was persisted before error exit.
            $runA2 = self::json($this->controller->translateAction($this->postRequest([
                'pageUid' => 2,
                'languages' => [1],
                'mode' => 'missing',
                'token' => $retryTokenA,
            ])));
            self::assertTrue($runA2['ok']);
            self::assertSame('[L1] Partial Parent Failure', $this->liveRow('tt_content', $deParentUid)['header']);
            self::assertSame('[L1] Body To Complete On Retry', $this->liveRow('tt_content', $deParentUid)['bodytext']);

            // Scenario B: Child inlineLocalizeSynchronize creates the DE child row, then DataHandler reports an error.
            $refConn->insert('sys_file_reference', [
                'uid' => 720,
                'pid' => 2,
                'uid_local' => 1,
                'uid_foreign' => 710,
                'tablenames' => 'tt_content',
                'fieldname' => 'assets',
                'sorting_foreign' => 1,
                'sys_language_uid' => 0,
                'l10n_parent' => 0,
                't3ver_wsid' => 0,
                'deleted' => 0,
                'hidden' => 0,
                'alternative' => 'Partial Sync Child Alt',
                'title' => 'Partial Sync Child Title',
            ]);
            $this->editInWorkspace(['tt_content' => [710 => ['assets' => '720']]]);
            $publishB = self::json($this->controller->publishAction($this->postRequest([
                'selections' => [['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 710)]],
                'pageUid' => 2,
            ])));
            $tokenB = Value::string(Value::stringKeyArray($publishB['publishedTranslatable'] ?? null)['token'] ?? null);
            self::assertNotSame('', $tokenB);

            $hookClass::$failNextInlineSync = true;
            $runB1 = self::json($this->controller->translateAction($this->postRequest([
                'pageUid' => 2,
                'languages' => [1],
                'mode' => 'changed',
                'token' => $tokenB,
            ])));
            self::assertFalse($runB1['ok']);
            $deChildUid = $this->availabilityService->findLiveTranslationUid('sys_file_reference', 720, 1);
            self::assertGreaterThan(0, $deChildUid, 'Child translation row was created before DataHandler error');
            self::assertNotSame('[L1] Partial Sync Child Alt', $this->liveRow('sys_file_reference', $deChildUid)['alternative']);

            // Retry in changed mode MUST translate the persisted incomplete child completely.
            $runB2 = self::json($this->controller->translateAction($this->postRequest([
                'pageUid' => 2,
                'languages' => [1],
                'mode' => 'changed',
                'token' => $tokenB,
            ])));
            self::assertTrue($runB2['ok']);
            self::assertSame('[L1] Partial Sync Child Alt', $this->liveRow('sys_file_reference', $deChildUid)['alternative']);
            self::assertSame('[L1] Partial Sync Child Title', $this->liveRow('sys_file_reference', $deChildUid)['title']);
        } finally {
            unset($GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass'][$hookKey]);
        }
    }

    private function ensureAutotranslateExcludeColumn(string $table): void
    {
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable($table);
        $columns = array_change_key_case($conn->createSchemaManager()->listTableColumns($table), CASE_LOWER);
        if (!isset($columns['autotranslate_exclude'])) {
            $conn->executeStatement(sprintf(
                'ALTER TABLE %s ADD COLUMN autotranslate_exclude INTEGER NOT NULL DEFAULT 0',
                $conn->quoteIdentifier($table),
            ));
        }
    }
}
