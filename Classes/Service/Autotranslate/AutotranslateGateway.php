<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Service\Autotranslate;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\WebconEasyWorkspace\Utility\Value;

/**
 * Runtime provider bridge to `thieleundklose/autotranslate` (^3.8).
 *
 * All references to EXT:autotranslate classes are resolved dynamically behind
 * `ExtensionManagementUtility::isLoaded('autotranslate')` and `class_exists()`,
 * keeping EXT:autotranslate strictly optional (suggest-only) and PHPStan
 * level-8 clean both with and without EXT:autotranslate installed.
 *
 * Delegates ONLY pure text translation to vendor's `TranslationProviderFactory`
 * (and optional `GlossaryService`), never calling vendor's monolithic
 * `Translator::translate()` which performs direct SQL updates and
 * workspace-unrestricted queries.
 */
final readonly class AutotranslateGateway implements AutotranslateGatewayInterface
{
    private const string PROVIDER_FACTORY_CLASS = 'ThieleUndKlose\\Autotranslate\\Translation\\TranslationProviderFactory';
    private const string HELPER_CLASS = 'ThieleUndKlose\\Autotranslate\\Utility\\TranslationHelper';
    private const string HOOK_CLASS = 'ThieleUndKlose\\Autotranslate\\Hooks\\DataHandler';
    private const string GLOSSARY_SERVICE_CLASS = 'ThieleUndKlose\\Autotranslate\\Service\\GlossaryService';

    public function __construct(
        private ExtensionConfiguration $extensionConfiguration,
        private LoggerInterface $logger,
    ) {}

    #[\Override]
    public function isAvailable(): bool
    {
        return ExtensionManagementUtility::isLoaded('autotranslate')
            && $this->resolveClass(self::PROVIDER_FACTORY_CLASS) !== null
            && $this->resolveClass(self::HELPER_CLASS) !== null
            && $this->resolveClass(self::HOOK_CLASS) !== null;
    }

    #[\Override]
    public function usesCustomProvider(): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }
        $factoryClass = $this->resolveClass(self::PROVIDER_FACTORY_CLASS);
        if ($factoryClass !== null && is_callable([$factoryClass, 'usesCustomProvider'])) {
            return (bool)$factoryClass::usesCustomProvider();
        }

        return $this->hasConfiguredCustomProviderClass();
    }

    #[\Override]
    public function isConfiguredForSite(Site $site): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        return $this->hasCredentialsForSite($site);
    }

    /**
     * Checks whether `$site` has a usable provider or API key configured
     * without making live HTTP calls and without falling back to another
     * site's `deeplAuthKey`.
     */
    public function hasCredentialsForSite(Site $site): bool
    {
        if ($this->usesCustomProvider() || $this->hasConfiguredCustomProviderClass()) {
            return true;
        }

        return $this->resolveSiteApiKey($site) !== null;
    }

    /**
     * Resolves the DeepL API key strictly for `$site` (site's own
     * `deeplAuthKey`, then global `autotranslate.apiKey`, then global
     * `deepltranslate_core.apiKey` when glossary is loaded) — NEVER falling
     * back to another site's configuration.
     */
    public function resolveSiteApiKey(Site $site): ?string
    {
        $siteConfiguration = $site->getConfiguration();
        $siteKey = $siteConfiguration['deeplAuthKey'] ?? null;
        if (is_string($siteKey) && trim($siteKey) !== '') {
            return trim($siteKey);
        }

        $globalKey = $this->extensionSetting('autotranslate', 'apiKey');
        if (is_string($globalKey) && trim($globalKey) !== '') {
            return trim($globalKey);
        }

        if (ExtensionManagementUtility::isLoaded('deepltranslate_glossary')) {
            $glossaryKey = $this->extensionSetting('deepltranslate_core', 'apiKey');
            if (is_string($glossaryKey) && trim($glossaryKey) !== '') {
                return trim($glossaryKey);
            }
        }

        return null;
    }

    #[\Override]
    public function tablesToTranslate(): array
    {
        $result = $this->callStatic(self::HELPER_CLASS, 'tablesToTranslate');

        return Value::stringList($result);
    }

    #[\Override]
    public function additionalReferenceTables(): array
    {
        $result = $this->callStatic(self::HELPER_CLASS, 'additionalReferenceTables');

        return Value::stringList($result);
    }

    #[\Override]
    public function translationTextfields(int $pageId, string $table): ?array
    {
        try {
            $fields = $this->callStatic(self::HELPER_CLASS, 'translationTextfields', [$pageId, $table]);
        } catch (\Throwable) {
            return null;
        }

        return is_array($fields) ? Value::stringList($fields) : null;
    }

    #[\Override]
    public function translationFileReferences(int $pageId, string $table): ?array
    {
        try {
            $columns = $this->callStatic(self::HELPER_CLASS, 'translationFileReferences', [$pageId, $table]);
        } catch (\Throwable) {
            return null;
        }

        return is_array($columns) ? Value::stringList($columns) : null;
    }

    #[\Override]
    public function translationReferenceColumns(int $pageId, string $table, string $referenceTable): ?array
    {
        try {
            $columns = $this->callStatic(self::HELPER_CLASS, 'translationReferenceColumns', [$pageId, $table, $referenceTable]);
        } catch (\Throwable) {
            return null;
        }

        return is_array($columns) ? Value::stringList($columns) : null;
    }

    #[\Override]
    public function runWithSuspendedHook(\Closure $callback): mixed
    {
        $hookClass = $this->isAvailable() ? $this->resolveClass(self::HOOK_CLASS) : null;
        if ($hookClass !== null && is_callable([$hookClass, 'runWithSuspendedHook'])) {
            return $hookClass::runWithSuspendedHook($callback);
        }

        return $callback();
    }

    #[\Override]
    public function translateTexts(
        Site $site,
        int $pageId,
        array $texts,
        int $targetLanguageId,
        bool $html = false,
    ): array {
        if ($texts === []) {
            return [];
        }

        $factoryClass = $this->isAvailable() ? $this->resolveClass(self::PROVIDER_FACTORY_CLASS) : null;
        if ($factoryClass === null || !is_callable([$factoryClass, 'create'])) {
            throw new \RuntimeException('EXT:autotranslate translation provider is not available.');
        }

        $apiKey = $this->resolveSiteApiKey($site);
        if (!$this->usesCustomProvider() && $apiKey === null) {
            throw new \RuntimeException('No translation API key is configured for this site.');
        }

        $targetLang = $this->resolveTargetLanguageCode($site, $targetLanguageId);
        if ($targetLang === '') {
            throw new \RuntimeException(sprintf('No translation target language is configured for site language %d.', $targetLanguageId));
        }
        $sourceLang = $this->resolveSourceLanguageCode($site);

        $provider = $factoryClass::create($apiKey);
        if (!is_object($provider) || !is_callable([$provider, 'translate'])) {
            throw new \RuntimeException('Configured EXT:autotranslate provider does not implement translate().');
        }

        // Apply optional site glossary when configured and supported by the provider.
        $provider = $this->applyGlossaryIfEnabled($provider, $sourceLang, $targetLang, $pageId);
        $translate = [$provider, 'translate'];
        if (!is_callable($translate)) {
            throw new \RuntimeException('Configured EXT:autotranslate provider does not implement translate().');
        }

        $rawResults = $translate(array_values($texts), $sourceLang, $targetLang, $html);
        if (!is_array($rawResults) || count($rawResults) !== count($texts)) {
            throw new \RuntimeException('Translation provider returned an unexpected number of results.');
        }

        $translated = [];
        foreach ($rawResults as $item) {
            if (is_object($item) && property_exists($item, 'text') && is_string($item->text)) {
                $translated[] = $item->text;
            } elseif (is_string($item)) {
                $translated[] = $item;
            } else {
                throw new \RuntimeException('Translation provider returned an invalid result item.');
            }
        }

        return $translated;
    }

    private function applyGlossaryIfEnabled(
        object $provider,
        ?string $sourceLang,
        string $targetLang,
        int $pageId,
    ): object {
        if ($sourceLang === null || $sourceLang === '' || !is_callable([$provider, 'withGlossary'])) {
            return $provider;
        }
        if (!(bool)$this->callStatic(self::HELPER_CLASS, 'glossaryEnabled', [$pageId])) {
            return $provider;
        }
        $glossaryClass = $this->resolveClass(self::GLOSSARY_SERVICE_CLASS);
        if ($glossaryClass === null) {
            return $provider;
        }
        try {
            $glossaryService = $this->instantiate($glossaryClass);
            if (!is_callable([$glossaryService, 'getGlossaryForProvider'])) {
                return $provider;
            }
            $glossary = $glossaryService->getGlossaryForProvider($sourceLang, $targetLang, $pageId, $provider);
            if (is_object($glossary) && property_exists($glossary, 'glossaryId') && is_string($glossary->glossaryId) && $glossary->glossaryId !== '') {
                $scoped = $provider->withGlossary($glossary->glossaryId);
                if (is_object($scoped) && is_callable([$scoped, 'translate'])) {
                    return $scoped;
                }
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Easy Workspace glossary lookup failed for page {pageId}: {error}', [
                'pageId' => $pageId,
                'error' => $exception->getMessage(),
            ]);
        }

        return $provider;
    }

    private function resolveSourceLanguageCode(Site $site): ?string
    {
        $rawConfig = $site->getConfiguration();
        foreach (is_array($rawConfig['languages'] ?? null) ? $rawConfig['languages'] : [] as $rawLang) {
            if (!is_array($rawLang)) {
                continue;
            }
            if (Value::int($rawLang['languageId'] ?? null) === 0) {
                $code = trim(Value::string($rawLang['deeplSourceLang'] ?? null));

                return $code !== '' ? $code : null;
            }
        }

        return null;
    }

    private function resolveTargetLanguageCode(Site $site, int $targetLanguageId): string
    {
        $rawConfig = $site->getConfiguration();
        foreach (is_array($rawConfig['languages'] ?? null) ? $rawConfig['languages'] : [] as $rawLang) {
            if (!is_array($rawLang)) {
                continue;
            }
            if (Value::int($rawLang['languageId'] ?? null) === $targetLanguageId) {
                return trim(Value::string($rawLang['deeplTargetLang'] ?? null));
            }
        }

        return '';
    }

    private function hasConfiguredCustomProviderClass(): bool
    {
        $configured = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass'] ?? '';

        return is_string($configured) && trim($configured) !== '';
    }

    /**
     * Resolves an optional class name to a `class-string` only when loaded at runtime.
     *
     * @return class-string|null
     */
    private function resolveClass(string $className): ?string
    {
        return class_exists($className) ? $className : null;
    }

    /**
     * @param list<mixed> $arguments
     */
    private function callStatic(string $className, string $method, array $arguments = []): mixed
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $class = $this->resolveClass($className);
        if ($class === null) {
            return null;
        }
        $callable = [$class, $method];
        if (!is_callable($callable)) {
            return null;
        }

        return $callable(...$arguments);
    }

    /**
     * @param class-string $className
     */
    private function instantiate(string $className, mixed ...$constructorArguments): object
    {
        return GeneralUtility::makeInstance($className, ...$constructorArguments);
    }

    private function extensionSetting(string $extensionKey, string $path): mixed
    {
        try {
            return $this->extensionConfiguration->get($extensionKey, $path);
        } catch (\Throwable) {
            return null;
        }
    }
}
