const { defineConfig } = require('@playwright/test');

module.exports = defineConfig({
  testDir: './tests/playwright',
  testMatch: '**/*.spec.js',
  fullyParallel: false,
  workers: 1,
  timeout: 90_000,
  expect: { timeout: 10_000 },
  reporter: 'list',
  use: {
    baseURL: process.env.FISHNET_BASE_URL || 'http://localhost/fauquier-fish-drms',
    headless: true,
    trace: 'retain-on-failure',
  },
});
