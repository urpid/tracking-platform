import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync, unlinkSync } from "node:fs";
import { chromium } from "@playwright/test";

const baseURL = process.argv[2];
const seedFile = process.argv[3];
const serverDirectory = process.argv[4];
if (!baseURL || !seedFile || !serverDirectory) {
  throw new Error(
    "Usage: node tests/integration/http/http-auth-fragment-browser-smoke.mjs BASE_URL SEED_FILE SERVER_DIRECTORY",
  );
}

const seed = JSON.parse(readFileSync(seedFile, "utf8"));
const routeURL = (route) => `${baseURL}?route=${encodeURIComponent(route)}`;
const fragmentURL = (probe) =>
  `${routeURL("de/email-bestaetigen")}${probe ? `&probe=${probe}` : ""}#${seed.token}`;
const checkState = (state) => {
  execFileSync(
    "php",
    [
      "tests/integration/http/http-auth-fragment-smoke.php",
      `--server-directory=${serverDirectory}`,
      `--seed-file=${seedFile}`,
      `--check-state=${state}`,
    ],
    { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] },
  );
};

const browser = await chromium.launch();
try {
  const context = await browser.newContext();
  const page = await context.newPage();
  const initialRequests = [];
  page.on("request", (request) => {
    if (request.url().includes("email-bestaetigen")) {
      initialRequests.push(request.url());
    }
  });

  const english = await page.goto(routeURL("en/login"), {
    waitUntil: "networkidle",
  });
  assert.equal(english?.status(), 200);
  await page.getByRole("heading", { name: "Sign in" }).waitFor();
  assert.equal(await page.locator("html").getAttribute("lang"), "en");
  assert.equal(
    (await context.cookies()).find(
      (cookie) => cookie.name === "tracking_locale",
    )?.value,
    "en",
  );
  await page.getByRole("link", { name: "Deutsch" }).click();
  await page.waitForURL(
    (url) => url.searchParams.get("route") === "de/anmelden",
  );
  await page.getByRole("heading", { name: "Anmelden" }).waitFor();
  assert.equal(await page.locator("html").getAttribute("lang"), "de");
  assert.equal(
    (await context.cookies()).find(
      (cookie) => cookie.name === "tracking_locale",
    )?.value,
    "de",
  );

  await context.clearCookies();
  await context.setExtraHTTPHeaders({ "Accept-Language": "en-US,en;q=0.9" });
  const root = await page.goto(baseURL, { waitUntil: "networkidle" });
  assert.equal(root?.status(), 200);
  await page.getByRole("heading", { name: "Sign in" }).waitFor();
  assert.equal(await page.locator("html").getAttribute("lang"), "en");
  assert.equal(
    (await context.cookies()).find(
      (cookie) => cookie.name === "tracking_locale",
    )?.value,
    "en",
  );
  await context.clearCookies();
  await context.setExtraHTTPHeaders({});

  const initial = await page.goto(fragmentURL("initial"), {
    waitUntil: "networkidle",
  });
  assert.equal(initial?.status(), 200);
  await expectFragmentForm(page, seed.token);
  assert.equal(initialRequests.length > 0, true);
  assert.equal(initialRequests[0].includes(seed.token), false);
  assert.equal(
    new URL(page.url()).hash === "",
    true,
    "Fragment must be removed",
  );
  checkState("pending");

  await page.reload({ waitUntil: "networkidle" });
  assert.equal(
    await page.locator("input[data-fragment-token]").inputValue(),
    "",
  );
  checkState("pending");

  await page.goto(fragmentURL("second"), { waitUntil: "networkidle" });
  await expectFragmentForm(page, seed.token);
  await page.getByRole("button", { name: "Bestätigen" }).click();
  await page.waitForURL(
    (url) => url.searchParams.get("route") === "de/anmelden",
  );
  await page.getByRole("heading", { name: "Anmelden" }).waitFor();
  assert.equal(
    (await context.cookies()).some(
      (cookie) => cookie.name === "tracking_http_test_session",
    ),
    false,
  );
  checkState("verified");

  await page.goto(fragmentURL("used"), { waitUntil: "networkidle" });
  await expectFragmentForm(page, seed.token);
  await page.getByRole("button", { name: "Bestätigen" }).click();
  await assert.doesNotReject(() => page.getByRole("alert").waitFor());
  checkState("verified");

  console.log(
    JSON.stringify({
      status: "ok",
      get_without_token_request: true,
      initial_get_state_unchanged: true,
      reload_state_unchanged: true,
      explicit_post_verified: true,
      no_auto_session: true,
      used_token_post_state_unchanged: true,
    }),
  );
} finally {
  await browser.close();
  unlinkSync(seedFile);
}

async function expectFragmentForm(page, token) {
  await assert.doesNotReject(() =>
    page.locator("[data-fragment-action]").waitFor(),
  );
  assert.equal(
    (await page.locator("input[data-fragment-token]").inputValue()) === token,
    true,
    "The form must contain the expected fragment token",
  );
}
