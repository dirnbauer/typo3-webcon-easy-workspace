/**
 * Easy Workspace backend module — interactive bindings.
 *
 * The module's HTML is fully server-rendered with Fluid. This script
 * is the small client-side complement that wires the rendered DOM
 * into TYPO3 Core's modal / notification / ajax APIs:
 *
 *   - Discard button:  Modal.confirm → POST → reload
 *   - History button:  navigate to TYPO3 core's record_history route
 *   - Diff fallback:   Modal.advanced({type: ajax}) on the diff endpoint
 *   - Edit / open:     Modal.advanced({type: iframe}, position: sheet)
 *   - Preview link:    AjaxRequest → clipboard + Notification
 *   - Publish form:    select-all sync + deselect button
 *
 * There is no client-side rendering. The Fluid layout is the source
 * of truth; this file only attaches behaviour to it.
 */

import AjaxRequest from '@typo3/core/ajax/ajax-request.js';
import Notification from '@typo3/backend/notification.js';
import Modal, { Sizes as ModalSizes, Types as ModalTypes, Positions as ModalPositions } from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import '@typo3/backend/multi-record-selection.js';
import { discardMessageKey } from '@webconsulting/webcon-easy-workspace/menu-context.js';
import { wireHistoryTabs, wireRollbackButtons } from '@webconsulting/webcon-easy-workspace/menu-modals.js';
import {
  executeSequentialTranslation,
  summarizeTranslationOutcome,
} from '@webconsulting/webcon-easy-workspace/translate-runner.js';

const root = document.querySelector('[data-wew-module]');
const LABELS = parseLabelMap(root);
const AUTOTRANSLATE = parseJsonAttr(root, 'wewAutotranslate', null);
const HISTORY_ROLLBACK_ENDPOINT = TYPO3.settings.ajaxUrls?.webcon_easy_workspace_history_rollback || '';
const JSON_HEADERS = { headers: { 'Content-Type': 'application/json; charset=utf-8' } };

let moduleTranslateBusy = false;
let moduleLastRetry = null;

// The module publishes and discards through form posts that reload this
// frame. The toolbar of this tab re-counts on that load by itself
// (`typo3-module-loaded`) and hands a changed count to the other tabs, so
// the module does not announce anything: a message from here made every
// open tab ask the server on every module load.
if (root) {
  init(root);
  initDocHeader(root);
}

function parseJsonAttr(container, key, fallback) {
  if (!container || !container.dataset?.[key]) return fallback;
  try {
    return JSON.parse(container.dataset[key]);
  } catch {
    return fallback;
  }
}

function parseLabelMap(container) {
  if (!container) return {};
  try {
    return JSON.parse(container.dataset.wewLabels || '{}');
  } catch (error) {
    console.warn('[easy-workspace-module] could not parse label map; falling back to keys.', error);
    return {};
  }
}

