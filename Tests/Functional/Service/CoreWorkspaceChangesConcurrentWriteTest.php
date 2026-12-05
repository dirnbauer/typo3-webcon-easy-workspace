<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\WebconEasyWorkspace\Dto\WorkspaceChange;
use Webconsulting\WebconEasyWorkspace\Service\PendingItems\CoreWorkspaceChanges;

/**
 * A list asked for while a publish or discard runs: the rows were read,
 * then a version went away before core's dependency resolver looked at it
 * ("Element … does not exist", 1393960943). Seen on the lab when the
 * dropdown refreshed during a discard: the list failed with an HTML error
 * page. The scan reads the rows again instead.
 */
final class CoreWorkspaceChangesConcurrentWriteTest extends FunctionalTestCase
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

    #[Test]
    public function aVersionThatVanishedAfterTheRowsWereReadDoesNotFailTheList(): void
    {
        $this->editInWorkspace(['tt_content' => [100 => ['header' => 'Hero (edited)'], 110 => ['header' => 'Second (edited)']]]);
        $subject = $this->get(CoreWorkspaceChanges::class);
        // The rows are read (and cached for this revision) …
        self::assertNotSame([], $subject->rows(1));
        // … then a concurrent discard removes a version without this
        // request seeing a new revision yet.
        $second = $this->versionOf('tt_content', 110);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->delete('tt_content', ['uid' => $second]);

        $entries = $subject->entries(1, 2);

        $ids = array_map(static fn(WorkspaceChange $entry): string => $entry->table . ':' . $entry->workspaceUid, $entries);
        self::assertContains('tt_content:' . $this->versionOf('tt_content', 100), $ids);
        self::assertNotContains('tt_content:' . $second, $ids);
    }
}
