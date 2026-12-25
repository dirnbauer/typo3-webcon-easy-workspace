import { html, nothing } from 'lit';
import { label, configBool } from '@webconsulting/webcon-easy-workspace/menu-context.js';
import { layoutName } from '@webconsulting/webcon-easy-workspace/menu-layout.js';

/** The layouts the menu offers, in this order: a short name and what it is for (User Settings holds the same choice). */
export const VIEW_LAYOUTS = Object.freeze([
  { name: 'clarity', labelKey: 'toolbar.view.clarity', hintKey: 'toolbar.view.clarityHint' },
  { name: 'efficiency', labelKey: 'toolbar.view.efficiency', hintKey: 'toolbar.view.efficiencyHint' },
  { name: 'core', labelKey: 'toolbar.view.core', hintKey: 'toolbar.view.coreHint' },
]);

export function viewMenuId(host) {
  return `${host.titleId || 'wew'}-view`;
}

function check(on) {
  return html`<span class="wew-view__check" aria-hidden="true">${on ? html`<typo3-backend-icon identifier="actions-check" size="small"></typo3-backend-icon>` : nothing}</span>`;
}

/**
 * "View": the options an editor sets once, out of the working area — the
 * dropdown's layout and whether related records show under a row. Both
 * are the editor's User Settings (stored through Core's persistent
 * storage); the menu changes them in place. A WAI-ARIA menu button: the
 * items are menuitemradio / menuitemcheckbox, arrow keys move, Escape and
 * Tab close it, focus returns to the button.
 */
export function renderViewMenu(host) {
  const open = Boolean(host.viewOpen);
  const name = label(host, 'toolbar.view.title');
  const current = layoutName(host);
  const related = configBool(host, 'showSubelementsInToolbar', false);
  const menuId = viewMenuId(host);
  return html`
    <div class="wew-view ${open ? 'is-open' : ''}" data-wew-view>
      <button type="button"
              class="btn btn-borderless btn-sm wew-view__toggle"
              aria-haspopup="menu"
              aria-expanded=${open ? 'true' : 'false'}
              aria-controls=${open ? menuId : nothing}
              aria-label=${name}
              title=${name}
              data-wew-view-toggle
              @click=${() => host.handleViewToggle()}>
        <typo3-backend-icon identifier="actions-cog" size="small"></typo3-backend-icon>
      </button>
      ${open ? html`
        <div class="wew-view__menu" role="menu" id=${menuId} aria-label=${name} data-wew-view-menu
             @keydown=${(event) => host.handleViewKeydown(event)}>
          <p class="wew-view__heading" id=${`${menuId}-layout`} aria-hidden="true">${label(host, 'toolbar.view.layout')}</p>
          <div role="group" aria-labelledby=${`${menuId}-layout`}>
            ${VIEW_LAYOUTS.map((layout) => html`
              <button type="button"
                      role="menuitemradio"
                      class="wew-view__item"
                      tabindex="-1"
                      aria-checked=${layout.name === current ? 'true' : 'false'}
                      data-wew-view-layout=${layout.name}
                      @click=${() => host.handleViewLayout(layout.name)}>
                ${check(layout.name === current)}<span class="wew-view__text"><span class="wew-view__name">${label(host, layout.labelKey)}</span><span class="wew-view__hint">${label(host, layout.hintKey)}</span></span>
              </button>`)}
          </div>
          <div class="wew-view__separator" role="separator"></div>
          <button type="button"
                  role="menuitemcheckbox"
                  class="wew-view__item"
                  tabindex="-1"
                  aria-checked=${related ? 'true' : 'false'}
                  data-wew-view-related
                  @click=${() => host.handleViewRelated()}>
            ${check(related)}<span class="wew-view__text"><span class="wew-view__name">${label(host, 'toolbar.view.related')}</span></span>
          </button>
          ${host.autotranslate?.available && host.autotranslate?.canTranslatePage && host.pageUid > 0 ? html`
            <div class="wew-view__separator" role="separator"></div>
            <button type="button"
                    role="menuitem"
                    class="wew-view__item"
                    tabindex="-1"
                    ?disabled=${Boolean(host.publishing || host.translating)}
                    data-wew-view-translate-all
                    @click=${() => host.handleTranslateAll?.()}>
              <span class="wew-view__check" aria-hidden="true"><typo3-backend-icon identifier="actions-translate" size="small"></typo3-backend-icon></span>
              <span class="wew-view__text"><span class="wew-view__name">${label(host, 'toolbar.translate.allAction')}</span></span>
            </button>` : nothing}
        </div>` : nothing}
    </div>
  `;
}
