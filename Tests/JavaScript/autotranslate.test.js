import { afterEach, describe, expect, it, vi } from 'vitest';
import Modal from '@typo3/backend/modal.js';
import { __calls, __reset, __respond } from '@typo3/core/ajax/ajax-request.js';
import { __notifications } from '@typo3/backend/notification.js';
import { WebconEasyWorkspaceMenu } from '@webconsulting/webcon-easy-workspace/components/wew-toolbar-menu.js';
import { LAYOUTS } from '@webconsulting/webcon-easy-workspace/layouts/index.js';
import { publish, translateAllLanguages } from '@webconsulting/webcon-easy-workspace/menu-actions.js';
import { executeSequentialTranslation, summarizeTranslationOutcome } from '@webconsulting/webcon-easy-workspace/translate-runner.js';
import { GERMAN, LANGUAGES, change, host as menuHost } from './fixtures/items.js';

function autotranslatePayload(overrides = {}) {
  return {
    available: true,
    defaultChecked: false,
    pageUid: 2228,
    canTranslatePage: true,
    languages: [
      { uid: 1, title: 'German', code: 'DE', flag: 'flags-de', targetLang: 'DE', hasMissing: false, hasExisting: true, hasDraft: false, freeMode: false },
      { uid: 2, title: 'Chinese (Simplified)', code: 'ZH', flag: 'flags-cn', targetLang: 'ZH-HANS', hasMissing: true, hasExisting: false, hasDraft: false, freeMode: false },
      { uid: 3, title: 'Hungarian', code: 'HU', flag: 'flags-hu', targetLang: 'HU', hasMissing: false, hasExisting: true, hasDraft: true, freeMode: false },
    ],
    items: {
      'tt_content:100': {
        table: 'tt_content',
        liveUid: 10,
        workspaceUid: 100,
        pageId: 2228,
        translatable: true,
        isNew: false,
        changedFields: ['header'],
        languages: {
          1: { status: 'update', hasDraft: false, freeMode: false },
          2: { status: 'create', hasDraft: false, freeMode: false },
          3: { status: 'update', hasDraft: true, freeMode: false },
        },
      },
    },
    pageLanguages: {
      1: { exists: true, missingCount: 0, hasDraft: false, freeMode: false },
      2: { exists: false, missingCount: 2, hasDraft: false, freeMode: false },
      3: { exists: true, missingCount: 0, hasDraft: true, freeMode: false },
    },
    ...overrides,
  };
}

async function mountDropdown({ layout = 'clarity', items = [change(100, { title: 'Hero' })], autotranslate = autotranslatePayload(), state = 'loaded' } = {}) {
  const container = document.createElement('div');
  container.className = 'toolbar-item webcon-easy-workspace-toolbar';
  const menu = document.createElement('div');
  menu.className = 'dropdown-menu show';
  container.append(menu);
  document.body.append(container);

  const element = new WebconEasyWorkspaceMenu();
  element.setAttribute('config', JSON.stringify({
    pageUid: 2228, activeWorkspaceId: 1, enableRevert: true, enablePreviewLink: true,
    moduleUrl: '/typo3/module/easy-workspace', labels: GERMAN, layout,
  }));
  element.languages = LANGUAGES;
  element.viewLanguages = [0];
  element.items = items;
  element.state = state;
  element.workspaceTitle = 'Redaktion';
  element.pageUid = 2228;
  element.badgeCount = items.length;
  element.listVersion = 1;
  element.selection = new Set(items.map((item) => `${item.table}:${item.workspaceUid}`));
  element.autotranslate = autotranslate;
  element.translateLanguages = new Set([1, 2]);
  menu.append(element);
  element.badge?.stop();
  element.badge = { request: vi.fn(async () => {}), apply: vi.fn(), stop() {} };
  await element.updateComplete;
  return element;
}

afterEach(() => {
  document.body.innerHTML = '';
  __reset();
  __notifications.length = 0;
  vi.restoreAllMocks();
});

