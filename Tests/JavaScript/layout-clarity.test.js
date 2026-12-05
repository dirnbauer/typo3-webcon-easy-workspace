import { afterEach, describe, expect, it } from 'vitest';
import { render } from 'lit';
import clarity, {
  renderSummary,
  summaryLead,
} from '@webconsulting/webcon-easy-workspace/layouts/clarity.js';
import { LAYOUTS, layoutFor } from '@webconsulting/webcon-easy-workspace/layouts/index.js';
import { renderRow } from '@webconsulting/webcon-easy-workspace/templates/row.js';
import { bindNumbers, renderHeader } from '@webconsulting/webcon-easy-workspace/templates/header.js';
import { summaryText } from '@webconsulting/webcon-easy-workspace/menu-toolbar-helpers.js';
import { actionsOf } from '@webconsulting/webcon-easy-workspace/menu-keyboard.js';
import { GERMAN, change, companion, copy, host } from './fixtures/items.js';

function mount(template) {
  const container = document.createElement('div');
  document.body.append(container);
  render(template, container);
  return container;
}

/** A clarity host; `requestUpdate` and `updateComplete` like the Lit element's. */
function clarityHost(items, overrides = {}) {
  const updates = [];
  const h = host(items, { layoutProfile: clarity, ...overrides });
  h.requestUpdate = () => updates.push(true);
  h.updateComplete = Promise.resolve(true);
  h.updates = updates;
  return h;
}

const heroWithCopies = () => change(1, { companions: [companion(1), companion(2), companion(3)] });

afterEach(() => {
  document.body.innerHTML = '';
});

describe('clarity profile', () => {
  it('is the registry default with the shared flags and its renderers', () => {
    expect(LAYOUTS.clarity).toBe(clarity);
    expect(layoutFor({ _config: {} })).toBe(clarity);
    expect(clarity.name).toBe('clarity');
    expect(clarity.flags).toEqual({ selectAllMin: 2, otherLanguagesOpenUpTo: 0, cleanupOpen: 'alone', keyboardHintKey: 'toolbar.keyboardHint' });
    expect(typeof clarity.renderSummary).toBe('function');
    expect(clarity.renderHeader).toBeUndefined();
    expect(typeof clarity.renderCompanions).toBe('function');
    // 1.12: no explainer any more — it explained the unchanged copies, which the list no longer names.
    expect(clarity.renderGroupExtras).toBeUndefined();
    expect(Object.isFrozen(clarity)).toBe(true);
  });
});

describe('clarity header', () => {
  it('leads with the edits and keeps the summary sentence intact', () => {
    const items = [heroWithCopies(), change(2, { languageUid: 1 }), copy(3, { companions: [companion(2)] })];
    const h = clarityHost(items, { badgeCount: 5 });
    const summary = mount(renderHeader(h)).querySelector('[data-wew-count-chip]');
    expect(summary.id).toBe('wew-summary-test');
    expect(summary.textContent).toBe(bindNumbers(summaryText(h)));
    expect(summary.querySelector('.wew-menu__summary-lead').textContent).toBe('2\u00A0Änderungen auf dieser Seite');
    expect(summary.querySelector('.wew-menu__summary-lead').classList.contains('is-quiet')).toBe(false);
    expect(Array.from(summary.querySelectorAll('.wew-menu__summary-part'), (part) => part.textContent))
      .toEqual(['3\u00A0weitere im Workspace']);
  });

  it('says "none" as the lead and stays quiet while loading or without context', () => {
    expect(summaryLead(clarityHost([], { state: 'empty' }))).toBe('Keine Änderungen auf dieser Seite');
    expect(summaryLead(clarityHost([change(1)], { state: 'loaded', newsUid: 7 }))).toBe('1 Änderung in diesem Artikel');
    for (const state of ['loading', 'no-context', 'error']) {
      const h = clarityHost([], { state, badgeCount: 4 });
      const summary = mount(renderSummary(h, summaryText(h)));
      expect(summary.textContent).toBe(summaryText(h));
      expect(summary.querySelector('.wew-menu__summary-lead.is-quiet')).not.toBeNull();
    }
  });

  it('keeps the shared header contract: title, stage, View and refresh', () => {
    const h = clarityHost([change(1)]);
    const head = mount(renderHeader(h));
    expect(head.querySelector('h2#wew-title-test').textContent.trim()).toBe('AI Review Test');
    expect(head.querySelector('[data-wew-stage]').textContent).toBe('Stufe: Bearbeitung');
    expect(head.querySelector('[data-wew-view-toggle]').getAttribute('aria-label')).toBe(GERMAN['toolbar.view.title']);
    expect(head.querySelector('[data-wew-refresh]').disabled).toBe(false);
    expect(mount(renderHeader(clarityHost([], { state: 'error' }))).querySelector('[data-wew-count-chip]').hidden).toBe(true);
  });
});

