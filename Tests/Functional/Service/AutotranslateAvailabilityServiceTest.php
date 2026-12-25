<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\WebconEasyWorkspace\Configuration\ConfigurationProvider;
use Webconsulting\WebconEasyWorkspace\Enum\ToolbarContext;
use Webconsulting\WebconEasyWorkspace\Security\BackendAccessGuard;
use Webconsulting\WebconEasyWorkspace\Service\Autotranslate\AutotranslateAvailabilityService;
use Webconsulting\WebconEasyWorkspace\Service\PendingItems\CoreWorkspaceChanges;
use Webconsulting\WebconEasyWorkspace\Service\RecordSchemaInspector;
use Webconsulting\WebconEasyWorkspace\Tests\Functional\Fixtures\FakeAutotranslateGateway;
use Webconsulting\WebconEasyWorkspace\Utility\WorkspaceTablePolicy;

final class AutotranslateAvailabilityServiceTest extends FunctionalTestCase
{
    use TranslationCompanionScenario;

    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'webconsulting/webcon-easy-workspace',
        __DIR__ . '/../Fixtures/Extensions/inline_stub',
    ];

    private FakeAutotranslateGateway $gateway;
    private AutotranslateAvailabilityService $subject;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompanionScenario();
        $this->writeAutotranslateSite('secret-deepl-key');
        $this->gateway = new FakeAutotranslateGateway();
        $this->subject = new AutotranslateAvailabilityService(
            $this->gateway,
            $this->get(SiteFinder::class),
            $this->get(ConnectionPool::class),
            $this->get(TcaSchemaFactory::class),
            $this->get(BackendAccessGuard::class),
            $this->get(WorkspaceTablePolicy::class),
            $this->get(RecordSchemaInspector::class),
        );
    }

    private function writeAutotranslateSite(string $deeplAuthKey, bool $includeTargetLangs = true): void
    {
        $path = Environment::getConfigPath() . '/sites/companions';
        GeneralUtility::mkdir_deep($path);
        $languages = [
            ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/', 'flag' => 'us'],
            ['languageId' => 1, 'title' => 'German', 'locale' => 'de_AT.UTF-8', 'base' => '/de/', 'flag' => 'de', ...($includeTargetLangs ? ['deeplTargetLang' => 'DE'] : [])],
            ['languageId' => 2, 'title' => 'Chinese', 'locale' => 'zh_CN.UTF-8', 'base' => '/zh/', 'flag' => 'cn', ...($includeTargetLangs ? ['deeplTargetLang' => 'ZH-HANS'] : [])],
            ['languageId' => 3, 'title' => 'Hungarian', 'locale' => 'hu_HU.UTF-8', 'base' => '/hu/', 'flag' => 'hu', ...($includeTargetLangs ? ['deeplTargetLang' => 'HU'] : [])],
            // Disabled language must never appear even with deeplTargetLang.
            ['languageId' => 4, 'title' => 'French', 'locale' => 'fr_FR.UTF-8', 'base' => '/fr/', 'flag' => 'fr', 'enabled' => false, 'deeplTargetLang' => 'FR'],
        ];
        file_put_contents($path . '/config.yaml', Yaml::dump([
            'rootPageId' => 1,
            'base' => 'https://companions.test/',
            'deeplAuthKey' => $deeplAuthKey,
            'languages' => $languages,
        ]));
        $this->get(CacheManager::class)->getCache('core')->remove('sites-configuration');
    }

    /**
     * @param array<string, mixed>|null $configOverride
     * @return array<string, mixed>|null
     */
    private function availability(int $pageUid = 2, ?array $configOverride = null): ?array
    {
        $entries = $this->get(CoreWorkspaceChanges::class)->entries(1, $pageUid);
        $config = $configOverride ?? $this->get(ConfigurationProvider::class)->get();

        return $this->subject->forContext(ToolbarContext::Page, $pageUid, 0, 1, $entries, $config);
    }

    #[Test]
    public function returnsNullWhenExtensionDisabledUnconfiguredOrLackingPermissions(): void
    {
        // 1. Extension not available
        $this->gateway->available = false;
        self::assertNull($this->availability());
        $this->gateway->available = true;

        // 2. Disabled via TSconfig
        $config = $this->get(ConfigurationProvider::class)->get();
        $config['enableAutotranslate'] = false;
        self::assertNull($this->availability(2, $config));

        // 3. Site has no API key (and another site having a key must NOT leak!)
        $this->writeAutotranslateSite('');
        $otherSitePath = Environment::getConfigPath() . '/sites/other-site';
        GeneralUtility::mkdir_deep($otherSitePath);
        file_put_contents($otherSitePath . '/config.yaml', Yaml::dump([
            'rootPageId' => 999,
            'base' => 'https://other.test/',
            'deeplAuthKey' => 'other-site-secret-key',
            'languages' => [['languageId' => 0, 'title' => 'EN', 'locale' => 'en_US.UTF-8', 'base' => '/']],
        ]));
        $this->get(CacheManager::class)->getCache('core')->remove('sites-configuration');
        self::assertNull($this->availability());

        // 4. Site has key, but languages have no deeplTargetLang
        $this->writeAutotranslateSite('secret-key', includeTargetLangs: false);
        self::assertNull($this->availability());
        $this->writeAutotranslateSite('secret-key', includeTargetLangs: true);

        // 5. Non-admin user without Live workspace edit permission
        $user = $this->setUpBackendUser(5);
        $user->setWorkspace(1);
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect(1));
        self::assertNull($this->availability());
    }

    #[Test]
    public function filtersTargetLanguagesByEnabledFlagAndUserLanguageAccess(): void
    {
        $pool = $this->get(ConnectionPool::class);
        // Create a non-admin user with Live edit access, page access, and ONLY language 1 (DE) allowed.
        $pool->getConnectionForTable('be_groups')->insert('be_groups', [
            'uid' => 10,
            'pid' => 0,
            'title' => 'DE Editors',
            'tables_select' => 'pages,tt_content,sys_file_reference',
            'tables_modify' => 'pages,tt_content,sys_file_reference',
            'allowed_languages' => '0,1',
            'db_mountpoints' => '1',
            'workspace_perms' => 1, // bit 0 = Live workspace edit access
            'non_exclude_fields' => '',
            'pagetypes_select' => '1',
        ]);
        $pool->getConnectionForTable('be_users')->insert('be_users', [
            'uid' => 10,
            'pid' => 0,
            'username' => 'de-editor',
            'password' => '',
            'admin' => 0,
            'usergroup' => '10',
            'workspace_perms' => 1,
        ]);
        $pool->getConnectionForTable('pages')->update('pages', ['perms_everybody' => 31], ['uid' => 1]);
        $pool->getConnectionForTable('pages')->update('pages', ['perms_everybody' => 31], ['uid' => 2]);
        $pool->getConnectionForTable('sys_workspace')->update('sys_workspace', ['members' => 'be_users_5,be_users_10'], ['uid' => 1]);

        $user = $this->setUpBackendUser(10);
        $user->setWorkspace(1);
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect(1));

        $result = $this->availability();
        self::assertIsArray($result);
        self::assertSame([1], array_column($result['languages'], 'uid'));
        self::assertSame(['DE'], array_column($result['languages'], 'code'));
    }

    #[Test]
    public function evaluatesRecordEligibilityAndPerLanguageStatus(): void
    {
        // 1. Text edit on tt_content:100 -> eligible ('header')
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);
        // 2. Template/exclude-only edit on pages:2 -> NOT eligible
        $this->editInWorkspace(['pages' => [2 => ['backend_layout' => 'pagets__campaign']]]);
        // 3. Visibility-only edit on tt_content:110 -> NOT eligible
        $this->editInWorkspace(['tt_content' => [110 => ['hidden' => 1]]]);
        // 4. Deletion of tt_content:120 -> NOT eligible
        $this->editInWorkspace([], ['tt_content' => [120 => ['delete' => 1]]]);
        // 5. New default-language element -> eligible (isNew: true, changedFields: [])
        $this->editInWorkspace(['tt_content' => ['NEW1' => ['pid' => 2, 'CType' => 'text', 'header' => 'Brand new', 'colPos' => 0]]]);
        // 6. Edit on sys_file_reference:200 alternative -> marks tt_content:100 'image' changed
        $this->editInWorkspace(['sys_file_reference' => [200 => ['alternative' => 'Updated alt text']]]);

        $result = $this->availability();
        self::assertIsArray($result);
        self::assertTrue($result['available']);
        self::assertFalse($result['defaultChecked']);
        self::assertSame([1, 2, 3], array_column($result['languages'], 'uid'));

        $heroKey = 'tt_content:' . $this->versionOf('tt_content', 100);
        $pageKey = 'pages:' . $this->versionOf('pages', 2);
        $hiddenKey = 'tt_content:' . $this->versionOf('tt_content', 110);
        $deletedKey = 'tt_content:' . $this->versionOf('tt_content', 120);

        self::assertArrayHasKey($heroKey, $result['items']);
        self::assertArrayNotHasKey($pageKey, $result['items'], 'template/exclude-only edit must not be translatable');
        self::assertArrayNotHasKey($hiddenKey, $result['items'], 'visibility-only edit must not be translatable');
        self::assertArrayNotHasKey($deletedKey, $result['items'], 'deleted record must not be translatable');

        $heroMeta = $result['items'][$heroKey];
        self::assertFalse($heroMeta['isNew']);
        self::assertContains('header', $heroMeta['changedFields']);
        self::assertContains('image', $heroMeta['changedFields']);
        // Companions in the current workspace publish atomically with hero -> NOT blocking drafts!
        foreach ([1, 2, 3] as $langId) {
            self::assertSame('update', $heroMeta['languages'][$langId]['status']);
            self::assertFalse($heroMeta['languages'][$langId]['hasDraft'], 'current-workspace companion is not a blocking draft');
        }

        // The new element has status 'create' for all target languages.
        $items = is_array($result['items'] ?? null) ? $result['items'] : [];
        $newItems = array_values(array_filter($items, static fn(array $item): bool => $item['isNew'] === true));
        self::assertCount(1, $newItems);
        self::assertSame([], $newItems[0]['changedFields']);
        foreach ([1, 2, 3] as $langId) {
            self::assertSame('create', $newItems[0]['languages'][$langId]['status']);
        }
    }

    #[Test]
    public function flagsIndependentTranslatorDraftsForeignWorkspaceDraftsAndFreeMode(): void
    {
        // Edit hero in default language, AND create an independent translator edit in DE (101)
        // plus a foreign workspace draft in ZH (102, t3ver_wsid = 2).
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)']]]);
        $this->editInWorkspace(['tt_content' => [101 => ['header' => 'Held (eigener Entwurf)']]]);

        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'pid' => 2,
            'CType' => 'text',
            'header' => '英雄 (WS 2)',
            'sys_language_uid' => 2,
            'l18n_parent' => 100,
            't3ver_oid' => 102,
            't3ver_wsid' => 2,
            't3ver_state' => 0,
            'deleted' => 0,
        ]);

        // Also add a live free-mode element in language 3 (HU) on page 6 and edit a new default element on page 6.
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 400,
            'pid' => 6,
            'CType' => 'text',
            'header' => 'Hungarian free mode',
            'sys_language_uid' => 3,
            'l18n_parent' => 0,
            't3ver_oid' => 0,
            't3ver_wsid' => 0,
            'deleted' => 0,
        ]);
        $this->editInWorkspace(['tt_content' => ['NEW6' => ['pid' => 6, 'CType' => 'text', 'header' => 'Page 6 element', 'colPos' => 0]]]);

        $page2 = $this->availability(2);
        self::assertIsArray($page2);
        $heroKey = 'tt_content:' . $this->versionOf('tt_content', 100);
        self::assertTrue($page2['items'][$heroKey]['languages'][1]['hasDraft'], 'independent DE draft in same workspace blocks DE');
        self::assertTrue($page2['items'][$heroKey]['languages'][2]['hasDraft'], 'foreign workspace draft blocks ZH');
        self::assertFalse($page2['items'][$heroKey]['languages'][3]['hasDraft'], 'unmodified HU companion does not block HU');

        $page6 = $this->availability(6);
        self::assertIsArray($page6);
        $newOnPage6 = array_values($page6['items'])[0];
        self::assertTrue($newOnPage6['languages'][3]['freeMode'], 'free-mode HU record on page 6 is flagged');
        self::assertFalse($newOnPage6['languages'][1]['freeMode']);
    }
}
