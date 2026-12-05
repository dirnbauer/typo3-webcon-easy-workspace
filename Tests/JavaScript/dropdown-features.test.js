import { afterEach, describe, expect, it, vi } from 'vitest';
import Modal from '@typo3/backend/modal.js';
import { __calls, __reset, __respond } from '@typo3/core/ajax/ajax-request.js';
import { __notifications } from '@typo3/backend/notification.js';
import { WebconEasyWorkspaceMenu } from '@webconsulting/webcon-easy-workspace/components/wew-toolbar-menu.js';
import { LAYOUTS } from '@webconsulting/webcon-easy-workspace/layouts/index.js';
import { GERMAN, LANGUAGES, change, companion, copy } from './fixtures/items.js';

/**
 * 1.12: every feature of the dropdown stays reachable — by its accessible
 * name, in each of the three layouts — and the options set once live in
 * the header's "View" menu.
 */

function toolbar() {
  const item = document.createElement('div');
  item.className = 'toolbar-item webcon-easy-workspace-toolbar';
  const toggle = document.createElement('button');
  toggle.className = 'dropdown-toggle';
  const menu = document.createElement('div');
  menu.className = 'dropdown-menu show';
  menu.showPopover = vi.fn(() => menu.classList.add('show'));
  item.append(toggle, menu);
  document.body.append(item);
  return { item, toggle, menu };
}

/** A dozen changes of mixed kinds, as the lab's scratch page has them. */
function dozen() {
  const synced = (language) => companion(language, 'synced', ['Startzeit']);
  return [
    change(1, { table: 'pages', title: 'Produkt', isPrimary: true, changedFields: ['Seitentitel'], companions: [companion(1), companion(2), companion(3)] }),
    change(2, { title: 'Hero', changedFields: ['Überschrift'], locateTable: 'tt_content', locateLiveUid: 102, companions: [companion(1), companion(2), companion(3)] }),
    change(3, { title: 'Text', changedFields: ['Startzeit'], locateTable: 'tt_content', locateLiveUid: 103, companions: [synced(2), synced(3)] }),
    change(4, { title: 'Liste', isHidden: true, visibilityChanged: true }),
    change(5, { title: 'Tabelle', kindKey: 'delete', companions: [companion(1, 'deleted'), companion(2, 'deleted')] }),
    change(6, { title: 'Studio', changedFields: ['Überschrift', 'Text'] }),
    change(7, { title: 'Öffnungszeiten', kindKey: 'move', companions: [companion(1, 'moved')] }),
    change(8, { title: 'Angebot', kindKey: 'new' }),
    change(9, { title: 'Kontakt', kindKey: 'new' }),
    change(10, { title: 'Anfahrt', kindKey: 'new' }),
    change(11, { title: 'Text (DE)', languageUid: 1, changedFields: ['Text'] }),
    change(12, { title: 'Paket (HU)', languageUid: 3, changedFields: ['Überschrift'] }),
    copy(13, { title: 'Kopie', companions: [companion(1)] }),
  ];
}

async function dropdown(layout, items = dozen(), config = {}) {
  const { menu, toggle, item } = toolbar();
  const element = new WebconEasyWorkspaceMenu();
  element.setAttribute('config', JSON.stringify({
    pageUid: 2228, activeWorkspaceId: 1, enableRevert: true, enablePreviewLink: true, moduleUrl: '/typo3/module/easy-workspace',
    labels: GERMAN, layout, ...config,
  }));
  element.languages = LANGUAGES;
  element.viewLanguages = [0];
  element.items = items;
  element.state = 'loaded';
  element.workspaceTitle = 'Redaktion';
  element.pageUid = 2228;
  element.badgeCount = items.filter((entry) => entry.role === 'change').length + 3;
  element.listVersion = 1;
  // As after the first list: every edit selected.
  element.selection = new Set(items.filter((entry) => entry.role === 'change').map((entry) => `${entry.table}:${entry.workspaceUid}`));
  menu.append(element);
  element.badge?.stop();
  element.badge = { request: vi.fn(async () => {}), stop() {} };
  // Every section open, so its rows are in the document.
  await element.updateComplete;
  for (const toggleEl of element.querySelectorAll('[data-wew-section-toggle][aria-expanded="false"]')) toggleEl.click();
  await element.updateComplete;
  return { element, menu, toggle, item };
}

