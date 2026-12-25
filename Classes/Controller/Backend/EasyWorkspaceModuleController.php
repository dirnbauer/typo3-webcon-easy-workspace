<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder as BackendUriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use Webconsulting\WebconEasyWorkspace\Configuration\ConfigurationProvider;
use Webconsulting\WebconEasyWorkspace\Enum\ModuleSection;
use Webconsulting\WebconEasyWorkspace\Security\BackendAccessGuard;
use Webconsulting\WebconEasyWorkspace\Service\EasyWorkspaceModuleDocHeaderBuilder;
use Webconsulting\WebconEasyWorkspace\Service\LocalizationService;
use Webconsulting\WebconEasyWorkspace\Service\ModuleSectionViewDataFactory;
use Webconsulting\WebconEasyWorkspace\Service\PublishSelectedService;
use Webconsulting\WebconEasyWorkspace\Utility\PublishSelectionNormalizer;
use Webconsulting\WebconEasyWorkspace\Utility\Value;
use Webconsulting\WebconEasyWorkspace\Utility\WorkspaceTablePolicy;

#[AsController]
final readonly class EasyWorkspaceModuleController
{
    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private PageRenderer $pageRenderer,
        private BackendUriBuilder $backendUriBuilder,
        private TcaSchemaFactory $tcaSchemaFactory,
        private BackendAccessGuard $accessGuard,
        private ConfigurationProvider $configurationProvider,
        private LocalizationService $localizationService,
        private PublishSelectedService $publishService,
        private FlashMessageService $flashMessageService,
        private WorkspaceTablePolicy $workspaceTablePolicy,
        private PublishSelectionNormalizer $publishSelectionNormalizer,
        private ModuleSectionViewDataFactory $sectionViewDataFactory,
        private EasyWorkspaceModuleDocHeaderBuilder $docHeaderBuilder,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if ($method === 'POST') {
            $parsed = $this->parsedBody($request);
            $action = Value::string(($parsed['_action'] ?? null));
            if ($action === 'publish') {
                return $this->handlePublish($request);
            }
            if ($action === 'request-review') {
                return $this->handleRequestReview($request);
            }
            if ($action === 'approve-publish') {
                return $this->handleApproveAndPublish($request);
            }
            if ($action === 'discard') {
                return $this->handleDiscard($request);
            }
        }

        return $this->renderModule($request);
    }

    private function renderModule(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        $pageUid = Value::int($queryParams['id'] ?? null);
        $newsUid = Value::int($queryParams['newsUid'] ?? null);
        $section = $this->resolveSection($request);

        $newsRecord = $this->resolveNewsRecord($newsUid);
        if ($pageUid <= 0 && $newsRecord !== []) {
            $pageUid = Value::int($newsRecord['pid'] ?? null);
        }

        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $pageRecord = $this->resolvePageRecord($pageUid, $request);
        $rootLine = $this->resolveRootLine($pageUid, $request);
        $activeWorkspaceId = $this->accessGuard->activeWorkspaceId($request);
        $config = $this->configurationProvider->get($pageUid > 0 ? $pageUid : null);

        $this->pageRenderer->loadJavaScriptModule('@webconsulting/webcon-easy-workspace/easy-workspace-module.js');
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/element/contextual-record-edit-trigger.js');
        $this->pageRenderer->addCssFile('EXT:webcon_easy_workspace/Resources/Public/Css/tokens.css');
        $this->pageRenderer->addCssFile('EXT:webcon_easy_workspace/Resources/Public/Css/module.css');
        $this->pageRenderer->addCssFile('EXT:webcon_easy_workspace/Resources/Public/Css/diff.css');

        $moduleTemplate->makeDocHeaderModuleMenu($this->buildModuleMenuParameters($pageUid, $newsUid));

        if ($pageRecord !== []) {
            $moduleTemplate->getDocHeaderComponent()->setPageBreadcrumb($pageRecord);
            $this->docHeaderBuilder->addPageActionButtons($moduleTemplate, $request, $pageRecord, $pageUid, $rootLine);
        }

        $pageTitle = $newsRecord !== []
            ? BackendUtility::getRecordTitle('tx_news_domain_model_news', $newsRecord)
            : ($pageRecord !== [] ? BackendUtility::getRecordTitle('pages', $pageRecord) : '');
        $moduleTemplate->setTitle($this->localizationService->translate('module.title'), $pageTitle);

        $canRender = $config['enabled'] && $activeWorkspaceId > 0;
        $disabledMessage = $this->disabledMessage($config['enabled'], $activeWorkspaceId);
        $hasContext = $section === ModuleSection::Diagnostics || $pageUid > 0 || $newsUid > 0;

        $viewData = [
            'moduleTitle' => $this->localizationService->translate('module.title'),
            'moduleDescription' => $this->localizationService->translate('module.description'),
            'sectionTitle' => $this->localizationService->translate($section->titleKey()),
            'sectionDescription' => $this->localizationService->translate($section->descriptionKey()),
            'pageTitle' => $pageTitle,
            'canRenderEasyWorkspace' => $canRender,
            'disabledMessage' => $disabledMessage,
            'section' => $section->value,
            'sectionPartial' => $section->partialName(),
            'canSeeDiagnostics' => $this->accessGuard->user($request)?->isAdmin() ?? false,
            'moduleUrls' => $this->buildModuleUrls($pageUid, $newsUid),
            'config' => $config,
            'hasContext' => $hasContext,
            'pageUid' => $pageUid,
            'newsUid' => $newsUid,
            'activeWorkspaceId' => $activeWorkspaceId,
            'formAction' => $this->buildSelfUrl($request),
            'previewLinkUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('ajax_webcon_easy_workspace_preview_link'),
            'diffUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('ajax_webcon_easy_workspace_diff'),
            'publishUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('ajax_webcon_easy_workspace_publish'),
            'translateUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('ajax_webcon_easy_workspace_translate'),
            'jsLabelsJson' => json_encode($this->buildJsLabelMap(), JSON_THROW_ON_ERROR),
            'autotranslateJson' => 'null',
        ];

        if ($canRender && $hasContext) {
            $sectionData = $this->sectionViewDataFactory->build($section, $pageUid, $newsUid, $config, $activeWorkspaceId);
            $viewData['data'] = $sectionData;
            $viewData['autotranslateJson'] = json_encode($sectionData['autotranslate'] ?? null, JSON_THROW_ON_ERROR);
        }

        $moduleTemplate->assignMultiple($viewData);

        return $moduleTemplate->renderResponse('Backend/EasyWorkspace/Index');
    }

    private function handlePublish(ServerRequestInterface $request): ResponseInterface
    {
        $parsed = $this->parsedBody($request);
        $rawSelections = is_array($parsed['selections'] ?? null) ? $parsed['selections'] : [];
        $config = $this->configurationProvider->get();
        if (!$config['enabled']) {
            $this->enqueueFlash($this->localizationService->translate('error.disabled'), ContextualFeedbackSeverity::ERROR);
            return $this->redirectBack($request);
        }

        $result = $this->publishService->publish(
            $this->publishSelectionNormalizer->fromModuleForm($rawSelections),
            $this->accessGuard->user($request),
        );
        if ($result['success']) {
            $message = $result['published'] > 0
                ? $this->localizationService->translate('publish.success.message', ['count' => $result['published']])
                : $this->localizationService->translate('module.publish.empty');
            $severity = $result['published'] > 0 ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::INFO;
            $this->enqueueFlash($message, $severity, $this->localizationService->translate('publish.success.title'));
            $this->enqueueWarnings($result['warnings'], 'publish.warning.title');
        } else {
            $errors = implode(' / ', $result['errors'] ?: [$this->localizationService->translate('error.unknown')]);
            $this->enqueueFlash($errors, ContextualFeedbackSeverity::WARNING, $this->localizationService->translate('publish.warning.title'));
        }

        return $this->redirectBack($request);
    }

    private function handleRequestReview(ServerRequestInterface $request): ResponseInterface
    {
        $parsed = $this->parsedBody($request);
        $rawSelections = is_array($parsed['selections'] ?? null) ? $parsed['selections'] : [];
        $config = $this->configurationProvider->get();
        if (!$config['enabled']) {
            $this->enqueueFlash($this->localizationService->translate('error.disabled'), ContextualFeedbackSeverity::ERROR);
            return $this->redirectBack($request);
        }

        $result = $this->publishService->requestReview(
            $this->publishSelectionNormalizer->fromModuleForm($rawSelections),
            $this->accessGuard->user($request),
        );
        if ($result['success']) {
            $message = $result['changed'] > 0
                ? $this->localizationService->translate('review.success.message', ['count' => $result['changed']])
                : $this->localizationService->translate('module.publish.empty');
            $severity = $result['changed'] > 0 ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::INFO;
            $this->enqueueFlash($message, $severity, $this->localizationService->translate('review.success.title'));
            $this->enqueueWarnings($result['warnings'], 'review.warning.title');
        } else {
            $errors = implode(' / ', $result['errors'] ?: [$this->localizationService->translate('error.unknown')]);
            $this->enqueueFlash($errors, ContextualFeedbackSeverity::WARNING, $this->localizationService->translate('review.warning.title'));
        }

        return $this->redirectBack($request);
    }

    private function handleApproveAndPublish(ServerRequestInterface $request): ResponseInterface
    {
        $parsed = $this->parsedBody($request);
        $rawSelections = is_array($parsed['selections'] ?? null) ? $parsed['selections'] : [];
        $config = $this->configurationProvider->get();
        if (!$config['enabled']) {
            $this->enqueueFlash($this->localizationService->translate('error.disabled'), ContextualFeedbackSeverity::ERROR);
            return $this->redirectBack($request);
        }

        $result = $this->publishService->approveAndPublish(
            $this->publishSelectionNormalizer->fromModuleForm($rawSelections),
            $this->accessGuard->user($request),
        );
        if ($result['success']) {
            $message = $result['published'] > 0
                ? $this->localizationService->translate('approval.success.message', ['count' => $result['published']])
                : $this->localizationService->translate('module.publish.empty');
            $severity = $result['published'] > 0 ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::INFO;
            $this->enqueueFlash($message, $severity, $this->localizationService->translate('approval.success.title'));
            $this->enqueueWarnings($result['warnings'], 'approval.warning.title');
        } else {
            $errors = implode(' / ', $result['errors'] ?: [$this->localizationService->translate('error.unknown')]);
            $this->enqueueFlash($errors, ContextualFeedbackSeverity::WARNING, $this->localizationService->translate('approval.warning.title'));
        }

        return $this->redirectBack($request);
    }

    private function handleDiscard(ServerRequestInterface $request): ResponseInterface
    {
        $parsed = $this->parsedBody($request);
        $table = Value::string($parsed['table'] ?? null);
        $workspaceUid = Value::int($parsed['workspaceUid'] ?? null);
        $config = $this->configurationProvider->get();
        if (!$config['enabled']) {
            $this->enqueueFlash($this->localizationService->translate('error.disabled'), ContextualFeedbackSeverity::ERROR);
            return $this->redirectBack($request);
        }
        if (!$config['enableRevert']) {
            $this->enqueueFlash($this->localizationService->translate('error.revertDisabled'), ContextualFeedbackSeverity::ERROR);
            return $this->redirectBack($request);
        }
        if (!$this->workspaceTablePolicy->isAllowed($table) || $workspaceUid <= 0) {
            $this->enqueueFlash($this->localizationService->translate('error.missingTableWorkspace'), ContextualFeedbackSeverity::ERROR);
            return $this->redirectBack($request);
        }
        if (!$this->accessGuard->canModifyTable($table, $request)) {
            $this->enqueueFlash($this->localizationService->translate('error.noTablePermission'), ContextualFeedbackSeverity::ERROR);
            return $this->redirectBack($request);
        }

        $result = $this->publishService->discard($table, $workspaceUid, $this->accessGuard->user($request));
        if ($result['success']) {
            $message = $this->localizationService->translate('discard.success.message', ['title' => '#' . $workspaceUid]);
            if ($result['dependentsDiscarded'] > 0) {
                $message .= ' ' . $this->localizationService->translate('discard.success.dependents', ['count' => $result['dependentsDiscarded']]);
            }
            $this->enqueueFlash(
                $message,
                ContextualFeedbackSeverity::OK,
                $this->localizationService->translate('discard.success.title'),
            );
            $this->enqueueWarnings($result['warnings'], 'discard.warning.title');
        } else {
            $errors = implode(' / ', $result['errors'] ?: [$this->localizationService->translate('error.unknown')]);
            $this->enqueueFlash($errors, ContextualFeedbackSeverity::ERROR, $this->localizationService->translate('discard.error.title'));
        }

        return $this->redirectBack($request);
    }

    /**
     * @return array<value-of<ModuleSection>, string>
     */
    private function buildModuleUrls(int $pageUid, int $newsUid): array
    {
        $parameters = $this->buildModuleMenuParameters($pageUid, $newsUid);
        $urls = [];
        foreach (ModuleSection::cases() as $section) {
            $urls[$section->value] = (string)$this->backendUriBuilder->buildUriFromRoute($section->moduleIdentifier(), $parameters);
        }

        return $urls;
    }

    private function resolveSection(ServerRequestInterface $request): ModuleSection
    {
        $section = $this->requestedSection($request);
        // Diagnostics expose schema-level scan details (orphaned rows,
        // raw repair SQL) — admin only, mirroring the module registration.
        if ($section->isAdminOnly() && !($this->accessGuard->user($request)?->isAdmin() ?? false)) {
            return ModuleSection::Pending;
        }

        return $section;
    }

    private function requestedSection(ServerRequestInterface $request): ModuleSection
    {
        $path = rtrim($request->getUri()->getPath(), '/');
        if (str_ends_with($path, '/module/content/easy-workspace')) {
            return ModuleSection::Pending;
        }

        $module = $request->getAttribute('module');
        if ($module instanceof ModuleInterface) {
            return ModuleSection::fromModuleIdentifier($module->getIdentifier());
        }

        return ModuleSection::tryFrom(Value::string($request->getQueryParams()['section'] ?? null)) ?? ModuleSection::Pending;
    }

    /**
     * @return array<string, string>
     */
    private function buildJsLabelMap(): array
    {
        $keys = [
            'discard.modal.title',
            'discard.modal.message',
            'discard.modal.message.modified',
            'discard.modal.message.new',
            'discard.modal.message.delete',
            'discard.modal.message.move',
            'discard.modal.dependents',
            'discard.modal.dependentEdits',
            'discard.modal.cancel',
            'discard.modal.confirm',
            'edit.title',
            'edit.noForm',
            'edit.modalTitle',
            'diff.noTitle',
            'diff.modal.historyTitle',
            'rollback.failedTitle',
            'rollback.missingData',
            'rollback.noField',
            'rollback.confirmField',
            'rollback.confirmLinear',
            'rollback.successTitle',
            'rollback.successField',
            'rollback.successLinear',
            'rollback.errorTitle',
            'error.unknown',
            'preview.button.preview',
            'preview.open.opening',
            'preview.link.title',
            'preview.link.noUrl',
            'error.unexpected',
            'toolbar.publishToLive',
            'approval.publishSelected',
            'toolbar.publishAndTranslateCount',
            'approval.publishAndTranslateCount',
            'module.publishBar.summary',
            'toolbar.publishing',
            'module.publishBar.unselected',
            'module.approvalBar.summary',
            'module.approvalBar.unselected',
            'publish.success.title',
            'publish.success.message',
            'publish.warning.title',
            'publish.failedTitle',
            'toolbar.translate.status.update',
            'toolbar.translate.status.new',
            'toolbar.translate.status.draft',
            'toolbar.translate.status.draftTitle',
            'toolbar.translate.progress',
            'toolbar.translate.allAction',
            'toolbar.translate.allConfirmTitle',
            'toolbar.translate.allConfirmMessage',
            'toolbar.translate.allConfirmButton',
            'toolbar.translate.successTitle',
            'toolbar.translate.successMessage',
            'toolbar.translate.skippedMessage',
            'toolbar.translate.partialTitle',
            'toolbar.translate.failedTitle',
            'toolbar.translate.failedSummary',
            'toolbar.translate.retryFailed',
            'toolbar.translate.dismiss',
        ];
        $map = [];
        foreach ($keys as $key) {
            $map[$key] = $this->localizationService->translate($key);
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function buildSelfUrl(ServerRequestInterface $request, array $parameters = []): string
    {
        $query = $request->getQueryParams();
        unset($query['_action']);
        unset($query['section']);
        $merged = array_replace($query, $parameters);

        return (string)$this->backendUriBuilder->buildUriFromRoute($this->currentModuleIdentifier($request), $merged);
    }

    /**
     * @return array<string, mixed>
     */
    private function parsedBody(ServerRequestInterface $request): array
    {
        $parsedBody = $request->getParsedBody();

        return is_array($parsedBody) ? Value::stringKeyArray($parsedBody) : [];
    }

    private function redirectBack(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        unset($query['_action']);
        unset($query['section']);
        $url = (string)$this->backendUriBuilder->buildUriFromRoute($this->currentModuleIdentifier($request), $query);

        return new RedirectResponse($url, 303);
    }

    /**
     * @return array<string, int>
     */
    private function buildModuleMenuParameters(int $pageUid, int $newsUid): array
    {
        return array_filter(
            [
                'id' => $pageUid,
                'newsUid' => $newsUid,
            ],
            static fn(int $value): bool => $value > 0,
        );
    }

    private function currentModuleIdentifier(ServerRequestInterface $request): string
    {
        $module = $request->getAttribute('module');
        if ($module instanceof ModuleInterface && $module->getIdentifier() !== 'webcon_easy_workspace') {
            return $module->getIdentifier();
        }

        return ModuleSection::Pending->moduleIdentifier();
    }

    private function enqueueFlash(string $message, ContextualFeedbackSeverity $severity, string $title = ''): void
    {
        $queue = $this->flashMessageService->getMessageQueueByIdentifier();
        $queue->enqueue(new FlashMessage($message, $title, $severity, true));
    }

    /**
     * What DataHandler reported about records taken along (translation
     * copies) while the selected change itself went through.
     *
     * @param list<string> $warnings
     */
    private function enqueueWarnings(array $warnings, string $titleKey): void
    {
        if ($warnings !== []) {
            $this->enqueueFlash(implode(' / ', $warnings), ContextualFeedbackSeverity::WARNING, $this->localizationService->translate($titleKey));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvePageRecord(int $pageUid, ServerRequestInterface $request): array
    {
        $backendUser = $this->accessGuard->user($request);
        if ($pageUid <= 0 || $backendUser === null) {
            return [];
        }

        $pageRecord = BackendUtility::readPageAccess($pageUid, $backendUser->getPagePermsClause(Permission::PAGE_SHOW));

        return is_array($pageRecord) ? Value::stringKeyArray($pageRecord) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveNewsRecord(int $newsUid): array
    {
        if ($newsUid <= 0 || !$this->tcaSchemaFactory->has('tx_news_domain_model_news')) {
            return [];
        }

        $newsRecord = BackendUtility::getRecord('tx_news_domain_model_news', $newsUid);

        return is_array($newsRecord) ? Value::stringKeyArray($newsRecord) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resolveRootLine(int $pageUid, ServerRequestInterface $request): array
    {
        $backendUser = $this->accessGuard->user($request);
        if ($backendUser === null || $pageUid <= 0) {
            return [];
        }

        try {
            $rootLine = BackendUtility::BEgetRootLine($pageUid, $backendUser->getPagePermsClause(Permission::PAGE_SHOW));

            return array_values(array_map(
                Value::stringKeyArray(...),
                array_filter($rootLine, is_array(...)),
            ));
        } catch (\Throwable) {
            return [];
        }
    }

    private function disabledMessage(bool $enabled, int $activeWorkspaceId): string
    {
        if (!$enabled) {
            return $this->localizationService->translate('module.disabledBySettings');
        }
        if ($activeWorkspaceId <= 0) {
            return $this->localizationService->translate('module.liveWorkspace');
        }

        return '';
    }
}
