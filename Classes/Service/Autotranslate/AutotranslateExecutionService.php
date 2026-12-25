<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Service\Autotranslate;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\WebconEasyWorkspace\Service\LocalizationService;
use Webconsulting\WebconEasyWorkspace\Service\RecordSchemaInspector;
use Webconsulting\WebconEasyWorkspace\Service\WorkspaceRevision;
use Webconsulting\WebconEasyWorkspace\Utility\Value;

/**
 * Runs post-publish and standalone ("Translate all languages") translations
 * in Live workspace context (`workspace = 0`) with EXT:autotranslate's
 * DataHandler hook suspended.
 *
 * Uses vendor's `TranslationProviderFactory` strictly for pure text translation
 * ({@see AutotranslateGatewayInterface::translateTexts()}) and routes EVERY
 * TYPO3 record localization, child synchronization, orphan deletion, slug
 * update and text update through Easy Workspace's single Core `DataHandler`
 * choke point — guaranteeing:
 *  - strict live-only queries (`t3ver_wsid = 0`, never touching unpublished
 *    workspace children);
 *  - strict site-identity revalidation on every record's live PID (never
 *    allowing cross-site records or cross-site API-key fallback);
 *  - full preflight across the record, its existing target translation,
 *    permitted live children and target-side orphans (permissions, `editlock`,
 *    `autotranslate_exclude`, `non_exclude_fields`, file mounts and active
 *    workspace drafts in ANY workspace);
 *  - zero `fieldsToCopy` overwrites (`hidden`, untouched `pi_flexform`) and
 *    zero unrelated `select`/`group`/`category` relation overwrites;
 *  - strict snapshot requirement in `changed` mode;
 *  - read-only `sys_file_metadata` inheritance notes (never touching
 *    unrequested languages);
 *  - `DataHandler::$errorLog` checking and independent mutation tracking for
 *    page cache flush + `WorkspaceRevision::bump(0)`;
 *  - user-bound completion/retry tokens for both snapshot and standalone runs.
 */
