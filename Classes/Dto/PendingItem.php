<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Dto;

use Webconsulting\WebconEasyWorkspace\Enum\ChangeRole;

final readonly class PendingItem
{
    /**
     * @param list<array{field: string, label: string, before: string, after: string, beforeFull: string, afterFull: string, type: string, kind: string}> $diff
     * @param list<array{kindKey: string, kindLabel: string, badge: string}> $changeBadges
     * @param list<PendingChildChange> $childChanges
     * @param list<PendingRecordReference> $publishRecords
     * @param list<PendingChangeRecord> $changeRecords
     * @param int|null $languageUid The record's language; null for a table without one.
     * @param array{table: string, uid: int, title: string}|null $parent The record this one is part of — a collection item's or file reference's element.
     * @param ChangeRole|null $role A change (counted, selectable) or a copy (offered for cleanup); null for a live record.
     * @param list<PendingCompanion> $companions Translation copies that go live and are discarded with this change.
     * @param list<array{table: string, workspaceUid: int, languageUid: int, edited: bool}> $dependents Other translations core's discard of this record removes along (pointing at its version): new ones, and with `edited` ones with edits of their own.
     * @param string $copyGroup The cleanup group of a copy: table and the record it translates.
     * @param list<string> $changedFieldLabels The labels of the fields this version changes, in the order of the record's columns, without position, page, visibility and translation pointers (what the dropdown names in its change line).
     * @param bool $visibilityChanged Whether this version hides or shows the record.
     */
    public function __construct(
        public string $table,
        public int $liveUid,
        public int $workspaceUid,
        public string $title,
        public string $kindKey,
        public string $kindLabel,
        public string $badge,
        public string $iconIdentifier,
        public ?string $thumbnailUrl,
        public bool $isPrimary,
        public bool $isChanged,
        public bool $isHidden,
        public string $tableLabel,
        public string $typeLabel,
        public ?string $editUrl,
        public ?string $contextualEditUrl = null,
        public ?string $historyUrl = null,
        public array $diff = [],
        public array $changeBadges = [],
        public array $childChanges = [],
        public array $publishRecords = [],
        public array $changeRecords = [],
        public int $historyDiffCount = 0,
        public ?int $colPos = null,
        public ?string $colPosLabel = null,
        public ?string $locateTable = null,
        public ?int $locateLiveUid = null,
        public ?int $locateWorkspaceUid = null,
        public int $tstamp = 0,
        public int $latestChangeAt = 0,
        public int $latestChangeUserUid = 0,
        public string $latestChangeUser = '',
        public int $stageId = 0,
        public ?int $languageUid = null,
        public ?array $parent = null,
        /** False for a version TYPO3 made along with an edit elsewhere (ContentChangeDetector). */
        public bool $contentChanged = true,
        public ?ChangeRole $role = null,
        public array $companions = [],
        public array $dependents = [],
        public string $copyGroup = '',
        public array $changedFieldLabels = [],
        public bool $visibilityChanged = false,
    ) {}

    /**
     * A version whose content, or the content of a record that belongs to
     * it, differs from live. A translation or an element TYPO3 only
     * versioned along with an edit elsewhere has none.
     */
    public function hasContentChanges(): bool
    {
        if (!$this->isChanged) {
            return false;
        }
        if ($this->contentChanged) {
            return true;
        }
        foreach ($this->childChanges as $child) {
            if ($child->contentChanged) {
                return true;
            }
        }

        return false;
    }

    public function isChangeRole(): bool
    {
        return $this->role === ChangeRole::Change;
    }

    /**
     * A copy with some constructor arguments replaced.
     *
     * @param array<string, mixed> $overrides Keyed by constructor argument name.
     */
    public function with(array $overrides): self
    {
        /** @var array<string, mixed> $arguments */
        $arguments = array_replace(get_object_vars($this), $overrides);

        return new self(...$arguments);
    }

    public function withPublishMetadata(): self
    {
        if (!$this->isChanged) {
            return $this;
        }

        return $this->with([
            'publishRecords' => [PendingRecordReference::fromPendingItem($this)],
            'changeRecords' => [PendingChangeRecord::fromPendingItem($this)],
        ]);
    }

    public function identityUid(): int
    {
        return $this->kindKey === 'new' || $this->liveUid <= 0 ? $this->workspaceUid : $this->liveUid;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->toClientArray(includeDiff: true);
    }

    /**
     * Serialization for the backend module (no field diffs unless asked).
     *
     * @return array<string, mixed>
     */
    public function toClientArray(bool $includeDiff = false): array
    {
        return [
            'table' => $this->table,
            'liveUid' => $this->liveUid,
            'workspaceUid' => $this->workspaceUid,
            'title' => $this->title,
            'kindKey' => $this->kindKey,
            'kindLabel' => $this->kindLabel,
            'badge' => $this->badge,
            'iconIdentifier' => $this->iconIdentifier,
            'thumbnailUrl' => $this->thumbnailUrl,
            'isPrimary' => $this->isPrimary,
            'isChanged' => $this->isChanged,
            'isHidden' => $this->isHidden,
            'tableLabel' => $this->tableLabel,
            'typeLabel' => $this->typeLabel,
            'editUrl' => $this->editUrl,
            'contextualEditUrl' => $this->contextualEditUrl,
            'historyUrl' => $this->historyUrl,
            'historyDiffCount' => $this->historyDiffCount,
            'childChanges' => array_map(static fn(PendingChildChange $child): array => $child->toArray(), $this->childChanges),
            'colPos' => $this->colPos,
            'colPosLabel' => $this->colPosLabel,
            'locateTable' => $this->locateTable,
            'locateLiveUid' => $this->locateLiveUid,
            'locateWorkspaceUid' => $this->locateWorkspaceUid,
            'tstamp' => $this->tstamp,
            'latestChangeAt' => $this->latestChangeAt,
            'latestChangeUserUid' => $this->latestChangeUserUid,
            'latestChangeUser' => $this->latestChangeUser,
            'stageId' => $this->stageId,
            'languageUid' => $this->languageUid,
            'parent' => $this->parent,
            'role' => $this->role?->value,
            'companions' => array_map(static fn(PendingCompanion $companion): array => $companion->toArray(), $this->companions),
            'dependents' => $this->dependents,
            'copyGroup' => $this->copyGroup,
            'changeBadges' => $this->isChanged ? ($this->changeBadges ?: [[
                'kindKey' => $this->kindKey,
                'kindLabel' => $this->kindLabel,
                'badge' => $this->badge,
            ]]) : [],
            'publishRecords' => array_map(static fn(PendingRecordReference $record): array => $record->toArray(), $this->publishRecords),
            'changeRecords' => array_map(
                static fn(PendingChangeRecord $record): array => $includeDiff ? $record->toArray() : [
                    'table' => $record->table,
                    'liveUid' => $record->liveUid,
                    'workspaceUid' => $record->workspaceUid,
                    'title' => $record->title,
                    'kindKey' => $record->kindKey,
                    'kindLabel' => $record->kindLabel,
                    'badge' => $record->badge,
                    'historyDiffCount' => $record->historyDiffCount,
                    'editUrl' => $record->editUrl,
                    'contextualEditUrl' => $record->contextualEditUrl,
                    'historyUrl' => $record->historyUrl,
                ],
                $this->changeRecords,
            ),
        ];
    }

    /**
     * What the toolbar dropdown renders and acts on — nothing more. The
     * module's serialization repeats every change record with its URLs;
     * the dropdown only needs the records it publishes.
     *
     * @return array<string, mixed>
     */
    public function toToolbarArray(): array
    {
        return [
            'table' => $this->table,
            'liveUid' => $this->liveUid,
            'workspaceUid' => $this->workspaceUid,
            'title' => $this->title,
            'kindKey' => $this->kindKey,
            'iconIdentifier' => $this->iconIdentifier,
            'thumbnailUrl' => $this->thumbnailUrl,
            'isPrimary' => $this->isPrimary,
            'isChanged' => $this->isChanged,
            'contentChanged' => $this->hasContentChanges(),
            'isHidden' => $this->isHidden,
            'tableLabel' => $this->tableLabel,
            'typeLabel' => $this->typeLabel,
            'editUrl' => $this->editUrl,
            'contextualEditUrl' => $this->contextualEditUrl,
            'historyUrl' => $this->historyUrl,
            'historyDiffCount' => $this->historyDiffCount,
            'childChanges' => array_map(static fn(PendingChildChange $child): array => $child->toToolbarArray(), $this->childChanges),
            'colPosLabel' => $this->colPosLabel,
            'locateTable' => $this->locateTable,
            'locateLiveUid' => $this->locateLiveUid,
            'locateWorkspaceUid' => $this->locateWorkspaceUid,
            'tstamp' => $this->tstamp,
            'latestChangeAt' => $this->latestChangeAt,
            'latestChangeUserUid' => $this->latestChangeUserUid,
            'latestChangeUser' => $this->latestChangeUser,
            'languageUid' => $this->languageUid,
            'parent' => $this->parent,
            // The record and the records nested below it; the server adds
            // the companions when it publishes or discards.
            'publishRecords' => array_map(static fn(PendingRecordReference $record): array => $record->toArray(), $this->publishRecords),
            'role' => $this->role?->value,
            'companions' => array_map(static fn(PendingCompanion $companion): array => $companion->toArray(), $this->companions),
            'dependents' => $this->dependents,
            'copyGroup' => $this->copyGroup,
            // What changed, in the editor's words: the change line of the row.
            'changedFields' => $this->changedFieldLabels,
            'visibilityChanged' => $this->visibilityChanged,
        ];
    }
}
