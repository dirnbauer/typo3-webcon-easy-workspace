<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\FlexForm\FlexFormTools;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\ReferenceIndex;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\WebconEasyWorkspace\Controller\Backend\EasyWorkspaceAjaxController;
use Webconsulting\WebconEasyWorkspace\Utility\Value;

/**
 * Real-vendor integration test exercising `AutotranslateGateway` against the
 * actual `thieleundklose/autotranslate` (^3.8) `TranslationProviderFactory`
 * and `TranslationHelper` with a stubbed `TranslationProviderInterface`
 * (zero live DeepL HTTP calls).
 *
 * Deliberately keeps `fieldsToCopy = 'pi_flexform,hidden'` ENABLED in
 * EXT:autotranslate extension configuration to prove Easy Workspace's single
 * Core `DataHandler` choke point NEVER lets vendor `fieldsToCopy` or
 * `synchronizeLocalizedRelations` clobber localized `pi_flexform`, `hidden`,
 * categories/relations or untouched sibling captions, and NEVER touches
 * unpublished default-language workspace children (`t3ver_wsid > 0`).
 *
 * Skips cleanly when `thieleundklose/autotranslate` is not installed in the
 * extension's isolated dev vendor directory; runs in full whenever the optional
 * package is installed (e.g. from the lab root installation).
 */
final class AutotranslateVendorIntegrationTest extends FunctionalTestCase
{
    use TranslationCompanionScenario;