function init(container) {
  const diffUrl = container.dataset.wewDiffUrl || '';

  // Discard — one click, one confirm modal, one POST, one reload.
  container.addEventListener('click', (event) => {
    const discardBtn = event.target.closest('[data-wew-discard]');
    if (discardBtn) {
      event.preventDefault();
      onDiscard(discardBtn);
      return;
    }

    const editBtn = event.target.closest('[data-wew-edit]');
    if (editBtn) {
      event.preventDefault();
      onEdit(editBtn);
      return;
    }

    const historyBtn = event.target.closest('[data-wew-history-url]');
    if (historyBtn && onHistory(historyBtn)) {
      event.preventDefault();
      return;
    }

    const diffBtn = event.target.closest('[data-wew-diff]');
    if (diffBtn && diffUrl) {
      event.preventDefault();
      onDiff(diffBtn, diffUrl);
      return;
    }

    const deselectBtn = event.target.closest('[data-wew-deselect-all]');
    if (deselectBtn) {
      event.preventDefault();
      onDeselectAll(container);
      return;
    }

    const relatedOpenAllBtn = event.target.closest('[data-wew-related-open-all]');
    if (relatedOpenAllBtn) {
      event.preventDefault();
      setRelatedChangesOpen(relatedOpenAllBtn, true);
      return;
    }

    const relatedCloseAllBtn = event.target.closest('[data-wew-related-close-all]');
    if (relatedCloseAllBtn) {
      event.preventDefault();
      setRelatedChangesOpen(relatedCloseAllBtn, false);
      return;
    }

    const langPill = event.target.closest('[data-wew-module-translate-lang]');
    if (langPill && !langPill.disabled && !moduleTranslateBusy) {
      event.preventDefault();
      onModuleTranslateLangClick(container, langPill);
      return;
    }

    const translateAllBtn = event.target.closest('[data-wew-module-translate-all]');
    if (translateAllBtn && !moduleTranslateBusy) {
      event.preventDefault();
      onModuleTranslateAll(container, translateAllBtn);
      return;
    }

    const retryBtn = event.target.closest('[data-wew-module-translate-retry]');
    if (retryBtn && !moduleTranslateBusy && moduleLastRetry) {
      event.preventDefault();
      runModuleTranslation(container, moduleLastRetry, { reloadOnSuccess: true });
      return;
    }

    const dismissBtn = event.target.closest('[data-wew-module-translate-dismiss]');
    if (dismissBtn) {
      event.preventDefault();
      hideModuleTranslateBanner(container);
    }
  });

  // Selection counter updates as the editor (de)checks rows or translate options.
  container.addEventListener('change', (event) => {
    if (event.target.closest('[data-wew-module-translate-toggle]')) {
      syncModuleTranslateUi(container);
      updateSelectionSummary(container);
      return;
    }
    const check = event.target.closest('[data-wew-row-check]');
    if (!check) return;
    syncModuleTranslateUi(container);
    updateSelectionSummary(container);
  });

  // Publishing, requesting review and approving post the form and reload
  // the frame — unless "Also translate" is active on a publish action, in
  // which case two-step AJAX runs Publish first and Translate per language.
  container.addEventListener('submit', (event) => {
    const form = event.target.closest('[data-wew-publish-form]');
    if (!form) return;
    if (shouldRunPublishAndTranslate(container, form, event)) {
      event.preventDefault();
      onModulePublishAndTranslate(container, form, event.submitter);
      return;
    }
    guardSubmit(form, event);
  });

  syncModuleTranslateUi(container);
  updateSelectionSummary(container);
  initRelatedChangeControls(container);
}

/**
 * The first submit of the publish form goes through; any further one
 * (a double click, Enter held down) is stopped. Its buttons are disabled
 * and marked busy one task later — disabling the clicked button at once
 * would drop its `_action` from the form data — and the primary button
 * says "Wird veröffentlicht …". The rows stay as they are: the reload
 * after the post shows the result.
 */
export function guardSubmit(form, event) {
  if (form.dataset.wewSubmitting === '1') {
    event.preventDefault();
    return false;
  }
  form.dataset.wewSubmitting = '1';
  form.setAttribute('aria-busy', 'true');
  window.setTimeout(() => {
    for (const button of form.querySelectorAll('[data-wew-publish-submit], [data-wew-secondary-submit], [data-wew-deselect-all], [data-wew-row-check]')) {
      button.disabled = true;
    }
    const submitLabel = form.querySelector('[data-wew-publish-label]');
    if (submitLabel && event.submitter?.matches?.('[data-wew-publish-submit]')) submitLabel.textContent = label('toolbar.publishing');
  }, 0);
  return true;
}

function initDocHeader(container) {
  const previewUrl = container.dataset.wewPreviewUrl || '';
  document.addEventListener('click', (event) => {
    const previewBtn = event.target.closest('[data-wew-preview-trigger]');
    if (!previewBtn || !previewUrl) {
      return;
    }
    if (previewBtn.matches('a[href][target]') && previewBtn.dataset.wewPreviewLink) {
      return;
    }
    event.preventDefault();
    onPreview(previewBtn, previewUrl);
  });
}

function onHistory(btn) {
  const historyUrl = btn.dataset.wewHistoryUrl || '';
  if (!historyUrl) {
    return false;
  }
  window.location.href = historyUrl;
  return true;
}

/**
 * The confirm text: what discarding the change does and which other
 * translations Core's discard removes with it — new ones, and, named apart,
 * ones with edits of their own (`data-wew-dependents` and
 * `data-wew-dependent-edits`: language titles, rendered by Fluid). Built
 * from text nodes only.
 */