/** The accessible name the way a screen reader computes it for these controls. */
function accessibleName(control) {
  const labelled = control.getAttribute('aria-labelledby');
  if (labelled) return labelled.split(' ').map((id) => document.getElementById(id)?.textContent || '').join(' ').replace(/\s+/g, ' ').trim();
  const aria = control.getAttribute('aria-label');
  if (aria) return aria.trim();
  if (control.id) {
    const forLabel = document.querySelector(`label[for="${CSS.escape(control.id)}"]`);
    if (forLabel) return forLabel.textContent.replace(/\s+/g, ' ').trim();
  }
  return control.textContent.replace(/\s+/g, ' ').trim();
}

function names(root) {
  return Array.from(root.querySelectorAll('button, a[href], input')).map(accessibleName);
}

const g = (key, variables = {}) => Object.entries(variables).reduce((text, [name, value]) => text.replaceAll(`{${name}}`, value), GERMAN[key]);

afterEach(() => {
  document.body.innerHTML = '';
});

describe.each(Object.keys(LAYOUTS))('every feature is reachable by name in the "%s" layout', (layout) => {
  it('lists header, rows, sections, cleanup and footer controls', async () => {
    const { element } = await dropdown(layout);
    expect(element.querySelector('.wew-menu').getAttribute('data-wew-layout')).toBe(layout);
    const all = names(element);
    const expected = [
      g('toolbar.view.title'),
      g('toolbar.refresh'),
      g('toolbar.row.select', { title: 'Hero' }),
      g('toolbar.row.edit'),
      g('toolbar.row.preview'),
      g('toolbar.openModule'),
      g('toolbar.preview.open'),
      g('toolbar.preview.more'),
      g('toolbar.companions.edit', { code: 'ZH', language: 'Chinese (Simplified)' }),
    ];
    for (const name of expected) expect(all, name).toContain(name);
    // Changes and history, by the title of its kind.
    expect(element.querySelectorAll('[data-wew-action="diff"]').length).toBeGreaterThan(0);
    for (const button of element.querySelectorAll('[data-wew-action]')) expect(accessibleName(button), button.outerHTML.slice(0, 80)).not.toBe('');
    // Discard, on every row.
    expect(element.querySelectorAll('[data-wew-row] [data-wew-action="discard"]')).toHaveLength(element.querySelectorAll('[data-wew-row]').length);
    // Select all, publish with its number.
    expect(accessibleName(element.querySelector('[data-wew-select-all]'))).toContain(GERMAN['toolbar.deselectAllChanges']);
    expect(element.querySelector('[data-wew-publish]').textContent).toContain('12');
    // Other languages: a toggle and a checkbox that selects the section.
    expect(element.querySelector('[data-wew-section="other-languages"] [data-wew-section-toggle]')).not.toBeNull();
    expect(accessibleName(element.querySelector('[data-wew-section-check]'))).not.toBe('');
    // The cleanup of copies left behind: toggle and discard.
    expect(element.querySelector('[data-wew-cleanup] [data-wew-section-toggle]')).not.toBeNull();
    expect(accessibleName(element.querySelector('[data-wew-discard-copies]'))).not.toBe('');
    // Status region and keyboard help for screen readers.
    expect(element.querySelector('[data-wew-status]').getAttribute('role')).toBe('status');
  });

  it('names no translation TYPO3 only copied, and every translation that changes', async () => {
    const { element } = await dropdown(layout);
    const hero = element.querySelector('[data-wew-row][data-wew-key="tt_content:2"]');
    expect(hero.querySelector('[data-wew-companions]')).toBeNull();
    const text = element.querySelector('[data-wew-row][data-wew-key="tt_content:3"] [data-wew-companions]');
    expect(text.querySelectorAll('[data-wew-companion-language]')).toHaveLength(2);
    expect(element.querySelector('[data-wew-row][data-wew-key="tt_content:5"] [data-wew-companion-kind="deleted"]')).not.toBeNull();
    expect(element.querySelector('[data-wew-row][data-wew-key="tt_content:7"] [data-wew-companion-kind="moved"]')).not.toBeNull();
    expect(element.querySelector('[data-wew-companion-kind="identical"]')).toBeNull();
    // No count of copies anywhere in the header.
    expect(element.querySelector('[data-wew-count-chip]').textContent).not.toMatch(/Kopie|Entw/);
  });

  it('opens the View menu, switches the layout in place and keeps it', async () => {
    const { element } = await dropdown(layout);
    const persist = vi.spyOn(element, 'persistSetting').mockResolvedValue(true);
    const toggle = element.querySelector('[data-wew-view-toggle]');
    expect(toggle.getAttribute('aria-expanded')).toBe('false');
    toggle.click();
    await element.updateComplete;
    await element.updateComplete;
    const menu = element.querySelector('[data-wew-view-menu]');
    expect(menu.getAttribute('role')).toBe('menu');
    const radios = Array.from(menu.querySelectorAll('[role="menuitemradio"]'));
    expect(radios.map((radio) => radio.getAttribute('data-wew-view-layout'))).toEqual(['clarity', 'efficiency', 'core']);
    expect(radios.find((radio) => radio.getAttribute('aria-checked') === 'true').getAttribute('data-wew-view-layout')).toBe(layout);
    // Focus starts on the checked layout; arrows move.
    expect(document.activeElement.getAttribute('data-wew-view-layout')).toBe(layout);
    const related = menu.querySelector('[role="menuitemcheckbox"]');
    expect(accessibleName(related)).toBe(GERMAN['toolbar.view.related']);

    const other = layout === 'core' ? 'clarity' : 'core';
    menu.querySelector(`[data-wew-view-layout="${other}"]`).click();
    await element.updateComplete;
    expect(element.querySelector('.wew-menu').getAttribute('data-wew-layout')).toBe(other);
    expect(persist).toHaveBeenCalledWith('webconEasyWorkspaceLayout', other);
    expect(element.querySelector('[data-wew-view-menu]')).toBeNull();
    await element.updateComplete;
    expect(document.activeElement).toBe(element.querySelector('[data-wew-view-toggle]'));
  });
});

