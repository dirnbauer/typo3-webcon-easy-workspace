import AjaxRequest from '@typo3/core/ajax/ajax-request.js';

const JSON_HEADERS = { headers: { 'Content-Type': 'application/json; charset=utf-8' } };

/**
 * Shared sequential per-language `/translate` runner used by both the toolbar
 * dropdown (`menu-translate.js`) and the Easy Workspace backend module
 * (`easy-workspace-module.js`).
 *
 * Runs one language request at a time so the UI reports live progress
 * ("Translating DE (1/3)…") and partial failures preserve already-completed
 * languages while returning a ready-to-use `retryContext` for the failed ones.
 *
 * @param {{
 *   endpoint: string,
 *   pageUid: number,
 *   languageIds: number[],
 *   mode?: string,
 *   token?: string|null,
 *   languages?: Array<{uid: number|string, code?: string, title?: string}>,
 *   formatLabel: (key: string, vars?: Record<string, string|number>) => string,
 *   onProgress?: (progressText: string, info: {languageUid: number, code: string, index: number, total: number}) => void,
 * }} options
 * @returns {Promise<{
 *   ok: boolean,
 *   partial: boolean,
 *   translated: Array<Record<string, unknown>>,
 *   skipped: Array<Record<string, unknown>>,
 *   failed: Array<Record<string, unknown>>,
 *   notes: string[],
 *   translatedCodes: string[],
 *   failedCodes: string[],
 *   skipReasons: string[],
 *   retryContext: {pageUid: number, languageIds: number[], mode: string, token: string|null}|null,
 * }>}
 */
export async function executeSequentialTranslation({
  endpoint,
  pageUid,
  languageIds,
  mode = 'changed',
  token = null,
  languages = [],
  formatLabel,
  onProgress = null,
}) {
  const ids = Array.from(new Set((languageIds || []).map((id) => Number(id)).filter((id) => id > 0)));
  if (!endpoint || pageUid <= 0 || ids.length === 0) {
    return {
      ok: true,
      partial: false,
      translated: [],
      skipped: [],
      failed: [],
      notes: [],
      translatedCodes: [],
      failedCodes: [],
      skipReasons: [],
      retryContext: null,
    };
  }

  const langById = new Map((languages || []).map((lang) => [Number(lang.uid), lang]));
  const codeOf = (langId) => String(langById.get(Number(langId))?.code || langId);
  const titleOf = (langId) => String(langById.get(Number(langId))?.title || codeOf(langId));

  const translated = [];
  const skipped = [];
  const failed = [];
  const notes = new Set();
  let activeToken = token || null;

  for (let index = 0; index < ids.length; index += 1) {
    const langId = ids[index];
    const code = codeOf(langId);
    const progress = formatLabel('toolbar.translate.progress', {
      code,
      current: index + 1,
      total: ids.length,
    });
    onProgress?.(progress, { languageUid: langId, code, index, total: ids.length });

    try {
      const body = { pageUid, languages: [langId], mode };
      if (activeToken) body.token = activeToken;
      const response = await new AjaxRequest(endpoint).post(body, JSON_HEADERS);
      const result = await response.resolve();

      if (typeof result?.retryToken === 'string' && result.retryToken !== '') {
        activeToken = result.retryToken;
      }
      if (Array.isArray(result?.translated)) translated.push(...result.translated);
      if (Array.isArray(result?.skipped)) skipped.push(...result.skipped);
      if (Array.isArray(result?.failed)) failed.push(...result.failed);
      if (Array.isArray(result?.notes)) {
        for (const note of result.notes) {
          if (typeof note === 'string' && note !== '') notes.add(note);
        }
      }
      if (result?.ok === false && (!Array.isArray(result?.failed) || result.failed.length === 0)) {
        failed.push({
          languageUid: langId,
          code,
          title: titleOf(langId),
          error: String(result?.error || formatLabel('error.unknown')),
        });
      }
    } catch (error) {
      failed.push({
        languageUid: langId,
        code,
        title: titleOf(langId),
        error: error?.message || formatLabel('error.unexpected'),
      });
    }
  }

  const translatedCodes = translated.map((entry) => String(entry.code || codeOf(entry.languageUid)));
  const failedCodes = failed.map((entry) => String(entry.code || codeOf(entry.languageUid)));
  const failedIds = Array.from(new Set(failed.map((entry) => Number(entry.languageUid)).filter((id) => id > 0)));
  const skipReasons = Array.from(new Set(
    skipped.flatMap((entry) => (Array.isArray(entry.reasons) ? entry.reasons : [])).filter(Boolean),
  ));

  return {
    ok: failed.length === 0,
    partial: failed.length > 0 && translated.length > 0,
    translated,
    skipped,
    failed,
    notes: Array.from(notes),
    translatedCodes,
    failedCodes,
    skipReasons,
    retryToken: activeToken,
    retryContext: failedIds.length > 0 ? { pageUid, languageIds: failedIds, mode, token: activeToken } : null,
  };
}

/**
 * Formats the user-facing notification/banner strings for a completed
 * sequential translation run.
 */
export function summarizeTranslationOutcome(outcome, formatLabel) {
  if (outcome.failed.length > 0) {
    const errors = Array.from(new Set(outcome.failed.map((entry) => entry.error).filter(Boolean))).join('; ');
    const summary = formatLabel('toolbar.translate.failedSummary', {
      languages: outcome.failedCodes.join(', '),
      error: errors || formatLabel('error.unknown'),
    });
    const detail = outcome.translated.length > 0
      ? `${formatLabel('toolbar.translate.successMessage', { languages: outcome.translatedCodes.join(', ') })} ${summary}`
      : summary;
    const title = formatLabel(outcome.translated.length > 0 ? 'toolbar.translate.partialTitle' : 'toolbar.translate.failedTitle');
    return {
      bannerType: outcome.translated.length > 0 ? 'partial' : 'error',
      title,
      message: detail,
    };
  }
  if (outcome.translated.length > 0) {
    return {
      bannerType: null,
      title: formatLabel('toolbar.translate.successTitle'),
      message: formatLabel('toolbar.translate.successMessage', { languages: outcome.translatedCodes.join(', ') }),
    };
  }
  return { bannerType: null, title: '', message: '' };
}
