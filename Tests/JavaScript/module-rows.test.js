import { beforeAll, describe, expect, it, vi } from 'vitest';
import { moduleLabelKeys, xliffLabels } from './fixtures/labels.js';

/**
 * The backend module's rows (RecordRow.html) since 1.12: a translation copy
 * in which nothing differs from live is no line on its change's row, no
 * count and no selection of its own; the change's expanded view names it
 * once. The module's publish form posts the change — the server takes the
 * copies along (DropdownTranslationCopiesTest, PublishSelectedServiceCompanionTest).
 * The markup below is what the template renders for that case.
 */
const german = xliffLabels('de');
let module;

function markup() {
  return `
  <div data-wew-module data-wew-labels='${JSON.stringify(Object.fromEntries(moduleLabelKeys().map((key) => [key, german[key] ?? key]))).replaceAll("'", '&#39;')}'>
    <form method="post" action="/publish" data-wew-publish-form>
      <table><tbody>
        <tr class="wew-record-row wew-record-row--changed">
          <td class="col-checkbox"><input type="checkbox" name="selections[]" value="tt_content:161266" data-wew-row-check checked></td>
          <td><span class="fw-semibold">Hero</span>
            <details class="wew-related-thread" data-wew-related-changes>
              <summary>1 zugehörige Änderung</summary>
              <ul><li>Bild</li><li data-wew-copies-along>${german['module.copiesAlong'].replace('{languages}', 'DE, ZH, HU')}</li></ul>
            </details>
          </td>
        </tr>
        <tr class="wew-record-row wew-record-row--changed">
          <td class="col-checkbox"><input type="checkbox" name="selections[]" value="tt_content:161300" data-wew-row-check checked></td>
          <td><span class="fw-semibold">Text</span>
            <span data-wew-companions data-wew-companion-kind="synced">${german['toolbar.companions.synced'].replace('{fields}', 'Startzeit')} ZH, HU</span>
          </td>
        </tr>
      </tbody></table>
      <div data-wew-publishbar data-wew-total="2" data-wew-summary-key="module.publishBar.summary" data-wew-unselected-key="module.publishBar.unselected" data-wew-primary-label-key="toolbar.publishToLive">
        <strong data-wew-selected-count>2</strong><div data-wew-publishbar-summary></div>
        <button type="button" data-wew-deselect-all>x</button>
        <button type="submit" name="_action" value="publish" data-wew-publish-submit><span data-wew-publish-label></span></button>
      </div>
    </form>
  </div>`;
}

beforeAll(async () => {
  document.body.innerHTML = markup();
  vi.resetModules();
  module = await import('@webconsulting/webcon-easy-workspace/easy-workspace-module.js');
});

describe('the module\'s rows and unchanged translation copies', () => {
  it('names no unchanged copy on a row: only translations that change have a line', () => {
    const lines = Array.from(document.querySelectorAll('[data-wew-companions]'));
    expect(lines).toHaveLength(1);
    expect(lines[0].getAttribute('data-wew-companion-kind')).toBe('synced');
    expect(document.body.textContent).not.toContain('Übersetzungen unverändert');
    // The expanded view names them once.
    expect(document.querySelector('[data-wew-related-changes] [data-wew-copies-along]').textContent)
      .toBe('Arbeitskopien, die mit dieser Änderung live gehen: DE, ZH, HU');
  });

  it('counts and selects changes only, and posts the changes, never the copies', () => {
    const root = document.querySelector('[data-wew-module]');
    module.updateSelectionSummary(root);
    expect(root.querySelector('[data-wew-selected-count]').textContent).toBe('2');
    expect(root.querySelector('[data-wew-publishbar-summary]').textContent).toBe('2 Änderungen ausgewählt');
    const posted = new FormData(root.querySelector('form')).getAll('selections[]');
    expect(posted).toEqual(['tt_content:161266', 'tt_content:161300']);
  });

  it('sends the publish form once and says it is publishing', async () => {
    const form = document.querySelector('[data-wew-publish-form]');
    const submitter = form.querySelector('[data-wew-publish-submit]');
    const first = new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter });
    form.dispatchEvent(first);
    expect(first.defaultPrevented).toBe(false);
    expect(form.getAttribute('aria-busy')).toBe('true');
    // The clicked button keeps its _action for this post; it is disabled a task later.
    expect(submitter.disabled).toBe(false);
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(submitter.disabled).toBe(true);
    expect(form.querySelector('[data-wew-publish-label]').textContent).toBe(german['toolbar.publishing']);
    expect(Array.from(form.querySelectorAll('[data-wew-row-check]')).every((check) => check.disabled)).toBe(true);

    const second = new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter });
    form.dispatchEvent(second);
    expect(second.defaultPrevented).toBe(true);
  });
});