describe('EXT:autotranslate footer controls across all three layouts', () => {
  it('hides translate controls completely when autotranslate is absent', async () => {
    const element = await mountDropdown({ autotranslate: null });
    expect(element.querySelector('[data-wew-translate]')).toBeNull();
    expect(element.querySelector('[data-wew-publish]').textContent).toContain('1 Änderung veröffentlichen');
  });

  it.each(Object.keys(LAYOUTS))('toggles language pills, mode selector and dynamic button label in "%s" layout', async (layout) => {
    const element = await mountDropdown({ layout });

    // Checkbox starts unchecked; pills stay hidden and primary button reads standard Publish.
    const checkbox = element.querySelector('[data-wew-translate-toggle]');
    expect(checkbox).not.toBeNull();
    expect(checkbox.checked).toBe(false);
    expect(element.querySelector('[data-wew-translate-options]')).toBeNull();
    expect(element.querySelector('[data-wew-publish]').textContent).toContain('1 Änderung veröffentlichen');

    // Checking "Auch übersetzen" reveals language pills and switches button to "Veröffentlichen & übersetzen (1)".
    checkbox.checked = true;
    checkbox.dispatchEvent(new Event('change'));
    await element.updateComplete;

    expect(element.querySelector('[data-wew-translate-options]')).not.toBeNull();
    expect(element.querySelector('[data-wew-publish]').textContent).toContain('Veröffentlichen & übersetzen (1)');

    const pillDe = element.querySelector('[data-wew-translate-lang="1"]');
    const pillZh = element.querySelector('[data-wew-translate-lang="2"]');
    const pillHu = element.querySelector('[data-wew-translate-lang="3"]');
    expect(pillDe.getAttribute('aria-pressed')).toBe('true');
    expect(pillDe.getAttribute('data-wew-translate-status')).toBe('update');
    expect(pillZh.getAttribute('aria-pressed')).toBe('true');
    expect(pillZh.getAttribute('data-wew-translate-status')).toBe('new');
    // HU has a blocking draft -> disabled and badged as draft.
    expect(pillHu.disabled).toBe(true);
    expect(pillHu.getAttribute('data-wew-translate-status')).toBe('draft');

    // Toggling off all languages reverts primary button label back to plain publish.
    element.querySelector('[data-wew-translate-lang="all"]').click();
    await element.updateComplete;
    expect(element.translateLanguages.size).toBe(0);
    expect(element.querySelector('[data-wew-publish]').textContent).toContain('1 Änderung veröffentlichen');

    // Toggling "All" again selects DE and ZH (skipping blocked HU).
    element.querySelector('[data-wew-translate-lang="all"]').click();
    await element.updateComplete;
    expect([...element.translateLanguages].sort()).toEqual([1, 2]);

    // Switching translation mode radio updates host.translateMode.
    const missingRadio = element.querySelector('[data-wew-translate-mode="missing"]');
    missingRadio.checked = true;
    missingRadio.dispatchEvent(new Event('change'));
    await element.updateComplete;
    expect(element.translateMode).toBe('missing');
  });
});

