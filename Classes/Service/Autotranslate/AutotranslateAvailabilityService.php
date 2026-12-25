<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Service\Autotranslate;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use Webconsulting\WebconEasyWorkspace\Dto\WorkspaceChange;
use Webconsulting\WebconEasyWorkspace\Enum\ChangeKind;
use Webconsulting\WebconEasyWorkspace\Enum\ChangeRole;
use Webconsulting\WebconEasyWorkspace\Enum\ToolbarContext;
use Webconsulting\WebconEasyWorkspace\Security\BackendAccessGuard;
use Webconsulting\WebconEasyWorkspace\Service\RecordSchemaInspector;
use Webconsulting\WebconEasyWorkspace\Utility\Value;
use Webconsulting\WebconEasyWorkspace\Utility\WorkspaceTablePolicy;

/**
 * Computes optional EXT:autotranslate availability, target languages and
 * per-record translation eligibility without making live HTTP calls to DeepL.
 *
 * Returns null whenever EXT:autotranslate is not installed, disabled via
 * TSconfig, unconfigured for the current site, or the acting backend user
 * lacks Live workspace edit access or target language permissions — keeping
 * the dropdown and backend module completely clean when unavailable.
 */
final readonly class AutotranslateAvailabilityService
{
    private const string NEWS_TABLE = 'tx_news_domain_model_news';

    public function __construct(
        private AutotranslateGatewayInterface $gateway,
        private SiteFinder $siteFinder,
        private ConnectionPool $connectionPool,
        private TcaSchemaFactory $tcaSchemaFactory,
        private BackendAccessGuard $accessGuard,
        private WorkspaceTablePolicy $workspaceTablePolicy,
        private RecordSchemaInspector $schemaInspector,
    ) {}

    /**
     * Compact availability & eligibility payload for the toolbar dropdown
     * and the backend module. Returns null when unavailable.
     *
     * @param list<WorkspaceChange> $entries Classified workspace entries for the context.
     * @param array<string, mixed> $config Normalized configuration from ConfigurationProvider.
     * @return array{
     *     available: true,
     *     defaultChecked: bool,
     *     pageUid: int,
     *     languages: list<array{uid: int, title: string, code: string, flag: string, targetLang: string, hasMissing: bool, hasExisting: bool, hasDraft: bool, freeMode: bool}>,
     *     items: array<string, array{table: string, liveUid: int, workspaceUid: int, pageId: int, translatable: bool, isNew: bool, changedFields: list<string>, languages: array<int, array{status: string, hasDraft: bool, freeMode: bool}>}>,
     *     canTranslatePage: bool,
     *     pageLanguages: array<int, array{exists: bool, missingCount: int, hasDraft: bool, freeMode: bool}>
     * }|null
     */
    public function forContext(
        ToolbarContext $context,
        int $pageUid,
        int $newsUid,
        int $workspaceId,
        array $entries,
        array $config,
        ?ServerRequestInterface $request = null,
    ): ?array {
        if (!($config['enableAutotranslate'] ?? true) || !$this->gateway->isAvailable()) {
            return null;
        }

        $user = $this->accessGuard->user($request);
        if ($user === null || !$this->canEditLiveWorkspace($user)) {
            return null;
        }

        $sitePageUid = $this->resolveSitePageUid($context, $pageUid, $newsUid);
        if ($sitePageUid <= 0) {
            return null;
        }

        $site = $this->findSite($sitePageUid);
        if ($site === null || !$this->gateway->isConfiguredForSite($site)) {
            return null;
        }

        $targetLanguages = $this->targetLanguagesForSite($site, $user);
        if ($targetLanguages === []) {
            return null;
        }

        $pageRow = BackendUtility::readPageAccess($sitePageUid, $user->getPagePermsClause(Permission::PAGE_SHOW));
        if (!is_array($pageRow)) {
            return null;
        }
        $canEditPage = $user->doesUserHaveAccess($pageRow, Permission::PAGE_EDIT);
        $canEditContent = $user->doesUserHaveAccess($pageRow, Permission::CONTENT_EDIT);
        if (!$canEditPage && !$canEditContent) {
            return null;
        }

        $languageIds = array_keys($targetLanguages);
        $languageStats = [];
        foreach ($targetLanguages as $langId => $lang) {
            $languageStats[$langId] = [
                'hasMissing' => false,
                'hasExisting' => false,
                'hasDraft' => false,
                'freeMode' => false,
            ];
        }

        $items = [];
        foreach ($entries as $entry) {
            if ($entry->role !== ChangeRole::Change) {
                continue;
            }
            $eligibleFields = $this->eligibleFieldsForEntry($entry, $sitePageUid, $user);
            if ($eligibleFields === null) {
                continue;
            }

            $isNew = $entry->kind() === ChangeKind::New;
            $recordPageId = $entry->table === 'pages' ? $entry->liveUid : ($entry->pid > 0 ? $entry->pid : $sitePageUid);
            $companionUids = [];
            foreach ($entry->companions as $companion) {
                if ($companion->table === $entry->table && $companion->workspaceUid > 0) {
                    $companionUids[] = $companion->workspaceUid;
                }
            }

            $perLanguage = [];
            foreach ($languageIds as $langId) {
                $existingLiveUid = $isNew ? 0 : $this->findLiveTranslationUid($entry->table, $entry->liveUid, $langId);
                $hasDraft = $this->hasBlockingWorkspaceDraft(
                    $entry->table,
                    $entry->liveUid,
                    $existingLiveUid,
                    $langId,
                    $workspaceId,
                    $companionUids,
                );
                $freeMode = $existingLiveUid === 0
                    && $entry->table !== 'pages'
                    && $this->hasFreeModeRecordsOnPage($entry->table, $recordPageId, $langId);
                $status = $existingLiveUid > 0 ? 'update' : 'create';

                $perLanguage[$langId] = [
                    'status' => $status,
                    'hasDraft' => $hasDraft,
                    'freeMode' => $freeMode,
                ];

                if ($status === 'update') {
                    $languageStats[$langId]['hasExisting'] = true;
                } else {
                    $languageStats[$langId]['hasMissing'] = true;
                }
                if ($hasDraft) {
                    $languageStats[$langId]['hasDraft'] = true;
                }
                if ($freeMode) {
                    $languageStats[$langId]['freeMode'] = true;
                }
            }

            $items[$entry->table . ':' . $entry->workspaceUid] = [
                'table' => $entry->table,
                'liveUid' => $entry->liveUid,
                'workspaceUid' => $entry->workspaceUid,
                'pageId' => $recordPageId,
                'translatable' => true,
                'isNew' => $isNew,
                'changedFields' => $eligibleFields,
                'languages' => $perLanguage,
            ];
        }

        $pageSummary = $context === ToolbarContext::Page && $pageUid > 0
            ? $this->summarizeLivePage($pageUid, $languageIds, $user)
            : ['canTranslatePage' => false, 'pageLanguages' => []];

        $languagesOut = [];
        foreach ($targetLanguages as $langId => $lang) {
            $stats = $languageStats[$langId] ?? [];
            $languagesOut[] = [
                'uid' => $lang['uid'],
                'title' => $lang['title'],
                'code' => $lang['code'],
                'flag' => $lang['flag'],
                'targetLang' => $lang['targetLang'],
                'hasMissing' => (bool)($stats['hasMissing'] ?? false),
                'hasExisting' => (bool)($stats['hasExisting'] ?? false),
                'hasDraft' => (bool)($stats['hasDraft'] ?? false),
                'freeMode' => (bool)($stats['freeMode'] ?? false),
            ];
        }

        return [
            'available' => true,
            'defaultChecked' => (bool)($config['autotranslateDefaultChecked'] ?? false),
            'pageUid' => $sitePageUid,
            'languages' => $languagesOut,
            'items' => $items,
            'canTranslatePage' => $pageSummary['canTranslatePage'],
            'pageLanguages' => $pageSummary['pageLanguages'],
        ];
    }

    public function canEditLiveWorkspace(BackendUserAuthentication $user): bool
    {
        return $user->isAdmin() || $user->checkWorkspace(0) !== false;
    }

    /**
     * Target languages configured on `$site` that are enabled, define a
     * non-empty `deeplTargetLang` and pass the user's language access check.
     *
     * @return array<int, array{uid: int, title: string, code: string, flag: string, targetLang: string}>
     */
    public function targetLanguagesForSite(Site $site, BackendUserAuthentication $user): array
    {
        $siteLanguages = $site->getLanguages();
        $codeUses = [];
        foreach ($siteLanguages as $language) {
            $code = $language->getLocale()->getLanguageCode();
            $codeUses[$code] = ($codeUses[$code] ?? 0) + 1;
        }

        $targetLangById = [];
        $rawConfig = $site->getConfiguration();
        foreach (is_array($rawConfig['languages'] ?? null) ? $rawConfig['languages'] : [] as $rawLang) {
            if (!is_array($rawLang)) {
                continue;
            }
            $langId = Value::int($rawLang['languageId'] ?? null);
            $targetLang = trim(Value::string($rawLang['deeplTargetLang'] ?? null));
            if ($langId > 0 && $targetLang !== '') {
                $targetLangById[$langId] = $targetLang;
            }
        }

        $targets = [];
        foreach ($siteLanguages as $language) {
            $languageId = $language->getLanguageId();
            if ($languageId <= 0 || !$language->isEnabled()) {
                continue;
            }
            $targetLang = $targetLangById[$languageId] ?? '';
            if ($targetLang === '' || !$user->checkLanguageAccess($languageId)) {
                continue;
            }
            $locale = $language->getLocale();
            $targets[$languageId] = [
                'uid' => $languageId,
                'title' => $language->getTitle(),
                'code' => strtoupper(($codeUses[$locale->getLanguageCode()] ?? 0) > 1 ? $locale->getName() : $locale->getLanguageCode()),
                'flag' => $language->getFlagIdentifier(),
                'targetLang' => $targetLang,
            ];
        }
        ksort($targets);

        return $targets;
    }

    /**
     * Returns the list of changed translatable text/file/inline columns for a
     * workspace change (empty list for a New record meaning "all configured
     * fields"), or null when the record is not eligible for Publish & Translate.
     *
     * @return list<string>|null
     */
    public function eligibleFieldsForEntry(WorkspaceChange $entry, int $sitePageUid, BackendUserAuthentication $user): ?array
    {
        if (($entry->languageUid ?? -1) !== 0) {
            return null;
        }
        $kind = $entry->kind();
        if ($kind === ChangeKind::Deleted || $kind === ChangeKind::Moved) {
            return null;
        }
        if ($kind === ChangeKind::Identical && !$this->hasChangedChild($entry)) {
            return null;
        }
        if (!$this->workspaceTablePolicy->isAllowed($entry->table) || !$this->tcaSchemaFactory->has($entry->table)) {
            return null;
        }
        if (!in_array($entry->table, $this->gateway->tablesToTranslate(), true)) {
            return null;
        }

        $recordPageUid = $entry->table === 'pages'
            ? ($entry->liveUid > 0 ? $entry->liveUid : $entry->workspaceUid)
            : ($entry->pid > 0 ? $entry->pid : $sitePageUid);
        if (!$this->canEditTableOnPage($entry->table, $recordPageUid, $user)) {
            return null;
        }

        $textFields = $this->gateway->translationTextfields($sitePageUid, $entry->table);
        if ($textFields === null) {
            return null;
        }

        $row = BackendUtility::getRecord($entry->table, $entry->workspaceUid);
        if (!is_array($row)) {
            return null;
        }
        $row = Value::stringKeyArray($row);
        if (Value::int($row['autotranslate_exclude'] ?? null) === 1) {
            return null;
        }
        if (!$user->checkRecordEditAccess($entry->table, $row, $kind === ChangeKind::New)->isAllowed) {
            return null;
        }

        $referenceColumns = $this->translatableReferenceColumns($sitePageUid, $entry->table);
        if ($kind === ChangeKind::New) {
            return $textFields !== [] || $referenceColumns !== [] ? [] : null;
        }

        $allowed = array_values(array_unique([...$textFields, ...$referenceColumns]));
        if ($entry->table === 'sys_file_reference') {
            $allowed = array_values(array_unique([...$allowed, 'uid_local', 'crop', 'autoplay']));
        }
        $changed = array_values(array_intersect(array_keys($entry->changedFields), $allowed));

        // Detect changed child file references or language-aware inline children.
        foreach ($entry->children as $child) {
            if ($child->kind() === ChangeKind::Identical) {
                continue;
            }
            if ($child->table === 'sys_file_reference') {
                $childRow = BackendUtility::getRecord('sys_file_reference', $child->workspaceUid, 'fieldname');
                $fieldName = is_array($childRow) ? Value::string($childRow['fieldname'] ?? null) : '';
                if ($fieldName !== '' && $this->isLanguageAwareRelationColumn($entry->table, $fieldName)) {
                    $changed[] = $fieldName;
                }
                continue;
            }
            foreach ($this->inlineColumnsForForeignTable($entry->table, $child->table) as $inlineColumn) {
                $changed[] = $inlineColumn;
            }
        }

        $changed = array_values(array_unique($changed));

        return $changed !== [] ? $changed : null;
    }

    public function canEditTableOnPage(string $table, int $pageUid, BackendUserAuthentication $user): bool
    {
        if (!$this->workspaceTablePolicy->isAllowed($table) || !$user->check('tables_modify', $table)) {
            return false;
        }
        if ($pageUid <= 0) {
            return false;
        }
        $pageRow = BackendUtility::readPageAccess($pageUid, $user->getPagePermsClause(Permission::PAGE_SHOW));
        if (!is_array($pageRow)) {
            return false;
        }
        $permission = $table === 'pages' ? Permission::PAGE_EDIT : Permission::CONTENT_EDIT;

        return $user->doesUserHaveAccess($pageRow, $permission);
    }

    /**
     * Language-aware `file` and `inline` columns of `$table` configured for
     * translation in EXT:autotranslate for `$sitePageUid`.
     *
     * @return list<string>
     */
    public function translatableReferenceColumns(int $sitePageUid, string $table): array
    {
        $columns = [];
        foreach ($this->gateway->translationFileReferences($sitePageUid, $table) ?? [] as $col) {
            $columns[] = $col;
        }
        foreach ($this->gateway->additionalReferenceTables() as $refTable) {
            if ($refTable === 'sys_file_reference') {
                continue;
            }
            foreach ($this->gateway->translationReferenceColumns($sitePageUid, $table, $refTable) ?? [] as $col) {
                $columns[] = $col;
            }
        }

        return array_values(array_unique($columns));
    }

    /**
     * Language-aware `file` and `inline` relation columns on `$table`.
     *
     * @return array<string, array{type: string, foreignTable: string, foreignField: string, foreignTableField: string, foreignMatchFields: array<string, string>, foreignSortby: string}>
     */
    public function languageAwareFileAndInlineColumns(string $table): array
    {
        if (!$this->tcaSchemaFactory->has($table)) {
            return [];
        }
        $columns = [];
        foreach ($this->tcaSchemaFactory->get($table)->getFields() as $field) {
            $config = $field->getConfiguration();
            $type = Value::string($config['type'] ?? null);
            if ($type !== 'file' && $type !== 'inline') {
                continue;
            }
            $foreignTable = $type === 'file'
                ? 'sys_file_reference'
                : Value::string($config['foreign_table'] ?? null);
            if ($foreignTable === '' || !$this->tcaSchemaFactory->has($foreignTable)) {
                continue;
            }
            if (!$this->tcaSchemaFactory->get($foreignTable)->isLanguageAware()) {
                continue;
            }
            $foreignField = Value::string($config['foreign_field'] ?? null);
            if ($foreignField === '' && $type === 'file') {
                $foreignField = 'uid_foreign';
            }
            if ($foreignField === '') {
                continue;
            }
            $foreignTableField = Value::string($config['foreign_table_field'] ?? null);
            if ($foreignTableField === '' && $type === 'file') {
                $foreignTableField = 'tablenames';
            }
            $matchFields = [];
            foreach (is_array($config['foreign_match_fields'] ?? null) ? $config['foreign_match_fields'] : [] as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $matchFields[$k] = (string)$v;
                }
            }
            if ($type === 'file' && !isset($matchFields['fieldname'])) {
                $matchFields['fieldname'] = $field->getName();
            }
            $foreignSortby = Value::string($config['foreign_sortby'] ?? null);
            if ($foreignSortby === '' && $type === 'file') {
                $foreignSortby = 'sorting_foreign';
            }

            $columns[$field->getName()] = [
                'type' => $type,
                'foreignTable' => $foreignTable,
                'foreignField' => $foreignField,
                'foreignTableField' => $foreignTableField,
                'foreignMatchFields' => $matchFields,
                'foreignSortby' => $foreignSortby,
            ];
        }

        return $columns;
    }

    /**
     * Live translation UID of a default-language record, or 0 if missing.
     *
     * @phpstan-impure Queries live database state which may change between calls.
     */
    public function findLiveTranslationUid(string $table, int $liveUid, int $languageUid): int
    {
        if ($liveUid <= 0 || $languageUid <= 0 || !$this->tcaSchemaFactory->has($table)) {
            return 0;
        }
        $schema = $this->tcaSchemaFactory->get($table);
        if (!$schema->isLanguageAware()) {
            return 0;
        }
        $langCap = $schema->getCapability(TcaSchemaCapability::Language);
        $langField = $langCap->getLanguageField()->getName();
        $parentField = $langCap->getTranslationOriginPointerField()->getName();

        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $constraints = [
            $qb->expr()->eq($parentField, $qb->createNamedParameter($liveUid, Connection::PARAM_INT)),
            $qb->expr()->eq($langField, $qb->createNamedParameter($languageUid, Connection::PARAM_INT)),
        ];
        if ($schema->isWorkspaceAware()) {
            $constraints[] = $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT));
        }
        $deletedField = $this->schemaInspector->softDeleteField($table);
        if ($deletedField !== null) {
            $constraints[] = $qb->expr()->eq($deletedField, $qb->createNamedParameter(0, Connection::PARAM_INT));
        }

        return Value::int($qb->select('uid')->from($table)->where(...$constraints)->setMaxResults(1)->executeQuery()->fetchOne());
    }

    /**
     * True when any active (non-deleted) workspace version exists for this
     * translation in any workspace, excluding companions of the current
     * workspace that are about to be published atomically in Step 1.
     *
     * @param list<int> $excludedCurrentWorkspaceUids Companion version UIDs in `$currentWorkspaceId`.
     */
    public function hasBlockingWorkspaceDraft(
        string $table,
        int $defaultLiveUid,
        int $translationLiveUid,
        int $languageUid,
        int $currentWorkspaceId = 0,
        array $excludedCurrentWorkspaceUids = [],
    ): bool {
        if (($defaultLiveUid <= 0 && $translationLiveUid <= 0) || $languageUid <= 0 || !$this->tcaSchemaFactory->has($table)) {
            return false;
        }
        $schema = $this->tcaSchemaFactory->get($table);
        if (!$schema->isWorkspaceAware() || !$schema->isLanguageAware()) {
            return false;
        }
        $langCap = $schema->getCapability(TcaSchemaCapability::Language);
        $langField = $langCap->getLanguageField()->getName();
        $parentField = $langCap->getTranslationOriginPointerField()->getName();

        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $matchParts = [];
        if ($defaultLiveUid > 0) {
            $matchParts[] = $qb->expr()->and(
                $qb->expr()->eq($parentField, $qb->createNamedParameter($defaultLiveUid, Connection::PARAM_INT)),
                $qb->expr()->eq($langField, $qb->createNamedParameter($languageUid, Connection::PARAM_INT)),
            );
        }
        if ($translationLiveUid > 0) {
            $matchParts[] = $qb->expr()->eq('t3ver_oid', $qb->createNamedParameter($translationLiveUid, Connection::PARAM_INT));
        }
        $matchTranslation = count($matchParts) === 1 ? $matchParts[0] : $qb->expr()->or(...$matchParts);

        $constraints = [
            $qb->expr()->gt('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            $matchTranslation,
        ];
        $deletedField = $this->schemaInspector->softDeleteField($table);
        if ($deletedField !== null) {
            $constraints[] = $qb->expr()->eq($deletedField, $qb->createNamedParameter(0, Connection::PARAM_INT));
        }

        $rows = $qb->select('uid', 't3ver_wsid')->from($table)->where(...$constraints)->executeQuery()->fetchAllAssociative();
        $excludedMap = array_fill_keys($excludedCurrentWorkspaceUids, true);
        foreach ($rows as $row) {
            $uid = Value::int($row['uid'] ?? null);
            $wsid = Value::int($row['t3ver_wsid'] ?? null);
            if ($currentWorkspaceId > 0 && $wsid === $currentWorkspaceId && isset($excludedMap[$uid])) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * True when the page already contains live free-mode records
     * (`l18n_parent = 0`, `sys_language_uid = $languageUid`) in `$table`.
     */
    public function hasFreeModeRecordsOnPage(string $table, int $pageUid, int $languageUid): bool
    {
        if ($table === 'pages' || $pageUid <= 0 || $languageUid <= 0 || !$this->tcaSchemaFactory->has($table)) {
            return false;
        }
        $schema = $this->tcaSchemaFactory->get($table);
        if (!$schema->isLanguageAware()) {
            return false;
        }
        $langCap = $schema->getCapability(TcaSchemaCapability::Language);
        $langField = $langCap->getLanguageField()->getName();
        $parentField = $langCap->getTranslationOriginPointerField()->getName();

        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $constraints = [
            $qb->expr()->eq('pid', $qb->createNamedParameter($pageUid, Connection::PARAM_INT)),
            $qb->expr()->eq($langField, $qb->createNamedParameter($languageUid, Connection::PARAM_INT)),
            $qb->expr()->eq($parentField, $qb->createNamedParameter(0, Connection::PARAM_INT)),
        ];
        if ($schema->isWorkspaceAware()) {
            $constraints[] = $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT));
        }
        $deletedField = $this->schemaInspector->softDeleteField($table);
        if ($deletedField !== null) {
            $constraints[] = $qb->expr()->eq($deletedField, $qb->createNamedParameter(0, Connection::PARAM_INT));
        }

        return $qb->select('uid')->from($table)->where(...$constraints)->setMaxResults(1)->executeQuery()->fetchOne() !== false;
    }

    public function findSite(int $pageUid): ?Site
    {
        if ($pageUid <= 0) {
            return null;
        }
        try {
            return $this->siteFinder->getSiteByPageId($pageUid);
        } catch (SiteNotFoundException) {
            return null;
        }
    }

    public function resolveSitePageUid(ToolbarContext $context, int $pageUid, int $newsUid): int
    {
        if ($context === ToolbarContext::Page || ($pageUid > 0 && $newsUid <= 0)) {
            return $pageUid;
        }
        if ($newsUid > 0 && $this->tcaSchemaFactory->has(self::NEWS_TABLE)) {
            $news = BackendUtility::getRecord(self::NEWS_TABLE, $newsUid, 'pid');
            if (is_array($news)) {
                return Value::int($news['pid'] ?? null);
            }
        }

        return $pageUid;
    }

    /**
     * Collects live default-language translatable records on `$pageUid`
     * (pages + tt_content) for the standalone "Translate all languages" action.
     *
     * @param list<int> $languageIds
     * @return array{canTranslatePage: bool, pageLanguages: array<int, array{exists: bool, missingCount: int, hasDraft: bool, freeMode: bool}>}
     */
    private function summarizeLivePage(int $pageUid, array $languageIds, BackendUserAuthentication $user): array
    {
        $records = $this->liveTranslatableRecordsForPage($pageUid, $user);
        if ($records === []) {
            return ['canTranslatePage' => false, 'pageLanguages' => []];
        }

        $pageLanguages = [];
        foreach ($languageIds as $langId) {
            $exists = false;
            $missingCount = 0;
            $hasDraft = false;
            $freeMode = false;
            foreach ($records as ['table' => $table, 'uid' => $liveUid]) {
                $translationUid = $this->findLiveTranslationUid($table, $liveUid, $langId);
                if ($translationUid > 0) {
                    $exists = true;
                } else {
                    ++$missingCount;
                    if ($table !== 'pages' && $this->hasFreeModeRecordsOnPage($table, $pageUid, $langId)) {
                        $freeMode = true;
                    }
                }
                if ($this->hasBlockingWorkspaceDraft($table, $liveUid, $translationUid, $langId)) {
                    $hasDraft = true;
                }
            }
            $pageLanguages[$langId] = [
                'exists' => $exists,
                'missingCount' => $missingCount,
                'hasDraft' => $hasDraft,
                'freeMode' => $freeMode,
            ];
        }

        return [
            'canTranslatePage' => true,
            'pageLanguages' => $pageLanguages,
        ];
    }

    /**
     * Live default-language records on `$pageUid` that are configured for
     * autotranslate, not excluded, and editable by `$user`.
     *
     * @return list<array{table: string, uid: int, pageId: int}>
     */
    public function liveTranslatableRecordsForPage(int $pageUid, BackendUserAuthentication $user): array
    {
        if ($pageUid <= 0) {
            return [];
        }
        $tablesToTranslate = $this->gateway->tablesToTranslate();
        $records = [];

        // 1. Page record itself.
        if (in_array('pages', $tablesToTranslate, true)
            && $this->canEditTableOnPage('pages', $pageUid, $user)
            && $this->gateway->translationTextfields($pageUid, 'pages') !== null
        ) {
            $page = $this->fetchLiveDefaultRecord('pages', $pageUid);
            if ($page !== null && Value::int($page['autotranslate_exclude'] ?? null) !== 1 && $user->checkRecordEditAccess('pages', $page)->isAllowed) {
                $records[] = ['table' => 'pages', 'uid' => $pageUid, 'pageId' => $pageUid];
            }
        }

        // 2. Content elements on the page (ordered by colPos, sorting, uid).
        if (in_array('tt_content', $tablesToTranslate, true)
            && $this->canEditTableOnPage('tt_content', $pageUid, $user)
            && $this->gateway->translationTextfields($pageUid, 'tt_content') !== null
        ) {
            $qb = $this->connectionPool->getQueryBuilderForTable('tt_content');
            $qb->getRestrictions()->removeAll();
            $constraints = [
                $qb->expr()->eq('pid', $qb->createNamedParameter($pageUid, Connection::PARAM_INT)),
                $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('l18n_parent', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('deleted', $qb->createNamedParameter(0, Connection::PARAM_INT)),
            ];
            $rows = $qb->select('*')
                ->from('tt_content')
                ->where(...$constraints)
                ->orderBy('colPos', 'ASC')
                ->addOrderBy('sorting', 'ASC')
                ->addOrderBy('uid', 'ASC')
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($rows as $row) {
                $row = Value::stringKeyArray($row);
                if (Value::int($row['autotranslate_exclude'] ?? null) === 1) {
                    continue;
                }
                if (!$user->checkRecordEditAccess('tt_content', $row)->isAllowed) {
                    continue;
                }
                $records[] = ['table' => 'tt_content', 'uid' => Value::int($row['uid'] ?? null), 'pageId' => $pageUid];
            }
        }

        return $records;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchLiveDefaultRecord(string $table, int $uid): ?array
    {
        if ($uid <= 0 || !$this->tcaSchemaFactory->has($table)) {
            return null;
        }
        $schema = $this->tcaSchemaFactory->get($table);
        if (!$schema->isLanguageAware()) {
            return null;
        }
        $langCap = $schema->getCapability(TcaSchemaCapability::Language);
        $langField = $langCap->getLanguageField()->getName();
        $parentField = $langCap->getTranslationOriginPointerField()->getName();

        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $constraints = [
            $qb->expr()->eq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)),
            $qb->expr()->eq($langField, $qb->createNamedParameter(0, Connection::PARAM_INT)),
            $qb->expr()->eq($parentField, $qb->createNamedParameter(0, Connection::PARAM_INT)),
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

    private function hasChangedChild(WorkspaceChange $entry): bool
    {
        foreach ($entry->children as $child) {
            if ($child->kind() !== ChangeKind::Identical) {
                return true;
            }
        }

        return false;
    }

    private function isLanguageAwareRelationColumn(string $table, string $column): bool
    {
        return isset($this->languageAwareFileAndInlineColumns($table)[$column]);
    }

    /**
     * @return list<string>
     */
    private function inlineColumnsForForeignTable(string $table, string $foreignTable): array
    {
        $matching = [];
        foreach ($this->languageAwareFileAndInlineColumns($table) as $col => $meta) {
            if ($meta['foreignTable'] === $foreignTable) {
                $matching[] = $col;
            }
        }

        return $matching;
    }
}
