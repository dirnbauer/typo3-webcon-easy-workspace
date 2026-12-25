<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Functional\Fixtures;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Site\Entity\Site;
use Webconsulting\WebconEasyWorkspace\Service\Autotranslate\AutotranslateGatewayInterface;

/**
 * Deterministic in-process pure-provider test double for EXT:autotranslate.
 *
 * Performs NO database writes — all TYPO3 record localizations, child syncs
 * and updates run through Easy Workspace's real Core `DataHandler` choke point,
 * while this double records every text-translation call (including hook
 * suspension and workspace state) and allows simulated per-language or
 * per-text failures for retry testing.
 */
final class FakeAutotranslateGateway implements AutotranslateGatewayInterface
{
    public bool $available = true;
    public bool $customProvider = false;

    /** @var list<string> */
    public array $tables = ['pages', 'tt_content', 'sys_file_reference'];

    /** @var list<string> */
    public array $additionalReferences = ['sys_file_reference'];

    /** @var array<string, list<string>> */
    public array $textfields = [
        'pages' => ['title', 'subtitle', 'description'],
        'tt_content' => ['header', 'subheader', 'bodytext'],
        'sys_file_reference' => ['alternative', 'title', 'description'],
    ];

    /** @var array<string, list<string>> */
    public array $fileReferenceColumns = [
        'pages' => ['media'],
        'tt_content' => ['image', 'assets'],
    ];

    /** @var array<int, string> languageUid => exception message thrown */
    public array $throwForLanguage = [];

    /** @var array<string, string> substring in any input text => exception message thrown */
    public array $throwForTextContaining = [];

    /** @var list<array{pageId: int, texts: list<string>, targetLanguageId: int, html: bool, hookSuspended: bool, workspace: int}> */
    public array $calls = [];

    private bool $hookSuspended = false;

    #[\Override]
    public function isAvailable(): bool
    {
        return $this->available;
    }

    #[\Override]
    public function usesCustomProvider(): bool
    {
        return $this->available && $this->customProvider;
    }

    #[\Override]
    public function isConfiguredForSite(Site $site): bool
    {
        if (!$this->available) {
            return false;
        }
        if ($this->customProvider) {
            return true;
        }
        $key = $site->getConfiguration()['deeplAuthKey'] ?? '';

        return is_string($key) && trim($key) !== '';
    }

    #[\Override]
    public function tablesToTranslate(): array
    {
        return $this->available ? $this->tables : [];
    }

    #[\Override]
    public function additionalReferenceTables(): array
    {
        return $this->available ? $this->additionalReferences : [];
    }

    #[\Override]
    public function translationTextfields(int $pageId, string $table): ?array
    {
        if (!$this->available) {
            return null;
        }

        return $this->textfields[$table] ?? null;
    }

    #[\Override]
    public function translationFileReferences(int $pageId, string $table): ?array
    {
        if (!$this->available) {
            return null;
        }

        return $this->fileReferenceColumns[$table] ?? null;
    }

    #[\Override]
    public function translationReferenceColumns(int $pageId, string $table, string $referenceTable): ?array
    {
        if (!$this->available) {
            return null;
        }
        if ($referenceTable === 'sys_file_reference') {
            return $this->fileReferenceColumns[$table] ?? null;
        }

        return null;
    }

    #[\Override]
    public function runWithSuspendedHook(\Closure $callback): mixed
    {
        $previous = $this->hookSuspended;
        $this->hookSuspended = true;
        try {
            return $callback();
        } finally {
            $this->hookSuspended = $previous;
        }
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

        $user = $GLOBALS['BE_USER'] ?? null;
        $workspace = $user instanceof BackendUserAuthentication ? $user->workspace : -1;
        $this->calls[] = [
            'pageId' => $pageId,
            'texts' => array_values($texts),
            'targetLanguageId' => $targetLanguageId,
            'html' => $html,
            'hookSuspended' => $this->hookSuspended,
            'workspace' => $workspace,
        ];

        if (isset($this->throwForLanguage[$targetLanguageId])) {
            throw new \RuntimeException($this->throwForLanguage[$targetLanguageId]);
        }
        foreach ($this->throwForTextContaining as $needle => $error) {
            foreach ($texts as $text) {
                if (str_contains($text, $needle)) {
                    throw new \RuntimeException($error);
                }
            }
        }

        return array_map(
            static fn(string $text): string => '[L' . $targetLanguageId . '] ' . $text,
            array_values($texts),
        );
    }
}
