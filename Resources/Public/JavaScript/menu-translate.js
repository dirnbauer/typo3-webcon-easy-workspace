import Notification from '@typo3/backend/notification.js';

import { ENDPOINTS } from '@webconsulting/webcon-easy-workspace/menu-constants.js';
import { label } from '@webconsulting/webcon-easy-workspace/menu-context.js';
import { key } from '@webconsulting/webcon-easy-workspace/menu-selection.js';
import { isChangeRow } from '@webconsulting/webcon-easy-workspace/menu-toolbar-helpers.js';
import {
  executeSequentialTranslation,
  summarizeTranslationOutcome,
} from '@webconsulting/webcon-easy-workspace/translate-runner.js';

/**
 * True when the server reported an available, configured EXT:autotranslate
 * setup with at least one eligible target language for this context.
 */
export function isAutotranslateAvailable(host) {
  return Boolean(
    host?.autotranslate?.available
    && Array.isArray(host.autotranslate.languages)
    && host.autotranslate.languages.length > 0,
  );
}

/**
 * Currently selected change items that are eligible for Publish & Translate
 * (default-language new or edited records with translatable text/file changes).
 */
export function selectedTranslatableItems(host) {
  if (!isAutotranslateAvailable(host)) return [];
  const itemMap = host.autotranslate.items && typeof host.autotranslate.items === 'object'
    ? host.autotranslate.items
    : {};
  const selection = host.selection instanceof Set ? host.selection : new Set();
  const eligible = [];
  for (const item of Array.isArray(host.items) ? host.items : []) {
    if (!isChangeRow(item)) continue;
    const itemKey = key(host, item);
    if (!selection.has(itemKey)) continue;
    const meta = itemMap[itemKey];
    if (meta && meta.translatable) {
      eligible.push(meta);
    }
  }
  return eligible;
}

/**
 * Per-language pill state derived from the currently selected translatable
 * items: `draft` (blocked for every selected item), `new` (missing in every
 * selected item), or `update` (at least one selected item already has a
 * connected translation in this language).
 */
export function languageOptionStates(host, selectedItems = selectedTranslatableItems(host)) {
  if (!isAutotranslateAvailable(host)) return [];
  return host.autotranslate.languages.map((lang) => {
    const uid = Number(lang.uid);
    let allDraft = selectedItems.length > 0;
    let anyUpdate = false;
    let anyFreeMode = false;
    for (const item of selectedItems) {
      const state = item.languages?.[uid] || item.languages?.[String(uid)] || null;
      if (!state?.hasDraft) allDraft = false;
      if (state?.status === 'update') anyUpdate = true;
      if (state?.freeMode) anyFreeMode = true;
    }
    const blocked = selectedItems.length > 0 ? allDraft : Boolean(lang.hasDraft);
    const status = blocked ? 'draft' : (anyUpdate ? 'update' : 'new');
    return {
      uid,
      title: String(lang.title || ''),
      code: String(lang.code || ''),
      flag: String(lang.flag || ''),
      blocked,
      status,
      freeMode: anyFreeMode,
    };
  });
}

/**
 * Active (checked and non-blocked) target language UIDs for the current selection.
 */
export function activeSelectedLanguageIds(host, selectedItems = selectedTranslatableItems(host)) {
  const chosen = host.translateLanguages instanceof Set ? host.translateLanguages : new Set();
  return languageOptionStates(host, selectedItems)
    .filter((lang) => !lang.blocked && chosen.has(lang.uid))
    .map((lang) => lang.uid);
}

/**
 * True when clicking Publish should run Step 1 (publish) followed by Step 2
 * (translate selected languages).
 */
export function willTranslateOnPublish(host) {
  if (!host?.translateEnabled || !isAutotranslateAvailable(host)) return false;
  const selected = selectedTranslatableItems(host);
  if (selected.length === 0) return false;
  return activeSelectedLanguageIds(host, selected).length > 0;
}

/**
 * Synchronises the host's translate toggle & selected language set whenever
 * the list refreshes, resetting defaults on context switches while preserving
 * the editor's explicit choices within the same context.
 */
export function syncTranslateState(host, contextKey) {
  if (!isAutotranslateAvailable(host)) {
    host.translateEnabled = false;
    host.translateLanguages = new Set();
    return;
  }
  const availableIds = host.autotranslate.languages.map((lang) => Number(lang.uid)).filter((id) => id > 0);
  const nonDraftIds = host.autotranslate.languages
    .filter((lang) => !lang.hasDraft)
    .map((lang) => Number(lang.uid))
    .filter((id) => id > 0);

  if (host._translateContextKey !== contextKey) {
    host._translateContextKey = contextKey;
    host._translateTouched = false;
    host.translateEnabled = Boolean(host.autotranslate.defaultChecked);
    host.translateMode = 'changed';
    host.translateLanguages = new Set(nonDraftIds);
    host.translateBanner = null;
    return;
  }

  if (!host._translateTouched) {
    host.translateEnabled = Boolean(host.autotranslate.defaultChecked);
    host.translateLanguages = new Set(nonDraftIds);
    return;
  }

  // Keep only languages still available on this site.
  const valid = new Set(availableIds);
  const current = host.translateLanguages instanceof Set ? host.translateLanguages : new Set();
  host.translateLanguages = new Set(Array.from(current).filter((id) => valid.has(id)));
}

/**
 * Runs Step 2 (`/translate`) via the shared sequential runner so the dropdown
 * reports live progress ("Translating DE (1/3)…") and partial failures offer a
 * one-click retry without discarding already-completed languages.
 */
export async function runTranslationLanguages(host, { pageUid, languageIds, mode = 'changed', token = null }) {
  const formatLabel = (keyName, vars) => label(host, keyName, vars);

  host.translating = true;
  host.translateBanner = null;
  host.requestUpdate?.();

  let outcome;
  try {
    outcome = await executeSequentialTranslation({
      endpoint: ENDPOINTS.translate,
      pageUid,
      languageIds,
      mode,
      token,
      languages: host.autotranslate?.languages || [],
      formatLabel,
      onProgress: (progress) => {
        host.translateProgressText = progress;
        host.setStatus?.(progress);
        host.requestUpdate?.();
      },
    });
  } finally {
    host.translating = false;
    host.translateProgressText = '';
    host.requestUpdate?.();
  }

  const summary = summarizeTranslationOutcome(outcome, formatLabel);
  if (outcome.failed.length > 0) {
    host.translateBanner = {
      type: summary.bannerType || 'error',
      title: summary.title,
      message: summary.message,
      retryContext: outcome.retryContext,
    };
    host.setStatus?.(summary.message);
    if (outcome.translated.length > 0) {
      Notification.warning(summary.title, summary.message);
    } else {
      Notification.error(summary.title, summary.message);
    }
  } else {
    host.translateBanner = null;
    if (summary.message !== '') {
      Notification.success(summary.title, summary.message);
      host.setStatus?.(summary.message);
    }
  }

  if (outcome.skipReasons.length > 0) {
    Notification.info(
      label(host, 'toolbar.translate.successTitle'),
      label(host, 'toolbar.translate.skippedMessage', { details: outcome.skipReasons.join(' · ') }),
    );
  }
  for (const note of outcome.notes) {
    Notification.info(label(host, 'toolbar.translate.successTitle'), note);
  }
  host.requestUpdate?.();

  return outcome;
}