    private const string PROVIDER_INTERFACE = 'ThieleUndKlose\\Autotranslate\\Translation\\TranslationProviderInterface';
    private const string TRANSLATED_TEXT_CLASS = 'ThieleUndKlose\\Autotranslate\\Translation\\TranslatedText';
    private const string FACTORY_CLASS = 'ThieleUndKlose\\Autotranslate\\Translation\\TranslationProviderFactory';
    private const string STUB_PROVIDER_SERVICE_ID = 'test.webcon_easy_workspace.stub_translation_provider';

    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'webconsulting/webcon-easy-workspace',
        __DIR__ . '/../Fixtures/Extensions/inline_stub',
    ];

    /** @var list<array{texts: list<string>, target: string}> */
    private array $providerCalls = [];

    private bool $vendorBooted = false;

    #[\Override]
    protected function setUp(): void
    {
        if (!class_exists(self::FACTORY_CLASS) || !interface_exists(self::PROVIDER_INTERFACE)) {
            self::markTestSkipped('Optional package thieleundklose/autotranslate is not installed.');
        }

        $this->testExtensionsToLoad[] = 'thieleundklose/autotranslate';
        // Keep fieldsToCopy ENABLED with pi_flexform & hidden (the vendor default hazard)!
        $this->configurationToUseInTestInstance['EXTENSIONS']['autotranslate'] = [
            'translationProviderClass' => self::STUB_PROVIDER_SERVICE_ID,
            'additionalReferenceTables' => 'sys_file_reference',
            'fieldsToCopy' => 'pi_flexform,hidden',
            'enableFileMetadataTranslation' => 0,
        ];

        $this->vendorBooted = true;
        parent::setUp();
        $this->setUpCompanionScenario();
        $this->registerStubProvider();
        $this->writeVendorAutotranslateSite();
        $this->seedSecondFile();
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->vendorBooted) {
            parent::tearDown();
        }
    }

    private function registerStubProvider(): void
    {
        $interface = $this->resolveType(self::PROVIDER_INTERFACE);
        $translatedTextClass = $this->resolveType(self::TRANSLATED_TEXT_CLASS);
        self::assertNotNull($interface);
        self::assertNotNull($translatedTextClass);

        $stub = self::createStub($interface);
        $this->configureStubMethod($stub, 'translate', function (
            array $texts,
            ?string $sourceLanguage,
            string $targetLanguage,
            bool $html = false,
        ) use ($translatedTextClass): array {
            $stringTexts = array_values(array_map(static fn(mixed $t): string => Value::string($t), $texts));
            $this->providerCalls[] = ['texts' => $stringTexts, 'target' => $targetLanguage];

            return array_map(
                static fn(string $text): object => GeneralUtility::makeInstance($translatedTextClass, '[' . $targetLanguage . '] ' . $text),
                $stringTexts,
            );
        });
        $this->configureStubMethod($stub, 'getLanguages', static fn(): array => [['DE', 'German'], ['EN', 'English']]);
        $this->configureStubMethod($stub, 'getCacheIdentifier', static fn(): string => 'easy-workspace-test-stub-v1');

        $container = $this->getContainer();
        if (method_exists($container, 'set')) {
            $container->set(self::STUB_PROVIDER_SERVICE_ID, $stub);
        }
    }

    /**
     * @return class-string|null
     */
    private function resolveType(string $name): ?string
    {
        return (class_exists($name) || interface_exists($name)) ? $name : null;
    }

    private function configureStubMethod(object $stub, string $methodName, \Closure $callback): void
    {
        if (!is_callable([$stub, 'method'])) {
            return;
        }
        $invocation = $stub->method($methodName);
        if (is_object($invocation) && is_callable([$invocation, 'willReturnCallback'])) {
            $invocation->willReturnCallback($callback);
        }
    }

    private function writeVendorAutotranslateSite(): void
    {
        $path = Environment::getConfigPath() . '/sites/companions';
        GeneralUtility::mkdir_deep($path);
        file_put_contents($path . '/config.yaml', Yaml::dump([
            'rootPageId' => 1,
            'base' => 'https://companions.test/',
            'autotranslatePagesEnabled' => true,
            'autotranslatePagesLanguages' => '1',
            'autotranslatePagesTextfields' => 'title,subtitle,description',
            'autotranslatePagesUpdateSlug' => true,
            'autotranslateTtContentEnabled' => true,
            'autotranslateTtContentLanguages' => '1',
            'autotranslateTtContentTextfields' => 'header,subheader,bodytext,pi_flexform',
            'autotranslateTtContentFileReferences' => 'image',
            'autotranslateSysFileReferenceTextfields' => 'alternative,title,description',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'flag' => 'us', 'deeplSourceLang' => 'EN'],
                ['languageId' => 1, 'title' => 'German', 'locale' => 'de_AT.UTF-8', 'base' => '/de/', 'flag' => 'de', 'deeplTargetLang' => 'DE'],
            ],
        ]));
        $this->get(CacheManager::class)->getCache('core')->remove('sites-configuration');
    }

    private function seedSecondFile(): void
    {
        file_put_contents(Environment::getPublicPath() . '/fileadmin/second.jpg', 'jpeg2');
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('sys_file')->insert('sys_file', [
            'uid' => 2, 'pid' => 0, 'storage' => 1, 'identifier' => '/second.jpg',
            'name' => 'second.jpg', 'type' => 2, 'mime_type' => 'image/jpeg', 'size' => 100, 'missing' => 0,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postRequest(array $body): ServerRequest
    {
        $user = $GLOBALS['BE_USER'];
        self::assertInstanceOf(BackendUserAuthentication::class, $user);
        $stream = new Stream('php://temp', 'rw');
        $stream->write((string)json_encode($body, JSON_THROW_ON_ERROR));
        $stream->rewind();

        return new ServerRequest('https://typo3-testing.local/typo3/ajax/webcon-easy-workspace', 'POST')
            ->withAttribute('backend.user', $user)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($stream);
    }

    #[Test]
    public function realVendorProviderPreservesHiddenFlexFormCategoriesCaptionsAndIgnoresWorkspaceChildren(): void
    {
        $pool = $this->get(ConnectionPool::class);
        $flexTools = $this->get(FlexFormTools::class);
        $defaultFlex = $flexTools->flexArray2Xml(['data' => ['sDEF' => ['lDEF' => ['xmlTitle' => ['vDEF' => 'English Flex Title']]]]]);
        $manualDeFlex = $flexTools->flexArray2Xml(['data' => ['sDEF' => ['lDEF' => ['xmlTitle' => ['vDEF' => 'Manueller DE Flex Titel']]]]]);

        // Seed localized category relation on DE (101) distinct from EN (100).
        $pool->getConnectionForTable('sys_category')->insert('sys_category', [
            'uid' => 70, 'pid' => 1, 'title' => 'EN Category', 'sys_language_uid' => 0, 'l10n_parent' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('sys_category')->insert('sys_category', [
            'uid' => 71, 'pid' => 1, 'title' => 'DE Custom Category', 'sys_language_uid' => 1, 'l10n_parent' => 0, 'deleted' => 0,
        ]);
        $pool->getConnectionForTable('sys_category_record_mm')->insert('sys_category_record_mm', [
            'uid_local' => 70, 'uid_foreign' => 100, 'tablenames' => 'tt_content', 'fieldname' => 'categories', 'sorting' => 1, 'sorting_foreign' => 1,
        ]);
        $pool->getConnectionForTable('sys_category_record_mm')->insert('sys_category_record_mm', [
            'uid_local' => 71, 'uid_foreign' => 101, 'tablenames' => 'tt_content', 'fieldname' => 'categories', 'sorting' => 1, 'sorting_foreign' => 1,
        ]);

        // DE (101) has hidden=1, manual pi_flexform, manual bodytext, and custom category 71.
        $pool->getConnectionForTable('tt_content')->update('tt_content', [
            'bodytext' => 'Default body',
            'pi_flexform' => $defaultFlex,
            'hidden' => 0,
            'categories' => 1,
            'image' => 2,
        ], ['uid' => 100]);
        $pool->getConnectionForTable('tt_content')->update('tt_content', [
            'bodytext' => 'Manueller DE Text',
            'pi_flexform' => $manualDeFlex,
            'hidden' => 1,
            'categories' => 1,
            'image' => 2,
        ], ['uid' => 101]);

        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', [
            'alternative' => 'First EN alt', 'title' => 'First EN title', 'sorting_foreign' => 1,
        ], ['uid' => 200]);
        $pool->getConnectionForTable('sys_file_reference')->update('sys_file_reference', [
            'alternative' => 'Manueller DE Alt 1', 'title' => 'Manueller DE Titel 1', 'sorting_foreign' => 1,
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
        $refIndex = $this->get(ReferenceIndex::class);
        $refIndex->updateRefIndexTable('tt_content', 100);
        $refIndex->updateRefIndexTable('tt_content', 101);
        $refIndex->updateRefIndexTable('sys_file_reference', 250);
        $refIndex->updateRefIndexTable('sys_file_reference', 251);

        $controller = $this->get(EasyWorkspaceAjaxController::class);

        // 1. Edit ONLY header on tt_content:100 and ONLY alternative on sys_file_reference:200.
        $this->editInWorkspace([
            'tt_content' => [100 => ['header' => 'Updated Vendor Header', 'image' => '200,250']],
            'sys_file_reference' => [200 => ['alternative' => 'Updated Vendor Alt 1']],
        ]);

        $publishResp = $controller->publishAction($this->postRequest([
            'selections' => [
                ['table' => 'tt_content', 'workspaceUid' => $this->versionOf('tt_content', 100)],
                ['table' => 'sys_file_reference', 'workspaceUid' => $this->versionOf('sys_file_reference', 200)],
            ],
            'pageUid' => 2,
        ]));
        self::assertSame(200, $publishResp->getStatusCode(), (string)$publishResp->getBody());
        $publishPayload = Value::stringKeyArray(json_decode((string)$publishResp->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertTrue($publishPayload['success'] ?? false, (string)$publishResp->getBody());
        self::assertSame([], $this->workspaceRows());
        $token = Value::string(Value::stringKeyArray($publishPayload['publishedTranslatable'] ?? null)['token'] ?? null);
        self::assertNotSame('', $token);

        // Attach an UNPUBLISHED default-language workspace child (t3ver_wsid=1) to tt_content:100 after publish.
        $pool->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'uid' => 280, 'pid' => 2, 'uid_local' => 2, 'uid_foreign' => 100, 'tablenames' => 'tt_content',
            'fieldname' => 'image', 'sorting_foreign' => 3, 'sys_language_uid' => 0, 'l10n_parent' => 0,
            'alternative' => 'Unpublished WS Draft Child', 't3ver_oid' => 0, 't3ver_wsid' => 1, 't3ver_state' => 1, 'deleted' => 0,
        ]);

        $translateResp = $controller->translateAction($this->postRequest([
            'pageUid' => 2,
            'languages' => [1],
            'mode' => 'changed',
            'token' => $token,
        ]));
        self::assertSame(200, $translateResp->getStatusCode(), (string)$translateResp->getBody());
        $translatePayload = Value::stringKeyArray(json_decode((string)$translateResp->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertTrue($translatePayload['ok'], (string)$translateResp->getBody());
        self::assertNotEmpty($translatePayload['translated'], (string)$translateResp->getBody());

        // Changed fields WERE translated via real TranslationProviderFactory:
        $de101 = $this->liveRow('tt_content', 101);
        self::assertSame('[DE] Updated Vendor Header', $de101['header']);
        self::assertSame('[DE] Updated Vendor Alt 1', $this->liveRow('sys_file_reference', 201)['alternative']);

        // fieldsToCopy ('pi_flexform,hidden'), untouched bodytext, custom category, and untouched sibling captions MUST stay intact!
        self::assertSame(1, Value::int($de101['hidden']), 'localized hidden=1 must NOT be overwritten by fieldsToCopy');
        self::assertSame($manualDeFlex, $de101['pi_flexform'], 'localized pi_flexform must NOT be overwritten by fieldsToCopy');
        self::assertSame('Manueller DE Text', $de101['bodytext']);
        $deCategories = $pool->getConnectionForTable('sys_category_record_mm')
            ->select(['uid_local'], 'sys_category_record_mm', ['uid_foreign' => 101, 'tablenames' => 'tt_content', 'fieldname' => 'categories'])
            ->fetchFirstColumn();
        self::assertSame([71], array_map(Value::int(...), $deCategories), 'localized categories relation must NOT be clobbered');
        self::assertSame('Manueller DE Titel 1', $this->liveRow('sys_file_reference', 201)['title']);
        self::assertSame('Manueller DE Alt 2', $this->liveRow('sys_file_reference', 251)['alternative']);
        self::assertSame('Manueller DE Titel 2', $this->liveRow('sys_file_reference', 251)['title']);

        // Unpublished workspace child 280 MUST be ignored (never localized or translated)!
        $translatedOf280 = $pool->getConnectionForTable('sys_file_reference')
            ->select(['uid'], 'sys_file_reference', ['l10n_parent' => 280])
            ->fetchOne();
        self::assertFalse($translatedOf280, 'unpublished workspace child 280 must never be localized');
        foreach ($this->providerCalls as $call) {
            self::assertNotContains('Unpublished WS Draft Child', $call['texts']);
        }
    }
}