export function discardConfirmContent(btn) {
  const title = btn.dataset.wewTitle || '';
  const table = btn.dataset.wewTable || '';
  const paragraphs = [formatMessage(label(discardMessageKey(btn.dataset.wewKindKey || '')), { title, table })];
  const added = btn.dataset.wewDependents || '';
  const edited = btn.dataset.wewDependentEdits || '';
  if (added !== '') {
    paragraphs.push(formatMessage(label('discard.modal.dependents'), { languages: added }));
  }
  if (edited !== '') {
    paragraphs.push(formatMessage(label('discard.modal.dependentEdits'), { languages: edited }));
  }
  const content = document.createElement('div');
  content.className = 'wew-confirm';
  for (const text of paragraphs) {
    const paragraph = document.createElement('p');
    paragraph.textContent = text;
    content.append(paragraph);
  }
  return content;
}

function onDiscard(btn) {
  const table = btn.dataset.wewTable || '';
  const workspaceUid = parseInt(btn.dataset.wewWorkspaceUid || '0', 10);
  if (!table || workspaceUid <= 0) return;

  const form = btn.closest('form');
  const modal = Modal.confirm(
    label('discard.modal.title'),
    discardConfirmContent(btn),
    SeverityEnum.warning,
    [
      { text: label('discard.modal.cancel'), btnClass: 'btn-default', name: 'cancel', trigger: () => modal.hideModal() },
      { text: label('discard.modal.confirm'), btnClass: 'btn-warning', name: 'discard', active: true, trigger: () => modal.hideModal() },
    ],
  );
  modal.addEventListener('button.clicked', (event) => {
    if (event.target?.getAttribute('name') !== 'discard') return;
    submitDiscardForm(form || btn.closest('[data-wew-module]'), table, workspaceUid);
  });
}

function submitDiscardForm(referenceForm, table, workspaceUid) {
  // Submit a synthetic POST form so the controller's redirect-back
  // flow drives the reload — same flow as the publish button.
  const action = (referenceForm?.action)
    || (referenceForm?.querySelector?.('form')?.action)
    || window.location.href;
  const form = document.createElement('form');
  form.method = 'post';
  form.action = action;
  appendField(form, '_action', 'discard');
  appendField(form, 'table', table);
  appendField(form, 'workspaceUid', String(workspaceUid));
  document.body.appendChild(form);
  form.submit();
}

function appendField(form, name, value) {
  const input = document.createElement('input');
  input.type = 'hidden';
  input.name = name;
  input.value = value;
  form.appendChild(input);
}

function onEdit(btn) {
  const editUrl = btn.dataset.wewEditUrl || '';
  const contextual = btn.dataset.wewContextual === '1';
  const title = btn.dataset.wewTitle || '';
  if (!editUrl) {
    Notification.info(label('edit.title'), label('edit.noForm'));
    return;
  }
  const modal = Modal.advanced({
    title: contextual ? '' : formatMessage(label('edit.modalTitle'), { title }),
    type: ModalTypes.iframe,
    content: editUrl,
    size: contextual ? ModalSizes.expand : ModalSizes.large,
    position: ModalPositions.sheet,
    hideHeader: contextual,
    additionalCssClasses: ['wew-edit-modal-shell'],
  });
  if (contextual) {
    setupContextualEditMessageHandling(modal, btn);
  }
}

function setupContextualEditMessageHandling(modal, trigger) {
  const messageTarget = window.top || window;
  let closedFromIframe = false;
  let saved = false;

  const onMessage = (event) => {
    if (event.origin !== window.location.origin) {
      return;
    }
    if (event.data?.actionName === 'typo3:editform:saved') {
      saved = true;
    }
    if (event.data?.actionName === 'typo3:editform:closed' || event.data?.actionName === 'typo3:editform:navigate') {
      closedFromIframe = true;
      modal.hideModal();
    }
  };

  messageTarget.addEventListener('message', onMessage);
  modal.addEventListener('typo3-modal-hide', (event) => {
    if (closedFromIframe) {
      return;
    }
    event.preventDefault();
    modal.querySelector('iframe')?.contentWindow?.postMessage(
      { actionName: 'typo3:editform:requestclose' },
      window.location.origin,
    );
  });
  modal.addEventListener('typo3-modal-hidden', () => {
    messageTarget.removeEventListener('message', onMessage);
    if (saved) {
      window.location.reload();
      return;
    }
    trigger.focus();
  });
}

