<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Configuration;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use Webconsulting\WebconEasyWorkspace\Enum\ToolbarLayout;
use Webconsulting\WebconEasyWorkspace\Security\BackendAccessGuard;
use Webconsulting\WebconEasyWorkspace\Utility\Value;

/**
 * Reads the Easy Workspace feature flags from User TSconfig (and
 * optionally Page TSconfig if a page context is provided).
 *
 * Defaults live in EXT:webcon_easy_workspace/Configuration/user.tsconfig
 * (auto-loaded by TYPO3 v14), so this class only needs to handle
 * normalization, type coercion and a couple of safety fallbacks if a
 * site has not touched the defaults at all.
 */
final readonly class ConfigurationProvider
{
    private const array DEFAULTS = [
        // Master switch
        'enabled' => true,
        // Per-user defaults
        'userEnabledDefault' => true,
        'showSubelementsInToolbar' => false,
        'showSubelementsInModule' => true,
        // Default for the personal dropdown layout (see ToolbarLayout)
        'layout' => 'clarity',
        // Header
        'enableWorkspaceChip' => true,
        'enablePreviewLink' => true,
        // List rendering
        'enableThumbnails' => true,
        'enableTypeLabels' => true,
        'enableHiddenBadge' => true,
        'showHidden' => true,
        'maxItems' => 200,
        // Client-side only: gates toolbar news-detail detection in JS (detectNewsUid).
        // The server never scans news off pages; use forNews() when newsUid is known.
        'enableNewsBundles' => true,
        // Per-row actions
        'enableHoverHighlight' => true,
        'enableRevert' => true,
        // Review workflow stages
        'approvalStageId' => 1,
        'publishStageId' => -10,
        // Optional EXT:autotranslate integration
        'enableAutotranslate' => true,
        'autotranslateDefaultChecked' => false,
    ];

    private const string NAMESPACE_KEY = 'webcon_easy_workspace.';
    public function __construct(private BackendAccessGuard $accessGuard) {}

    /**
     * Returns the effective configuration for the current backend user.
     *
     * @param int|null $pageUid Optional page uid — when provided, Page
     *                          TSconfig overrides at that page take
     *                          precedence over User TSconfig.
     * @return array{
     *     enabled: bool,
     *     userEnabled: bool,
     *     showSubelementsInToolbar: bool,
     *     showSubelementsInModule: bool,
     *     layout: string,
     *     enableWorkspaceChip: bool,
     *     enablePreviewLink: bool,
     *     enableThumbnails: bool,
     *     enableTypeLabels: bool,
     *     enableHiddenBadge: bool,
     *     showHidden: bool,
     *     maxItems: int,
     *     enableNewsBundles: bool,
     *     enableHoverHighlight: bool,
     *     enableRevert: bool,
     *     approvalStageId: int,
     *     publishStageId: int,
     *     enableAutotranslate: bool,
     *     autotranslateDefaultChecked: bool
     * }
     */
    public function get(?int $pageUid = null): array
    {
        $merged = self::DEFAULTS;

        // User TSconfig (applies to every backend page in the current user's session).
        $userOptions = $this->extractOptions($this->getUserTsConfig());
        $merged = array_merge($merged, $userOptions);

        // Page TSconfig overrides for the specific page context, if any.
        if ($pageUid !== null && $pageUid > 0) {
            $pageOptions = $this->extractOptions(Value::stringKeyArray(BackendUtility::getPagesTSconfig($pageUid)));
            $merged = array_merge($merged, $pageOptions);
        }

        // Normalize types.
        $tsConfigEnabled = $this->toBool($merged['enabled']);
        $userEnabled = $this->getUserSettingBool('webconEasyWorkspaceEnabled', $this->toBool($merged['userEnabledDefault']));
        return [
            'enabled' => $tsConfigEnabled && $userEnabled,
            'userEnabled' => $userEnabled,
            'showSubelementsInToolbar' => $this->getUserSettingBool('webconEasyWorkspaceShowSubelementsToolbar', $this->toBool($merged['showSubelementsInToolbar'])),
            'showSubelementsInModule' => $this->getUserSettingBool('webconEasyWorkspaceShowSubelementsModule', $this->toBool($merged['showSubelementsInModule'])),
            'layout' => $this->layout($merged['layout']),
            'enableWorkspaceChip' => $this->toBool($merged['enableWorkspaceChip']),
            'enablePreviewLink' => $this->toBool($merged['enablePreviewLink']),
            'enableThumbnails' => $this->toBool($merged['enableThumbnails']),
            'enableTypeLabels' => $this->toBool($merged['enableTypeLabels']),
            'enableHiddenBadge' => $this->toBool($merged['enableHiddenBadge']),
            'showHidden' => $this->toBool($merged['showHidden']),
            'maxItems' => max(1, Value::int($merged['maxItems'])),
            'enableNewsBundles' => $this->toBool($merged['enableNewsBundles']),
            'enableHoverHighlight' => $this->toBool($merged['enableHoverHighlight']),
            'enableRevert' => $this->toBool($merged['enableRevert']),
            'approvalStageId' => Value::int($merged['approvalStageId']),
            'publishStageId' => Value::int($merged['publishStageId']),
            'enableAutotranslate' => $this->toBool($merged['enableAutotranslate']),
            'autotranslateDefaultChecked' => $this->getUserSettingBool('webconEasyWorkspaceAutotranslateDefault', $this->toBool($merged['autotranslateDefaultChecked'])),
        ];
    }

    /**
     * Pull the `options.webcon_easy_workspace.*` subtree out of any
     * TSconfig array and flatten it into a one-level associative array.
     *
     * @param array<string, mixed> $tsConfig
     * @return array<string, mixed>
     */
    private function extractOptions(array $tsConfig): array
    {
        $optionsRoot = Value::stringKeyArray($tsConfig['options.'] ?? null);
        $options = $optionsRoot[self::NAMESPACE_KEY] ?? null;
        if (!is_array($options)) {
            return [];
        }
        $flat = [];
        foreach ($options as $key => $value) {
            if (is_string($key) && !str_ends_with($key, '.')) {
                $flat[$key] = $value;
            }
        }
        return $flat;
    }

    /**
     * @return array<string, mixed>
     */
    private function getUserTsConfig(): array
    {
        $backendUser = $this->accessGuard->user();
        if ($backendUser === null) {
            return [];
        }
        return Value::stringKeyArray($backendUser->getTSConfig());
    }

    /**
     * The editor's own choice in User Settings wins over the TSconfig
     * default. A value no layout answers to (a typo, a layout of a later
     * release) is skipped: the TSconfig default, then the default layout.
     */
    private function layout(mixed $tsConfigDefault): string
    {
        $userSettings = $this->accessGuard->user()?->getUserSettings();
        $choice = $userSettings !== null && $userSettings->has('webconEasyWorkspaceLayout')
            ? $userSettings->get('webconEasyWorkspaceLayout')
            : null;
        foreach ([$choice, $tsConfigDefault] as $value) {
            $layout = ToolbarLayout::tryFromSetting($value);
            if ($layout !== null) {
                return $layout->value;
            }
        }

        return ToolbarLayout::Clarity->value;
    }

    private function getUserSettingBool(string $key, bool $default): bool
    {
        $backendUser = $this->accessGuard->user();
        if ($backendUser === null) {
            return $default;
        }

        $userSettings = $backendUser->getUserSettings();
        if (!$userSettings->has($key)) {
            return $default;
        }

        return $this->toBool($userSettings->get($key));
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $value = strtolower(trim($value));
            return $value === '1' || $value === 'true' || $value === 'on' || $value === 'yes';
        }
        return false;
    }
}
