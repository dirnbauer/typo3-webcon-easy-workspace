import { html, nothing } from 'lit';
import { label, configBool } from '@webconsulting/webcon-easy-workspace/menu-context.js';
import { footerState } from '@webconsulting/webcon-easy-workspace/menu-toolbar-helpers.js';
import { callLayout, layoutFlag, viaLayout } from '@webconsulting/webcon-easy-workspace/menu-layout.js';
import { moduleHref } from '@webconsulting/webcon-easy-workspace/menu-actions.js';
import {
  isAutotranslateAvailable,
  languageOptionStates,
  selectedTranslatableItems,
  willTranslateOnPublish,
} from '@webconsulting/webcon-easy-workspace/menu-translate.js';

export function renderPreviewSplit(host) {
  const open = Boolean(host.splitOpen);
  const openLabel = label(host, 'toolbar.preview.open');
  return html`
    <div class="wew-split ${open ? 'is-open' : ''}" data-wew-split>
      <button type="button"
              class="btn btn-default btn-sm wew-split__main"
              title=${label(host, 'toolbar.preview.openTitle')}
              aria-label=${openLabel}
              data-wew-preview-open
              @click=${() => host.handlePreviewOpen()}>
        <typo3-backend-icon identifier="actions-eye" size="small"></typo3-backend-icon>
        <span>${openLabel}</span>
      </button>
      <button type="button"
              class="btn btn-default btn-sm wew-split__toggle"
              aria-haspopup="menu"
              aria-expanded=${open ? 'true' : 'false'}
              aria-label=${label(host, 'toolbar.preview.more')}
              title=${label(host, 'toolbar.preview.more')}
              data-wew-split-toggle
              @click=${() => host.handleSplitToggle()}>
        <typo3-backend-icon identifier="actions-chevron-up" size="small"></typo3-backend-icon>
      </button>
      <ul class="wew-split__menu" role="menu" ?hidden=${!open}>
        <li role="none">
          <button type="button" role="menuitem" class="wew-split__item" data-wew-preview-copy @click=${() => host.handlePreviewCopy()}>
            <typo3-backend-icon identifier="actions-link" size="small"></typo3-backend-icon>
            <span>${label(host, 'toolbar.preview.copyLink')}</span>
          </button>
        </li>
      </ul>
    </div>
  `;
}

/**
 * The way to the full review queue: quiet, beside Preview. The module
 * opens for the page in view (menu-actions.js openModule()).
 */
export function renderModuleLink(host) {
  const href = moduleHref(host);
  if (!href) return nothing;
  const name = label(host, 'toolbar.openModule');
  return html`
    <a class="btn btn-default btn-sm wew-menu__module"
       href=${href}
       title=${name}
       aria-label=${name}
       data-wew-open-module
       @click=${(event) => host.handleOpenModule(event)}>
      <typo3-backend-icon identifier="wew-module" size="small"></typo3-backend-icon>
    </a>
  `;
}

/**
 * Select-all as a Core `.form-check` (the wrapper defines the checkbox
 * tokens; a bare `.form-check-input` renders without a box). The label says
 * "Alle (5)" when everything is selected and "2 von 5" otherwise; the full
 * sentence is the checkbox's name and the hover title.
 */
export function renderSelectAll(host, { total, selectedCount, allChecked, someChecked }) {
  const inputId = `${host.titleId}-select-all`;
  const action = allChecked ? label(host, 'toolbar.deselectAllChanges') : label(host, 'toolbar.selectAllChanges');
  const count = label(host, 'toolbar.selection.count', { selected: selectedCount, total });
  const visible = allChecked
    ? label(host, 'toolbar.selection.all', { total })
    : label(host, 'toolbar.selectedOf', { selected: selectedCount, total });
  return html`
    <div class="wew-menu__selectall form-check" title=${`${action} · ${count}`}>
      <input type="checkbox"
             class="form-check-input"
             id=${inputId}
             .checked=${allChecked}
             .indeterminate=${someChecked}
             ?disabled=${Boolean(host.publishing)}
             aria-label=${`${action} (${count})`}
             data-wew-select-all
             @change=${(event) => host.handleSelectAll(event)} />
      <label class="form-check-label wew-menu__count" for=${inputId} data-wew-selection-count>${visible}</label>
    </div>
  `;
}

/**
 * Optional "Also translate" block shown directly above the publish button
 * when EXT:autotranslate is available and at least one selected change is
 * translatable. Uses Core `.form-check` markup and `--wew-*` tokens.
 */