describe('Two-step publish -> translate, partial failure retry and standalone translate-all', () => {
  it('runs Step 1 (/publish) followed by sequential per-language Step 2 (/translate) with progress and retry', async () => {
    const progressObserved = [];
    let failZh = true;
    __respond(async (request) => {
      if (request.url.includes('/publish')) {
        return {
          success: true,
          published: 1,
          companions: 0,
          skippedCompanions: [],
          warnings: [],
          errors: [],
          badge: { contextCount: 0, changedCount: 0, stamp: 's1' },
          publishedTranslatable: { token: 'abcdef0123456789abcdef0123456789', pageUid: 2228, records: [{ table: 'tt_content', uid: 10, pageId: 2228 }] },
        };
      }
      if (request.url.includes('/translate')) {
        const langId = request.body.languages[0];
        if (langId === 2 && failZh) {
          return {
            ok: false,
            partial: false,
            translated: [],
            skipped: [],
            failed: [{ languageUid: 2, code: 'ZH', title: 'Chinese', error: 'DeepL timeout' }],
            notes: [],
          };
        }
        return {
          ok: true,
          partial: false,
          translated: [{ languageUid: langId, code: langId === 1 ? 'DE' : 'ZH', title: langId === 1 ? 'German' : 'Chinese', records: 1, fields: 1 }],
          skipped: [],
          failed: [],
          notes: [],
        };
      }
      return { context: 'page', items: [], autotranslate: autotranslatePayload({ items: {} }) };
    });

    const element = await mountDropdown();
    element.translateEnabled = true;
    element.translateLanguages = new Set([1, 2]);
    element.setStatus = vi.fn((msg) => progressObserved.push(msg));
    await element.updateComplete;

    await publish(element);
    await element.updateComplete;

    // Step 1 called /publish, Step 2 called /translate for DE (1) then ZH (2) with the snapshot token.
    const publishCalls = __calls.filter((c) => c.url.includes('/publish'));
    const translateCalls = __calls.filter((c) => c.url.includes('/translate'));
    expect(publishCalls).toHaveLength(1);
    expect(translateCalls).toHaveLength(2);
    expect(translateCalls[0].body).toEqual({
      pageUid: 2228,
      languages: [1],
      mode: 'changed',
      token: 'abcdef0123456789abcdef0123456789',
    });
    expect(translateCalls[1].body).toEqual({
      pageUid: 2228,
      languages: [2],
      mode: 'changed',
      token: 'abcdef0123456789abcdef0123456789',
    });
    expect(progressObserved.some((text) => text.includes('DE') && text.includes('1/2'))).toBe(true);
    expect(progressObserved.some((text) => text.includes('ZH') && text.includes('2/2'))).toBe(true);

    // Partial failure banner renders with Retry button for ONLY failed ZH.
    const banner = element.querySelector('[data-wew-translate-banner]');
    expect(banner).not.toBeNull();
    expect(banner.textContent).toContain('ZH');
    expect(banner.textContent).toContain('DeepL timeout');

    // Clicking Retry re-sends ONLY language 2 with the exact same snapshot token!
    failZh = false;
    element.querySelector('[data-wew-translate-retry]').click();
    await new Promise((resolve) => setTimeout(resolve, 20));
    await element.updateComplete;

    const retryCalls = __calls.filter((c) => c.url.includes('/translate'));
    expect(retryCalls).toHaveLength(3);
    expect(retryCalls[2].body).toEqual({
      pageUid: 2228,
      languages: [2],
      mode: 'changed',
      token: 'abcdef0123456789abcdef0123456789',
    });
    expect(element.querySelector('[data-wew-translate-banner]')).toBeNull();
  });

  it('offers standalone "Translate all languages" in View menu and empty state', async () => {
    const emptyElement = await mountDropdown({ items: [], state: 'empty' });
    expect(emptyElement.querySelector('[data-wew-empty-translate-all]')).not.toBeNull();

    // Open View menu and verify "Alle Sprachen übersetzen" item is present.
    emptyElement.querySelector('[data-wew-view-toggle]').click();
    await emptyElement.updateComplete;
    expect(emptyElement.querySelector('[data-wew-view-translate-all]')).not.toBeNull();

    // Mock Modal.advanced to immediately trigger the primary confirm button.
    vi.spyOn(Modal, 'advanced').mockImplementation((cfg) => {
      const confirmBtn = cfg.buttons.find((b) => b.name === 'confirm');
      confirmBtn.trigger();
      return { hideModal: vi.fn() };
    });
    __respond(async (request) => {
      if (request.url.includes('/translate')) {
        return {
          ok: true,
          partial: false,
          translated: [{ languageUid: request.body.languages[0], code: 'DE', title: 'German', records: 2, fields: 4 }],
          skipped: [],
          failed: [],
          notes: [],
        };
      }
      return { context: 'page', items: [], autotranslate: autotranslatePayload() };
    });

    const host = menuHost([], {
      pageUid: 2228,
      autotranslate: autotranslatePayload(),
      badge: { apply: vi.fn() },
      setStatus: vi.fn(),
      requestUpdate: vi.fn(),
    });
    await translateAllLanguages(host);

    const calls = __calls.filter((c) => c.url.includes('/translate'));
    // Standalone runs all configured target languages in mode 'all'; server handles per-record draft guards.
    expect(calls.map((c) => c.body)).toEqual([
      { pageUid: 2228, languages: [1], mode: 'all' },
      { pageUid: 2228, languages: [2], mode: 'all' },
      { pageUid: 2228, languages: [3], mode: 'all' },
    ]);
  });
});

