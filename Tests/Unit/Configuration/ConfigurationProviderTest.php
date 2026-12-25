<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Authentication\UserSettings;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Webconsulting\WebconEasyWorkspace\Configuration\ConfigurationProvider;
use Webconsulting\WebconEasyWorkspace\Security\BackendAccessGuard;

final class ConfigurationProviderTest extends UnitTestCase
{
    private ConfigurationProvider $subject;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new ConfigurationProvider(new BackendAccessGuard(new Context()));
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER']);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $tsConfigOptions options.webcon_easy_workspace.* values
     * @param array<string, mixed> $userSettings
     */
    private function setUpBackendUserWith(array $tsConfigOptions, array $userSettings = []): void
    {
        $backendUser = self::createStub(BackendUserAuthentication::class);
        $backendUser->method('getTSConfig')->willReturn(
            $tsConfigOptions === [] ? [] : ['options.' => ['webcon_easy_workspace.' => $tsConfigOptions]],
        );
        $backendUser->method('getUserSettings')->willReturn(new UserSettings($userSettings));
        $GLOBALS['BE_USER'] = $backendUser;
    }

    #[Test]
    public function defaultsApplyWithoutBackendUser(): void
    {
        $config = $this->subject->get();

        self::assertTrue($config['enabled']);
        self::assertSame(200, $config['maxItems']);
        self::assertTrue($config['enableRevert']);
    }

    #[Test]
    public function userTsConfigDisablesTheExtension(): void
    {
        $this->setUpBackendUserWith(['enabled' => '0']);

        $config = $this->subject->get();

        self::assertFalse($config['enabled']);
        // The per-user opt-in is independent of the master switch.
        self::assertTrue($config['userEnabled']);
    }

    #[Test]
    public function userSettingOverridesUserEnabledDefault(): void
    {
        $this->setUpBackendUserWith([], ['webconEasyWorkspaceEnabled' => '0']);

        $config = $this->subject->get();

        self::assertFalse($config['enabled']);
        self::assertFalse($config['userEnabled']);
    }

    #[Test]
    public function booleanStringsAreNormalized(): void
    {
        $this->setUpBackendUserWith([
            'enableThumbnails' => 'off',
            'enableRevert' => 'yes',
            'showHidden' => '0',
        ]);

        $config = $this->subject->get();

        self::assertFalse($config['enableThumbnails']);
        self::assertTrue($config['enableRevert']);
        self::assertFalse($config['showHidden']);
    }

    #[Test]
    public function theLayoutIsClarityUnlessTsConfigOrTheEditorChoosesAnother(): void
    {
        self::assertSame('clarity', $this->subject->get()['layout']);

        $this->setUpBackendUserWith(['layout' => 'core']);
        self::assertSame('core', $this->subject->get()['layout']);

        // The editor's own choice in User Settings wins.
        $this->setUpBackendUserWith(['layout' => 'core'], ['webconEasyWorkspaceLayout' => 'efficiency']);
        self::assertSame('efficiency', $this->subject->get()['layout']);

        // Case and blanks do not matter.
        $this->setUpBackendUserWith([], ['webconEasyWorkspaceLayout' => ' Core ']);
        self::assertSame('core', $this->subject->get()['layout']);
    }

    #[Test]
    public function anUnknownLayoutFallsBackToTheDefault(): void
    {
        $this->setUpBackendUserWith(['layout' => 'fancy']);
        self::assertSame('clarity', $this->subject->get()['layout']);

        // An unknown choice leaves the TSconfig default in place.
        $this->setUpBackendUserWith(['layout' => 'efficiency'], ['webconEasyWorkspaceLayout' => 'removed-in-2.0']);
        self::assertSame('efficiency', $this->subject->get()['layout']);

        $this->setUpBackendUserWith([], ['webconEasyWorkspaceLayout' => 3]);
        self::assertSame('clarity', $this->subject->get()['layout']);
    }

    #[Test]
    public function maxItemsIsCoercedToAtLeastOne(): void
    {
        $this->setUpBackendUserWith(['maxItems' => '0']);
        self::assertSame(1, $this->subject->get()['maxItems']);

        $this->setUpBackendUserWith(['maxItems' => '50']);
        self::assertSame(50, $this->subject->get()['maxItems']);
    }

    #[Test]
    public function autotranslateDefaultsAndUserSettingOverride(): void
    {
        $defaults = $this->subject->get();
        self::assertTrue($defaults['enableAutotranslate']);
        self::assertFalse($defaults['autotranslateDefaultChecked']);

        $this->setUpBackendUserWith([
            'enableAutotranslate' => '0',
            'autotranslateDefaultChecked' => '1',
        ]);
        $fromTsConfig = $this->subject->get();
        self::assertFalse($fromTsConfig['enableAutotranslate']);
        self::assertTrue($fromTsConfig['autotranslateDefaultChecked']);

        // Personal user setting overrides TSconfig autotranslateDefaultChecked.
        $this->setUpBackendUserWith(
            ['autotranslateDefaultChecked' => '0'],
            ['webconEasyWorkspaceAutotranslateDefault' => '1'],
        );
        self::assertTrue($this->subject->get()['autotranslateDefaultChecked']);

        $this->setUpBackendUserWith(
            ['autotranslateDefaultChecked' => '1'],
            ['webconEasyWorkspaceAutotranslateDefault' => '0'],
        );
        self::assertFalse($this->subject->get()['autotranslateDefaultChecked']);
    }
}
