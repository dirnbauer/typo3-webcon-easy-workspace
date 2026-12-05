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

const root = document.querySelector('[data-wew-module]');
const LABELS = parseLabelMap(root);
const HISTORY_ROLLBACK_ENDPOINT = TYPO3.settings.ajaxUrls?.webcon_easy_workspace_history_rollback || '';

// The module publishes and discards through form posts that reload this
// frame. The toolbar of this tab re-counts on that load by itself
// (`typo3-module-loaded`) and hands a changed count to the other tabs, so
// the module does not announce anything: a message from here made every
// open tab ask the server on every module load.
if (root) {
  init(root);
  initDocHeader(root);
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
    }
  });

  // Selection counter updates as the editor (de)checks rows.
  container.addEventListener('change', (event) => {
    const check = event.target.closest('[data-wew-row-check]');
    if (!check) return;
    updateSelectionSummary(container);
  });

  // Publishing, requesting review and approving post the form and reload
  // the frame: one post only, and the bar says it is busy until then.
  container.addEventListener('submit', (event) => {
    const form = event.target.closest('[data-wew-publish-form]');
    if (form) guardSubmit(form, event);
  });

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
    submit.disabled = selected === 0;
  }
  const secondarySubmit = container.querySelector('[data-wew-secondary-submit]');
  if (secondarySubmit) {
    secondarySubmit.disabled = selected === 0;
  }
  const submitLabel = container.querySelector('[data-wew-publish-label]');
  if (submitLabel) {
    const base = label(primaryLabelKey);
    submitLabel.textContent = selected > 0 ? `${base} (${selected})` : base;
  }
  if (Number.isFinite(total)) {
    const deselect = container.querySelector('[data-wew-deselect-all]');
    if (deselect) deselect.hidden = selected === 0;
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