export function renderTranslateControls(host) {
  if (!isAutotranslateAvailable(host)) return nothing;
  const translatable = selectedTranslatableItems(host);
  if (translatable.length === 0) return nothing;

  const busy = Boolean(host.publishing || host.translating);
  const enabled = Boolean(host.translateEnabled);
  const inputId = `${host.titleId}-also-translate`;
  const options = languageOptionStates(host, translatable);
  const selectable = options.filter((lang) => !lang.blocked);
  const chosen = host.translateLanguages instanceof Set ? host.translateLanguages : new Set();
  const allSelected = selectable.length > 0 && selectable.every((lang) => chosen.has(lang.uid));
  const mode = host.translateMode === 'missing' ? 'missing' : 'changed';

  return html`
    <div class="wew-translate" data-wew-translate>
      <div class="form-check wew-translate__toggle">
        <input type="checkbox"
               class="form-check-input"
               id=${inputId}
               .checked=${enabled}
               ?disabled=${busy}
               data-wew-translate-toggle
               @change=${(event) => host.handleTranslateToggle?.(event)} />
        <label class="form-check-label wew-translate__label" for=${inputId}>
          <typo3-backend-icon identifier="actions-translate" size="small" aria-hidden="true"></typo3-backend-icon>
          <span>${label(host, 'toolbar.translate.alsoTranslate')}</span>
        </label>
      </div>
      ${enabled ? html`
        <div class="wew-translate__options" data-wew-translate-options>
          <div class="wew-translate__pills" role="group" aria-label=${label(host, 'toolbar.translate.languagesAria')}>
            <button type="button"
                    class="wew-translate__pill ${allSelected ? 'is-selected' : ''}"
                    aria-pressed=${allSelected ? 'true' : 'false'}
                    ?disabled=${busy || selectable.length === 0}
                    data-wew-translate-lang="all"
                    @click=${() => host.handleTranslateLanguageToggle?.('all')}>
              <span class="wew-translate__pill-check" aria-hidden="true">${allSelected ? '✓' : ''}</span>
              <span>${label(host, 'toolbar.translate.allLanguages')}</span>
            </button>
            ${options.map((lang) => {
              const selected = !lang.blocked && chosen.has(lang.uid);
              const statusText = label(host, `toolbar.translate.status.${lang.status}`);
              const title = lang.blocked
                ? label(host, 'toolbar.translate.status.draftTitle', { language: lang.title || lang.code })
                : (lang.freeMode ? label(host, 'toolbar.translate.status.freeModeTitle', { language: lang.title || lang.code }) : lang.title || lang.code);
              return html`
                <button type="button"
                        class="wew-translate__pill ${selected ? 'is-selected' : ''} ${lang.blocked ? 'is-blocked' : ''}"
                        aria-pressed=${selected ? 'true' : 'false'}
                        ?disabled=${busy || lang.blocked}
                        title=${title}
                        data-wew-translate-lang=${lang.uid}
                        data-wew-translate-status=${lang.status}
                        @click=${() => host.handleTranslateLanguageToggle?.(lang.uid)}>
                  ${selected ? html`<span class="wew-translate__pill-check" aria-hidden="true">✓</span>` : nothing}
                  ${lang.flag ? html`<typo3-backend-icon identifier=${lang.flag} size="small" aria-hidden="true"></typo3-backend-icon>` : nothing}
                  <span class="wew-translate__pill-code">${lang.code}</span>
                  <span class="wew-translate__pill-status">· ${statusText}</span>
                </button>`;
            })}
          </div>
          <div class="wew-translate__mode" role="radiogroup" aria-label=${label(host, 'toolbar.translate.modeAria')}>
            <label class="wew-translate__mode-choice">
              <input type="radio"
                     name="${host.titleId}-tr-mode"
                     value="changed"
                     .checked=${mode === 'changed'}
                     ?disabled=${busy}
                     data-wew-translate-mode="changed"
                     @change=${() => host.handleTranslateModeChange?.('changed')} />
              <span>${label(host, 'toolbar.translate.mode.changed')}</span>
            </label>
            <label class="wew-translate__mode-choice">
              <input type="radio"
                     name="${host.titleId}-tr-mode"
                     value="missing"
                     .checked=${mode === 'missing'}
                     ?disabled=${busy}
                     data-wew-translate-mode="missing"
                     @change=${() => host.handleTranslateModeChange?.('missing')} />
              <span>${label(host, 'toolbar.translate.mode.missing')}</span>
            </label>
          </div>
        </div>
      ` : nothing}
    </div>
  `;
}

/**
 * Completion/failure banner when one or more languages failed during Step 2,
 * offering a one-click retry without losing publish confirmation.
 */
