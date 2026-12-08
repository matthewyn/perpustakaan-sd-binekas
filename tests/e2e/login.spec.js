// @ts-check
import { test, expect } from './support/qa-test.js';

test('@smoke QA administrator can log in and log out', async ({ page, baseURL }) => {
  const username = process.env.QA_USERNAME;
  const password = process.env.QA_PASSWORD;

  if (!username || !password) {
    throw new Error('Set QA_USERNAME and QA_PASSWORD before running tests.');
  }
  if (!baseURL) {
    throw new Error('Set use.baseURL to the QA application in playwright.config.js.');
  }
  const qaOrigin = new URL(baseURL).origin;

  await test.step('Log in through the QA login form', async () => {
    await page.goto('/login');
    await page.getByLabel('Username', { exact: true }).fill(username);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.locator('#loginForm button[type="submit"]').click();

    await expect(page).toHaveURL(url =>
      url.origin === qaOrigin && /^\/(?:index\.php\/?)?$/.test(url.pathname)
    );
    await expect(page.locator('a[href$="/logout"]')).toHaveCount(1);
  });

  await test.step('Keep the authenticated session after reloading', async () => {
    await page.reload();
    await expect(page.locator('a[href$="/logout"]')).toHaveCount(1);
  });

  await test.step('Log out and verify the session has ended', async () => {
    await page.goto('/logout');
    await expect(page).toHaveURL(url =>
      url.origin === qaOrigin && /^(?:\/index\.php)?\/login\/?$/.test(url.pathname)
    );
    await expect(page.locator('#loginForm')).toBeVisible();

    await page.goto('/');
    await expect(page.locator('a[href$="/logout"]')).toHaveCount(0);
    await expect(page.locator('#loginLink')).toBeVisible();
  });
});
