import { defineConfig } from "@playwright/test";

const baseURL = process.env.TRACKING_HTTP_BASE;

if (!baseURL) {
  throw new Error(
    "TRACKING_HTTP_BASE is required for an isolated test installation.",
  );
}

export default defineConfig({
  testDir: "./tests/integration/browser",
  timeout: 30000,
  fullyParallel: false,
  workers: 1,
  reporter: [["list"], ["html", { open: "never" }]],
  use: {
    baseURL,
    browserName: "chromium",
    trace: "retain-on-failure",
  },
});