function onDiff(btn, diffEndpoint) {
  const table = btn.dataset.wewTable || '';
  const workspaceUid = parseInt(btn.dataset.wewWorkspaceUid || '0', 10);
  const title = btn.dataset.wewTitle || label('diff.noTitle');
  if (!table || workspaceUid <= 0) return;
  const url = `${diffEndpoint}&table=${encodeURIComponent(table)}&workspaceUid=${workspaceUid}`;
  Modal.advanced({
    title: formatMessage(label('diff.modal.historyTitle'), { title }),
    type: ModalTypes.ajax,
    content: url,
    size: ModalSizes.expand,
    additionalCssClasses: ['wew-diff-modal-shell'],
    ajaxCallback: (modal) => {
      wireHistoryTabs(modal);
      wireRollbackButtons(modal, { table, workspaceUid, title }, {
        endpoint: HISTORY_ROLLBACK_ENDPOINT,
        translate: (key, vars) => (vars === undefined ? label(key) : formatMessage(label(key), vars)),
        onSuccess: () => window.location.reload(),
      });
    },
  });
}

async function onPreview(btn, endpoint) {
  const pageUid = parseInt(btn.dataset.wewPreviewPageUid || '0', 10);
  const staticPreviewLink = btn.dataset.wewPreviewLink || '';
  if (pageUid <= 0 && !staticPreviewLink) return;

  if (staticPreviewLink) {
    openPreviewUrl(staticPreviewLink);
    return;
  }

  const previewWindow = openBlankPreviewWindow();
  btn.disabled = true;
  const labelElement = btn.querySelector('.btn-label');
  const originalLabel = labelElement?.textContent || '';
  if (labelElement) {
    labelElement.textContent = label('preview.open.opening');
  }
  try {
    const response = await new AjaxRequest(endpoint).withQueryArguments({ pageUid }).get();
    const data = await response.resolve();
    if (!data?.url) {
      closePreviewWindow(previewWindow);
      Notification.error(label('preview.link.title'), data?.error || label('preview.link.noUrl'));
      return;
    }
    openPreviewUrl(data.url, previewWindow);
  } catch (error) {
    closePreviewWindow(previewWindow);
    Notification.error(label('preview.link.title'), error?.message || label('error.unexpected'));
  } finally {
    window.setTimeout(() => {
      if (labelElement) {
        labelElement.textContent = originalLabel || label('preview.button.preview');
      }
      btn.disabled = false;
    }, 1200);
  }
}

function openBlankPreviewWindow() {
  try {
    const opener = window.top || window;
    const previewWindow = opener.open('about:blank', '_blank');
    if (previewWindow) {
      previewWindow.opener = null;
      previewWindow.document.title = label('preview.open.opening');
    }
    return previewWindow;
  } catch {
    return null;
  }
}

function openPreviewUrl(url, previewWindow = null) {
  if (previewWindow && !previewWindow.closed) {
    previewWindow.location.href = url;
    return;
  }

  try {
    const opener = window.top || window;
    const opened = opener.open(url, '_blank');
    if (opened) {
      opened.opener = null;
      return;
    }
    opener.location.href = url;
  } catch {
    try {
      (window.top || window).location.href = url;
    } catch {
      window.location.href = url;
    }
  }
}

function closePreviewWindow(previewWindow) {
  if (previewWindow && !previewWindow.closed) {
    previewWindow.close();
  }
}

function onDeselectAll(container) {
  container.querySelectorAll('[data-wew-row-check]').forEach((input) => {
    setRowCheckState(input, false);
  });
  updateSelectionSummary(container);
}

function setRowCheckState(input, checked) {
  if (input.checked === checked) {
    return;
  }
  input.checked = checked;
  input.dispatchEvent(new Event('change', { bubbles: true }));
}

function initRelatedChangeControls(container) {
  container.querySelectorAll('[data-wew-related-open-all], [data-wew-related-close-all]').forEach((button) => {
    updateRelatedChangeControls(button.closest('.card') || container);
  });

  container.addEventListener('toggle', (event) => {
    if (!event.target.closest?.('[data-wew-related-changes]')) {
      return;
    }
    updateRelatedChangeControls(event.target.closest('.card') || container);
  }, true);
}

