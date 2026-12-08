import { defineConfig, devices } from "@playwright/test";
import { existsSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { validateQaApplicationUrl, HOSTED_QA_ORIGIN } from "./tests/e2e/support/qa-target.js";

const qaEnvFile = fileURLToPath(new URL("./.env.qa", import.meta.url));
if (existsSync(qaEnvFile)) process.loadEnvFile(qaEnvFile);
const qaBaseURL = validateQaApplicationUrl(process.env.QA_BASE_URL || "http://127.0.0.1:8081");

export default defineConfig({
  testDir: "./tests",
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: 0,
  // Leave room for the expanded API suite and QA network latency within the 20-minute job.
  globalTimeout: process.env.CI ? 15 * 60 * 1000 : undefined,
  reporter: [
    ["list"],
    ["html", { open: "never" }],
    ["junit", { outputFile: process.env.PLAYWRIGHT_JUNIT_OUTPUT_FILE || "test-results/junit.xml" }],
  ],

  use: {
    baseURL: qaBaseURL,
    trace: qaBaseURL === HOSTED_QA_ORIGIN ? "off" : "retain-on-failure",
    screenshot: "only-on-failure",
    serviceWorkers: "block",
  },

  projects: [
    { name: "integration", testDir: "./tests/integration" },
    { name: "chromium", testDir: "./tests/e2e", use: { ...devices["Desktop Chrome"] } },
    { name: "firefox", testDir: "./tests/e2e", use: { ...devices["Desktop Firefox"] } },
    { name: "webkit", testDir: "./tests/e2e", use: { ...devices["Desktop Safari"] } },
  ],
});