describe('View menu', () => {
  it('shows and hides related records, and keeps the choice', async () => {
    const { element, item } = await dropdown('clarity', [change(1, { childChanges: [{ table: 'sys_file_reference', title: 'Bild', kindKey: 'new', contentChanged: true }] })]);
    const persist = vi.spyOn(element, 'persistSetting').mockResolvedValue(true);
    expect(element.querySelector('[data-wew-children]')).toBeNull();
    expect(item.classList.contains('webcon-easy-workspace-toolbar--compact')).toBe(true);
    element.handleViewToggle();
    await element.updateComplete;
    element.querySelector('[data-wew-view-related]').click();
    await element.updateComplete;
    expect(element.querySelector('[data-wew-children]')).not.toBeNull();
    expect(item.classList.contains('webcon-easy-workspace-toolbar--compact')).toBe(false);
    expect(persist).toHaveBeenCalledWith('webconEasyWorkspaceShowSubelementsToolbar', 1);
  });

  it('moves with the arrow keys and closes on Escape before the dropdown does', async () => {
    const { element } = await dropdown('efficiency');
    element.handleViewToggle();
    await element.updateComplete;
    await element.updateComplete;
    const items = Array.from(element.querySelectorAll('[data-wew-view-menu] [role^="menuitem"]'));
    expect(items).toHaveLength(4);
    items[1].focus();
    items[1].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    expect(document.activeElement).toBe(items[2]);
    items[2].dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true }));
    expect(document.activeElement).toBe(items[3]);
    const close = vi.spyOn(element, '_closeDropdown');
    items[3].dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await element.updateComplete;
    await element.updateComplete;
    expect(element.viewOpen).toBe(false);
    expect(close).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(element.querySelector('[data-wew-view-toggle]'));
    // The next Escape closes the dropdown.
    element.querySelector('.wew-menu').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    expect(close).toHaveBeenCalled();
  });
});

