import { expect, test } from '@playwright/test';
import { currentWorkspaceId, env, goto, openBackend, selectors, switchWorkspace } from './backend.js';

/**
 * Screenshot gallery of the Easy Workspace module's pending list, light and
 * dark, for whatever the test page holds (WEW_E2E_GALLERY_STATE names it).
 * Opt-in (WEW_E2E_GALLERY=1); WEW_E2E_SHOT_PREFIX prefixes the file names
 * (default "module").
 */
test.describe.configure({ mode: 'serial' });

const shotDir = process.env.WEW_E2E_SHOT_DIR || 'Build/Reports/screenshots';
const state = process.env.WEW_E2E_GALLERY_STATE || 'current';
const prefix = process.env.WEW_E2E_SHOT_PREFIX || 'module';

let context;
let page;
let originalWorkspaceId = 0;

test.beforeAll(async ({ browser }) => {
  test.skip(process.env.WEW_E2E_GALLERY !== '1' || env.password === '' || env.workspaceId <= 0 || env.pageUid <= 0, 'Set WEW_E2E_GALLERY=1 and the WEW_E2E_* environment to capture the module gallery.');
  ({ context, page } = await openBackend(browser));
  originalWorkspaceId = await currentWorkspaceId(page);
  await switchWorkspace(page, env.workspaceId);
});

test.afterAll(async () => {
  if (!page) return;
  await switchWorkspace(page, originalWorkspaceId).catch(() => {});
  await context.close();
});

for (const scheme of ['light', 'dark']) {
  test(`module gallery: ${scheme}, state ${state}`, async () => {
    await page.emulateMedia({ colorScheme: scheme });
    await goto(page, `/typo3/module/content/easy-workspace/pending?id=${env.pageUid}`);
    const frame = page.frameLocator(selectors.contentIframe);
    await frame.locator('[data-wew-module]').waitFor({ timeout: 60_000 });
    await page.waitForTimeout(800);
    const iframe = page.locator(selectors.contentIframe);
    await iframe.screenshot({ path: `${shotDir}/${prefix}-${scheme}-${state}.png` });
    // The expanded view of a change, where the module has one.
    const details = frame.locator('details[data-wew-related-changes]');
    if (state === 'dozen' && await details.count() > 0) {
      await details.first().evaluate((element) => { element.open = true; element.scrollIntoView({ block: 'center' }); });
      await page.waitForTimeout(300);
      await iframe.screenshot({ path: `${shotDir}/${prefix}-${scheme}-${state}-details.png` });
    }
    await expect(frame.locator('[data-wew-module]')).toBeVisible();
  });
}
