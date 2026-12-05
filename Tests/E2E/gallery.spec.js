import { expect, test } from '@playwright/test';
import {
  currentWorkspaceId,
  env,
  goto,
  openBackend,
  selectors,
  switchWorkspace,
  waitForModuleFrame,
} from './backend.js';

/**
 * Screenshot gallery of the dropdown: every layout in the light and the dark
 * scheme, for whatever the test page holds right now. Opt-in
 * (WEW_E2E_GALLERY=1): it only looks, and the documentation and review
 * screenshots come from it.
 *
 *   WEW_E2E_GALLERY_STATE  name of the page's state in the file names
 *                          ("one", "dozen", "empty"); with "empty" the run
 *                          also captures the loading and the error state.
 *   WEW_E2E_SHOT_DIR       where the PNGs go (Build/Reports/screenshots).
 *   WEW_E2E_LAYOUTS        comma-separated layouts (all three).
 *
 * The layout is switched the way the "View" menu does it: the editor's uc
 * key webconEasyWorkspaceLayout through Core's persistent storage, then a
 * reload. The editor's own choice is restored afterwards.
 */
test.describe.configure({ mode: 'serial' });

const shotDir = process.env.WEW_E2E_SHOT_DIR || 'Build/Reports/screenshots';
const state = process.env.WEW_E2E_GALLERY_STATE || 'current';
const layouts = (process.env.WEW_E2E_LAYOUTS || 'clarity,efficiency,core').split(',').map((name) => name.trim()).filter(Boolean);
const pageModule = () => `/typo3/module/web/layout?id=${env.pageUid}`;

let context;
let page;
let originalWorkspaceId = 0;
let originalLayout = null;

async function setLayout(target, layout) {
  return target.evaluate(async (value) => {
    const { default: persistent } = await import('@typo3/backend/storage/persistent.js');
    const before = persistent.get('webconEasyWorkspaceLayout') ?? '';
    await persistent.set('webconEasyWorkspaceLayout', value);
    return before;
  }, layout);
}

async function openDropdown(target) {
  await goto(target, pageModule());
  await waitForModuleFrame(target, '/layout');
  await target.locator(selectors.toggle).waitFor({ timeout: 30_000 });
  await target.locator(selectors.toggle).click();
  await target.locator(selectors.menu).waitFor({ timeout: 20_000 });
  return target.locator(selectors.menu);
}

async function settle(target) {
  await expect.poll(() => target.locator('[data-wew-loading]').count(), { timeout: 30_000 }).toBe(0);
  // Icons are web components that load their SVG after the first render.
  await target.waitForTimeout(600);
}

test.beforeAll(async ({ browser }) => {
  test.skip(process.env.WEW_E2E_GALLERY !== '1' || env.password === '' || env.workspaceId <= 0 || env.pageUid <= 0, 'Set WEW_E2E_GALLERY=1 and the WEW_E2E_* environment to capture the gallery.');
  ({ context, page } = await openBackend(browser));
  originalWorkspaceId = await currentWorkspaceId(page);
  await switchWorkspace(page, env.workspaceId);
});

test.afterAll(async () => {
  if (!page) return;
  if (originalLayout !== null) await setLayout(page, originalLayout).catch(() => {});
  await switchWorkspace(page, originalWorkspaceId).catch(() => {});
  await context.close();
});

for (const layout of layouts) {
  test(`gallery: ${layout}, state ${state}`, async () => {
    const before = await setLayout(page, layout);
    if (originalLayout === null) originalLayout = before;
    for (const scheme of ['light', 'dark']) {
      await page.emulateMedia({ colorScheme: scheme });
      const menu = await openDropdown(page);
      await expect(menu).toHaveAttribute('data-wew-layout', layout);
      await settle(page);
      await menu.screenshot({ path: `${shotDir}/${layout}-${scheme}-${state}.png` });
      if (state === 'dozen' && process.env.WEW_E2E_GALLERY_DETAILS !== '0') {
        // A hovered row shows its actions; the View menu holds the options set once.
        const row = page.locator(selectors.rows).nth(1);
        if (await row.count() > 0) {
          await row.hover();
          await page.waitForTimeout(300);
          await menu.screenshot({ path: `${shotDir}/${layout}-${scheme}-hover.png` });
        }
        const view = page.locator('[data-wew-view-toggle]');
        if (await view.count() > 0) {
          await view.click();
          await page.locator('[data-wew-view-menu]').waitFor({ timeout: 5_000 });
          await page.waitForTimeout(250);
          await menu.screenshot({ path: `${shotDir}/${layout}-${scheme}-view.png` });
          await page.keyboard.press('Escape');
        }
      }
      if (state === 'one' && process.env.WEW_E2E_GALLERY_DETAILS !== '0') {
        // A publish whose answer is slow, then lost: busy, the slow note,
        // and the clear state at the end. Nothing is published (aborted).
        await page.route('**/webcon-easy-workspace/publish*', async (route) => {
          await new Promise((resolve) => setTimeout(resolve, 9_000));
          await route.abort('failed').catch(() => {});
        });
        await page.locator('[data-wew-publish]').click();
        await page.locator('[data-wew-publish-slow]').waitFor({ timeout: 15_000 });
        await menu.screenshot({ path: `${shotDir}/${layout}-${scheme}-publishing.png` });
        await page.locator('.alert, typo3-notification-message').first().waitFor({ timeout: 30_000 });
        await page.waitForTimeout(600);
        await page.screenshot({ path: `${shotDir}/${layout}-${scheme}-publish-failed.png`, clip: { x: 760, y: 0, width: 680, height: 900 } });
        await page.unrouteAll({ behavior: 'ignoreErrors' });
      }
      await page.keyboard.press('Escape');

      if (state !== 'empty') continue;
      const emptyItems = JSON.stringify({ context: 'page', items: [], languages: [], viewLanguages: null, workspaceId: env.workspaceId });
      await page.route('**/webcon-easy-workspace/items*', async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 6_000));
        await route.fulfill({ status: 200, contentType: 'application/json', body: emptyItems }).catch(() => {});
      });
      // The skeleton belongs to the first load of a page: start afresh.
      await goto(page, pageModule());
      await page.locator(selectors.toggle).waitFor({ timeout: 30_000 });
      await page.locator(selectors.toggle).click();
      await page.locator('[data-wew-loading]').waitFor({ timeout: 15_000 });
      await page.waitForTimeout(400);
      await page.locator(selectors.menu).screenshot({ path: `${shotDir}/${layout}-${scheme}-loading.png` });
      await page.unrouteAll({ behavior: 'ignoreErrors' });
      await page.keyboard.press('Escape');

      await page.route('**/webcon-easy-workspace/items*', (route) => route.fulfill({ status: 500, body: '{}' }));
      await goto(page, pageModule());
      await page.locator(selectors.toggle).waitFor({ timeout: 30_000 });
      await page.locator(selectors.toggle).click();
      await page.locator('[data-wew-error]').waitFor({ timeout: 15_000 });
      await page.waitForTimeout(400);
      await page.locator(selectors.menu).screenshot({ path: `${shotDir}/${layout}-${scheme}-error.png` });
      await page.unrouteAll({ behavior: 'ignoreErrors' });
      await page.keyboard.press('Escape');
    }
  });
}
