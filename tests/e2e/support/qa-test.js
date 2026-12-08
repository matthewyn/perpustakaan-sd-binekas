import { test as base, expect } from '@playwright/test';
import { validateQaApplicationUrl, allowQaBrowserRequest } from './qa-target.js';

export const test = base.extend({
  qaOriginGuard: [async ({ context, baseURL }, use) => {
    const origin = validateQaApplicationUrl(baseURL);
    await context.route('**/*', async route => {
      const request = route.request();
      const allowed = allowQaBrowserRequest({
        url: request.url(), method: request.method(), resourceType: request.resourceType(),
        navigation: request.isNavigationRequest(),
      }, origin);
      if (allowed) await route.continue();
      else await route.abort('blockedbyclient');
    });
    await use();
  }, { auto: true }],
});

export { expect };
