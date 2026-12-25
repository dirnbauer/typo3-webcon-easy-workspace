<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Service\Autotranslate;

use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Soft-dependency boundary to the optional `thieleundklose/autotranslate`
 * extension.
 *
 * Exposes site/configuration discovery, hook suspension, and pure text
 * translation through vendor's `TranslationProviderFactory` (plus optional
 * glossary support). All TYPO3 record localizations, child synchronizations
 * and field writes stay inside Easy Workspace's single Core `DataHandler`
 * choke point so permissions, workspace boundaries (`t3ver_wsid = 0`),
 * `sys_refindex` and untouched fields are strictly respected.
 */
interface AutotranslateGatewayInterface
{
    public function isAvailable(): bool;

    public function usesCustomProvider(): bool;

    /**
     * True when the site has a usable translation provider or API key
     * configured WITHOUT performing live HTTP requests and WITHOUT falling
     * back to another site's `deeplAuthKey`.
     */
    public function isConfiguredForSite(Site $site): bool;

    /**
     * @return list<string>
     */
    public function tablesToTranslate(): array;

    /**
     * @return list<string>
     */
    public function additionalReferenceTables(): array;

    /**
     * @return list<string>|null Null when the table is not enabled for translation on this site.
     */
    public function translationTextfields(int $pageId, string $table): ?array;

    /**
     * @return list<string>|null
     */
    public function translationFileReferences(int $pageId, string $table): ?array;

    /**
     * @return list<string>|null
     */
    public function translationReferenceColumns(int $pageId, string $table, string $referenceTable): ?array;

    /**
     * Runs `$callback` with EXT:autotranslate's DataHandler hook suspended.
     *
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public function runWithSuspendedHook(\Closure $callback): mixed;

    /**
     * Translates a batch of text strings for `$site` into `$targetLanguageId`
     * via vendor's `TranslationProviderFactory` (strictly using `$site`'s own
     * credentials or the configured custom provider — never cross-site fallback).
     *
     * @param list<string> $texts
     * @return list<string> Translated texts in identical order.
     */
    public function translateTexts(
        Site $site,
        int $pageId,
        array $texts,
        int $targetLanguageId,
        bool $html = false,
    ): array;
}
