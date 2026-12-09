import { defineConfig } from 'cypress';

export default defineConfig({
  e2e: {
    supportFile: 'tests/e2e/support/e2e.{js,jsx,ts,tsx}',
    specPattern: 'tests/e2e/specs/**/*.cy.{js,jsx,ts,tsx}',
    videosFolder: 'tests/e2e/videos',
    screenshotsFolder: 'tests/e2e/screenshots',
    baseUrl: process.env.CYPRESS_BASE_URL ?? 'http://localhost:8101',
    // The suite waits for real HTTP round trips: the setup of the first
    // administrator, the lookup of the authentication methods and the
    // login itself. The defaults (4s per command) are enough on a warm
    // laptop and not enough on a loaded machine or a slow CI runner, where
    // they turn a passing suite into a timing failure.
    defaultCommandTimeout: 15000,
    requestTimeout: 30000,
    responseTimeout: 30000,
    pageLoadTimeout: 120000,
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    setupNodeEvents(on, config) {
      // implement node event listeners here
    },
  },
});