final readonly class AutotranslateExecutionService
{
    public const string MODE_CHANGED = 'changed';
    public const string MODE_MISSING = 'missing';
    public const string MODE_ALL = 'all';

    public function __construct(
        private AutotranslateGatewayInterface $gateway,
        private AutotranslateAvailabilityService $availabilityService,
        private PrePublishTranslationSnapshotService $snapshotService,
        private RecordFieldTranslator $fieldTranslator,
        private ConnectionPool $connectionPool,
        private TcaSchemaFactory $tcaSchemaFactory,
        private RecordSchemaInspector $schemaInspector,
        private ResourceFactory $resourceFactory,
        private Context $context,
        private WorkspaceRevision $workspaceRevision,
        private LocalizationService $localizationService,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param list<int> $requestedLanguageIds
     * @param list<array{table: string, uid: int}> $explicitRecords
     * @param array<string, mixed> $config
     * @return array{
     *     status: int,
     *     ok: bool,
     *     partial: bool,
     *     mode: string,
     *     pageUid: int,
     *     error?: string,
     *     retryToken?: string,
     *     translated: list<array{languageUid: int, code: string, title: string, records: int, fields: int}>,
     *     skipped: list<array{languageUid: int, code: string, title: string, records: int, reasons: list<string>}>,
     *     failed: list<array{languageUid: int, code: string, title: string, error: string, records: list<array{table: string, uid: int}>}>,
     *     notes: list<string>
     * }
     */
    public function execute(
        int $pageUid,
        array $requestedLanguageIds,
        string $mode,
        ?string $snapshotToken,
        array $explicitRecords,
        BackendUserAuthentication $user,
        array $config,
    ): array {
        if (!($config['enabled'] ?? true)) {
            return $this->errorResult(403, $mode, $pageUid, $this->localizationService->translate('error.disabled'));
        }
        if (!($config['enableAutotranslate'] ?? true)) {
            return $this->errorResult(403, $mode, $pageUid, $this->localizationService->translate('translate.error.disabled'));
        }
        if (!$this->gateway->isAvailable()) {
            return $this->errorResult(400, $mode, $pageUid, $this->localizationService->translate('translate.error.unavailable'));
        }
        if (!$this->availabilityService->canEditLiveWorkspace($user)) {
            return $this->errorResult(403, $mode, $pageUid, $this->localizationService->translate('translate.error.noLiveAccess'));
        }
        if (!in_array($mode, [self::MODE_CHANGED, self::MODE_MISSING, self::MODE_ALL], true)) {
            return $this->errorResult(400, $mode, $pageUid, $this->localizationService->translate('translate.error.invalidMode'));
        }
        if ($pageUid <= 0) {
            return $this->errorResult(400, $mode, $pageUid, $this->localizationService->translate('error.missingPageUid'));
        }

        $site = $this->availabilityService->findSite($pageUid);
        if ($site === null || !$this->gateway->isConfiguredForSite($site)) {
            return $this->errorResult(400, $mode, $pageUid, $this->localizationService->translate('translate.error.notConfigured'));
        }

        $allowedLanguages = $this->availabilityService->targetLanguagesForSite($site, $user);
        if ($allowedLanguages === []) {
            return $this->errorResult(403, $mode, $pageUid, $this->localizationService->translate('translate.error.noLanguages'));
        }

        $targetLanguages = [];
        $uniqueRequested = array_values(array_unique(array_filter(array_map(intval(...), $requestedLanguageIds), static fn(int $id): bool => $id > 0)));
        if ($uniqueRequested === []) {
            return $this->errorResult(400, $mode, $pageUid, $this->localizationService->translate('translate.error.noLanguages'));
        }
        foreach ($uniqueRequested as $langId) {
            if (!isset($allowedLanguages[$langId])) {
                return $this->errorResult(403, $mode, $pageUid, $this->localizationService->translate('error.accessDenied'));
            }
            $targetLanguages[$langId] = $allowedLanguages[$langId];
        }

        $resolved = $this->resolveWorkItems($pageUid, $mode, $snapshotToken, $explicitRecords, $site, $user);
        if (isset($resolved['error'])) {
            return $this->errorResult($resolved['status'], $mode, $pageUid, $resolved['error']);
        }
        $workItems = $resolved['items'];
        $completedMap = $resolved['completed'];
        $incompleteMap = $resolved['incomplete'];
        $activeToken = $resolved['token'];

        if ($workItems === []) {
            return [
                'status' => 200,
                'ok' => true,
                'partial' => false,
                'mode' => $mode,
                'pageUid' => $pageUid,
                'translated' => [],
                'skipped' => [],
                'failed' => [],
                'notes' => [$this->localizationService->translate('translate.note.nothingToTranslate')],
            ];
        }

        $workItems = $this->sortWorkItems($workItems);
        $workItemPageUids = [];
        foreach ($workItems as $wi) {
            if ($wi['table'] === 'pages') {
                $workItemPageUids[$wi['uid']] = true;
            }
        }
        $authorizedSiteIdentifier = $site->getIdentifier();

        return $this->runInLiveContext($user, function () use (
            $pageUid,
            $authorizedSiteIdentifier,
            $targetLanguages,
            $mode,
            $workItems,
            $workItemPageUids,
            $completedMap,
            $incompleteMap,
            $activeToken,
            $user,
        ): array {
            $translated = [];
            $skipped = [];
            $failed = [];
            $notes = [];
            $mutatedPageUids = [];

            foreach ($targetLanguages as $langId => $langMeta) {
                $langTranslatedRecords = 0;
                $langTranslatedFields = 0;
                $langSkippedRecords = 0;
                $langSkippedReasons = [];
                $langFailedRecords = [];
                $langErrors = [];

                foreach ($workItems as $item) {
                    $table = $item['table'];
                    $liveUid = $item['uid'];

                    $completionKey = PrePublishTranslationSnapshotService::completionKey($table, $liveUid, $langId);
                    if ($activeToken !== null && isset($completedMap[$completionKey])) {
                        continue;
                    }
                    $isIncompleteResume = isset($incompleteMap[$completionKey]);

                    $record = $this->availabilityService->fetchLiveDefaultRecord($table, $liveUid);
                    if ($record === null || Value::int($record['autotranslate_exclude'] ?? null) === 1) {
                        ++$langSkippedRecords;
                        continue;
                    }

                    // Re-derive actual live PID & site identity and revalidate site credentials + language access.
                    $livePageId = $table === 'pages' ? $liveUid : Value::int($record['pid'] ?? null);
                    $recordSite = $this->availabilityService->findSite($livePageId);
                    if ($recordSite === null
                        || $recordSite->getIdentifier() !== $authorizedSiteIdentifier
                        || $recordSite->getIdentifier() !== $item['siteIdentifier']
                        || !$this->gateway->isConfiguredForSite($recordSite)
                        || !isset($this->availabilityService->targetLanguagesForSite($recordSite, $user)[$langId])
                    ) {
                        ++$langSkippedRecords;
                        $langSkippedReasons[] = $this->localizationService->translate('translate.skip.noPermission', ['code' => $langMeta['code']]);
                        continue;
                    }

                    $existingUid = $this->availabilityService->findLiveTranslationUid($table, $liveUid, $langId);

                    // 1. Missing-only mode skips already-translated records, UNLESS a previous
                    //    attempt created the localization shell and failed before finishing writes.
                    if ($mode === self::MODE_MISSING && $existingUid > 0 && !$isIncompleteResume) {
                        ++$langSkippedRecords;
                        $langSkippedReasons[] = $this->localizationService->translate('translate.skip.exists', ['code' => $langMeta['code']]);
                        continue;
                    }

                    // 2. Free-mode guard: never create silent connected duplicates alongside free-mode records.
                    if ($table !== 'pages' && $existingUid === 0 && $this->availabilityService->hasFreeModeRecordsOnPage($table, $livePageId, $langId)) {
                        ++$langSkippedRecords;
                        $langSkippedReasons[] = $this->localizationService->translate('translate.skip.freeMode', ['code' => $langMeta['code']]);
                        continue;
                    }

                    // Resuming an incomplete creation in `missing` or `changed` mode translates all
                    // configured parent and child fields so no half-localized shell is left behind.
                    $effectiveMode = (($mode === self::MODE_MISSING || $mode === self::MODE_CHANGED) && $isIncompleteResume)
                        ? self::MODE_ALL
                        : $mode;

                    // 3. Preflight parent record + existing translation + live children permissions & drafts.
                    $preflightSkip = $this->preflightRecord(
                        $table,
                        $liveUid,
                        $record,
                        $existingUid,
                        $livePageId,
                        $langId,
                        $langMeta['code'],
                        $effectiveMode,
                        $effectiveMode === self::MODE_CHANGED && $existingUid > 0 ? $item['changedFields'] : null,
                        $item['fileColumns'],
                        $user,
                        $incompleteMap,
                    );
                    if ($preflightSkip !== null) {
                        ++$langSkippedRecords;
                        $langSkippedReasons[] = $preflightSkip;
                        continue;
                    }

                    // 4. Page-before-content: ensure parent page exists live first (with full child safeguards);
                    //    surface runtime errors as failures and never mask an incomplete page work item!
                    if ($table !== 'pages' && $livePageId > 0) {
                        $parentOutcome = $this->ensureParentPageTranslated(
                            $recordSite,
                            $livePageId,
                            $langId,
                            $langMeta['code'],
                            $user,
                            $mutatedPageUids,
                            $incompleteMap,
                            $activeToken,
                            isset($workItemPageUids[$livePageId]),
                        );
                        if ($parentOutcome['status'] === 'skip') {
                            ++$langSkippedRecords;
                            $langSkippedReasons[] = $parentOutcome['message'];
                            continue;
                        }
                        if ($parentOutcome['status'] === 'error') {
                            $langFailedRecords[] = ['table' => 'pages', 'uid' => $livePageId];
                            $langErrors[] = $parentOutcome['message'];
                            continue;
                        }
                    }

                    // 5. Translate & persist through Easy Workspace's single Core DataHandler choke point.
                    $markLocalizedIncomplete = function () use (&$incompleteMap, $completionKey, $activeToken, $user, $table, $liveUid, $langId): void {
                        $incompleteMap[$completionKey] = true;
                        if ($activeToken !== null) {
                            $this->snapshotService->markIncomplete($activeToken, $user, $table, $liveUid, $langId);
                        }
                    };
                    try {
                        $recordOutcome = $existingUid === 0
                            ? $this->createAndTranslateRecord(
                                $recordSite,
                                $livePageId,
                                $table,
                                $liveUid,
                                $record,
                                $langId,
                                $langMeta['code'],
                                $user,
                                $mutatedPageUids,
                                $markLocalizedIncomplete,
                            )
                            : $this->updateExistingTranslation(
                                $recordSite,
                                $livePageId,
                                $item,
                                $record,
                                $existingUid,
                                $langId,
                                $langMeta['code'],
                                $effectiveMode,
                                $user,
                                $mutatedPageUids,
                                $incompleteMap,
                                $activeToken,
                            );
                    } catch (\Throwable $exception) {
                        $this->logger->error('Easy Workspace autotranslate failed for {table}:{uid} in language {lang}: {error}', [
                            'table' => $table,
                            'uid' => $liveUid,
                            'lang' => $langId,
                            'error' => $exception->getMessage(),
                        ]);
                        $langFailedRecords[] = ['table' => $table, 'uid' => $liveUid];
                        $langErrors[] = $exception->getMessage();
                        continue;
                    }

                    if ($recordOutcome['skipReasons'] !== []) {
                        $langSkippedReasons = [...$langSkippedReasons, ...$recordOutcome['skipReasons']];
                    }

                    if ($recordOutcome['errors'] !== []) {
                        $langFailedRecords[] = ['table' => $table, 'uid' => $liveUid];
                        $langErrors = [...$langErrors, ...$recordOutcome['errors']];
                        if ($recordOutcome['translatedFields'] > 0) {
                            ++$langTranslatedRecords;
                            $langTranslatedFields += $recordOutcome['translatedFields'];
                        }
                        continue;
                    }

                    if ($recordOutcome['changed']) {
                        ++$langTranslatedRecords;
                        $langTranslatedFields += $recordOutcome['translatedFields'];
                        $completedMap[$completionKey] = true;
                        unset($incompleteMap[$completionKey]);
                        if ($activeToken !== null) {
                            $this->snapshotService->markCompleted($activeToken, $user, $table, $liveUid, $langId);
                        }

                        $translatedUid = $recordOutcome['translatedUid'];
                        if ($translatedUid > 0) {
                            $note = $this->inspectInheritedFileMetadata($table, $translatedUid, $langId);
                            if ($note !== null) {
                                $notes[$note] = $note;
                            }
                        }
                    } else {
                        ++$langSkippedRecords;
                    }
                }

                if ($langTranslatedRecords > 0) {
                    $translated[] = [
                        'languageUid' => $langId,
                        'code' => $langMeta['code'],
                        'title' => $langMeta['title'],
                        'records' => $langTranslatedRecords,
                        'fields' => $langTranslatedFields,
                    ];
                }
                if ($langFailedRecords !== []) {
                    $failed[] = [
                        'languageUid' => $langId,
                        'code' => $langMeta['code'],
                        'title' => $langMeta['title'],
                        'error' => implode('; ', array_values(array_unique($langErrors))),
                        'records' => $langFailedRecords,
                    ];
                } elseif ($langSkippedRecords > 0 && $langTranslatedRecords === 0) {
                    $skipped[] = [
                        'languageUid' => $langId,
                        'code' => $langMeta['code'],
                        'title' => $langMeta['title'],
                        'records' => $langSkippedRecords,
                        'reasons' => array_values(array_unique($langSkippedReasons)),
                    ];
                } elseif ($langSkippedReasons !== []) {
                    $skipped[] = [
                        'languageUid' => $langId,
                        'code' => $langMeta['code'],
                        'title' => $langMeta['title'],
                        'records' => $langSkippedRecords,
                        'reasons' => array_values(array_unique($langSkippedReasons)),
                    ];
                }
            }

            // Always flush caches & bump Live revision when ANY DataHandler mutation occurred,
            // even if a later record or language failed.
            if ($mutatedPageUids !== []) {
                $this->flushPageCaches(array_keys($mutatedPageUids), $user);
                $this->workspaceRevision->bump(0);
            }

            $response = [
                'status' => 200,
                'ok' => $failed === [],
                'partial' => $failed !== [] && $translated !== [],
                'mode' => $mode,
                'pageUid' => $pageUid,
                'translated' => $translated,
                'skipped' => $skipped,
                'failed' => $failed,
                'notes' => array_values($notes),
            ];

            // Persist a retry token on failures even for standalone runs so retrying skips succeeded
            // records and resumes any incomplete localizations in `missing` mode.
            if ($failed !== []) {
                $response['retryToken'] = $activeToken ?? $this->snapshotService->storeRetryState(
                    $pageUid,
                    $authorizedSiteIdentifier,
                    $workItems,
                    $completedMap,
                    $user,
                    $incompleteMap,
                );
            }

            return $response;
        });
    }

    /**
     * Single Core `DataHandler` choke point for every Live write.
     *
     * Automatically sets `l10n_state = custom` for any `allowLanguageSynchronization`
     * column being written on a localized record, checks `$dataHandler->errorLog`,
     * and marks `$mutatedPageUids[$pageUid] = true` whenever any write runs.
     *
     * @param array<string, array<int|string, array<string, mixed>>> $datamap
     * @param array<string, array<int, array<string, mixed>>> $cmdmap
     * @param array<int, true> $mutatedPageUids
     * @return array{errors: list<string>, copyMappingArray: array<string, array<int|string, int>>}
     */
    private function executeDataHandler(
        array $datamap,
        array $cmdmap,
        BackendUserAuthentication $user,
        int $pageUid,
        array &$mutatedPageUids,
    ): array {
        if ($datamap === [] && $cmdmap === []) {
            return ['errors' => [], 'copyMappingArray' => []];
        }

        $datamap = $this->applyCustomL10nStateToDatamap($datamap);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($datamap, $cmdmap, $user);
        if ($datamap !== []) {
            $dataHandler->process_datamap();
        }
        if ($cmdmap !== []) {
            $dataHandler->process_cmdmap();
        }
        if ($pageUid > 0) {
            $mutatedPageUids[$pageUid] = true;
        }

        $errors = array_values(array_filter($dataHandler->errorLog, is_string(...)));
        if ($errors !== []) {
            $this->logger->error('Easy Workspace autotranslate DataHandler write reported errors on page {pageUid}: {errors}', [
                'pageUid' => $pageUid,
                'errors' => implode('; ', $errors),
            ]);
        }

        /** @var array<string, array<int|string, int>> $mapping */
        $mapping = $dataHandler->copyMappingArray_merged !== []
            ? $dataHandler->copyMappingArray_merged
            : $dataHandler->copyMappingArray;

        return [
            'errors' => $errors,
            'copyMappingArray' => $mapping,
        ];
    }

    /**
     * Ensures translated values written to `allowLanguageSynchronization` columns
     * on localized records mark `l10n_state[$field] = 'custom'` so TYPO3 Core's
     * DataMapProcessor does not strip them.
     *
     * @param array<string, array<int|string, array<string, mixed>>> $datamap
     * @return array<string, array<int|string, array<string, mixed>>>
     */
    private function applyCustomL10nStateToDatamap(array $datamap): array
    {
        foreach ($datamap as $table => $records) {
            if (!$this->tcaSchemaFactory->has($table)) {
                continue;
            }
            $schema = $this->tcaSchemaFactory->get($table);
            if (!$schema->isLanguageAware()) {
                continue;
            }
            $allowSyncFields = [];
            foreach ($schema->getFields() as $field) {
                if (!empty($field->getConfiguration()['behaviour']['allowLanguageSynchronization'])) {
                    $allowSyncFields[$field->getName()] = true;
                }
            }
            if ($allowSyncFields === []) {
                continue;
            }
            foreach ($records as $uid => $fields) {
                $customStates = [];
                foreach (array_keys($fields) as $fieldName) {
                    if (isset($allowSyncFields[$fieldName])) {
                        $customStates[$fieldName] = 'custom';
                    }
                }
                if ($customStates !== []) {
                    $existingState = is_array($fields['l10n_state'] ?? null) ? $fields['l10n_state'] : [];
                    $datamap[$table][$uid]['l10n_state'] = array_merge($existingState, $customStates);
                }
            }
        }

        return $datamap;
    }

    /**
     * Creates a missing localization in `$langId` and translates its configured
     * text fields + permitted non-excluded live children via Core `DataHandler`.
     *
     * Translates parent text fields BEFORE invoking `localize` so a provider
     * error leaves zero partially created records behind.
     *
     * @param array<string, mixed> $sourceRow
     * @param array<int, true> $mutatedPageUids
     * @param \Closure(): void $onLocalized
     * @return array{changed: bool, translatedFields: int, translatedUid: int, errors: list<string>, skipReasons: list<string>}
     */
    private function createAndTranslateRecord(
        Site $site,
        int $livePageId,
        string $table,
        int $liveUid,
        array $sourceRow,
        int $langId,
        string $langCode,
        BackendUserAuthentication $user,
        array &$mutatedPageUids,
        \Closure $onLocalized,
    ): array {
        $configuredMainFields = Value::int($sourceRow['autotranslate_exclude'] ?? null) === 1
            ? []
            : ($this->gateway->translationTextfields($livePageId, $table) ?? []);

        // 1. Translate parent text fields FIRST (before mutating the DB via localize).
        $translatedParent = $this->fieldTranslator->translateFields(
            $site,
            $livePageId,
            $table,
            $sourceRow,
            $configuredMainFields,
            $langId,
        );

        // 2. Localize parent via Core DataHandler.
        $locResult = $this->executeDataHandler(
            [],
            [$table => [$liveUid => ['localize' => $langId]]],
            $user,
            $livePageId,
            $mutatedPageUids,
        );
        $localizedUid = $this->availabilityService->findLiveTranslationUid($table, $liveUid, $langId);
        if ($localizedUid > 0) {
            // Mark localization in-progress immediately — even if DataHandler reported an
            // error after partially creating the target row — so retries complete it.
            $onLocalized();
        }
        if ($locResult['errors'] !== []) {
            return [
                'changed' => $localizedUid > 0,
                'translatedFields' => 0,
                'translatedUid' => $localizedUid,
                'errors' => $locResult['errors'],
                'skipReasons' => [],
            ];
        }
        if ($localizedUid <= 0) {
            return [
                'changed' => false,
                'translatedFields' => 0,
                'translatedUid' => 0,
                'errors' => [sprintf('TYPO3 could not localize %s:%d into language %d.', $table, $liveUid, $langId)],
                'skipReasons' => [],
            ];
        }

        // 3. Remove any auto-copied child on THIS localized parent whose default source has autotranslate_exclude=1
        //    (scoped strictly to `$localizedUid` via relation metadata).
        $childErrors = [];
        $childSkipReasons = [];
        $relationColumns = $this->availabilityService->languageAwareFileAndInlineColumns($table);
        $translatableColumns = $this->translatableRelationColumns($livePageId, $table);
        foreach ($relationColumns as $columnName => $meta) {
            $childTable = $meta['foreignTable'];
            if (!$user->check('tables_modify', $childTable)) {
                continue;
            }
            $defaultChildren = $this->snapshotService->fetchLiveDefaultChildren($table, $liveUid, $meta);
            $excludedDeleteCmd = [];
            foreach ($defaultChildren as $defaultChild) {
                $childUid = Value::int($defaultChild['uid'] ?? null);
                if ($childUid <= 0 || Value::int($defaultChild['autotranslate_exclude'] ?? null) !== 1) {
                    continue;
                }
                $translatedChildUid = $this->findScopedChildTranslationUid($table, $localizedUid, $childUid, $langId, $meta);
                if ($translatedChildUid > 0) {
                    $excludedDeleteCmd[$childTable][$translatedChildUid] = ['delete' => 1];
                }
            }
            if ($excludedDeleteCmd !== []) {
                $del = $this->executeDataHandler([], $excludedDeleteCmd, $user, $livePageId, $mutatedPageUids);
                $childErrors = [...$childErrors, ...$del['errors']];
                if ($del['errors'] === [] && $this->canEditFields($table, [$columnName], $user)) {
                    $remaining = $this->fetchLiveTranslatedChildRows($table, $localizedUid, $langId, $meta);
                    $remainingUids = array_values(array_map(static fn(array $r): int => $r['uid'], $remaining));
                    $countSync = $this->executeDataHandler(
                        [$table => [$localizedUid => [$columnName => implode(',', $remainingUids)]]],
                        [],
                        $user,
                        $livePageId,
                        $mutatedPageUids,
                    );
                    $childErrors = [...$childErrors, ...$countSync['errors']];
                }
            }
        }

        $translatedFieldsCount = $translatedParent['translatedCount'];
        $parentUpdates = $translatedParent['fields'];

        // 4. Write translated parent fields + localized slug.
        if ($table === 'pages') {
            $localizedPageRow = $this->fetchLiveRowByUid('pages', $localizedUid);
            if ($localizedPageRow !== null) {
                $slug = $this->fieldTranslator->generateLocalizedPageSlug(
                    array_merge($localizedPageRow, $parentUpdates),
                    $site,
                    $parentUpdates,
                    true,
                    $user,
                );
                if ($slug !== null) {
                    $parentUpdates['slug'] = $slug;
                }
            }
        }

        if ($parentUpdates !== []) {
            $updateResult = $this->executeDataHandler(
                [$table => [$localizedUid => $parentUpdates]],
                [],
                $user,
                $livePageId,
                $mutatedPageUids,
            );
            if ($updateResult['errors'] !== []) {
                return [
                    'changed' => true,
                    'translatedFields' => $translatedFieldsCount,
                    'translatedUid' => $localizedUid,
                    'errors' => array_values(array_unique([...$childErrors, ...$updateResult['errors']])),
                    'skipReasons' => [],
                ];
            }
        }

        // 5. Translate permitted non-excluded children scoped strictly to THIS localized parent.
        foreach ($translatableColumns as $meta) {
            $childTable = $meta['foreignTable'];
            if (!$user->check('tables_modify', $childTable)) {
                continue;
            }
            $defaultChildren = $this->snapshotService->fetchLiveDefaultChildren($table, $liveUid, $meta);
            $childTextFields = $this->gateway->translationTextfields($livePageId, $childTable) ?? [];
            if ($childTextFields === []) {
                continue;
            }
            foreach ($defaultChildren as $defaultChild) {
                $childUid = Value::int($defaultChild['uid'] ?? null);
                if ($childUid <= 0 || Value::int($defaultChild['autotranslate_exclude'] ?? null) === 1) {
                    continue;
                }
                $translatedChildRow = $this->fetchScopedChildTranslationRow($table, $localizedUid, $childUid, $langId, $meta);
                $translatedChildUid = $translatedChildRow !== null ? Value::int($translatedChildRow['uid'] ?? null) : 0;
                if ($translatedChildUid <= 0) {
                    continue;
                }
                $childSkip = $this->preflightSingleChild($childTable, $childUid, $defaultChild, $translatedChildUid, $livePageId, $langId, $langCode, $childTextFields, $user);
                if ($childSkip !== null) {
                    $childSkipReasons[] = $childSkip;
                    continue;
                }
                $translatedChild = $this->fieldTranslator->translateFields(
                    $site,
                    $livePageId,
                    $childTable,
                    $defaultChild,
                    $childTextFields,
                    $langId,
                    $translatedChildRow,
                );
                if ($translatedChild['fields'] !== []) {
                    $childUpdate = $this->executeDataHandler(
                        [$childTable => [$translatedChildUid => $translatedChild['fields']]],
                        [],
                        $user,
                        $livePageId,
                        $mutatedPageUids,
                    );
                    if ($childUpdate['errors'] !== []) {
                        $childErrors = [...$childErrors, ...$childUpdate['errors']];
                    } else {
                        $translatedFieldsCount += $translatedChild['translatedCount'];
                    }
                }
            }
        }

        return [
            'changed' => true,
            'translatedFields' => $translatedFieldsCount,
            'translatedUid' => $localizedUid,
            'errors' => array_values(array_unique($childErrors)),
            'skipReasons' => array_values(array_unique($childSkipReasons)),
        ];
    }

    /**
     * Updates an existing connected translation (`$existingUid > 0`) in
     * `changed` or `all` mode strictly via Core `DataHandler`:
     *  - synchronizes permitted non-excluded live children & permitted orphans;
     *  - propagates replaced `uid_local`/`crop`/`autoplay` non-destructively;
     *  - translates ONLY the exact changed fields (`changed` mode) or configured
     *    textfields (`all` mode) on parent and permitted live children, never
     *    touching `fieldsToCopy` (`hidden`, untouched `pi_flexform`), unrelated
     *    relations, or untouched sibling captions.
     *
     * @param array{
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
     * } $item
     * @param array<string, mixed> $sourceRow
     * @param array<int, true> $mutatedPageUids
     * @param array<string, true> $incompleteMap
     * @return array{changed: bool, translatedFields: int, translatedUid: int, errors: list<string>, skipReasons: list<string>}
     */
    private function updateExistingTranslation(
        Site $site,
        int $livePageId,
        array $item,
        array $sourceRow,
        int $existingUid,
        int $langId,
        string $langCode,
        string $mode,
        BackendUserAuthentication $user,
        array &$mutatedPageUids,
        array &$incompleteMap,
        ?string $activeToken,
    ): array {
        $table = $item['table'];
        $liveUid = $item['uid'];
        $errors = [];
        $skipReasons = [];
        $changed = false;
        $translatedFieldsCount = 0;

        // 1. Explicit live-only child sync + preflighted orphan deletion + non-clobbering file property sync.
        $syncResult = $this->synchronizePermittedChildren(
            $item,
            $existingUid,
            $livePageId,
            $langId,
            $langCode,
            $mode,
            $user,
            $mutatedPageUids,
            $incompleteMap,
            $activeToken,
        );
        if ($syncResult['mutated']) {
            $changed = true;
        }
        $errors = [...$errors, ...$syncResult['errors']];
        $skipReasons = [...$skipReasons, ...$syncResult['skipReasons']];
        if ($errors !== []) {
            return [
                'changed' => $changed,
                'translatedFields' => 0,
                'translatedUid' => $existingUid,
                'errors' => array_values(array_unique($errors)),
                'skipReasons' => array_values(array_unique($skipReasons)),
            ];
        }

        // 2. Translate ONLY the allowed main-record text fields (merging FlexForm leaves into existing target XML).
        $configuredMainFields = Value::int($sourceRow['autotranslate_exclude'] ?? null) === 1
            ? []
            : ($this->gateway->translationTextfields($livePageId, $table) ?? []);
        $mainCandidateFields = ($mode === self::MODE_CHANGED && $item['changedFields'] !== null)
            ? array_values(array_intersect($configuredMainFields, $item['changedFields']))
            : $configuredMainFields;

        if ($mainCandidateFields !== []) {
            $existingTargetRow = $this->fetchLiveRowByUid($table, $existingUid);
            $translatedMain = $this->fieldTranslator->translateFields(
                $site,
                $livePageId,
                $table,
                $sourceRow,
                $mainCandidateFields,
                $langId,
                $existingTargetRow,
            );
            $parentUpdates = $translatedMain['fields'];
            if ($table === 'pages' && $parentUpdates !== [] && $existingTargetRow !== null) {
                $slug = $this->fieldTranslator->generateLocalizedPageSlug(
                    array_merge($existingTargetRow, $parentUpdates),
                    $site,
                    $parentUpdates,
                    false,
                    $user,
                );
                if ($slug !== null) {
                    $parentUpdates['slug'] = $slug;
                }
            }
            if ($parentUpdates !== []) {
                $write = $this->executeDataHandler(
                    [$table => [$existingUid => $parentUpdates]],
                    [],
                    $user,
                    $livePageId,
                    $mutatedPageUids,
                );
                if ($write['errors'] !== []) {
                    $errors = [...$errors, ...$write['errors']];
                } else {
                    $changed = true;
                    $translatedFieldsCount += $translatedMain['translatedCount'];
                }
            }
        }

        // 3. Translate ONLY permitted live children attached to THIS localized parent that are
        //    newly localized, incomplete from an earlier retry, or changed (`changed` mode),
        //    or all permitted live children (`all` mode).
        $newlyLocalized = $syncResult['newlyLocalized'];
        $childChangedMap = $item['childChangedFields'];
        foreach ($newlyLocalized as $childTable => $newUids) {
            foreach ($newUids as $newUid) {
                $childChangedMap[$childTable][$newUid] = null;
            }
        }

        $relationColumns = $this->translatableRelationColumns($livePageId, $table);
        $columnsWithIncompleteChildren = $this->columnsWithIncompleteChildren($table, $liveUid, $langId, $relationColumns, $incompleteMap);
        $targetColumns = $mode === self::MODE_ALL
            ? array_keys($relationColumns)
            : array_values(array_unique(array_intersect(
                [...$item['fileColumns'], ...$syncResult['syncedColumns'], ...$columnsWithIncompleteChildren],
                array_keys($relationColumns),
            )));

        foreach ($targetColumns as $col) {
            $meta = $relationColumns[$col];
            $childTable = $meta['foreignTable'];
            $configuredChildFields = $this->gateway->translationTextfields($livePageId, $childTable) ?? [];
            if ($configuredChildFields === [] || !$user->check('tables_modify', $childTable)) {
                continue;
            }

            $liveDefaults = $this->snapshotService->fetchLiveDefaultChildren($table, $liveUid, $meta);
            foreach ($liveDefaults as $defaultChild) {
                $childUid = Value::int($defaultChild['uid'] ?? null);
                if ($childUid <= 0 || Value::int($defaultChild['autotranslate_exclude'] ?? null) === 1) {
                    continue;
                }
                $translatedChildRow = $this->fetchScopedChildTranslationRow($table, $existingUid, $childUid, $langId, $meta);
                $translatedChildUid = $translatedChildRow !== null ? Value::int($translatedChildRow['uid'] ?? null) : 0;
                if ($translatedChildUid <= 0) {
                    continue;
                }

                $childIncompleteKey = PrePublishTranslationSnapshotService::completionKey($childTable, $childUid, $langId);
                $childIsIncomplete = isset($incompleteMap[$childIncompleteKey]);

                if ($childIsIncomplete) {
                    $childFields = $configuredChildFields;
                } elseif ($mode === self::MODE_CHANGED) {
                    $childScope = array_key_exists($childUid, $childChangedMap[$childTable] ?? [])
                        ? $childChangedMap[$childTable][$childUid]
                        : [];
                    $childFields = $childScope === null
                        ? $configuredChildFields
                        : array_values(array_intersect($configuredChildFields, $childScope));
                } else {
                    $childFields = $configuredChildFields;
                }

                if ($childFields === []) {
                    continue;
                }

                $childSkip = $this->preflightSingleChild($childTable, $childUid, $defaultChild, $translatedChildUid, $livePageId, $langId, $langCode, $childFields, $user);
                if ($childSkip !== null) {
                    $skipReasons[] = $childSkip;
                    continue;
                }

                $translatedChild = $this->fieldTranslator->translateFields(
                    $site,
                    $livePageId,
                    $childTable,
                    $defaultChild,
                    $childFields,
                    $langId,
                    $translatedChildRow,
                );
                if ($translatedChild['fields'] !== []) {
                    $childWrite = $this->executeDataHandler(
                        [$childTable => [$translatedChildUid => $translatedChild['fields']]],
                        [],
                        $user,
                        $livePageId,
                        $mutatedPageUids,
                    );
                    if ($childWrite['errors'] !== []) {
                        $errors = [...$errors, ...$childWrite['errors']];
                    } else {
                        $changed = true;
                        $translatedFieldsCount += $translatedChild['translatedCount'];
                        if ($childIsIncomplete) {
                            unset($incompleteMap[$childIncompleteKey]);
                            if ($activeToken !== null) {
                                $this->snapshotService->clearIncomplete($activeToken, $user, $childTable, $childUid, $langId);
                            }
                        }
                    }
                } elseif ($childIsIncomplete) {
                    unset($incompleteMap[$childIncompleteKey]);
                    if ($activeToken !== null) {
                        $this->snapshotService->clearIncomplete($activeToken, $user, $childTable, $childUid, $langId);
                    }
                }
            }
        }

        return [
            'changed' => $changed,
            'translatedFields' => $translatedFieldsCount,
            'translatedUid' => $existingUid,
            'errors' => array_values(array_unique($errors)),
            'skipReasons' => array_values(array_unique($skipReasons)),
        ];
    }

    /**
     * Explicit, preflighted live-only child synchronization on an existing
     * connected translation (`$translationLiveUid > 0`):
     *
     *  - Never touches unpublished workspace children (`t3ver_wsid = 0` only).
     *  - Never localizes default children with `autotranslate_exclude = 1`.
     *  - Preflights every target-side orphan individually before deleting it
     *    via explicit `DataHandler` `delete` (leaving drafted, excluded,
     *    editlocked or unpermitted orphans completely intact with a skip reason!).
     *  - Uses Core `DataHandler` `inlineLocalizeSynchronize` ONLY with
     *    `'action' => ''` and explicit verified `'ids'` so Core localizes ONLY
     *    permitted non-excluded missing children and preserves sorting,
     *    translation-only items (`l10n_parent = 0`), parent counts and
     *    `sys_refindex` without ever performing blind orphan deletion!
     *  - Propagates replaced `uid_local`/`crop`/`autoplay` non-destructively.
     *
     * @param array{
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
     * } $item
     * @param array<int, true> $mutatedPageUids
     * @param array<string, true> $incompleteMap
     * @return array{syncedColumns: list<string>, mutated: bool, newlyLocalized: array<string, list<int>>, errors: list<string>, skipReasons: list<string>}
     */
    private function synchronizePermittedChildren(
        array $item,
        int $translationLiveUid,
        int $livePageId,
        int $langId,
        string $langCode,
        string $mode,
        BackendUserAuthentication $user,
        array &$mutatedPageUids,
        array &$incompleteMap,
        ?string $activeToken,
    ): array {
        $table = $item['table'];
        $defaultLiveUid = $item['uid'];

        if ($table === 'sys_file_reference' && $item['fileReferenceSnapshots'] !== [] && $user->check('tables_modify', 'sys_file_reference')) {
            $liveSelf = $this->availabilityService->fetchLiveDefaultRecord('sys_file_reference', $defaultLiveUid);
            if ($liveSelf !== null) {
                $prop = $this->propagateReplacedFileProperties(
                    [$liveSelf],
                    $item['fileReferenceSnapshots'],
                    $livePageId,
                    $langId,
                    $user,
                    $mutatedPageUids,
                    null,
                    0,
                    null,
                    $translationLiveUid,
                );

                return [
                    'syncedColumns' => $prop['mutated'] && $prop['errors'] === [] ? ['uid_local'] : [],
                    'mutated' => $prop['mutated'],
                    'newlyLocalized' => [],
                    'errors' => $prop['errors'],
                    'skipReasons' => [],
                ];
            }

            return ['syncedColumns' => [], 'mutated' => false, 'newlyLocalized' => [], 'errors' => [], 'skipReasons' => []];
        }

        $relationColumns = $this->translatableRelationColumns($livePageId, $table);
        if ($relationColumns === []) {
            return ['syncedColumns' => [], 'mutated' => false, 'newlyLocalized' => [], 'errors' => [], 'skipReasons' => []];
        }

        $targetColumns = $mode === self::MODE_ALL
            ? array_keys($relationColumns)
            : array_values(array_intersect($item['fileColumns'], array_keys($relationColumns)));
        if ($targetColumns === []) {
            return ['syncedColumns' => [], 'mutated' => false, 'newlyLocalized' => [], 'errors' => [], 'skipReasons' => []];
        }

        $syncedColumns = [];
        $mutated = false;
        $newlyLocalized = [];
        $errors = [];
        $skipReasons = [];
        $translationParentRow = $this->fetchLiveRowByUid($table, $translationLiveUid);

        foreach ($targetColumns as $column) {
            $meta = $relationColumns[$column];
            $foreignTable = $meta['foreignTable'];
            if (!$user->check('tables_modify', $foreignTable)) {
                continue;
            }

            $postDefaults = $this->snapshotService->fetchLiveDefaultChildren($table, $defaultLiveUid, $meta);
            $postDefaultByUid = [];
            $postDefaultOrder = [];
            foreach ($postDefaults as $row) {
                $uid = Value::int($row['uid'] ?? null);
                if ($uid > 0) {
                    $postDefaultByUid[$uid] = $row;
                    $postDefaultOrder[] = $uid;
                }
            }

            $targetChildren = $this->fetchLiveTranslatedChildRows($table, $translationLiveUid, $langId, $meta);
            $translatedByOrigin = [];
            $connectedOriginOrder = [];
            $orphanRows = [];
            foreach ($targetChildren as $trRow) {
                $origin = $trRow['origin'];
                if ($origin <= 0) {
                    continue; // Translation-only record: ALWAYS preserve!
                }
                if (!isset($postDefaultByUid[$origin])) {
                    $orphanRows[] = $trRow['row'];
                } else {
                    $translatedByOrigin[$origin] = $trRow['uid'];
                    $connectedOriginOrder[] = $origin;
                }
            }

            // A. Plan permitted target-side orphan deletions (pure read — zero mutations yet).
            $orphanDeleteCmd = [];
            $plannedDeletedUidSet = [];
            foreach ($orphanRows as $orphanRow) {
                $orphanUid = Value::int($orphanRow['uid'] ?? null);
                $orphanOrigin = $this->originPointerOf($foreignTable, $orphanRow);
                $orphanSkip = $this->preflightOrphanDeletion($foreignTable, $orphanUid, $orphanOrigin, $orphanRow, $livePageId, $langId, $langCode, $user);
                if ($orphanSkip !== null) {
                    $skipReasons[] = $orphanSkip;
                    continue;
                }
                $orphanDeleteCmd[$foreignTable][$orphanUid] = ['delete' => 1];
                $plannedDeletedUidSet[$orphanUid] = true;
            }

            // Compute every live target row that would remain on this relation column after Step A.
            $retainedTargetRows = array_values(array_filter(
                $targetChildren,
                static fn(array $trRow): bool => !isset($plannedDeletedUidSet[$trRow['uid']]),
            ));

            // B. Plan permitted, non-excluded missing default children and/or reorder.
            $permittedMissingUids = [];
            foreach ($postDefaults as $defRow) {
                $defUid = Value::int($defRow['uid'] ?? null);
                if ($defUid <= 0 || isset($translatedByOrigin[$defUid])) {
                    continue;
                }
                // Never localize excluded default-language children!
                if (Value::int($defRow['autotranslate_exclude'] ?? null) === 1) {
                    continue;
                }
                $childSkip = $this->preflightSingleChild($foreignTable, $defUid, $defRow, 0, $livePageId, $langId, $langCode, [], $user);
                if ($childSkip !== null) {
                    $skipReasons[] = $childSkip;
                    continue;
                }
                $permittedMissingUids[] = $defUid;
            }

            $expectedConnectedOrder = array_values(array_intersect($postDefaultOrder, $connectedOriginOrder));
            $needsReorder = $connectedOriginOrder !== $expectedConnectedOrder && $connectedOriginOrder !== [];

            $idsToSync = $permittedMissingUids;
            if ($idsToSync === [] && $needsReorder) {
                // Passing an already-translated origin with `action => ''` rebuilds sorting
                // in Core DataHandler without localizing excluded children or deleting orphans!
                $idsToSync = [$connectedOriginOrder[0]];
            }
            $willDeleteOrphans = $orphanDeleteCmd !== [];
            $storedCount = $translationParentRow !== null ? Value::int($translationParentRow[$column] ?? null) : count($retainedTargetRows);
            $needsCountSync = $idsToSync === []
                && ($willDeleteOrphans || $storedCount !== count($retainedTargetRows));

            if ($willDeleteOrphans || $idsToSync !== [] || $needsCountSync) {
                // Preflight parent relation column access and EVERY retained target child row BEFORE
                // executing ANY orphan deletions or relation rewrites! Failing closed here prevents
                // deleting orphans with a stale parent count or letting Core's RelationHandler
                // rewrite `sorting`/`tstamp` on protected rows.
                $retainedSkip = $this->preflightRetainedRelationRows(
                    $table,
                    $column,
                    $foreignTable,
                    $retainedTargetRows,
                    $livePageId,
                    $langId,
                    $langCode,
                    $user,
                );
                if ($retainedSkip !== null) {
                    $skipReasons[] = $retainedSkip;
                } else {
                    if ($willDeleteOrphans) {
                        $delResult = $this->executeDataHandler([], $orphanDeleteCmd, $user, $livePageId, $mutatedPageUids);
                        $mutated = true;
                        if ($delResult['errors'] !== []) {
                            $errors = [...$errors, ...$delResult['errors']];
                            continue;
                        }
                        $syncedColumns[] = $column;
                    }

                    if ($idsToSync !== []) {
                        $syncCmd = [
                            $table => [
                                $translationLiveUid => [
                                    'inlineLocalizeSynchronize' => [
                                        'field' => $column,
                                        'language' => $langId,
                                        'action' => '',
                                        'ids' => $idsToSync,
                                    ],
                                ],
                            ],
                        ];
                        $syncRes = $this->executeDataHandler([], $syncCmd, $user, $livePageId, $mutatedPageUids);
                        $mutated = true;

                        foreach ($permittedMissingUids as $addedOriginUid) {
                            if ($this->findScopedChildTranslationUid($table, $translationLiveUid, $addedOriginUid, $langId, $meta) > 0) {
                                $newlyLocalized[$foreignTable][] = $addedOriginUid;
                                // Persist child as incomplete immediately — even if DataHandler reported
                                // an error after partially localizing some children — so retries translate them.
                                $childKey = PrePublishTranslationSnapshotService::completionKey($foreignTable, $addedOriginUid, $langId);
                                $incompleteMap[$childKey] = true;
                                if ($activeToken !== null) {
                                    $this->snapshotService->markIncomplete($activeToken, $user, $foreignTable, $addedOriginUid, $langId);
                                }
                            }
                        }

                        if ($syncRes['errors'] !== []) {
                            $errors = [...$errors, ...$syncRes['errors']];
                            continue;
                        }
                        $syncedColumns[] = $column;
                    } elseif ($needsCountSync) {
                        // Deletion-only sync: write the exact remaining child UID list on the parent so Core
                        // recalculates the parent relation count (including 0 when empty) and sys_refindex.
                        $remainingUids = array_values(array_map(static fn(array $r): int => $r['uid'], $retainedTargetRows));
                        $countRes = $this->executeDataHandler(
                            [$table => [$translationLiveUid => [$column => implode(',', $remainingUids)]]],
                            [],
                            $user,
                            $livePageId,
                            $mutatedPageUids,
                        );
                        $mutated = true;
                        if ($countRes['errors'] !== []) {
                            $errors = [...$errors, ...$countRes['errors']];
                            continue;
                        }
                        $syncedColumns[] = $column;
                    }
                }
            }

            // C. Non-clobbering propagation of replaced uid_local / crop / autoplay on sys_file_reference,
            //    strictly scoped to children attached to THIS localized parent + relation column.
            if ($foreignTable === 'sys_file_reference' && $item['fileReferenceSnapshots'] !== []) {
                $prop = $this->propagateReplacedFileProperties(
                    $postDefaults,
                    $item['fileReferenceSnapshots'],
                    $livePageId,
                    $langId,
                    $user,
                    $mutatedPageUids,
                    $table,
                    $translationLiveUid,
                    $meta,
                );
                if ($prop['mutated']) {
                    $mutated = true;
                }
                if ($prop['errors'] !== []) {
                    $errors = [...$errors, ...$prop['errors']];
                } elseif ($prop['mutated']) {
                    $syncedColumns[] = $column;
                }
            }
        }

        foreach ($newlyLocalized as $childTable => $uids) {
            $newlyLocalized[$childTable] = array_values(array_unique($uids));
        }

        return [
            'syncedColumns' => array_values(array_unique($syncedColumns)),
            'mutated' => $mutated,
            'newlyLocalized' => $newlyLocalized,
            'errors' => array_values(array_unique($errors)),
            'skipReasons' => array_values(array_unique($skipReasons)),
        ];
    }

    /**
     * Ensures the parent `pages` record has a live translation in `$langId`
     * before translating any content element on that page, routing through the
     * full child preflight, excluded-child cleanup, and child translation choke
     * point (`preflightRecord` + `createAndTranslateRecord` / `updateExistingTranslation`).
     *
     * Never clears an existing `pages:$pageUid:$langId` incomplete marker when
     * the page itself is owned by `$workItems` or when any parent/child error occurs.
     *
     * @param array<int, true> $mutatedPageUids
     * @param array<string, true> $incompleteMap
     * @return array{status: 'ready'|'created'|'skip'|'error', message: string}
     */
    private function ensureParentPageTranslated(
        Site $site,
        int $pageUid,
        int $langId,
        string $langCode,
        BackendUserAuthentication $user,
        array &$mutatedPageUids,
        array &$incompleteMap,
        ?string $activeToken,
        bool $ownedByWorkItems,
    ): array {
        $parentKey = PrePublishTranslationSnapshotService::completionKey('pages', $pageUid, $langId);
        $existingPageUid = $this->availabilityService->findLiveTranslationUid('pages', $pageUid, $langId);
        $wasAlreadyIncomplete = isset($incompleteMap[$parentKey]);
        if ($existingPageUid > 0 && (!$wasAlreadyIncomplete || $ownedByWorkItems)) {
            return ['status' => 'ready', 'message' => ''];
        }

        if ($this->availabilityService->hasBlockingWorkspaceDraft('pages', $pageUid, $existingPageUid, $langId)) {
            return ['status' => 'skip', 'message' => $this->localizationService->translate('translate.skip.parentPageDraft', ['code' => $langCode])];
        }
        if (!$this->availabilityService->canEditTableOnPage('pages', $pageUid, $user)) {
            return ['status' => 'skip', 'message' => $this->localizationService->translate('translate.skip.parentPageNoPermission', ['code' => $langCode])];
        }

        $pageRecord = $this->availabilityService->fetchLiveDefaultRecord('pages', $pageUid);
        if ($pageRecord === null) {
            return ['status' => 'skip', 'message' => $this->localizationService->translate('translate.skip.parentPageMissing', ['code' => $langCode])];
        }
        if (Value::int($pageRecord['autotranslate_exclude'] ?? null) === 1) {
            return ['status' => 'skip', 'message' => $this->localizationService->translate('translate.skip.parentPageExcluded', ['code' => $langCode])];
        }

        $pageRelationCols = array_keys($this->translatableRelationColumns($pageUid, 'pages'));
        $preflightSkip = $this->preflightRecord(
            'pages',
            $pageUid,
            $pageRecord,
            $existingPageUid,
            $pageUid,
            $langId,
            $langCode,
            self::MODE_ALL,
            null,
            $pageRelationCols,
            $user,
            $incompleteMap,
        );
        if ($preflightSkip !== null) {
            return ['status' => 'skip', 'message' => $preflightSkip];
        }

        $markPageIncomplete = function () use (&$incompleteMap, $parentKey, $activeToken, $user, $pageUid, $langId): void {
            $incompleteMap[$parentKey] = true;
            if ($activeToken !== null) {
                $this->snapshotService->markIncomplete($activeToken, $user, 'pages', $pageUid, $langId);
            }
        };

        try {
            if ($existingPageUid === 0) {
                $outcome = $this->createAndTranslateRecord(
                    $site,
                    $pageUid,
                    'pages',
                    $pageUid,
                    $pageRecord,
                    $langId,
                    $langCode,
                    $user,
                    $mutatedPageUids,
                    $markPageIncomplete,
                );
            } else {
                $syntheticPageItem = [
                    'table' => 'pages',
                    'uid' => $pageUid,
                    'pageId' => $pageUid,
                    'siteIdentifier' => $site->getIdentifier(),
                    'isNew' => false,
                    'changedFields' => null,
                    'childChangedFields' => [],
                    'fileColumns' => $pageRelationCols,
                    'preLiveChildUids' => [],
                    'fileReferenceSnapshots' => [],
                ];
                $outcome = $this->updateExistingTranslation(
                    $site,
                    $pageUid,
                    $syntheticPageItem,
                    $pageRecord,
                    $existingPageUid,
                    $langId,
                    $langCode,
                    self::MODE_ALL,
                    $user,
                    $mutatedPageUids,
                    $incompleteMap,
                    $activeToken,
                );
            }
        } catch (\Throwable $exception) {
            $this->logger->error('Easy Workspace parent page translation failed for pages:{uid} in language {lang}: {error}', [
                'uid' => $pageUid,
                'lang' => $langId,
                'error' => $exception->getMessage(),
            ]);

            return [
                'status' => 'error',
                'message' => $this->localizationService->translate('translate.skip.parentPageFailed', [
                    'code' => $langCode,
                    'reason' => $exception->getMessage(),
                ]),
            ];
        }

        if ($outcome['errors'] !== []) {
            return [
                'status' => 'error',
                'message' => $this->localizationService->translate('translate.skip.parentPageFailed', [
                    'code' => $langCode,
                    'reason' => implode('; ', $outcome['errors']),
                ]),
            ];
        }

        // Only clear `incomplete` if this helper owns the page completion (never masking
        // an incomplete page work item or child failure).
        if (!$ownedByWorkItems) {
            unset($incompleteMap[$parentKey]);
            if ($activeToken !== null) {
                $this->snapshotService->clearIncomplete($activeToken, $user, 'pages', $pageUid, $langId);
            }
        }

        return ['status' => 'created', 'message' => ''];
    }

    /**
     * Resolves the authorized work items for the requested mode.
     *
     * `mode = 'changed'` STRICTLY requires a valid, user-bound, non-expired
     * pre-publish snapshot (`kind === 'snapshot'`) matching both `$pageUid`
     * and `$site`. `all` and `missing` accept either a snapshot token or a
     * standalone retry token.
     *
     * @param list<array{table: string, uid: int}> $explicitRecords
     * @return array{error: string, status: int}|array{
     *     items: list<array{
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
     *     incomplete: array<string, true>,
     *     token: string|null
     * }
     */
    private function resolveWorkItems(
        int $pageUid,
        string $mode,
        ?string $snapshotToken,
        array $explicitRecords,
        Site $site,
        BackendUserAuthentication $user,
    ): array {
        $siteIdentifier = $site->getIdentifier();

        if ($mode === self::MODE_CHANGED && ($snapshotToken === null || $snapshotToken === '')) {
            return ['error' => $this->localizationService->translate('translate.error.expiredSnapshot'), 'status' => 400];
        }

        if ($snapshotToken !== null && $snapshotToken !== '') {
            $snapshot = $this->snapshotService->load($snapshotToken, $user);
            if ($snapshot === null) {
                return ['error' => $this->localizationService->translate('translate.error.expiredSnapshot'), 'status' => 400];
            }
            if ($mode === self::MODE_CHANGED && $snapshot['kind'] !== PrePublishTranslationSnapshotService::KIND_SNAPSHOT) {
                return ['error' => $this->localizationService->translate('translate.error.expiredSnapshot'), 'status' => 400];
            }
            if ($snapshot['pageUid'] !== $pageUid || $snapshot['siteIdentifier'] !== $siteIdentifier) {
                return ['error' => $this->localizationService->translate('error.accessDenied'), 'status' => 403];
            }

            return [
                'items' => $snapshot['records'],
                'completed' => $snapshot['completed'],
                'incomplete' => $snapshot['incomplete'],
                'token' => $snapshotToken,
            ];
        }

        if ($explicitRecords !== []) {
            $tablesToTranslate = $this->gateway->tablesToTranslate();
            $items = [];
            foreach ($explicitRecords as $ref) {
                $table = $ref['table'];
                $uid = $ref['uid'];
                if ($table === '' || $uid <= 0 || !in_array($table, $tablesToTranslate, true)) {
                    continue;
                }
                $record = $this->availabilityService->fetchLiveDefaultRecord($table, $uid);
                if ($record === null) {
                    continue;
                }
                $recordPageId = $table === 'pages' ? $uid : Value::int($record['pid'] ?? null);
                if ($recordPageId !== $pageUid) {
                    continue;
                }
                $recordSite = $this->availabilityService->findSite($recordPageId);
                if ($recordSite === null || $recordSite->getIdentifier() !== $siteIdentifier) {
                    continue;
                }
                if ($this->gateway->translationTextfields($pageUid, $table) === null) {
                    continue;
                }
                $items[] = [
                    'table' => $table,
                    'uid' => $uid,
                    'pageId' => $recordPageId,
                    'siteIdentifier' => $siteIdentifier,
                    'isNew' => false,
                    'changedFields' => null,
                    'childChangedFields' => [],
                    'fileColumns' => array_keys($this->availabilityService->languageAwareFileAndInlineColumns($table)),
                    'preLiveChildUids' => [],
                    'fileReferenceSnapshots' => [],
                ];
            }

            return ['items' => $items, 'completed' => [], 'incomplete' => [], 'token' => null];
        }

        $liveRecords = $this->availabilityService->liveTranslatableRecordsForPage($pageUid, $user);

        return [
            'items' => array_map(
                fn(array $rec): array => [
                    'table' => $rec['table'],
                    'uid' => $rec['uid'],
                    'pageId' => $rec['pageId'],
                    'siteIdentifier' => $siteIdentifier,
                    'isNew' => false,
                    'changedFields' => null,
                    'childChangedFields' => [],
                    'fileColumns' => array_keys($this->availabilityService->languageAwareFileAndInlineColumns($rec['table'])),
                    'preLiveChildUids' => [],
                    'fileReferenceSnapshots' => [],
                ],
                $liveRecords,
            ),
            'completed' => [],
            'incomplete' => [],
            'token' => null,
        ];
    }

    /**
     * Preflights the main record, its existing target translation, and any
     * non-excluded live child records that would be touched for permissions,
     * `editlock`, `autotranslate_exclude`, `non_exclude_fields`, file mounts
     * and active workspace drafts in ANY workspace.
     *
     * @param array<string, mixed> $sourceRow
     * @param list<string>|null $scopedChangedFields
     * @param list<string> $scopedFileColumns
     * @param array<string, true> $incompleteMap
     */
    private function preflightRecord(
        string $table,
        int $defaultLiveUid,
        array $sourceRow,
        int $existingUid,
        int $livePageId,
        int $langId,
        string $langCode,
        string $mode,
        ?array $scopedChangedFields,
        array $scopedFileColumns,
        BackendUserAuthentication $user,
        array $incompleteMap = [],
    ): ?string {
        $sourcePid = Value::int($sourceRow['pid'] ?? null);
        $recordPageId = $table === 'pages' ? $defaultLiveUid : ($sourcePid > 0 ? $sourcePid : $livePageId);
        $permissionTable = ($table === 'sys_file_reference' && Value::string($sourceRow['tablenames'] ?? null) === 'pages')
            ? 'pages'
            : $table;

        if (!$user->check('tables_modify', $table)
            || !$this->availabilityService->canEditTableOnPage($permissionTable, $recordPageId, $user)
            || !$user->checkRecordEditAccess($table, $sourceRow)->isAllowed
        ) {
            return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
        }

        $configuredFields = $this->gateway->translationTextfields($livePageId, $table) ?? [];
        $fieldsToCheck = $scopedChangedFields !== null
            ? array_values(array_intersect($configuredFields, $scopedChangedFields))
            : $configuredFields;
        if (!$user->isAdmin() && !$this->canEditFields($table, $fieldsToCheck, $user)) {
            return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
        }

        if ($this->availabilityService->hasBlockingWorkspaceDraft($table, $defaultLiveUid, $existingUid, $langId)) {
            return $this->localizationService->translate('translate.skip.workspaceDraft', ['code' => $langCode]);
        }

        $existingRow = null;
        if ($existingUid > 0) {
            $existingRow = $this->fetchLiveRowByUid($table, $existingUid);
            if ($existingRow === null
                || Value::int($existingRow['autotranslate_exclude'] ?? null) === 1
                || !$user->checkRecordEditAccess($table, $existingRow)->isAllowed
            ) {
                return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
            }
        }

        if ($table === 'sys_file_reference' && !$user->isAdmin()) {
            $fileUids = [Value::int($sourceRow['uid_local'] ?? null)];
            if (is_array($existingRow)) {
                $fileUids[] = Value::int($existingRow['uid_local'] ?? null);
            }
            foreach (array_unique(array_filter($fileUids, static fn(int $uid): bool => $uid > 0)) as $fileUid) {
                if (!$this->canAccessFile($fileUid)) {
                    return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
                }
            }
        }

        // Preflight live children in columns that will actually be touched.
        // When creating a new localization ($existingUid === 0), Core DataHandler::localize()
        // copies ALL language-aware file/inline children (not just translatable ones), so
        // preflight permissions/drafts across all language-aware relation columns!
        $relationColumns = $existingUid === 0
            ? $this->availabilityService->languageAwareFileAndInlineColumns($table)
            : $this->translatableRelationColumns($livePageId, $table);
        $incompleteCols = $this->columnsWithIncompleteChildren($table, $defaultLiveUid, $langId, $relationColumns, $incompleteMap);
        $columnsToCheck = ($mode === self::MODE_ALL || $existingUid === 0)
            ? array_keys($relationColumns)
            : array_values(array_unique(array_intersect(
                [...$scopedFileColumns, ...$incompleteCols],
                array_keys($relationColumns),
            )));

        foreach ($columnsToCheck as $col) {
            $meta = $relationColumns[$col];
            $childTable = $meta['foreignTable'];
            $childFields = $this->gateway->translationTextfields($livePageId, $childTable) ?? [];
            $children = $this->snapshotService->fetchLiveDefaultChildren($table, $defaultLiveUid, $meta);
            foreach ($children as $childRow) {
                $childUid = Value::int($childRow['uid'] ?? null);
                if ($childUid <= 0) {
                    continue;
                }
                if (Value::int($childRow['autotranslate_exclude'] ?? null) === 1) {
                    // For brand-new localizations, Core DataHandler::localize() will still copy
                    // the excluded child (which we then delete), so verify child table access.
                    if ($existingUid === 0 && !$user->check('tables_modify', $childTable)) {
                        return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
                    }
                    continue;
                }
                $childExistingUid = $existingUid > 0
                    ? $this->findScopedChildTranslationUid($table, $existingUid, $childUid, $langId, $meta)
                    : 0;
                $childSkip = $this->preflightSingleChild(
                    $childTable,
                    $childUid,
                    $childRow,
                    $childExistingUid,
                    $livePageId,
                    $langId,
                    $langCode,
                    $childFields,
                    $user,
                );
                if ($childSkip !== null) {
                    return $childSkip;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $childSourceRow
     * @param list<string> $fieldsToCheck
     */
    private function preflightSingleChild(
        string $childTable,
        int $childDefaultUid,
        array $childSourceRow,
        int $childTranslatedUid,
        int $livePageId,
        int $langId,
        string $langCode,
        array $fieldsToCheck,
        BackendUserAuthentication $user,
    ): ?string {
        $childPid = Value::int($childSourceRow['pid'] ?? null);
        $recordPageId = $childPid > 0 ? $childPid : $livePageId;
        $permissionTable = ($childTable === 'sys_file_reference' && Value::string($childSourceRow['tablenames'] ?? null) === 'pages')
            ? 'pages'
            : $childTable;

        if (!$user->check('tables_modify', $childTable)
            || !$this->availabilityService->canEditTableOnPage($permissionTable, $recordPageId, $user)
            || !$user->checkRecordEditAccess($childTable, $childSourceRow)->isAllowed
        ) {
            return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
        }
        if (!$user->isAdmin() && !$this->canEditFields($childTable, $fieldsToCheck, $user)) {
            return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
        }
        if ($this->availabilityService->hasBlockingWorkspaceDraft($childTable, $childDefaultUid, $childTranslatedUid, $langId)) {
            return $this->localizationService->translate('translate.skip.workspaceDraft', ['code' => $langCode]);
        }

        $existingRow = null;
        if ($childTranslatedUid > 0) {
            $existingRow = $this->fetchLiveRowByUid($childTable, $childTranslatedUid);
            if ($existingRow === null
                || Value::int($existingRow['autotranslate_exclude'] ?? null) === 1
                || !$user->checkRecordEditAccess($childTable, $existingRow)->isAllowed
            ) {
                return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
            }
        }

        if ($childTable === 'sys_file_reference' && !$user->isAdmin()) {
            $fileUids = [Value::int($childSourceRow['uid_local'] ?? null)];
            if (is_array($existingRow)) {
                $fileUids[] = Value::int($existingRow['uid_local'] ?? null);
            }
            foreach (array_unique(array_filter($fileUids, static fn(int $uid): bool => $uid > 0)) as $fileUid) {
                if (!$this->canAccessFile($fileUid)) {
                    return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
                }
            }
        }

        return null;
    }

    /**
     * Preflights a target-side orphan child before deleting it: checks
     * permissions, `editlock`, `autotranslate_exclude`, file-mount access, and
     * active workspace drafts across ALL workspaces (`t3ver_wsid > 0`).
     *
     * @param array<string, mixed> $orphanRow
     */
    private function preflightOrphanDeletion(
        string $childTable,
        int $orphanUid,
        int $orphanOriginUid,
        array $orphanRow,
        int $livePageId,
        int $langId,
        string $langCode,
        BackendUserAuthentication $user,
    ): ?string {
        if ($orphanUid <= 0) {
            return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
        }
        if (Value::int($orphanRow['autotranslate_exclude'] ?? null) === 1) {
            return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
        }
        if ($this->availabilityService->hasBlockingWorkspaceDraft($childTable, max(1, $orphanOriginUid), $orphanUid, $langId)) {
            return $this->localizationService->translate('translate.skip.workspaceDraft', ['code' => $langCode]);
        }
        $orphanPid = Value::int($orphanRow['pid'] ?? null);
        $recordPageId = $orphanPid > 0 ? $orphanPid : $livePageId;
        $permissionTable = ($childTable === 'sys_file_reference' && Value::string($orphanRow['tablenames'] ?? null) === 'pages')
            ? 'pages'
            : $childTable;
        if (!$user->check('tables_modify', $childTable)
            || !$this->availabilityService->canEditTableOnPage($permissionTable, $recordPageId, $user)
            || !$user->checkRecordEditAccess($childTable, $orphanRow)->isAllowed
        ) {
            return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
        }
        if ($childTable === 'sys_file_reference' && !$user->isAdmin()) {
            $fileUid = Value::int($orphanRow['uid_local'] ?? null);
            if ($fileUid > 0 && !$this->canAccessFile($fileUid)) {
                return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
            }
        }

        return null;
    }

    /**
     * Returns relation columns on `$table:$parentLiveUid` that have at least one
     * live default child marked `incomplete` in `$incompleteMap` for `$langId`.
     *
     * @param array<string, array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string}> $relationColumns
     * @param array<string, true> $incompleteMap
     * @return list<string>
     */
    private function columnsWithIncompleteChildren(
        string $table,
        int $parentLiveUid,
        int $langId,
        array $relationColumns,
        array $incompleteMap,
    ): array {
        if ($incompleteMap === [] || $relationColumns === []) {
            return [];
        }
        $columns = [];
        foreach ($relationColumns as $columnName => $meta) {
            foreach ($this->snapshotService->fetchLiveDefaultChildren($table, $parentLiveUid, $meta) as $defChild) {
                $childUid = Value::int($defChild['uid'] ?? null);
                if ($childUid <= 0) {
                    continue;
                }
                $key = PrePublishTranslationSnapshotService::completionKey($meta['foreignTable'], $childUid, $langId);
                if (isset($incompleteMap[$key])) {
                    $columns[] = $columnName;
                    break;
                }
            }
        }

        return $columns;
    }

    /**
     * Language-aware `file` and `inline` relation columns on `$table` whose
     * foreign table is configured for translation or is `sys_file_reference`.
     *
     * @return array<string, array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string}>
     */
    private function translatableRelationColumns(int $livePageId, string $table): array
    {
        $all = $this->availabilityService->languageAwareFileAndInlineColumns($table);
        if ($all === []) {
            return [];
        }
        $allowedCols = array_fill_keys($this->availabilityService->translatableReferenceColumns($livePageId, $table), true);
        $filtered = [];
        foreach ($all as $col => $meta) {
            if (isset($allowedCols[$col])) {
                $filtered[$col] = $meta;
            }
        }

        return $filtered;
    }

    /**
     * Preflights the parent relation column and EVERY retained live target
     * child row attached to `$translationLiveUid` before invoking Core's
     * `inlineLocalizeSynchronize` or writing the parent relation column
     * (because Core's `RelationHandler::writeForeignField()` updates `sorting`
     * and `tstamp` on every retained target row).
     *
     * @param list<array{uid: int, origin: int, row: array<string, mixed>}> $retainedTargetRows
     */
    private function preflightRetainedRelationRows(
        string $parentTable,
        string $parentColumn,
        string $childTable,
        array $retainedTargetRows,
        int $livePageId,
        int $langId,
        string $langCode,
        BackendUserAuthentication $user,
    ): ?string {
        if (!$user->isAdmin() && !$this->canEditFields($parentTable, [$parentColumn], $user)) {
            return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
        }

        foreach ($retainedTargetRows as $tr) {
            $rowUid = $tr['uid'];
            $originUid = $tr['origin'];
            $row = $tr['row'];

            if (Value::int($row['autotranslate_exclude'] ?? null) === 1) {
                return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
            }
            if ($this->availabilityService->hasBlockingWorkspaceDraft($childTable, $originUid, $rowUid, $langId)) {
                return $this->localizationService->translate('translate.skip.workspaceDraft', ['code' => $langCode]);
            }
            $rowPid = Value::int($row['pid'] ?? null);
            $recordPageId = $rowPid > 0 ? $rowPid : $livePageId;
            $permissionTable = ($childTable === 'sys_file_reference' && Value::string($row['tablenames'] ?? null) === 'pages')
                ? 'pages'
                : $childTable;
            if (!$user->check('tables_modify', $childTable)
                || !$this->availabilityService->canEditTableOnPage($permissionTable, $recordPageId, $user)
                || !$user->checkRecordEditAccess($childTable, $row)->isAllowed
            ) {
                return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
            }
            if ($childTable === 'sys_file_reference' && !$user->isAdmin()) {
                $fileUid = Value::int($row['uid_local'] ?? null);
                if ($fileUid > 0 && !$this->canAccessFile($fileUid)) {
                    return $this->localizationService->translate('translate.skip.noPermission', ['code' => $langCode]);
                }
            }
        }

        return null;
    }

    /**
     * Propagates `uid_local`, `crop`, and `autoplay` changes on existing
     * `sys_file_reference` rows into connected translations ONLY where the
     * translation still held the previous default value (never clobbering
     * intentionally localized media) and strictly scoped to the localized
     * parent + relation metadata when invoked from a parent record.
     *
     * @param list<array<string, mixed>> $postDefaultRefs
     * @param array<int, array{uid_local: int, crop: string, autoplay: int, fieldname: string}> $preSnapshots
     * @param array<int, true> $mutatedPageUids
     * @param array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string}|null $relationMeta
     * @return array{mutated: bool, errors: list<string>}
     */
    private function propagateReplacedFileProperties(
        array $postDefaultRefs,
        array $preSnapshots,
        int $livePageId,
        int $langId,
        BackendUserAuthentication $user,
        array &$mutatedPageUids,
        ?string $parentTable = null,
        int $translatedParentUid = 0,
        ?array $relationMeta = null,
        int $standaloneTargetUid = 0,
    ): array {
        $datamap = [];
        foreach ($postDefaultRefs as $defaultRef) {
            $refUid = Value::int($defaultRef['uid'] ?? null);
            $pre = $preSnapshots[$refUid] ?? null;
            if ($pre === null || Value::int($defaultRef['autotranslate_exclude'] ?? null) === 1) {
                continue;
            }
            $newUidLocal = Value::int($defaultRef['uid_local'] ?? null);
            $newCrop = Value::string($defaultRef['crop'] ?? null);
            $newAutoplay = Value::int($defaultRef['autoplay'] ?? null);

            $uidLocalChanged = $newUidLocal !== $pre['uid_local'];
            $cropChanged = $newCrop !== $pre['crop'];
            $autoplayChanged = $newAutoplay !== $pre['autoplay'];
            if (!$uidLocalChanged && !$cropChanged && !$autoplayChanged) {
                continue;
            }

            if ($parentTable !== null && $translatedParentUid > 0 && $relationMeta !== null) {
                $translatedRef = $this->fetchScopedChildTranslationRow($parentTable, $translatedParentUid, $refUid, $langId, $relationMeta);
            } elseif ($standaloneTargetUid > 0) {
                $translatedRef = $this->fetchLiveRowByUid('sys_file_reference', $standaloneTargetUid);
            } else {
                $translatedRef = null;
            }
            if ($translatedRef === null || Value::int($translatedRef['autotranslate_exclude'] ?? null) === 1) {
                continue;
            }
            $translatedRefUid = Value::int($translatedRef['uid'] ?? null);
            if ($translatedRefUid <= 0
                || $this->availabilityService->hasBlockingWorkspaceDraft('sys_file_reference', $refUid, $translatedRefUid, $langId)
                || !$user->checkRecordEditAccess('sys_file_reference', $translatedRef)->isAllowed
            ) {
                continue;
            }

            $trUidLocal = Value::int($translatedRef['uid_local'] ?? null);
            $trCrop = Value::string($translatedRef['crop'] ?? null);
            $trAutoplay = Value::int($translatedRef['autoplay'] ?? null);

            $updates = [];
            $sameUnderlyingFile = $trUidLocal === $pre['uid_local'] || $trUidLocal === $newUidLocal;
            if ($uidLocalChanged && $trUidLocal === $pre['uid_local']) {
                $updates['uid_local'] = 'sys_file_' . $newUidLocal;
            }
            if ($cropChanged && $sameUnderlyingFile && $trCrop === $pre['crop']) {
                $updates['crop'] = $newCrop;
            }
            if ($autoplayChanged && $sameUnderlyingFile && $trAutoplay === $pre['autoplay']) {
                $updates['autoplay'] = $newAutoplay;
            }

            if ($updates !== []) {
                $datamap['sys_file_reference'][$translatedRefUid] = $updates;
            }
        }

        if ($datamap === []) {
            return ['mutated' => false, 'errors' => []];
        }

        $res = $this->executeDataHandler($datamap, [], $user, $livePageId, $mutatedPageUids);

        return ['mutated' => true, 'errors' => $res['errors']];
    }

    /**
     * @param list<string> $fields
     */
    private function canEditFields(string $table, array $fields, BackendUserAuthentication $user): bool
    {
        if ($fields === [] || !$this->tcaSchemaFactory->has($table)) {
            return true;
        }
        $schema = $this->tcaSchemaFactory->get($table);
        foreach ($fields as $fieldName) {
            if (!$schema->hasField($fieldName)) {
                continue;
            }
            $config = $schema->getField($fieldName)->getConfiguration();
            if (($config['exclude'] ?? false) && !$user->check('non_exclude_fields', $table . ':' . $fieldName)) {
                return false;
            }
        }

        return true;
    }

    private function canAccessFile(int $fileUid): bool
    {
        try {
            $file = $this->resourceFactory->getFileObject($fileUid);

            return $file->getStorage()->checkFileActionPermission('read', $file);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Deterministic page-before-content-before-other-tables ordering.
     *
     * @template T of array{table: string, uid: int, pageId: int}
     * @param list<T> $items
     * @return list<T>
     */
    private function sortWorkItems(array $items): array
    {
        usort($items, static function (array $a, array $b): int {
            $rank = static fn(string $table): int => match ($table) {
                'pages' => 0,
                'tt_content' => 1,
                default => 2,
            };

            return [$rank($a['table']), $a['table'], $a['uid']] <=> [$rank($b['table']), $b['table'], $b['uid']];
        });

        return $items;
    }

    /**
     * Read-only inspection of translated `sys_file_reference` rows whose text
     * fields are `NULL` (inheriting from `sys_file_metadata`). Returns an
     * informational note when the referenced file's metadata has no live
     * translation in `$langId`.
     */
    private function inspectInheritedFileMetadata(
        string $parentTable,
        int $translatedParentUid,
        int $langId,
    ): ?string {
        if (!$this->tcaSchemaFactory->has('sys_file_reference') || !$this->tcaSchemaFactory->has('sys_file_metadata')) {
            return null;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $qb->getRestrictions()->removeAll();
        $refs = $qb->select('uid_local', 'alternative', 'title', 'description')
            ->from('sys_file_reference')
            ->where(
                $qb->expr()->eq('tablenames', $qb->createNamedParameter($parentTable)),
                $qb->expr()->eq('uid_foreign', $qb->createNamedParameter($translatedParentUid, Connection::PARAM_INT)),
                $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($langId, Connection::PARAM_INT)),
                $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('deleted', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        foreach ($refs as $ref) {
            $inherits = ($ref['alternative'] ?? null) === null
                || ($ref['title'] ?? null) === null
                || ($ref['description'] ?? null) === null;
            if (!$inherits) {
                continue;
            }
            $fileUid = Value::int($ref['uid_local'] ?? null);
            if ($fileUid <= 0) {
                continue;
            }
            $metaRow = $this->fetchDefaultFileMetadata($fileUid);
            if ($metaRow === null) {
                continue;
            }
            $metaUid = Value::int($metaRow['uid'] ?? null);
            if ($this->availabilityService->findLiveTranslationUid('sys_file_metadata', $metaUid, $langId) === 0) {
                return $this->localizationService->translate('translate.note.inheritedFileMetadata');
            }
        }

        return null;
    }

    /**
     * Fetches full live translated child rows (`t3ver_wsid = 0`, `deleted = 0`)
     * for preflighting orphans and detecting order changes.
     *
     * @param array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string} $meta
     * @return list<array{uid: int, origin: int, row: array<string, mixed>}>
     */
    private function fetchLiveTranslatedChildRows(string $parentTable, int $translatedParentUid, int $langId, array $meta): array
    {
        $foreignTable = $meta['foreignTable'];
        if (!$this->tcaSchemaFactory->has($foreignTable)) {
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
            $qb->expr()->eq($meta['foreignField'], $qb->createNamedParameter($translatedParentUid, Connection::PARAM_INT)),
            $qb->expr()->eq($langField, $qb->createNamedParameter($langId, Connection::PARAM_INT)),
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

        $out = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $rawRow) {
            $row = Value::stringKeyArray($rawRow);
            $out[] = [
                'uid' => Value::int($row['uid'] ?? null),
                'origin' => Value::int($row[$parentPointer] ?? null),
                'row' => $row,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function originPointerOf(string $table, array $row): int
    {
        if (!$this->tcaSchemaFactory->has($table)) {
            return 0;
        }
        $schema = $this->tcaSchemaFactory->get($table);
        if (!$schema->isLanguageAware()) {
            return 0;
        }
        $parentPointer = $schema->getCapability(TcaSchemaCapability::Language)->getTranslationOriginPointerField()->getName();

        return Value::int($row[$parentPointer] ?? null);
    }

    /**
     * Finds the live translated child row (`t3ver_wsid = 0`, `deleted = 0`)
     * attached specifically to `$translatedParentUid` via TCA relation metadata
     * (`foreign_field`, `foreign_table_field`, `foreign_match_fields`) and
     * pointing to `$defaultChildUid` via the child's translation origin pointer.
     *
     * @param array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string} $meta
     * @return array<string, mixed>|null
     */
    private function fetchScopedChildTranslationRow(
        string $parentTable,
        int $translatedParentUid,
        int $defaultChildUid,
        int $langId,
        array $meta,
    ): ?array {
        $foreignTable = $meta['foreignTable'];
        if ($translatedParentUid <= 0 || $defaultChildUid <= 0 || $langId <= 0 || !$this->tcaSchemaFactory->has($foreignTable)) {
            return null;
        }
        $schema = $this->tcaSchemaFactory->get($foreignTable);
        if (!$schema->isLanguageAware()) {
            return null;
        }
        $langCap = $schema->getCapability(TcaSchemaCapability::Language);
        $langField = $langCap->getLanguageField()->getName();
        $parentPointer = $langCap->getTranslationOriginPointerField()->getName();

        $qb = $this->connectionPool->getQueryBuilderForTable($foreignTable);
        $qb->getRestrictions()->removeAll();
        $constraints = [
            $qb->expr()->eq($meta['foreignField'], $qb->createNamedParameter($translatedParentUid, Connection::PARAM_INT)),
            $qb->expr()->eq($parentPointer, $qb->createNamedParameter($defaultChildUid, Connection::PARAM_INT)),
            $qb->expr()->eq($langField, $qb->createNamedParameter($langId, Connection::PARAM_INT)),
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
        $row = $qb->select('*')->from($foreignTable)->where(...$constraints)->setMaxResults(1)->executeQuery()->fetchAssociative();

        return is_array($row) ? Value::stringKeyArray($row) : null;
    }

    /**
     * @param array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string} $meta
     */
    private function findScopedChildTranslationUid(
        string $parentTable,
        int $translatedParentUid,
        int $defaultChildUid,
        int $langId,
        array $meta,
    ): int {
        $row = $this->fetchScopedChildTranslationRow($parentTable, $translatedParentUid, $defaultChildUid, $langId, $meta);

        return $row !== null ? Value::int($row['uid'] ?? null) : 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchLiveRowByUid(string $table, int $uid): ?array
    {
        if ($uid <= 0 || !$this->tcaSchemaFactory->has($table)) {
            return null;
        }
        $schema = $this->tcaSchemaFactory->get($table);
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $constraints = [
            $qb->expr()->eq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)),
        ];
        if ($schema->isWorkspaceAware()) {
            $constraints[] = $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT));
        }
        $deletedField = $this->schemaInspector->softDeleteField($table);
        if ($deletedField !== null) {
            $constraints[] = $qb->expr()->eq($deletedField, $qb->createNamedParameter(0, Connection::PARAM_INT));
        }
        $row = $qb->select('*')->from($table)->where(...$constraints)->setMaxResults(1)->executeQuery()->fetchAssociative();

        return is_array($row) ? Value::stringKeyArray($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchDefaultFileMetadata(int $fileUid): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file_metadata');
        $qb->getRestrictions()->removeAll();
        $row = $qb->select('*')
            ->from('sys_file_metadata')
            ->where(
                $qb->expr()->eq('file', $qb->createNamedParameter($fileUid, Connection::PARAM_INT)),
                $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? Value::stringKeyArray($row) : null;
    }

    /**
     * Switches the acting user and TYPO3 Context temporarily to Live (0) in
     * memory (without persisting `be_users.workspace_id`) and suspends
     * EXT:autotranslate's DataHandler hook for the duration of `$callback`.
     *
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    private function runInLiveContext(BackendUserAuthentication $user, \Closure $callback): mixed
    {
        $savedWorkspace = $user->workspace;
        $savedWorkspaceRec = $user->workspaceRec;
        $savedAspect = $this->context->getAspect('workspace');
        $savedGlobalUser = $GLOBALS['BE_USER'] ?? null;

        $GLOBALS['BE_USER'] = $user;
        $user->setTemporaryWorkspace(0);
        $this->context->setAspect('workspace', new WorkspaceAspect(0));

        try {
            return $this->gateway->runWithSuspendedHook($callback);
        } finally {
            $user->workspace = $savedWorkspace;
            $user->workspaceRec = $savedWorkspaceRec;
            $this->context->setAspect('workspace', $savedAspect);
            if ($savedGlobalUser === null) {
                unset($GLOBALS['BE_USER']);
            } else {
                $GLOBALS['BE_USER'] = $savedGlobalUser;
            }
        }
    }

    /**
     * @param list<int> $pageUids
     */
    private function flushPageCaches(array $pageUids, BackendUserAuthentication $user): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [], $user);
        foreach (array_unique($pageUids) as $pageUid) {
            if ($pageUid > 0) {
                $dataHandler->clear_cacheCmd($pageUid);
            }
        }
    }

    /**
     * @return array{
     *     status: int,
     *     ok: bool,
     *     partial: bool,
     *     mode: string,
     *     pageUid: int,
     *     error: string,
     *     translated: list<array{languageUid: int, code: string, title: string, records: int, fields: int}>,
     *     skipped: list<array{languageUid: int, code: string, title: string, records: int, reasons: list<string>}>,
     *     failed: list<array{languageUid: int, code: string, title: string, error: string, records: list<array{table: string, uid: int}>}>,
     *     notes: list<string>
     * }
     */
    private function errorResult(int $status, string $mode, int $pageUid, string $error): array
    {
        return [
            'status' => $status,
            'ok' => false,
            'partial' => false,
            'mode' => $mode,
            'pageUid' => $pageUid,
            'error' => $error,
            'translated' => [],
            'skipped' => [],
            'failed' => [],
            'notes' => [],
        ];
    }
}
