<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Service\Autotranslate;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\DataHandling\Model\RecordStateFactory;
use TYPO3\CMS\Core\DataHandling\SlugHelper;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\WebconEasyWorkspace\Utility\Value;

/**
 * Translates ONLY the explicitly selected, TCA-supported text, richtext and
 * FlexForm fields of a live default-language record via
 * {@see AutotranslateGatewayInterface::translateTexts()}, without performing
 * any database writes.
 *
 * Guarantees that untouched fields, `fieldsToCopy` (`hidden`, `pi_flexform`),
 * unrelated `select`/`group`/`category` relations, and `NULL` inherited
 * `sys_file_reference` metadata fields are never clobbered.
 */
final readonly class RecordFieldTranslator
{
    public function __construct(
        private AutotranslateGatewayInterface $gateway,
    ) {}

    /**
     * Translates `$candidateFields` of `$sourceRow` into `$targetLanguageId`.
     *
     * When `$targetRow` is supplied (updating an existing translation), FlexForm
     * text leaves are merged into `$targetRow`'s existing FlexForm XML tree so
     * target-specific selects, checkboxes, links and other settings are preserved.
     *
     * @param array<string, mixed> $sourceRow
     * @param list<string> $candidateFields
     * @param array<string, mixed>|null $targetRow
     * @return array{fields: array<string, string>, translatedCount: int}
     */
    public function translateFields(
        Site $site,
        int $pageId,
        string $table,
        array $sourceRow,
        array $candidateFields,
        int $targetLanguageId,
        ?array $targetRow = null,
    ): array {
        if ($candidateFields === []) {
            return ['fields' => [], 'translatedCount' => 0];
        }

        $plainToTranslate = [];
        $htmlToTranslate = [];
        $flexColumns = [];
        $updates = [];

        foreach (array_values(array_unique($candidateFields)) as $fieldName) {
            if (!array_key_exists($fieldName, $sourceRow)) {
                continue;
            }
            $fieldConfig = $this->fieldConfigurationForRecord($sourceRow, $table, $fieldName);
            if ($fieldConfig === []) {
                continue;
            }
            $value = $sourceRow[$fieldName];

            if (($fieldConfig['type'] ?? '') === 'flex') {
                if (is_string($value) && trim($value) !== '') {
                    $flexColumns[$fieldName] = $value;
                }
                continue;
            }

            if (!$this->isSupportedTextFieldConfig($fieldConfig)) {
                continue;
            }

            // Preserve NULL metadata inheritance on sys_file_reference columns.
            if ($value === null && $this->inheritsFileMetadata($table, $fieldConfig)) {
                continue;
            }

            if ($value === null || $value === '') {
                $updates[$fieldName] = '';
                continue;
            }

            if (!is_string($value) || trim($value) === '' || is_numeric($value)) {
                continue;
            }

            if (!empty($fieldConfig['enableRichtext'])) {
                $htmlToTranslate[$fieldName] = $value;
            } else {
                $plainToTranslate[$fieldName] = $value;
            }
        }

        $translatedCount = 0;

        if ($plainToTranslate !== []) {
            $keys = array_keys($plainToTranslate);
            $results = $this->gateway->translateTexts($site, $pageId, array_values($plainToTranslate), $targetLanguageId, false);
            foreach ($keys as $index => $fieldName) {
                if (isset($results[$index])) {
                    $updates[$fieldName] = $results[$index];
                    ++$translatedCount;
                }
            }
        }

        if ($htmlToTranslate !== []) {
            $keys = array_keys($htmlToTranslate);
            $results = $this->gateway->translateTexts($site, $pageId, array_values($htmlToTranslate), $targetLanguageId, true);
            foreach ($keys as $index => $fieldName) {
                if (isset($results[$index])) {
                    $updates[$fieldName] = $results[$index];
                    ++$translatedCount;
                }
            }
        }

        foreach ($flexColumns as $flexField => $rawXml) {
            $existingTargetXml = is_array($targetRow) && is_string($targetRow[$flexField] ?? null)
                ? $targetRow[$flexField]
                : null;
            $translatedXml = $this->translateFlexFormColumn(
                $site,
                $pageId,
                $table,
                $sourceRow,
                $flexField,
                $rawXml,
                $targetLanguageId,
                $existingTargetXml,
            );
            if ($translatedXml !== null) {
                $updates[$flexField] = $translatedXml;
                ++$translatedCount;
            }
        }

        return [
            'fields' => $updates,
            'translatedCount' => $translatedCount,
        ];
    }

    /**
     * Computes a localized page slug using TYPO3 Core's `SlugHelper` when a
     * page translation is newly created or when `autotranslatePagesUpdateSlug`
     * is enabled on `$site` and a slug-source field was translated.
     *
     * @param array<string, mixed> $localizedPageRow Live localized `pages` row merged with newly translated fields.
     * @param array<string, string> $translatedFields Fields translated during this operation.
     */
    public function generateLocalizedPageSlug(
        array $localizedPageRow,
        Site $site,
        array $translatedFields,
        bool $isNewLocalization,
        BackendUserAuthentication $user,
    ): ?string {
        $slugColumn = $GLOBALS['TCA']['pages']['columns']['slug'] ?? null;
        if (!is_array($slugColumn) || !is_array($slugColumn['config'] ?? null)) {
            return null;
        }
        if (($slugColumn['exclude'] ?? false) && !$user->isAdmin() && !$user->check('non_exclude_fields', 'pages:slug')) {
            return null;
        }
        $slugConfig = Value::stringKeyArray($slugColumn['config']);

        if (!$isNewLocalization) {
            if (empty($site->getConfiguration()['autotranslatePagesUpdateSlug'])) {
                return null;
            }
            if (!$this->slugUsesAnyTranslatedField($slugConfig, $translatedFields)) {
                return null;
            }
        }

        $uid = Value::int($localizedPageRow['uid'] ?? null);
        $pid = Value::int($localizedPageRow['pid'] ?? null);
        if ($uid <= 0) {
            return null;
        }

        $slugHelper = GeneralUtility::makeInstance(SlugHelper::class, 'pages', 'slug', $slugConfig);
        $state = RecordStateFactory::forName('pages')->fromArray($localizedPageRow, $pid, $uid);
        $slug = $slugHelper->generate($localizedPageRow, $pid);

        $evalList = GeneralUtility::trimExplode(',', Value::string($slugConfig['eval'] ?? null), true);
        if (in_array('uniqueInSite', $evalList, true)) {
            $slug = $slugHelper->buildSlugForUniqueInSite($slug, $state);
        } elseif (in_array('uniqueInPid', $evalList, true)) {
            $slug = $slugHelper->buildSlugForUniqueInPid($slug, $state);
        } elseif (in_array('unique', $evalList, true)) {
            $slug = $slugHelper->buildSlugForUniqueInTable($slug, $state);
        }

        $previousSlug = Value::string($localizedPageRow['slug'] ?? null);

        return $slug !== '' && $slug !== $previousSlug ? $slug : null;
    }

    /**
     * @param array<string, mixed> $slugConfig
     * @param array<string, string> $translatedFields
     */
    private function slugUsesAnyTranslatedField(array $slugConfig, array $translatedFields): bool
    {
        $generatorOptions = is_array($slugConfig['generatorOptions'] ?? null) ? $slugConfig['generatorOptions'] : [];
        $fieldGroups = is_array($generatorOptions['fields'] ?? null) ? $generatorOptions['fields'] : [];
        foreach ($fieldGroups as $group) {
            $names = is_array($group) ? $group : GeneralUtility::trimExplode(',', Value::string($group), true);
            foreach ($names as $fieldName) {
                if (is_string($fieldName) && array_key_exists($fieldName, $translatedFields)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Translates ONLY TCA-supported text/richtext leaf values inside a FlexForm
     * XML document. When `$existingTargetXml` is present and valid, merges the
     * translated text leaves into the existing target XML tree (creating only
     * missing sheet/language/field paths) so target-specific selects, checkboxes,
     * links and other settings are preserved untouched.
     *
     * @param array<string, mixed> $sourceRow
     */
    private function translateFlexFormColumn(
        Site $site,
        int $pageId,
        string $table,
        array $sourceRow,
        string $columnName,
        string $rawSourceXml,
        int $targetLanguageId,
        ?string $existingTargetXml = null,
    ): ?string {
        $sourceDom = $this->loadXmlDocument($rawSourceXml);
        if ($sourceDom === null) {
            return null;
        }
        $fieldConfigs = $this->flexFormFieldConfigs($sourceRow, $table, $columnName);
        if ($fieldConfigs === []) {
            return null;
        }

        $xpath = new \DOMXPath($sourceDom);
        $sourceDataNodes = $xpath->query('/T3FlexForms/data');
        $sourceData = $sourceDataNodes instanceof \DOMNodeList ? $sourceDataNodes->item(0) : null;
        if (!$sourceData instanceof \DOMElement) {
            return null;
        }

        $fieldNodes = $xpath->query('.//field', $sourceData);
        if (!$fieldNodes instanceof \DOMNodeList) {
            return null;
        }

        /** @var list<array{path: list<array{tag: string, index: string|null}>, text: string}> $plainEntries */
        $plainEntries = [];
        /** @var list<array{path: list<array{tag: string, index: string|null}>, text: string}> $htmlEntries */
        $htmlEntries = [];

        foreach ($fieldNodes as $fieldNode) {
            if (!$fieldNode instanceof \DOMElement) {
                continue;
            }
            $fieldName = trim($fieldNode->getAttribute('index'));
            if ($fieldName === '') {
                continue;
            }

            foreach ($fieldNode->childNodes as $childNode) {
                if (!$childNode instanceof \DOMElement || $childNode->localName !== 'value') {
                    continue;
                }
                // Skip container <value> elements that wrap nested <el> structures.
                if ($this->hasElementChild($childNode)) {
                    continue;
                }
                $path = $this->buildFlexPathFromData($childNode, $sourceData);
                if ($path === []) {
                    continue;
                }
                $dsKey = $this->flexDataStructureKeyForPath($path);
                if ($dsKey === '' || !isset($fieldConfigs[$dsKey])) {
                    continue;
                }
                $isRichtext = $fieldConfigs[$dsKey]['richtext'];

                $value = $childNode->textContent;
                if (trim($value) === '' || is_numeric($value)) {
                    continue;
                }
                if (!$isRichtext && $value !== strip_tags($value)) {
                    continue;
                }
                if ($isRichtext) {
                    $htmlEntries[] = ['path' => $path, 'text' => $value];
                } else {
                    $plainEntries[] = ['path' => $path, 'text' => $value];
                }
            }
        }

        if ($plainEntries === [] && $htmlEntries === []) {
            return null;
        }

        /** @var list<array{path: list<array{tag: string, index: string|null}>, value: string}> $replacements */
        $replacements = [];
        if ($plainEntries !== []) {
            $translatedPlain = $this->gateway->translateTexts(
                $site,
                $pageId,
                array_column($plainEntries, 'text'),
                $targetLanguageId,
                false,
            );
            foreach ($plainEntries as $index => $entry) {
                if (isset($translatedPlain[$index])) {
                    $replacements[] = ['path' => $entry['path'], 'value' => $translatedPlain[$index]];
                }
            }
        }
        if ($htmlEntries !== []) {
            $translatedHtml = $this->gateway->translateTexts(
                $site,
                $pageId,
                array_column($htmlEntries, 'text'),
                $targetLanguageId,
                true,
            );
            foreach ($htmlEntries as $index => $entry) {
                if (isset($translatedHtml[$index])) {
                    $replacements[] = ['path' => $entry['path'], 'value' => $translatedHtml[$index]];
                }
            }
        }

        if ($replacements === []) {
            return null;
        }

        $targetDom = ($existingTargetXml !== null && trim($existingTargetXml) !== '')
            ? $this->loadXmlDocument($existingTargetXml)
            : null;
        if ($targetDom === null) {
            $targetDom = $sourceDom;
        }

        $targetRoot = $targetDom->documentElement;
        if (!$targetRoot instanceof \DOMElement) {
            return null;
        }
        $targetData = $this->findOrCreateDirectChild($targetDom, $targetRoot, 'data', null);

        foreach ($replacements as $replacement) {
            $cursor = $targetData;
            foreach ($replacement['path'] as $step) {
                $cursor = $this->findOrCreateDirectChild($targetDom, $cursor, $step['tag'], $step['index']);
            }
            while ($cursor->firstChild !== null) {
                $cursor->removeChild($cursor->firstChild);
            }
            $cursor->appendChild($targetDom->createTextNode($replacement['value']));
        }

        $resultXml = $targetDom->saveXML();

        return is_string($resultXml) && $resultXml !== '' ? $resultXml : null;
    }

    private function loadXmlDocument(string $xml): ?\DOMDocument
    {
        $dom = new \DOMDocument('1.0', 'utf-8');
        $dom->preserveWhiteSpace = true;
        $dom->formatOutput = false;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $dom->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $loaded && $dom->documentElement instanceof \DOMElement ? $dom : null;
    }

    private function hasElementChild(\DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builds the ordered path of `(tag, index)` steps from `$dataRoot` down to `$leaf`.
     *
     * @return list<array{tag: string, index: string|null}>
     */
    private function buildFlexPathFromData(\DOMElement $leaf, \DOMElement $dataRoot): array
    {
        $steps = [];
        $current = $leaf;
        while ($current !== $dataRoot) {
            $tag = $current->localName;
            if (!is_string($tag) || $tag === '') {
                return [];
            }
            $steps[] = [
                'tag' => $tag,
                'index' => $current->hasAttribute('index') ? $current->getAttribute('index') : null,
            ];
            $parent = $current->parentNode;
            if (!$parent instanceof \DOMElement) {
                return [];
            }
            $current = $parent;
        }

        return array_reverse($steps);
    }

    private function findOrCreateDirectChild(
        \DOMDocument $dom,
        \DOMElement $parent,
        string $tag,
        ?string $index,
    ): \DOMElement {
        foreach ($parent->childNodes as $child) {
            if (!$child instanceof \DOMElement || $child->localName !== $tag) {
                continue;
            }
            if ($index === null) {
                if (!$child->hasAttribute('index')) {
                    return $child;
                }
            } elseif ($child->hasAttribute('index') && $child->getAttribute('index') === $index) {
                return $child;
            }
        }

        $created = $dom->createElement($tag);
        if ($index !== null) {
            $created->setAttribute('index', $index);
        }
        $parent->appendChild($created);

        return $created;
    }

    /**
     * Converts a FlexForm data XML path (from `<data>` down to the leaf
     * `<value>` node) into its canonical DataStructure key:
     *  - normal field: `sDEF/settings.heading`
     *  - section item field: `sDEF/settings.items/card/title`
     *  - nested non-section container field: `sDEF/group/sub`
     *
     * @param list<array{tag: string, index: string|null}> $path
     */
    private function flexDataStructureKeyForPath(array $path): string
    {
        $segments = [];
        $count = count($path);
        // Exclude the trailing leaf `<value index="vDEF">`.
        $limit = $count - 1;
        for ($i = 0; $i < $limit; ++$i) {
            $step = $path[$i];
            $tag = $step['tag'];
            $index = $step['index'] ?? '';
            if ($tag === 'sheet') {
                if ($index === '') {
                    return '';
                }
                $segments[] = $index;
                continue;
            }
            if ($tag === 'language' || $tag === 'el' || $tag === 'section') {
                continue;
            }
            if ($tag === 'itemType') {
                if ($index === '') {
                    return '';
                }
                $segments[] = $index;
                continue;
            }
            if ($tag === 'field') {
                // Section item wrapper: `<field index="65a1"><value index="card"><el>...`
                // Skip the dynamic section item instance ID and keep the container type (`card`).
                if ($i + 2 < $limit
                    && $path[$i + 1]['tag'] === 'value'
                    && $path[$i + 2]['tag'] === 'el'
                ) {
                    $containerType = $path[$i + 1]['index'] ?? '';
                    if ($containerType === '') {
                        return '';
                    }
                    $segments[] = $containerType;
                    ++$i;
                    continue;
                }
                if ($index === '') {
                    return '';
                }
                $segments[] = $index;
            }
        }

        return implode('/', $segments);
    }

    /**
     * Parses a FlexForm DataStructure XML and returns supported translatable
     * field configurations keyed by full structural path (`sheet/field` or
     * `sheet/section/containerType/field`), preventing leaf-name collisions
     * across sheets or section container types.
     *
     * @param array<string, mixed> $sourceRow
     * @return array<string, array{richtext: bool}>
     */
    private function flexFormFieldConfigs(array $sourceRow, string $table, string $columnName): array
    {
        $fieldConfig = $this->fieldConfigurationForRecord($sourceRow, $table, $columnName);
        $ds = $fieldConfig['ds'] ?? null;
        $dsXmlString = null;
        if (is_string($ds)) {
            $dsXmlString = $ds;
        } elseif (is_array($ds)) {
            $pointerField = Value::string($fieldConfig['ds_pointerField'] ?? null);
            $candidates = ['default'];
            if ($pointerField !== '') {
                $parts = GeneralUtility::trimExplode(',', $pointerField, true);
                if (count($parts) === 1) {
                    $v1 = Value::string($sourceRow[$parts[0]] ?? null);
                    $candidates = [$v1, 'default'];
                } elseif (count($parts) === 2) {
                    $v1 = Value::string($sourceRow[$parts[0]] ?? null);
                    $v2 = Value::string($sourceRow[$parts[1]] ?? null);
                    $candidates = [$v1 . ',' . $v2, $v1 . ',*', '*,' . $v2, $v1, 'default'];
                }
            }
            foreach ($candidates as $key) {
                if ($key !== '' && is_string($ds[$key] ?? null)) {
                    $dsXmlString = $ds[$key];
                    break;
                }
            }
        }

        if ($dsXmlString === null || $dsXmlString === '') {
            return [];
        }
        $dsXmlString = $this->resolveFlexFileReference($dsXmlString);
        if ($dsXmlString === null) {
            return [];
        }
        $dsDom = $this->loadXmlDocument($dsXmlString);
        if ($dsDom === null || !$dsDom->documentElement instanceof \DOMElement) {
            return [];
        }

        $configs = [];
        $sheetsNode = $this->firstDirectChildElement($dsDom->documentElement, 'sheets');
        if ($sheetsNode !== null) {
            foreach ($sheetsNode->childNodes as $sheetNode) {
                if (!$sheetNode instanceof \DOMElement) {
                    continue;
                }
                $sheetName = $sheetNode->localName;
                if (!is_string($sheetName) || $sheetName === '') {
                    continue;
                }
                $sheetRoot = $this->firstDirectChildElement($sheetNode, 'ROOT');
                if ($sheetRoot === null && !$this->hasElementChild($sheetNode)) {
                    $external = $this->resolveFlexFileReference(trim($sheetNode->textContent));
                    $extDom = $external !== null ? $this->loadXmlDocument($external) : null;
                    if ($extDom !== null && $extDom->documentElement instanceof \DOMElement) {
                        $sheetRoot = $extDom->documentElement->localName === 'ROOT'
                            ? $extDom->documentElement
                            : $this->firstDirectChildElement($extDom->documentElement, 'ROOT');
                    }
                }
                $elNode = $sheetRoot !== null ? $this->firstDirectChildElement($sheetRoot, 'el') : null;
                if ($elNode !== null) {
                    $this->collectFlexFormElementConfigs($elNode, $sheetName, $configs);
                }
            }
        } else {
            $rootNode = $this->firstDirectChildElement($dsDom->documentElement, 'ROOT');
            $elNode = $rootNode !== null ? $this->firstDirectChildElement($rootNode, 'el') : null;
            if ($elNode !== null) {
                $this->collectFlexFormElementConfigs($elNode, 'sDEF', $configs);
            }
        }

        return $configs;
    }

    /**
     * @param array<string, array{richtext: bool}> $configs
     */
    private function collectFlexFormElementConfigs(\DOMElement $elContainer, string $prefix, array &$configs): void
    {
        foreach ($elContainer->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $name = $child->localName;
            if (!is_string($name) || $name === '') {
                continue;
            }
            $currentPath = $prefix . '/' . $name;

            $nestedEl = $this->firstDirectChildElement($child, 'el');
            if ($nestedEl !== null) {
                $this->collectFlexFormElementConfigs($nestedEl, $currentPath, $configs);
                continue;
            }

            $cfgNode = $this->firstDirectChildElement($child, 'config');
            if ($cfgNode === null) {
                $tceForms = $this->firstDirectChildElement($child, 'TCEforms');
                $cfgNode = $tceForms !== null ? $this->firstDirectChildElement($tceForms, 'config') : null;
            }
            if ($cfgNode === null) {
                continue;
            }

            $type = $this->directChildText($cfgNode, 'type');
            if (!in_array($type, ['input', 'text'], true)) {
                continue;
            }
            $renderType = $this->directChildText($cfgNode, 'renderType');
            $softref = $this->directChildText($cfgNode, 'softref');
            if (in_array($renderType, ['inputLink', 'colorpicker', 'inputDateTime'], true) || str_contains($softref, 'typolink')) {
                continue;
            }
            $evalList = GeneralUtility::trimExplode(',', $this->directChildText($cfgNode, 'eval'), true);
            if (array_intersect($evalList, ['int', 'num', 'double2', 'date', 'datetime', 'time']) !== []) {
                continue;
            }
            $richtextFlag = strtolower(trim($this->directChildText($cfgNode, 'enableRichtext')));
            $configs[$currentPath] = [
                'richtext' => !in_array($richtextFlag, ['', '0', 'false'], true),
            ];
        }
    }

    private function resolveFlexFileReference(string $xmlOrFileRef): ?string
    {
        if (str_starts_with($xmlOrFileRef, 'FILE:')) {
            $fileName = GeneralUtility::getFileAbsFileName(substr($xmlOrFileRef, 5));
            if ($fileName === '' || !is_file($fileName)) {
                return null;
            }
            $contents = file_get_contents($fileName);

            return is_string($contents) && $contents !== '' ? $contents : null;
        }

        return $xmlOrFileRef !== '' ? $xmlOrFileRef : null;
    }

    private function firstDirectChildElement(\DOMElement $parent, string $localName): ?\DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $localName) {
                return $child;
            }
        }

        return null;
    }

    private function directChildText(\DOMElement $parent, string $localName): string
    {
        $child = $this->firstDirectChildElement($parent, $localName);

        return $child !== null ? trim($child->textContent) : '';
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function fieldConfigurationForRecord(array $record, string $table, string $columnName): array
    {
        $base = $GLOBALS['TCA'][$table]['columns'][$columnName]['config'] ?? null;
        if (!is_array($base)) {
            return [];
        }
        $typeField = $GLOBALS['TCA'][$table]['ctrl']['type'] ?? null;
        if (!is_string($typeField) || $typeField === '') {
            return Value::stringKeyArray($base);
        }
        $typeValue = Value::string($record[$typeField] ?? null);
        if ($typeValue === '') {
            return Value::stringKeyArray($base);
        }
        $override = $GLOBALS['TCA'][$table]['types'][$typeValue]['columnsOverrides'][$columnName]['config'] ?? null;
        if (!is_array($override)) {
            return Value::stringKeyArray($base);
        }

        return Value::stringKeyArray(array_replace_recursive($base, $override));
    }

    /**
     * @param array<string, mixed> $fieldConfig
     */
    private function isSupportedTextFieldConfig(array $fieldConfig): bool
    {
        $type = Value::string($fieldConfig['type'] ?? null);
        if (!in_array($type, ['input', 'text'], true)) {
            return false;
        }
        $renderType = Value::string($fieldConfig['renderType'] ?? null);
        if (in_array($renderType, ['inputLink', 'colorpicker', 'inputDateTime'], true)) {
            return false;
        }
        $evalList = GeneralUtility::trimExplode(',', Value::string($fieldConfig['eval'] ?? null), true);

        return array_intersect($evalList, ['int', 'num', 'double2', 'date', 'datetime', 'time']) === [];
    }

    /**
     * @param array<string, mixed> $fieldConfig
     */
    private function inheritsFileMetadata(string $table, array $fieldConfig): bool
    {
        if ($table !== 'sys_file_reference') {
            return false;
        }
        $nullable = !empty($fieldConfig['nullable']) || GeneralUtility::inList(Value::string($fieldConfig['eval'] ?? null), 'null');

        return $nullable
            && ($fieldConfig['mode'] ?? null) === 'useOrOverridePlaceholder'
            && str_starts_with(Value::string($fieldConfig['placeholder'] ?? null), '__row|uid_local|metadata|');
    }
}
