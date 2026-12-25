<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Unit\Service\Autotranslate;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Webconsulting\WebconEasyWorkspace\Service\Autotranslate\AutotranslateGateway;

final class AutotranslateGatewayTest extends UnitTestCase
{
    private mixed $savedProviderConfig = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->savedProviderConfig = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] ?? null;
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass']);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->savedProviderConfig === null) {
            unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] = $this->savedProviderConfig;
        }
        parent::tearDown();
    }

    private function gateway(string $globalApiKey = ''): AutotranslateGateway
    {
        $extConfig = self::createStub(ExtensionConfiguration::class);
        $extConfig->method('get')->willReturnCallback(
            static function (string $ext, string $path) use ($globalApiKey): mixed {
                if ($ext === 'autotranslate' && $path === 'apiKey') {
                    return $globalApiKey;
                }

                return '';
            },
        );

        return new AutotranslateGateway($extConfig, new NullLogger());
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function site(string $identifier, int $rootPageId, array $config = []): Site
    {
        return new Site($identifier, $rootPageId, [
            'base' => 'https://' . $identifier . '.test/',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/'],
                ['languageId' => 1, 'title' => 'German', 'locale' => 'de_AT.UTF-8', 'base' => '/de/', 'deeplTargetLang' => 'DE'],
            ],
            ...$config,
        ]);
    }

    #[Test]
    public function degradesSafelyWhenAutotranslateIsNotLoaded(): void
    {
        $gateway = $this->gateway('global-key');
        $site = self::site('main', 1, ['deeplAuthKey' => 'site-key']);

        self::assertFalse($gateway->isAvailable());
        self::assertFalse($gateway->usesCustomProvider());
        self::assertFalse($gateway->isConfiguredForSite($site));
        self::assertSame([], $gateway->tablesToTranslate());
        self::assertSame([], $gateway->additionalReferenceTables());
        self::assertNull($gateway->translationTextfields(1, 'pages'));
        self::assertNull($gateway->translationFileReferences(1, 'tt_content'));
        self::assertNull($gateway->translationReferenceColumns(1, 'tt_content', 'sys_file_reference'));

        // Empty input short-circuits cleanly without requiring provider.
        self::assertSame([], $gateway->translateTexts($site, 1, [], 1));

        // Suspended hook runner still executes the callback when extension is absent.
        self::assertSame('ran', $gateway->runWithSuspendedHook(static fn(): string => 'ran'));

        $this->expectException(\RuntimeException::class);
        $gateway->translateTexts($site, 1, ['Hello'], 1);
    }

    #[Test]
    public function siteCredentialsCheckDoesNotLeakAcrossSites(): void
    {
        $gateway = $this->gateway();
        $configuredSite = self::site('site-a', 1, ['deeplAuthKey' => 'secret-key-a']);
        $unconfiguredSite = self::site('site-b', 2, ['deeplAuthKey' => '   ']);
        $missingKeySite = self::site('site-c', 3);

        self::assertTrue($gateway->hasCredentialsForSite($configuredSite));
        self::assertSame('secret-key-a', $gateway->resolveSiteApiKey($configuredSite));
        self::assertFalse($gateway->hasCredentialsForSite($unconfiguredSite));
        self::assertNull($gateway->resolveSiteApiKey($unconfiguredSite));
        self::assertFalse($gateway->hasCredentialsForSite($missingKeySite));
        self::assertNull($gateway->resolveSiteApiKey($missingKeySite));
    }

    #[Test]
    public function globalApiKeyAndCustomProviderAreRecognized(): void
    {
        $siteWithoutKey = self::site('site-c', 3);

        self::assertTrue($this->gateway('global-deepl-key')->hasCredentialsForSite($siteWithoutKey));
        self::assertSame('global-deepl-key', $this->gateway('global-deepl-key')->resolveSiteApiKey($siteWithoutKey));
        self::assertFalse($this->gateway('   ')->hasCredentialsForSite($siteWithoutKey));

        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] = 'Vendor\\Ext\\CustomProvider';
        self::assertTrue($this->gateway()->hasCredentialsForSite($siteWithoutKey));
    }
}