function setRelatedChangesOpen(button, open) {
  const scope = button.closest('.card') || button.closest('[data-wew-module]') || document;
  scope.querySelectorAll('[data-wew-related-changes]').forEach((details) => {
    details.open = open;
  });
  updateRelatedChangeControls(scope);
}

function updateRelatedChangeControls(scope) {
  const relatedChanges = Array.from(scope.querySelectorAll('[data-wew-related-changes]'));
  const openCount = relatedChanges.filter((details) => details.open).length;
  scope.querySelectorAll('[data-wew-related-open-all]').forEach((button) => {
    button.disabled = relatedChanges.length === 0 || openCount === relatedChanges.length;
  });
  scope.querySelectorAll('[data-wew-related-close-all]').forEach((button) => {
    button.disabled = relatedChanges.length === 0 || openCount === 0;
  });
}

export function updateSelectionSummary(container) {
  const publishbar = container.querySelector('[data-wew-publishbar]');
  const total = parseInt(
    publishbar?.dataset.wewTotal || '0',
    10,
  );
  const summaryKey = publishbar?.dataset.wewSummaryKey || 'module.publishBar.summary';
  const unselectedKey = publishbar?.dataset.wewUnselectedKey || 'module.publishBar.unselected';
  const primaryLabelKey = publishbar?.dataset.wewPrimaryLabelKey || 'toolbar.publishToLive';
  const primaryTranslateLabelKey = publishbar?.dataset.wewPrimaryTranslateLabelKey || 'toolbar.publishAndTranslateCount';
  const selected = container.querySelectorAll('[data-wew-row-check]:checked').length;
  const counter = container.querySelector('[data-wew-selected-count]');
  if (counter) counter.textContent = String(selected);
  const summary = container.querySelector('[data-wew-publishbar-summary]');
  if (summary) {
    summary.textContent = selected > 0
      ? formatMessage(label(summaryKey), { count: selected })
      : label(unselectedKey);
  }
  const submit = container.querySelector('[data-wew-publish-submit]');
  if (submit) {
    submit.disabled = selected === 0 || moduleTranslateBusy;
  }
  const secondarySubmit = container.querySelector('[data-wew-secondary-submit]');
  if (secondarySubmit) {
    secondarySubmit.disabled = selected === 0 || moduleTranslateBusy;
  }
  const submitLabel = container.querySelector('[data-wew-publish-label]');
  if (submitLabel && !moduleTranslateBusy) {
    const translateActive = isModuleTranslateActive(container);
    if (selected > 0 && translateActive) {
      submitLabel.textContent = formatMessage(label(primaryTranslateLabelKey), { count: selected });
    } else {
      const base = label(primaryLabelKey);
      submitLabel.textContent = selected > 0 ? `${base} (${selected})` : base;
    }
  }
  if (Number.isFinite(total)) {
    const deselect = container.querySelector('[data-wew-deselect-all]');
    if (deselect) deselect.hidden = selected === 0;
  }
}

// ---- Optional EXT:autotranslate module workflow ----------------------------

function selectedTranslatableMeta(container) {
  const autotranslate = AUTOTRANSLATE;
  if (!autotranslate?.available || !autotranslate.items) return [];
  const list = [];
  container.querySelectorAll('[data-wew-row-check]:checked').forEach((input) => {
    const meta = autotranslate.items[input.value];
    if (meta?.translatable) list.push(meta);
  });
  return list;
}

function selectedModuleLanguageIds(container) {
  const ids = [];
  container.querySelectorAll('[data-wew-module-translate-lang]').forEach((btn) => {
    const raw = btn.dataset.wewModuleTranslateLang || '';
    if (raw === 'all' || btn.disabled) return;
    if (btn.getAttribute('aria-pressed') === 'true') {
      const uid = parseInt(raw, 10);
      if (uid > 0) ids.push(uid);
    }
  });
  return ids;
}

function isModuleTranslateActive(container) {
  const toggle = container.querySelector('[data-wew-module-translate-toggle]');
  if (!toggle || !toggle.checked) return false;
  if (selectedTranslatableMeta(container).length === 0) return false;
  return selectedModuleLanguageIds(container).length > 0;
}