describe('clarity translations foot', () => {
  it('puts the translate icon, one labelled group per kind and a chip per language on the card', () => {
    const item = change(1, { companions: [companion(3, 'moved'), companion(1, 'moved'), companion(2, 'synced', ['Startzeit']), companion(3)] });
    const h = clarityHost([item]);
    const row = mount(renderRow(h, item)).querySelector('[data-wew-row]');
    const foot = row.querySelector('[data-wew-companions]');
    expect(foot.id).toBe('wew-row-tt_content-1-companions');
    expect(row.querySelector('[data-wew-row-check]').getAttribute('aria-describedby')).toContain(foot.id);
    expect(foot.querySelector('.wew-row__companions-icon typo3-backend-icon').getAttribute('identifier')).toBe('actions-translate');
    const groups = foot.querySelectorAll('[data-wew-companion-kind]');
    expect(Array.from(groups, (group) => group.getAttribute('data-wew-companion-kind'))).toEqual(['synced', 'moved']);
    expect(groups[0].querySelector('.wew-row__companions-label').textContent).toBe('Ändert sich auch in den Übersetzungen (Startzeit):');
    expect(groups[0].querySelector('.wew-row__companions-label').title).toBe(GERMAN['toolbar.companions.help']);
    expect(groups[1].querySelector('.wew-row__companions-label').textContent).toBe('Übersetzungen werden mitverschoben:');
    expect(Array.from(groups[1].querySelectorAll('.wew-companion__code'), (code) => code.textContent)).toEqual(['DE', 'HU']);
    expect(foot.querySelector('.visually-hidden').textContent).toBe(GERMAN['toolbar.companions.help']);
  });

  it('keeps the chips as the row\'s actions: keyboard reach and the edit modal', () => {
    const item = change(1, { companions: [companion(1, 'synced', ['Startzeit']), companion(2, 'synced', ['Startzeit']), companion(3, 'synced', ['Startzeit'])] });
    const edits = [];
    const h = clarityHost([item], { handleCompanionEdit: (owner, member) => edits.push([owner.workspaceUid, member.languageUid]) });
    const row = mount(renderRow(h, item)).querySelector('[data-wew-row]');
    const chips = row.querySelectorAll('[data-wew-companion]');
    expect(chips).toHaveLength(3);
    expect(Array.from(chips, (chip) => chip.getAttribute('tabindex'))).toEqual(['-1', '-1', '-1']);
    expect(chips[0].getAttribute('aria-label')).toBe('DE: Übersetzung „German“ bearbeiten');
    const stop = row.querySelector('[data-wew-stop]');
    expect(actionsOf(stop).filter((element) => element.hasAttribute('data-wew-companion'))).toHaveLength(3);
    chips[1].click();
    expect(edits).toEqual([[1, 2]]);
  });

  it('shows translations moved or deleted along as plain codes', () => {
    const item = change(1, { kindKey: 'delete', companions: [companion(1, 'deleted'), companion(3, 'deleted')] });
    const foot = mount(renderRow(clarityHost([item]), item)).querySelector('[data-wew-companions]');
    expect(foot.querySelector('.wew-row__companions-label').textContent).toBe('Übersetzungen werden mitgelöscht:');
    expect(foot.querySelectorAll('[data-wew-companion]')).toHaveLength(0);
    expect(foot.querySelectorAll('.wew-companion--static')).toHaveLength(2);
  });

  it('leaves a card without translations that change without a foot', () => {
    const item = heroWithCopies();
    const row = mount(renderRow(clarityHost([item]), item)).querySelector('[data-wew-row]');
    expect(row.querySelector('[data-wew-companions]')).toBeNull();
    expect(row.querySelector('[data-wew-row-check]').getAttribute('aria-describedby')).toBe('wew-row-tt_content-1-meta');
  });
});