describe('Shared translate-runner sequential execution and summary', () => {
  it('aggregates partial results, deduplicates notes/skips and builds retryContext', async () => {
    const seenProgress = [];
    __respond(async (request) => {
      const langId = request.body.languages[0];
      if (langId === 1) {
        return {
          ok: true,
          translated: [{ languageUid: 1, code: 'DE', records: 2, fields: 3 }],
          skipped: [{ languageUid: 1, code: 'DE', records: 1, reasons: ['Übersprungen'] }],
          failed: [],
          notes: ['Shared metadata note'],
        };
      }
      if (langId === 2) {
        throw new Error('Gateway 504');
      }
      return {
        ok: false,
        translated: [],
        skipped: [],
        failed: [],
        error: 'Quota exceeded',
        notes: ['Shared metadata note'],
      };
    });

    const formatLabel = (key, vars = {}) => Object.entries(vars).reduce(
      (text, [name, value]) => text.replaceAll(`{${name}}`, String(value)),
      GERMAN[key] || key,
    );

    const outcome = await executeSequentialTranslation({
      endpoint: '/ajax/translate',
      pageUid: 42,
      languageIds: [1, 2, 3, 1],
      mode: 'changed',
      token: '0123456789abcdef0123456789abcdef',
      languages: [
        { uid: 1, code: 'DE', title: 'German' },
        { uid: 2, code: 'ZH', title: 'Chinese' },
        { uid: 3, code: 'HU', title: 'Hungarian' },
      ],
      formatLabel,
      onProgress: (text) => seenProgress.push(text),
    });

    expect(seenProgress).toHaveLength(3);
    expect(outcome.ok).toBe(false);
    expect(outcome.partial).toBe(true);
    expect(outcome.translatedCodes).toEqual(['DE']);
    expect(outcome.failedCodes).toEqual(['ZH', 'HU']);
    expect(outcome.skipReasons).toEqual(['Übersprungen']);
    expect(outcome.notes).toEqual(['Shared metadata note']);
    expect(outcome.retryContext).toEqual({
      pageUid: 42,
      languageIds: [2, 3],
      mode: 'changed',
      token: '0123456789abcdef0123456789abcdef',
    });

    const summary = summarizeTranslationOutcome(outcome, formatLabel);
    expect(summary.bannerType).toBe('partial');
    expect(summary.message).toContain('DE');
    expect(summary.message).toContain('ZH, HU');
    expect(summary.message).toContain('Gateway 504');
    expect(summary.message).toContain('Quota exceeded');
  });

  it('captures server retryToken on standalone runs so retry skips completed records', async () => {
    __respond(async () => ({
      ok: false,
      partial: true,
      retryToken: 'fedcba9876543210fedcba9876543210',
      translated: [{ languageUid: 1, code: 'DE', records: 1, fields: 1 }],
      skipped: [],
      failed: [{ languageUid: 1, code: 'DE', error: 'Rate limit' }],
      notes: [],
    }));

    const formatLabel = (key) => GERMAN[key] || key;
    const outcome = await executeSequentialTranslation({
      endpoint: '/ajax/translate',
      pageUid: 42,
      languageIds: [1],
      mode: 'all',
      token: null,
      languages: [{ uid: 1, code: 'DE', title: 'German' }],
      formatLabel,
    });

    expect(outcome.retryToken).toBe('fedcba9876543210fedcba9876543210');
    expect(outcome.retryContext).toEqual({
      pageUid: 42,
      languageIds: [1],
      mode: 'all',
      token: 'fedcba9876543210fedcba9876543210',
    });
  });
});