describe.each(Object.keys(LAYOUTS))('the cleanup asks first in the "%s" layout', (layout) => {
  it('opens Core\'s confirmation before it discards copies', async () => {
    const { element } = await dropdown(layout);
    const confirm = vi.spyOn(Modal, 'confirm');
    const discard = vi.fn();
    element.badge = { request: discard, stop() {} };
    const pending = element.handleDiscardCopies({ key: 'context', copies: [{ key: 'tt_content:113', members: [{}, {}], records: [{ table: 'tt_content', workspaceUid: 13 }] }] });
    expect(confirm).toHaveBeenCalledTimes(1);
    expect(confirm.mock.calls[0][1]).toContain('2');
    // Cancelled: nothing is sent.
    const modal = confirm.mock.results[0].value;
    modal.dispatchEvent(new Event('typo3-modal-hidden'));
    await pending;
    expect(discard).not.toHaveBeenCalled();
    expect(element.cleaning).toBe(false);
  });
});

describe('announcements', () => {
  it('says how many changes go live once a run of clicks settles', async () => {
    vi.useFakeTimers();
    try {
      const { element } = await dropdown('clarity');
      const status = vi.spyOn(element, 'setStatus');
      const rows = element.querySelectorAll('[data-wew-row-check]');
      rows[0].click();
      rows[1].click();
      vi.advanceTimersByTime(1000);
      expect(status).toHaveBeenCalledTimes(1);
      expect(status).toHaveBeenCalledWith(g('toolbar.status.selection', { selected: 10, total: 12 }));
    } finally {
      vi.useRealTimers();
    }
  });

  it('says the new number when a refreshed list has a different count', async () => {
    const { element } = await dropdown('core', [change(1), change(2)]);
    const status = vi.spyOn(element, 'setStatus');
    element._afterRefresh();
    expect(status).not.toHaveBeenCalled();
    element.items = [change(1)];
    element._afterRefresh();
    expect(status).toHaveBeenCalledWith('1 Änderung auf dieser Seite · 4 weitere im Workspace');
  });
});

describe('empty, error and loading states', () => {
  it.each(Object.keys(LAYOUTS))('keeps the way to the module in the "%s" layout', async (layout) => {
    const { element } = await dropdown(layout, []);
    element.state = 'empty';
    await element.updateComplete;
    expect(element.querySelector('[data-wew-empty-title]').textContent).toBe(GERMAN['toolbar.empty.title']);
    expect(element.querySelector('[data-wew-empty-elsewhere]')).not.toBeNull();
    element.state = 'error';
    await element.updateComplete;
    expect(element.querySelector('[data-wew-retry]')).not.toBeNull();
    expect(element.querySelector('[data-wew-error-module]')).not.toBeNull();
    element.state = 'loading';
    element.items = [];
    await element.updateComplete;
    expect(element.querySelector('[data-wew-loading]').getAttribute('aria-busy')).toBe('true');
  });
});