function syncModuleTranslateUi(container) {
  const block = container.querySelector('[data-wew-module-translate]');
  if (!block || !AUTOTRANSLATE?.available) return;
  const translatable = selectedTranslatableMeta(container);
  block.hidden = translatable.length === 0;
  const toggle = container.querySelector('[data-wew-module-translate-toggle]');
  const options = container.querySelector('[data-wew-module-translate-options]');
  if (options && toggle) {
    options.hidden = !toggle.checked;
  }
  if (translatable.length === 0) return;

  const langButtons = Array.from(container.querySelectorAll('[data-wew-module-translate-lang]'))
    .filter((btn) => btn.dataset.wewModuleTranslateLang !== 'all');
  for (const btn of langButtons) {
    const uid = parseInt(btn.dataset.wewModuleTranslateLang || '0', 10);
    let allDraft = true;
    let anyUpdate = false;
    for (const item of translatable) {
      const state = item.languages?.[uid] || item.languages?.[String(uid)] || null;
      if (!state?.hasDraft) allDraft = false;
      if (state?.status === 'update') anyUpdate = true;
    }
    const status = allDraft ? 'draft' : (anyUpdate ? 'update' : 'new');
    btn.disabled = allDraft || moduleTranslateBusy;
    btn.classList.toggle('is-blocked', allDraft);
    if (allDraft) {
      btn.setAttribute('aria-pressed', 'false');
      btn.classList.remove('is-selected');
    }
    const statusEl = btn.querySelector('[data-wew-module-translate-lang-status]');
    if (statusEl) {
      statusEl.textContent = `· ${label(`toolbar.translate.status.${status}`)}`;
    }
  }
  syncModuleAllPill(container);
}

function syncModuleAllPill(container) {
  const allBtn = container.querySelector('[data-wew-module-translate-lang="all"]');
  if (!allBtn) return;
  const selectable = Array.from(container.querySelectorAll('[data-wew-module-translate-lang]'))
    .filter((btn) => btn.dataset.wewModuleTranslateLang !== 'all' && !btn.disabled);
  const allPressed = selectable.length > 0 && selectable.every((btn) => btn.getAttribute('aria-pressed') === 'true');
  allBtn.setAttribute('aria-pressed', allPressed ? 'true' : 'false');
  allBtn.classList.toggle('is-selected', allPressed);
}

function onModuleTranslateLangClick(container, btn) {
  const target = btn.dataset.wewModuleTranslateLang || '';
  const selectable = Array.from(container.querySelectorAll('[data-wew-module-translate-lang]'))
    .filter((el) => el.dataset.wewModuleTranslateLang !== 'all' && !el.disabled);
  if (target === 'all') {
    const allPressed = selectable.length > 0 && selectable.every((el) => el.getAttribute('aria-pressed') === 'true');
    for (const el of selectable) {
      el.setAttribute('aria-pressed', allPressed ? 'false' : 'true');
      el.classList.toggle('is-selected', !allPressed);
    }
  } else {
    const next = btn.getAttribute('aria-pressed') !== 'true';
    btn.setAttribute('aria-pressed', next ? 'true' : 'false');
    btn.classList.toggle('is-selected', next);
  }
  syncModuleAllPill(container);
  updateSelectionSummary(container);
}

function shouldRunPublishAndTranslate(container, form, event) {
  const publishUrl = container.dataset.wewPublishUrl || '';
  const translateUrl = container.dataset.wewTranslateUrl || '';
  if (!publishUrl || !translateUrl || !isModuleTranslateActive(container)) return false;
  const action = event.submitter?.value || '';
  return action === 'publish' || action === 'approve-publish';
}

