import { html, nothing } from 'lit';
import { repeat } from 'lit/directives/repeat.js';
import { label } from '@webconsulting/webcon-easy-workspace/menu-context.js';
import { changeRowCount, chipKey } from '@webconsulting/webcon-easy-workspace/menu-toolbar-helpers.js';
import { renderCompanionChip } from '@webconsulting/webcon-easy-workspace/templates/row.js';
import { bindNumbers } from '@webconsulting/webcon-easy-workspace/templates/header.js';

/**
 * "Klar" (default): explains what goes live.
 *
 * One number everywhere, and it always means edits: the header leads with
 * it, the rest of the summary stays quiet. Every edit is a card on Core's
 * surface tokens — a slim bar in its change-type colour, the title, the
 * change line beneath ("Überschrift, Text · vor 2 Min. · von Ihnen"), and
 * at the foot of the card the translations that change along with it
 * ("Gilt auch für die Übersetzungen (Startzeit): ZH HU"), each language a
 * chip that opens that translation. A card that stays in the workspace is
 * quieter, so what goes live is visible at a glance. Translations TYPO3
 * only copied, with nothing changed, are not named (menu-toolbar-helpers.js
 * companionGroups()).
 *
 * Everything else (sections, cleanup, footer, states) is the shared markup,
 * styled by Css/layouts/clarity.css.
 */

/**
 * The statement the summary leads with: how many edits this page or article
 * has ("1 Änderung auf dieser Seite"), or that it has none. Empty in the
 * states that have no such statement (loading, error, no context).
 */
export function summaryLead(host) {
  if (host.state !== 'loaded' && host.state !== 'empty') return '';
  const count = changeRowCount(host.items);
  const isNews = host.newsUid > 0;
  return count > 0
    ? label(host, isNews ? 'toolbar.summary.news' : 'toolbar.summary.page', { count })
    : label(host, isNews ? 'toolbar.summary.noneNews' : 'toolbar.summary.nonePage');
}

/**
 * The summary with its lead (layout hook `renderSummary`): the edits here
 * in full ink, the rest — the other languages' share, copies, elsewhere —
 * quiet, and wrapping only between its parts. The text reads exactly as
 * summaryText(), so screen readers get one sentence.
 */
export function renderSummary(host, summary) {
  const text = String(summary);
  const lead = bindNumbers(summaryLead(host));
  if (lead === '' || !text.startsWith(lead)) {
    return html`<span class="wew-menu__summary-lead is-quiet">${text}</span>`;
  }
  const tail = text.slice(lead.length);
  // ", 2 davon in anderen Sprachen" runs on after the lead; every " · "
  // starts a part that never breaks inside, and a line ends with the dot.
  const [attached, ...parts] = tail.split(' · ');
  return html`<span class="wew-menu__summary-lead">${lead}</span>${attached}${parts.map((part) => html`<span class="wew-menu__summary-sep"> ·</span> <span class="wew-menu__summary-part">${part}</span>`)}`;
}

/**
 * The foot of an edit card: the translations that change along with it,
 * behind Core's translate icon in the icon column, one group per kind with
 * its label ("Übersetzungen werden mitverschoben:") and a chip per
 * language. The label's tooltip and a hidden sentence carry the long
 * explanation.
 */
export function renderCompanions(host, item, groups, ctx) {
  const help = label(host, 'toolbar.companions.help');
  return html`
    <span class="wew-row__companions" id=${`${ctx.row.id}-companions`} data-wew-companions>
      <span class="wew-row__companions-icon" aria-hidden="true">
        <typo3-backend-icon identifier="actions-translate" size="small"></typo3-backend-icon>
      </span>
      <span class="wew-row__companions-groups">
        ${groups.map((group) => html`
          <span class="wew-row__companion-group" data-wew-companion-kind=${group.kind}>
            <span class="wew-row__companions-label" title=${help}>${label(host, group.labelKey, { fields: group.fields })}</span>
            <span class="wew-row__chips">${repeat(group.chips, chipKey, (chip) => renderCompanionChip(host, item, chip, group))}</span>
          </span>`)}
      </span>
      <span class="visually-hidden">${help}</span>
    </span>
  `;
}

export default Object.freeze({
  name: 'clarity',
  flags: Object.freeze({
    selectAllMin: 2,
    otherLanguagesOpenUpTo: 0,
    cleanupOpen: 'alone',
    keyboardHintKey: 'toolbar.keyboardHint',
  }),
  renderSummary,
  renderCompanions,
});
