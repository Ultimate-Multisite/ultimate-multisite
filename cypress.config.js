const { defineConfig } = require("cypress");
const { admin, client, MAILPIT_URL } = require("./cypress.env.json");
const { runShell } = require("./tests/e2e/cypress/support/shell-task");

module.exports = defineConfig({
  viewportWidth: 1000,
  viewportHeight: 600,
  fileServerFolder: "tests/e2e/cypress",
  fixturesFolder: "tests/e2e/cypress/fixtures",
  downloadsFolder: "tests/e2e/cypress/downloads",
  screenshotsFolder: "tests/e2e/cypress/screenshots",
  videosFolder: "tests/e2e/cypress/videos",
  video: true,
  chromeWebSecurity: false,
  retries: {
    runMode: 1,
    openMode: 0,
  },
  e2e: {
    specPattern: "tests/e2e/cypress/integration/**/*.{js,jsx,ts,tsx}",
    supportFile: "tests/e2e/cypress/support/e2e.js",
    baseUrl: "http://localhost:8889",
    defaultCommandTimeout: 20000,
    requestTimeout: 30000,
    responseTimeout: 30000,
    pageLoadTimeout: 60000,
    setupNodeEvents(on, config) {
      on("task", { runShell });

      // Forward Stripe test keys from process.env to cy.env()
      config.env.STRIPE_TEST_PK_KEY = process.env.STRIPE_TEST_PK_KEY || "";
      config.env.STRIPE_TEST_SK_KEY = process.env.STRIPE_TEST_SK_KEY || "";
      return config;
    },
  },
  // Local test-site defaults, read in specs with Cypress.expose(). Keep real
  // secrets in env and read them with cy.env().
  expose: {
    admin,
    client,
    MAILPIT_URL,
  },
});