async function onModulePublishAndTranslate(container, form, submitter) {
  if (moduleTranslateBusy) return;
  const publishUrl = container.dataset.wewPublishUrl || '';
  const pageUid = parseInt(container.dataset.wewPageUid || '0', 10);
  const newsUid = parseInt(container.dataset.wewNewsUid || '0', 10);
  const approve = submitter?.value === 'approve-publish';
  const languageIds = selectedModuleLanguageIds(container);
  const modeInput = form.querySelector('[data-wew-module-translate-mode]:checked');
  const mode = modeInput?.value === 'missing' ? 'missing' : 'changed';

  const selections = [];
  form.querySelectorAll('[data-wew-row-check]:checked').forEach((input) => {
    const [table, rawUid] = String(input.value || '').split(':');
    const workspaceUid = parseInt(rawUid || '0', 10);
    if (table && workspaceUid > 0) selections.push({ table, workspaceUid });
  });
  if (selections.length === 0) return;

  moduleTranslateBusy = true;
  setModuleControlsDisabled(container, true);
  setModulePublishLabel(container, label('toolbar.publishing'));
  hideModuleTranslateBanner(container);

  try {
    const response = await new AjaxRequest(publishUrl)
      .post({ selections, pageUid, newsUid, approve }, JSON_HEADERS);
    const result = await response.resolve();
    if (!result?.success) {
      const errors = Array.isArray(result?.errors) && result.errors.length > 0
        ? result.errors.join(' / ')
        : (result?.error || label('error.unknown'));
      Notification.warning(label('publish.warning.title'), errors);
      return;
    }
    Notification.success(
      label('publish.success.title'),
      formatMessage(label('publish.success.message'), { count: selections.length }),
    );
    if (result?.publishedTranslatable?.token && languageIds.length > 0) {
      await runModuleTranslation(
        container,
        {
          pageUid: Number(result.publishedTranslatable.pageUid) || pageUid,
          languageIds,
          mode,
          token: String(result.publishedTranslatable.token),
        },
        { reloadOnSuccess: true },
      );
      return;
    }
    window.location.reload();
  } catch (error) {
    Notification.error(label('publish.failedTitle'), error?.message || label('error.unexpected'));
  } finally {
    moduleTranslateBusy = false;
    setModuleControlsDisabled(container, false);
    updateSelectionSummary(container);
  }
}

function onModuleTranslateAll(container, trigger) {
  if (!AUTOTRANSLATE?.available || !AUTOTRANSLATE?.canTranslatePage) return;
  const pageUid = Number(AUTOTRANSLATE.pageUid || container.dataset.wewPageUid || 0);
  const languages = Array.isArray(AUTOTRANSLATE.languages) ? AUTOTRANSLATE.languages : [];
  const languageIds = languages.map((lang) => Number(lang.uid)).filter((id) => id > 0);
  if (pageUid <= 0 || languageIds.length === 0) return;

  const languageNames = languages.map((lang) => lang.title || lang.code).join(', ');
  const modal = Modal.confirm(
    label('toolbar.translate.allConfirmTitle'),
    formatMessage(label('toolbar.translate.allConfirmMessage'), { languages: languageNames }),
    SeverityEnum.info,
    [
      { text: label('discard.modal.cancel'), btnClass: 'btn-default', name: 'cancel', trigger: () => modal.hideModal() },
      { text: label('toolbar.translate.allConfirmButton'), btnClass: 'btn-primary', name: 'translate', active: true, trigger: () => modal.hideModal() },
    ],
  );
  modal.addEventListener('button.clicked', async (event) => {
    if (event.target?.getAttribute('name') !== 'translate') return;
    await runModuleTranslation(
      container,
      { pageUid, languageIds, mode: 'all', token: null },
      { reloadOnSuccess: false, trigger },
    );
  });
}

