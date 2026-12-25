import { html, nothing } from 'lit';
import { label } from '@webconsulting/webcon-easy-workspace/menu-context.js';
import { changeRowCount } from '@webconsulting/webcon-easy-workspace/menu-toolbar-helpers.js';

const SKELETON_ROWS = [0, 1, 2];

/**
 * First load only (a refresh keeps the list and spins the refresh icon).
 * The skeleton copies the row grid — checkbox, icon, title, badge stub at
 * the start of line 2, three action stubs — so nothing jumps when the list
 * arrives.
 */
export function renderLoading(host) {
  return html`
    <ul class="wew-skeleton" aria-busy="true" aria-label=${label(host, 'toolbar.loading')} data-wew-loading>
      ${SKELETON_ROWS.map(() => html`
        <li class="wew-skeleton__row" aria-hidden="true">
          <span class="wew-skeleton__check"></span>
          <span class="wew-skeleton__block"></span>
          <span class="wew-skeleton__line wew-skeleton__line--title"></span>
          <span class="wew-skeleton__actions"><span></span><span></span><span></span></span>
          <span class="wew-skeleton__meta">
            <span class="wew-skeleton__badge"></span>
            <span class="wew-skeleton__line wew-skeleton__line--short"></span>
          </span>
        </li>`)}
    </ul>
  `;
}

/**
 * Nothing to publish here. When the workspace has changes on other pages,
 * the way to them is the module; otherwise the editor hears that this page
 * is as live as it gets.
 */
export function renderEmpty(host) {
  const elsewhere = Math.max(0, (Number(host.badgeCount) || 0) - changeRowCount(host.items));
  const isNews = host.newsUid > 0;
  const canTranslateAll = !isNews && Boolean(host.autotranslate?.available && host.autotranslate?.canTranslatePage && host.pageUid > 0);
  return html`
    <div class="wew-state wew-state--empty" data-wew-empty>
      <span class="wew-state__icon" aria-hidden="true"><typo3-backend-icon identifier="actions-check" size="small"></typo3-backend-icon></span>
      <h3 class="wew-state__title" tabindex="-1" data-wew-empty-title>${label(host, isNews ? 'toolbar.empty.titleNews' : 'toolbar.empty.title')}</h3>
      <p class="wew-state__text">${elsewhere > 0
        ? label(host, 'toolbar.empty.elsewhereText', { count: elsewhere })
        : label(host, isNews ? 'toolbar.empty.liveNews' : 'toolbar.empty.live')}</p>
      ${elsewhere > 0 || canTranslateAll ? html`
        <span class="wew-state__actions">
          ${elsewhere > 0 ? html`
            <button type="button" class="btn btn-default btn-sm wew-state__action" data-wew-empty-elsewhere @click=${(event) => host.handleOpenModule(event)}>
              <typo3-backend-icon identifier="wew-module" size="small"></typo3-backend-icon>
              <span>${label(host, 'toolbar.empty.elsewhere', { count: elsewhere })}</span>
            </button>` : nothing}
          ${canTranslateAll ? html`
            <button type="button"
                    class="btn btn-default btn-sm wew-state__action"
                    ?disabled=${Boolean(host.publishing || host.translating)}
                    data-wew-empty-translate-all
                    @click=${() => host.handleTranslateAll?.()}>
              <typo3-backend-icon identifier="actions-translate" size="small"></typo3-backend-icon>
              <span>${label(host, 'toolbar.translate.allAction')}</span>
            </button>` : nothing}
        </span>` : nothing}
    </div>
  `;
}

export function renderNoContext(host) {
  return html`
    <div class="wew-state wew-state--no-context" role="status" data-wew-no-context>
      <span class="wew-state__icon" aria-hidden="true"><typo3-backend-icon identifier="apps-pagetree-page-default" size="small"></typo3-backend-icon></span>
      <p class="wew-state__text">${label(host, 'toolbar.noContext')}</p>
      <button type="button" class="btn btn-default btn-sm wew-state__action" data-wew-no-context-module @click=${(event) => host.handleOpenModule(event)}>
        <typo3-backend-icon identifier="wew-module" size="small"></typo3-backend-icon>
        <span>${label(host, 'toolbar.openModule')}</span>
      </button>
    </div>
  `;
}

/**
 * The list could not be loaded: what happened, what to do — try again, or
 * work in the module, which loads on its own.
 */
export function renderError(host) {
  return html`
    <div class="wew-state wew-state--error" role="alert" data-wew-error>
      <span class="wew-state__icon" aria-hidden="true"><typo3-backend-icon identifier="actions-exclamation" size="small"></typo3-backend-icon></span>
      <p class="wew-state__title">${label(host, 'toolbar.loadError')}</p>
      <p class="wew-state__text">${label(host, 'toolbar.loadError.help')}</p>
      <span class="wew-state__actions">
        <button type="button" class="btn btn-default btn-sm wew-state__action" data-wew-retry @click=${() => host.handleRefresh()}>
          <typo3-backend-icon identifier="actions-refresh" size="small"></typo3-backend-icon>
          <span>${label(host, 'toolbar.retry')}</span>
        </button>
        <button type="button" class="btn btn-default btn-sm wew-state__action" data-wew-error-module @click=${(event) => host.handleOpenModule(event)}>
          <typo3-backend-icon identifier="wew-module" size="small"></typo3-backend-icon>
          <span>${label(host, 'toolbar.openModule')}</span>
        </button>
      </span>
    </div>
  `;
}