export function renderTranslateBanner(host) {
  const banner = host.translateBanner;
  if (!banner) return nothing;
  const busy = Boolean(host.publishing || host.translating);
  return html`
    <div class="wew-translate-banner wew-translate-banner--${banner.type || 'error'}" role="alert" data-wew-translate-banner>
      <p class="wew-translate-banner__text">${banner.message}</p>
      <div class="wew-translate-banner__actions">
        ${banner.retryContext?.languageIds?.length > 0 ? html`
          <button type="button"
                  class="btn btn-default btn-sm"
                  ?disabled=${busy}
                  data-wew-translate-retry
                  @click=${() => host.handleTranslateRetry?.()}>
            <typo3-backend-icon identifier="actions-refresh" size="small"></typo3-backend-icon>
            <span>${label(host, 'toolbar.translate.retryFailed')}</span>
          </button>` : nothing}
        <button type="button"
                class="btn btn-borderless btn-sm"
                aria-label=${label(host, 'toolbar.translate.dismiss')}
                title=${label(host, 'toolbar.translate.dismiss')}
                data-wew-translate-dismiss
                @click=${() => host.handleTranslateBannerDismiss?.()}>
          <typo3-backend-icon identifier="actions-close" size="small"></typo3-backend-icon>
        </button>
      </div>
    </div>
  `;
}

/**
 * The primary action: "1 Änderung veröffentlichen", or "Publish & translate (N)"
 * when Also translate is checked, or why it is disabled.
 * A layout with a publish shortcut (hook `publishShortcut` → {text, keys})
 * names it in the tooltip and in aria-keyshortcuts.
 */
export function renderPublishButton(host, { selectedCount }) {
  const hintId = `${host.titleId}-publish-hint`;
  const shortcut = callLayout(host, 'publishShortcut', [], null);
  const busy = Boolean(host.publishing || host.translating);
  const none = selectedCount <= 0 && !busy;
  const translateActive = willTranslateOnPublish(host);
  let text;
  if (host.translating) {
    text = host.translateProgressText || label(host, 'toolbar.publishing');
  } else if (host.publishing) {
    text = label(host, 'toolbar.publishing');
  } else if (selectedCount > 0 && translateActive) {
    text = label(host, 'toolbar.publishAndTranslateCount', { count: selectedCount });
  } else if (selectedCount > 0) {
    text = label(host, 'toolbar.publishCount', { count: selectedCount });
  } else {
    text = label(host, 'toolbar.publishToLive');
  }
  const icon = host.translating ? 'actions-translate' : 'wew-publish';
  return html`
    <button type="button"
            class="btn btn-primary btn-sm wew-menu__publish ${busy ? 'is-busy' : ''}"
            data-wew-publish
            ?disabled=${selectedCount <= 0 || busy}
            title=${shortcut ? label(host, 'toolbar.shortcut.publishTitle', { shortcut: shortcut.text }) : nothing}
            aria-keyshortcuts=${shortcut ? shortcut.keys : nothing}
            aria-describedby=${none ? hintId : nothing}
            aria-busy=${busy ? 'true' : 'false'}
            @click=${() => host.handlePublish()}>
      <typo3-backend-icon identifier=${icon} size="small"></typo3-backend-icon>
      <span>${text}</span>
    </button>
    ${none ? html`<span class="visually-hidden" id=${hintId}>${label(host, 'toolbar.publish.noneSelected')}</span>` : nothing}
  `;
}

/**
 * The label of the screen-reader keyboard help: the layout's `keyboardHint`
 * hook (it may depend on the configuration), else its flag.
 */
export function keyboardHintKey(host) {
  return String(callLayout(host, 'keyboardHint', [], null) || layoutFlag(host, 'keyboardHintKey') || 'toolbar.keyboardHint');
}

/**
 * Footer, always in view below the scrolling list: select-all (from two
 * edits on: with one, the publish label already carries the count), then
 * the quiet ways out — the module, the preview — and the one strong
 * element, the publish button with its number. Nothing destructive lives
 * here. Layout hook `footerExtras(host, state, ctx)` adds content before
 * the actions (shortcut hints).
 */
export function renderFooter(host) {
  const state = footerState(host);
  const { total } = state;
  const showPreview = configBool(host, 'enablePreviewLink', true) && host.pageUid > 0;
  const showSelectAll = total >= Math.max(1, Number(layoutFlag(host, 'selectAllMin')) || 2);

  return html`
    <footer class="wew-menu__foot" data-wew-footer>
      ${renderTranslateBanner(host)}
      ${total > 0 ? renderTranslateControls(host) : nothing}
      ${showSelectAll ? renderSelectAll(host, state) : nothing}
      ${viaLayout(host, 'footerExtras', [state], {}, () => nothing)}
      <div class="wew-menu__foot-actions">
        ${host.state === 'loaded' || host.state === 'empty' ? renderModuleLink(host) : nothing}
        ${showPreview ? renderPreviewSplit(host) : nothing}
        ${total > 0 || host.translating ? renderPublishButton(host, state) : nothing}
      </div>
      ${host.publishing && host.publishingSlow ? html`<p class="wew-menu__publish-note" data-wew-publish-slow>${label(host, 'toolbar.publishing.slow')}</p>` : nothing}
      <span class="visually-hidden">${label(host, keyboardHintKey(host))}</span>
      <span class="visually-hidden" role="status" data-wew-status>${host.statusMessage || ''}</span>
    </footer>
  `;
}