describe('a publish in progress', () => {
  /** A publish endpoint that answers when the test says so. */
  function slowPublish() {
    const gate = {};
    gate.answer = new Promise((resolve, reject) => { gate.resolve = resolve; gate.reject = reject; });
    __respond(async (request) => (request.url.includes('/publish') ? gate.answer : {}));
    return gate;
  }

  afterEach(() => {
    __reset();
    __notifications.length = 0;
    vi.useRealTimers();
  });

  it('is busy from the click until the answer, takes no second click, says when it is slow, ends published', async () => {
    vi.useFakeTimers();
    const { element } = await dropdown('clarity', [change(1), change(2), change(3)]);
    const status = vi.spyOn(element, 'setStatus');
    const gate = slowPublish();

    element.querySelector('[data-wew-publish]').click();
    await element.updateComplete;
    const button = element.querySelector('[data-wew-publish]');
    expect(element.publishing).toBe(true);
    expect(button.disabled).toBe(true);
    expect(button.getAttribute('aria-busy')).toBe('true');
    expect(button.textContent.trim()).toBe(GERMAN['toolbar.publishing']);
    expect(status).toHaveBeenCalledWith('3 Änderungen werden veröffentlicht …');
    // The rows are what goes live: no checkbox, row click, select-all or shortcut changes them now.
    expect(Array.from(element.querySelectorAll('[data-wew-row-check]')).every((check) => check.disabled)).toBe(true);
    expect(element.querySelector('[data-wew-select-all]').disabled).toBe(true);
    element.querySelector('[data-wew-row] .wew-row__title').click();
    element.handleSelectAll({ currentTarget: { checked: false } });
    expect(element.selection.size).toBe(3);
    // A second click, or a second call, starts nothing.
    button.click();
    element.handlePublish();
    await Promise.resolve();
    expect(__calls.filter((call) => call.url.includes('/publish'))).toHaveLength(1);

    // Slow: the footer and the status region say it is still at work.
    await vi.advanceTimersByTimeAsync(8_100);
    await element.updateComplete;
    expect(element.querySelector('[data-wew-publish-slow]').textContent).toBe(GERMAN['toolbar.publishing.slow']);
    expect(status).toHaveBeenCalledWith(GERMAN['toolbar.publishing.slow']);

    gate.resolve({ success: true, published: 3, companions: 0, skippedCompanions: [], warnings: [], errors: [] });
    await vi.advanceTimersByTimeAsync(500);
    await element.updateComplete;
    expect(element.publishing).toBe(false);
    expect(element.querySelector('[data-wew-publish-slow]')).toBeNull();
    expect(__notifications.at(-1)).toMatchObject({ severity: 'success', message: '3 Änderungen veröffentlicht.' });
  });

  it('ends a failed request with what is true: the changes still in the workspace are named', async () => {
    const { element } = await dropdown('efficiency', [change(1), change(2)]);
    const status = vi.spyOn(element, 'setStatus');
    // The answer never comes (a proxy timeout); the list afterwards still holds one of the two.
    __respond(async (request) => {
      if (request.url.includes('/publish')) throw new Error('Gateway Timeout');
      return {};
    });
    element.badge = { request: vi.fn(async () => { element.items = [change(2)]; }), apply: vi.fn(), stop() {} };

    await element.handlePublish();
    await vi.waitFor(() => expect(element.publishing).toBe(false));

    expect(element.badge.request).toHaveBeenCalled();
    const error = __notifications.at(-1);
    expect(error.severity).toBe('error');
    expect(error.message).toBe('1 Änderung veröffentlicht. 1 Änderung wurde nicht veröffentlicht und ist weiterhin im Workspace. (Gateway Timeout)');
    expect(status).toHaveBeenLastCalledWith(error.message);
  });

  it('reports a publish that went through although its answer was lost', async () => {
    const { element } = await dropdown('core', [change(1), change(2)]);
    __respond(async (request) => {
      if (request.url.includes('/publish')) throw new Error('network');
      return {};
    });
    element.badge = { request: vi.fn(async () => { element.items = []; element.state = 'empty'; }), apply: vi.fn(), stop() {} };

    await element.handlePublish();
    await vi.waitFor(() => expect(element.publishing).toBe(false));

    expect(__notifications.at(-1)).toMatchObject({ severity: 'success', message: '2 Änderungen veröffentlicht.' });
  });

  it('says the changes are still there when the server refuses', async () => {
    const { element } = await dropdown('clarity', [change(1)]);
    __respond(async (request) => (request.url.includes('/publish') ? { success: false, errors: ['Keine Berechtigung'] } : {}));

    await element.handlePublish();
    await vi.waitFor(() => expect(element.publishing).toBe(false));

    expect(__notifications.at(-1).message).toBe('1 Änderung wurde nicht veröffentlicht und ist weiterhin im Workspace. (Keine Berechtigung)');
  });
});