async function runModuleTranslation(container, { pageUid, languageIds, mode, token }, { reloadOnSuccess = false, trigger = null } = {}) {
  const translateUrl = container.dataset.wewTranslateUrl || '';
  if (!translateUrl || pageUid <= 0 || languageIds.length === 0) return;

  moduleTranslateBusy = true;
  moduleLastRetry = null;
  setModuleControlsDisabled(container, true);
  hideModuleTranslateBanner(container);

  const originalTriggerText = trigger?.textContent || '';
  const formatLabel = (key, vars) => (vars === undefined ? label(key) : formatMessage(label(key), vars));

  let outcome;
  try {
    outcome = await executeSequentialTranslation({
      endpoint: translateUrl,
      pageUid,
      languageIds,
      mode,
      token,
      languages: AUTOTRANSLATE?.languages || [],
      formatLabel,
      onProgress: (progress) => {
        setModulePublishLabel(container, progress);
        if (trigger) trigger.textContent = progress;
      },
    });
  } finally {
    moduleTranslateBusy = false;
    setModuleControlsDisabled(container, false);
    if (trigger && originalTriggerText) trigger.textContent = originalTriggerText;
    updateSelectionSummary(container);
  }

  const summary = summarizeTranslationOutcome(outcome, formatLabel);
  if (outcome.failed.length > 0) {
    moduleLastRetry = outcome.retryContext;
    showModuleTranslateBanner(container, summary.message, summary.bannerType || 'error');
    if (outcome.translated.length > 0) {
      Notification.warning(summary.title, summary.message);
    } else {
      Notification.error(summary.title, summary.message);
    }
    return;
  }

  if (summary.message !== '') {
    Notification.success(summary.title, summary.message);
  }
  if (outcome.skipReasons.length > 0) {
    Notification.info(
      label('toolbar.translate.successTitle'),
      formatMessage(label('toolbar.translate.skippedMessage'), { details: outcome.skipReasons.join(' · ') }),
    );
  }
  for (const note of outcome.notes) {
    Notification.info(label('toolbar.translate.successTitle'), note);
  }
  if (reloadOnSuccess) {
    window.location.reload();
  }
}

function setModuleControlsDisabled(container, disabled) {
  for (const el of container.querySelectorAll(
    '[data-wew-publish-submit], [data-wew-secondary-submit], [data-wew-deselect-all], [data-wew-row-check], [data-wew-module-translate-toggle], [data-wew-module-translate-mode], [data-wew-module-translate-all]',
  )) {
    el.disabled = disabled;
  }
  for (const pill of container.querySelectorAll('[data-wew-module-translate-lang]')) {
    if (!pill.classList.contains('is-blocked')) {
      pill.disabled = disabled;
    }
  }
}

function setModulePublishLabel(container, text) {
  const el = container.querySelector('[data-wew-publish-label]');
  if (el) el.textContent = text;
}

function showModuleTranslateBanner(container, message, type) {
  const banner = container.querySelector('[data-wew-module-translate-banner]');
  if (!banner) return;
  banner.hidden = false;
  banner.className = `wew-module-translate-banner wew-module-translate-banner--${type}`;
  banner.textContent = '';

  const text = document.createElement('p');
  text.className = 'wew-module-translate-banner__text';
  text.textContent = message;

  const actions = document.createElement('div');
  actions.className = 'wew-module-translate-banner__actions';

  const retryBtn = document.createElement('button');
  retryBtn.type = 'button';
  retryBtn.className = 'btn btn-default btn-sm';
  retryBtn.dataset.wewModuleTranslateRetry = '';
  retryBtn.textContent = label('toolbar.translate.retryFailed');

  const dismissBtn = document.createElement('button');
  dismissBtn.type = 'button';
  dismissBtn.className = 'btn btn-link btn-sm';
  dismissBtn.dataset.wewModuleTranslateDismiss = '';
  dismissBtn.textContent = label('toolbar.translate.dismiss');

  actions.append(retryBtn, dismissBtn);
  banner.append(text, actions);
}

function hideModuleTranslateBanner(container) {
  const banner = container.querySelector('[data-wew-module-translate-banner]');
  if (banner) {
    banner.hidden = true;
    banner.textContent = '';
  }
}

/**
 * Translation lookup driven by the single `data-wew-labels` JSON
 * blob the Fluid template emits on the module root. We avoid
 * bundling a label table on the JS side — the source of truth stays
 * on the PHP/XLF side.
 *
 * Fallback to the key itself if the entry is missing — the JS
 * never crashes if a label slips through; it just renders the key
 * which makes the gap obvious during development.
 */
function label(key) {
  return typeof LABELS[key] === 'string' && LABELS[key] !== '' ? LABELS[key] : key;
}

function formatMessage(template, vars) {
  let out = String(template);
  out = out.replace(
    /\{(\w+),\s*plural,\s*one\s*\{([^{}]*)\}\s*other\s*\{([^{}]*)\}\}/g,
    (_, name, one, other) => {
      const count = Number(vars?.[name] ?? 0);
      return (count === 1 ? one : other).replaceAll('#', String(count));
    },
  );
  for (const [name, value] of Object.entries(vars || {})) {
    out = out.replaceAll(`{${name}}`, String(value));
  }
  return out;
}
