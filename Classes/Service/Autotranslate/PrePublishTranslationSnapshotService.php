<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Service\Autotranslate;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\WebconEasyWorkspace\Dto\WorkspaceChange;
use Webconsulting\WebconEasyWorkspace\Enum\ChangeKind;
use Webconsulting\WebconEasyWorkspace\Enum\ToolbarContext;
use Webconsulting\WebconEasyWorkspace\Service\PendingItems\CompanionResolver;
use Webconsulting\WebconEasyWorkspace\Service\RecordSchemaInspector;
use Webconsulting\WebconEasyWorkspace\Utility\Value;

/**
 * Captures pre-publish changed fields, per-child changed fields, site identity
 * and live `sys_file_reference`/inline snapshots before PublishSelectedService
 * swaps drafts to Live, and also stores user-bound retry state tokens for
 * standalone (`all`/`missing`) translation runs.
 */
final readonly class PrePublishTranslationSnapshotService
{
    public const string KIND_SNAPSHOT = 'snapshot';
    public const string KIND_RETRY = 'retry';

    private const int TTL = 900;
    private const string CACHE_PREFIX = 'wew_tr_snap_';

    public function __construct(
        private AutotranslateGatewayInterface $gateway,
        private AutotranslateAvailabilityService $availabilityService,
        private CompanionResolver $companionResolver,
        private ConnectionPool $connectionPool,
        private TcaSchemaFactory $tcaSchemaFactory,
        private RecordSchemaInspector $schemaInspector,
        private FrontendInterface $cache,
    ) {}

    /**
     * Captures pre-publish translation metadata for all eligible selected
     * default-language records BEFORE DataHandler publishes them to Live.
     *
     * @param list<array{table: string, workspaceUid: int}> $selections
     * @param array<string, mixed> $config
     * @return array{
     *     pageUid: int,
     *     siteIdentifier: string,
     *     records: list<array{
     *         table: string,
     *         uid: int,
     *         pageId: int,
     *         siteIdentifier: string,
     *         isNew: bool,
     *         changedFields: list<string>|null,
     *         childChangedFields: array<string, array<int, list<string>|null>>,
     *         fileColumns: list<string>,
     *         preLiveChildUids: array<string, list<int>>,
     *         fileReferenceSnapshots: array<int, array{uid_local: int, crop: string, autoplay: int, fieldname: string}>
     *     }>
     * }|null
     */
    public function capture(
        int $workspaceId,
        array $selections,
        BackendUserAuthentication $user,
        int $pageUid,
        int $newsUid,
        array $config,
    ): ?array {
        if ($workspaceId <= 0
            || $selections === []
            || !($config['enableAutotranslate'] ?? true)
            || !$this->gateway->isAvailable()
            || !$this->availabilityService->canEditLiveWorkspace($user)
        ) {
            return null;
        }

        $context = ToolbarContext::resolve($pageUid, $newsUid);
        $sitePageUid = $this->availabilityService->resolveSitePageUid($context, $pageUid, $newsUid);
        if ($sitePageUid <= 0) {
            return null;
        }
        $contextSite = $this->availabilityService->findSite($sitePageUid);
        if ($contextSite === null || !$this->gateway->isConfiguredForSite($contextSite)) {
            return null;
        }
        if ($this->availabilityService->targetLanguagesForSite($contextSite, $user) === []) {
            return null;
        }
        $contextSiteIdentifier = $contextSite->getIdentifier();

        $owners = $this->companionResolver->ownerEntries($workspaceId, $selections, $user);
        $records = [];
        foreach ($owners as $entry) {
            $eligibleFields = $this->availabilityService->eligibleFieldsForEntry($entry, $sitePageUid, $user);
            if ($eligibleFields === null) {
                continue;
            }
            $isNew = $entry->kind() === ChangeKind::New;
            $liveUid = $isNew ? $entry->workspaceUid : $entry->liveUid;
            $recordPageId = $entry->table === 'pages'
                ? $liveUid
                : ($entry->pid > 0 ? $entry->pid : $sitePageUid);

            // Bind every snapshot record to its actual site resolved from its own PID.
            $recordSite = $this->availabilityService->findSite($recordPageId);
            if ($recordSite === null
                || $recordSite->getIdentifier() !== $contextSiteIdentifier
                || !$this->gateway->isConfiguredForSite($recordSite)
            ) {
                continue;
            }

            $relationColumns = $this->availabilityService->languageAwareFileAndInlineColumns($entry->table);
            $changedRelationColumns = $this->changedRelationColumns($entry, $eligibleFields, $relationColumns);

            $preLiveChildUids = [];
            $fileReferenceSnapshots = [];
            $childChangedFields = [];

            if (!$isNew) {
                if ($entry->table === 'sys_file_reference') {
                    $liveSelf = $this->availabilityService->fetchLiveDefaultRecord('sys_file_reference', $liveUid);
                    if ($liveSelf !== null) {
                        $fileReferenceSnapshots[$liveUid] = [
                            'uid_local' => Value::int($liveSelf['uid_local'] ?? null),
                            'crop' => Value::string($liveSelf['crop'] ?? null),
                            'autoplay' => Value::int($liveSelf['autoplay'] ?? null),
                            'fieldname' => Value::string($liveSelf['fieldname'] ?? null),
                        ];
                    }
                }

                foreach ($changedRelationColumns as $col) {
                    $meta = $relationColumns[$col] ?? null;
                    if ($meta === null) {
                        continue;
                    }
                    $foreignTable = $meta['foreignTable'];
                    $liveChildren = $this->fetchLiveDefaultChildren($entry->table, $liveUid, $meta);
                    $preLiveChildUids[$col] = array_map(
                        static fn(array $row): int => Value::int($row['uid'] ?? null),
                        $liveChildren,
                    );
                    foreach ($liveChildren as $childRow) {
                        $childUid = Value::int($childRow['uid'] ?? null);
                        if ($childUid <= 0) {
                            continue;
                        }
                        // Default every pre-existing sibling child to `[]` (untouched) so
                        // `changed` mode never overwrites untouched localized captions.
                        $childChangedFields[$foreignTable][$childUid] = [];
                        if ($foreignTable === 'sys_file_reference') {
                            $fileReferenceSnapshots[$childUid] = [
                                'uid_local' => Value::int($childRow['uid_local'] ?? null),
                                'crop' => Value::string($childRow['crop'] ?? null),
                                'autoplay' => Value::int($childRow['autoplay'] ?? null),
                                'fieldname' => Value::string($childRow['fieldname'] ?? $col),
                            ];
                        }
                    }
                }

                // Overlay exact changed fields for children actually modified or added in workspace.
                foreach ($entry->children as $child) {
                    $childKind = $child->kind();
                    if ($childKind === ChangeKind::New) {
                        $childChangedFields[$child->table][$child->workspaceUid] = null;
                    } elseif ($childKind === ChangeKind::Edited) {
                        $childChangedFields[$child->table][$child->liveUid] = array_keys($child->changedFields);
                    }
                }
            }

            $records[] = [
                'table' => $entry->table,
                'uid' => $liveUid,
                'pageId' => $recordPageId,
                'siteIdentifier' => $recordSite->getIdentifier(),
                'isNew' => $isNew,
                'changedFields' => $isNew ? null : $eligibleFields,
                'childChangedFields' => $childChangedFields,
                'fileColumns' => $changedRelationColumns,
                'preLiveChildUids' => $preLiveChildUids,
                'fileReferenceSnapshots' => $fileReferenceSnapshots,
            ];
        }

        if ($records === []) {
            return null;
        }

        return [
            'pageUid' => $sitePageUid,
            'siteIdentifier' => $contextSiteIdentifier,
            'records' => $records,
        ];
    }

    /**
     * Persists the snapshot after publish succeeds and returns the compact
     * client-safe payload (containing the opaque server-side snapshot token).
     *
     * @param array{
     *     pageUid: int,
     *     siteIdentifier: string,
     *     records: list<array{
     *         table: string,
     *         uid: int,
     *         pageId: int,
     *         siteIdentifier: string,
     *         isNew: bool,
     *         changedFields: list<string>|null,
     *         childChangedFields: array<string, array<int, list<string>|null>>,
     *         fileColumns: list<string>,
     *         preLiveChildUids: array<string, list<int>>,
     *         fileReferenceSnapshots: array<int, array{uid_local: int, crop: string, autoplay: int, fieldname: string}>
     *     }>
     * } $snapshot
     * @return array{token: string, pageUid: int, records: list<array{table: string, uid: int, pageId: int, isNew: bool, changedFields: list<string>|null}>}|null
     */
    public function store(array $snapshot, BackendUserAuthentication $user): ?array
    {
        $publishedRecords = [];
        foreach ($snapshot['records'] as $record) {
            if ($this->availabilityService->fetchLiveDefaultRecord($record['table'], $record['uid']) !== null) {
                $publishedRecords[] = $record;
            }
        }
        if ($publishedRecords === []) {
            return null;
        }

        $token = bin2hex(random_bytes(16));
        $this->cache->set(self::CACHE_PREFIX . $token, [
            'kind' => self::KIND_SNAPSHOT,
            'userUid' => Value::int($user->user['uid'] ?? null),
            'pageUid' => $snapshot['pageUid'],
            'siteIdentifier' => $snapshot['siteIdentifier'],
            'expires' => time() + self::TTL,
            'records' => $publishedRecords,
            'completed' => [],
            'incomplete' => [],
        ], [], self::TTL);

        return [
            'token' => $token,
            'pageUid' => $snapshot['pageUid'],
            'records' => array_map(
                static fn(array $record): array => [
                    'table' => $record['table'],
                    'uid' => $record['uid'],
                    'pageId' => $record['pageId'],
                    'isNew' => $record['isNew'],
                    'changedFields' => $record['changedFields'],
                ],
                $publishedRecords,
            ),
        ];
    }

    /**
     * Persists a user-bound retry token for a standalone (`all` or `missing`)
     * run that ended with partial/failed records, so retrying failed languages
     * skips records that already succeeded.
     *
     * @param list<array{
     *     table: string,
     *     uid: int,
     *     pageId: int,
     *     siteIdentifier: string,
     *     isNew: bool,
     *     changedFields: list<string>|null,
     *     childChangedFields: array<string, array<int, list<string>|null>>,
     *     fileColumns: list<string>,
     *     preLiveChildUids: array<string, list<int>>,
     *     fileReferenceSnapshots: array<int, array{uid_local: int, crop: string, autoplay: int, fieldname: string}>
     * }> $records
     * @param array<string, true> $completed
     * @param array<string, true> $incomplete
     */
    public function storeRetryState(
        int $pageUid,
        string $siteIdentifier,
        array $records,
        array $completed,
        BackendUserAuthentication $user,
        array $incomplete = [],
    ): string {
        $token = bin2hex(random_bytes(16));
        $this->cache->set(self::CACHE_PREFIX . $token, [
            'kind' => self::KIND_RETRY,
            'userUid' => Value::int($user->user['uid'] ?? null),
            'pageUid' => $pageUid,
            'siteIdentifier' => $siteIdentifier,
            'expires' => time() + self::TTL,
            'records' => $records,
            'completed' => $completed,
            'incomplete' => $incomplete,
        ], [], self::TTL);

        return $token;
    }

    /**
     * Loads a previously stored snapshot or retry state if valid and owned by `$user`.
     *
     * @return array{
     *     kind: string,
     *     pageUid: int,
     *     siteIdentifier: string,
     *     records: list<array{
     *         table: string,
     *         uid: int,
     *         pageId: int,
     *         siteIdentifier: string,
     *         isNew: bool,
     *         changedFields: list<string>|null,
     *         childChangedFields: array<string, array<int, list<string>|null>>,
     *         fileColumns: list<string>,
     *         preLiveChildUids: array<string, list<int>>,
     *         fileReferenceSnapshots: array<int, array{uid_local: int, crop: string, autoplay: int, fieldname: string}>
     *     }>,
     *     completed: array<string, true>,
     *     incomplete: array<string, true>
     * }|null
     */
    public function load(string $token, BackendUserAuthentication $user): ?array
    {
        $cached = $this->loadRaw($token, $user);
        if ($cached === null) {
            return null;
        }
        $records = $cached['records'] ?? null;
        if (!is_array($records) || $records === []) {
            return null;
        }
        $completed = [];
        foreach (is_array($cached['completed'] ?? null) ? $cached['completed'] : [] as $k => $v) {
            if (is_string($k) && $v === true) {
                $completed[$k] = true;
            }
        }
        $incomplete = [];
        foreach (is_array($cached['incomplete'] ?? null) ? $cached['incomplete'] : [] as $k => $v) {
            if (is_string($k) && $v === true) {
                $incomplete[$k] = true;
            }
        }
        $kind = Value::string($cached['kind'] ?? self::KIND_SNAPSHOT);

        /** @var list<array{table: string, uid: int, pageId: int, siteIdentifier: string, isNew: bool, changedFields: list<string>|null, childChangedFields: array<string, array<int, list<string>|null>>, fileColumns: list<string>, preLiveChildUids: array<string, list<int>>, fileReferenceSnapshots: array<int, array{uid_local: int, crop: string, autoplay: int, fieldname: string}>}> $records */
        return [
            'kind' => $kind !== '' ? $kind : self::KIND_SNAPSHOT,
            'pageUid' => Value::int($cached['pageUid'] ?? null),
            'siteIdentifier' => Value::string($cached['siteIdentifier'] ?? null),
            'records' => array_values($records),
            'completed' => $completed,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * Marks a `(table, liveUid, languageUid)` tuple as having been localized
     * in-progress so a `missing`-mode retry resumes finishing its parent/child
     * writes instead of skipping it as already existing.
     */
    public function markIncomplete(
        string $token,
        BackendUserAuthentication $user,
        string $table,
        int $liveUid,
        int $languageUid,
    ): void {
        $cached = $this->loadRaw($token, $user);
        if ($cached === null) {
            return;
        }
        $incomplete = is_array($cached['incomplete'] ?? null) ? $cached['incomplete'] : [];
        $key = self::completionKey($table, $liveUid, $languageUid);
        if (($incomplete[$key] ?? false) === true) {
            return;
        }
        $incomplete[$key] = true;
        $cached['incomplete'] = $incomplete;
        $remainingTtl = max(1, Value::int($cached['expires'] ?? null) - time());
        $this->cache->set(self::CACHE_PREFIX . $token, $cached, [], $remainingTtl);
    }

    /**
     * Clears an `incomplete` marker once a previously localized record (such
     * as an implicit parent page) finishes its writes.
     */
    public function clearIncomplete(
        string $token,
        BackendUserAuthentication $user,
        string $table,
        int $liveUid,
        int $languageUid,
    ): void {
        $cached = $this->loadRaw($token, $user);
        if ($cached === null) {
            return;
        }
        $incomplete = is_array($cached['incomplete'] ?? null) ? $cached['incomplete'] : [];
        $key = self::completionKey($table, $liveUid, $languageUid);
        if (!isset($incomplete[$key])) {
            return;
        }
        unset($incomplete[$key]);
        $cached['incomplete'] = $incomplete;
        $remainingTtl = max(1, Value::int($cached['expires'] ?? null) - time());
        $this->cache->set(self::CACHE_PREFIX . $token, $cached, [], $remainingTtl);
    }

    /**
     * Marks a `(table, liveUid, languageUid)` tuple as completed (and clears
     * any `incomplete` marker) in the cached snapshot/retry entry so retrying
     * failed languages skips succeeded work.
     */
    public function markCompleted(
        string $token,
        BackendUserAuthentication $user,
        string $table,
        int $liveUid,
        int $languageUid,
    ): void {
        $cached = $this->loadRaw($token, $user);
        if ($cached === null) {
            return;
        }
        $completed = is_array($cached['completed'] ?? null) ? $cached['completed'] : [];
        $incomplete = is_array($cached['incomplete'] ?? null) ? $cached['incomplete'] : [];
        $key = self::completionKey($table, $liveUid, $languageUid);
        if (($completed[$key] ?? false) === true && !isset($incomplete[$key])) {
            return;
        }
        $completed[$key] = true;
        unset($incomplete[$key]);
        $cached['completed'] = $completed;
        $cached['incomplete'] = $incomplete;
        $remainingTtl = max(1, Value::int($cached['expires'] ?? null) - time());
        $this->cache->set(self::CACHE_PREFIX . $token, $cached, [], $remainingTtl);
    }

    public static function completionKey(string $table, int $liveUid, int $languageUid): string
    {
        return $table . ':' . $liveUid . ':' . $languageUid;
    }

    /**
     * Fetches ordered live default-language child rows (`t3ver_wsid = 0`,
     * `deleted = 0`) for a `file`/`inline` relation column.
     *
     * @param array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string} $meta
     * @return list<array<string, mixed>>
     */
    public function fetchLiveDefaultChildren(string $parentTable, int $parentLiveUid, array $meta): array
    {
        $foreignTable = $meta['foreignTable'];
        if ($parentLiveUid <= 0 || !$this->tcaSchemaFactory->has($foreignTable)) {
            return [];
        }
        $schema = $this->tcaSchemaFactory->get($foreignTable);
        if (!$schema->isLanguageAware()) {
            return [];
        }
        $langCap = $schema->getCapability(TcaSchemaCapability::Language);
        $langField = $langCap->getLanguageField()->getName();
        $parentPointer = $langCap->getTranslationOriginPointerField()->getName();

        $qb = $this->connectionPool->getQueryBuilderForTable($foreignTable);
        $qb->getRestrictions()->removeAll();
        $constraints = [
            $qb->expr()->eq($meta['foreignField'], $qb->createNamedParameter($parentLiveUid, Connection::PARAM_INT)),
            $qb->expr()->eq($langField, $qb->createNamedParameter(0, Connection::PARAM_INT)),
            $qb->expr()->eq($parentPointer, $qb->createNamedParameter(0, Connection::PARAM_INT)),
        ];
        if ($meta['foreignTableField'] !== '') {
            $constraints[] = $qb->expr()->eq($meta['foreignTableField'], $qb->createNamedParameter($parentTable));
        }
        foreach ($meta['foreignMatchFields'] as $matchField => $matchValue) {
            $constraints[] = $qb->expr()->eq($matchField, $qb->createNamedParameter($matchValue));
        }
        if ($schema->isWorkspaceAware()) {
            $constraints[] = $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT));
        }
        $deletedField = $this->schemaInspector->softDeleteField($foreignTable);
        if ($deletedField !== null) {
            $constraints[] = $qb->expr()->eq($deletedField, $qb->createNamedParameter(0, Connection::PARAM_INT));
        }

        $qb->select('*')->from($foreignTable)->where(...$constraints);
        if ($meta['foreignSortby'] !== '') {
            $qb->orderBy($meta['foreignSortby'], 'ASC');
        }
        $qb->addOrderBy('uid', 'ASC');

        return array_map(Value::stringKeyArray(...), $qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadRaw(string $token, BackendUserAuthentication $user): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $cached = $this->cache->get(self::CACHE_PREFIX . $token);
        if (!is_array($cached)) {
            return null;
        }
        if (Value::int($cached['userUid'] ?? null) !== Value::int($user->user['uid'] ?? null)) {
            return null;
        }
        if (Value::int($cached['expires'] ?? null) <= time()) {
            return null;
        }

        return Value::stringKeyArray($cached);
    }

    /**
     * @param list<string> $eligibleFields
     * @param array<string, array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string}> $relationColumns
     * @return list<string>
     */
    private function changedRelationColumns(WorkspaceChange $entry, array $eligibleFields, array $relationColumns): array
    {
        if ($relationColumns === []) {
            return [];
        }
        if ($entry->kind() === ChangeKind::New) {
            return array_keys($relationColumns);
        }
        $changed = [];
        foreach ($eligibleFields as $field) {
            if (isset($relationColumns[$field])) {
                $changed[] = $field;
            }
        }
        foreach (array_keys($entry->changedFields) as $field) {
            if (isset($relationColumns[$field])) {
                $changed[] = $field;
            }
        }

        return array_values(array_unique($changed));
    }
}
