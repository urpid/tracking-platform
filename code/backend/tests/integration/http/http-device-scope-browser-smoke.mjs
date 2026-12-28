import assert from "node:assert/strict";
import { readFileSync, unlinkSync } from "node:fs";
import { chromium } from "@playwright/test";

const baseURL = process.argv[2];
const seedFile = process.argv[3];
if (!baseURL || !seedFile) {
  throw new Error(
    "Usage: node tests/integration/http/http-device-scope-browser-smoke.mjs BASE_URL SEED_FILE",
  );
}

const seed = JSON.parse(readFileSync(seedFile, "utf8"));
const password = "Scope-smoke-password-2026!";
const route = (path) => `${baseURL}?route=${encodeURIComponent(path)}`;
const routeFromPage = (page) => new URL(page.url()).searchParams.get("route");

async function contextWithSession(browser, token) {
  const context = await browser.newContext();
  await context.addCookies([
    {
      name: "tracking_http_test_session",
      value: token,
      url: baseURL,
    },
  ]);
  return context;
}

async function gotoRoute(page, path, expectedStatus = 200) {
  const response = await page.goto(route(path), {
    waitUntil: "domcontentloaded",
  });
  assert.equal(response?.status(), expectedStatus, `${path} status`);
  return response;
}

async function assertTrackingPages(page, publicId) {
  await gotoRoute(page, `de/geraete/${publicId}/karte`, 404);
  await gotoRoute(page, `de/geraete/${publicId}`);
  await assert.doesNotReject(() => page.locator("#tracking-map").waitFor());
  await assert.doesNotReject(() =>
    page.locator("[data-map-position-empty]").waitFor(),
  );
  await assert.doesNotReject(() =>
    page.getByRole("button", { name: "Heute" }).waitFor(),
  );

  await gotoRoute(page, `de/geraete/${publicId}/telemetrie`);
  await assert.doesNotReject(() =>
    page.getByText("Telemetrie und Hardware", { exact: true }).waitFor(),
  );
  await assert.doesNotReject(() =>
    page.getByText("Bekannte Telemetrie", { exact: true }).waitFor(),
  );

  await gotoRoute(page, `de/geraete/${publicId}/tracks`);
  await assert.doesNotReject(() =>
    page.getByText("Tracks", { exact: true }).waitFor(),
  );
  await assert.doesNotReject(() =>
    page.locator("[data-track-empty]").waitFor(),
  );
}

const browser = await chromium.launch();
const contexts = [];
try {
  const ownerContext = await contextWithSession(browser, seed.owner_session);
  contexts.push(ownerContext);
  const owner = await ownerContext.newPage();
  await gotoRoute(owner, "de/geraete");
  await assert.doesNotReject(() =>
    owner.getByText("Scope owner tracker").waitFor(),
  );
  await assert.doesNotReject(() =>
    owner.getByText("Scope smoke device type").waitFor(),
  );
  await gotoRoute(owner, `de/geraete/${seed.device_public}`);
  assert.equal(
    await owner.locator("main form[method='post']").count(),
    0,
    "device information has no write forms",
  );
  await owner.locator("#tracking-map").waitFor();
  await owner.locator("[data-map-position-empty]").waitFor();
  assert.equal(
    await owner.getByRole("link", { name: "Karte", exact: true }).count(),
    0,
  );
  await assert.doesNotReject(() =>
    owner.getByRole("link", { name: "Tracks" }).waitFor(),
  );
  await assert.doesNotReject(() =>
    owner.getByRole("link", { name: "Telemetrie", exact: true }).waitFor(),
  );
  await owner.getByRole("link", { name: "Einstellungen", exact: true }).click();
  assert.ok(
    (await owner.locator("main form[method='post']").count()) > 0,
    "owner has settings forms",
  );
  await assertTrackingPages(owner, seed.device_public);
  await gotoRoute(owner, "de/geraetetypen");
  await assert.doesNotReject(() =>
    owner.getByText("Scope smoke device type").waitFor(),
  );

  const readerContext = await contextWithSession(browser, seed.reader_session);
  contexts.push(readerContext);
  const reader = await readerContext.newPage();
  await gotoRoute(reader, "de/geraete");
  await assert.doesNotReject(() =>
    reader.getByText("Scope owner tracker").waitFor(),
  );
  await gotoRoute(reader, `de/geraete/${seed.device_public}`);
  await reader.locator("[data-map-position-empty]").waitFor();
  assert.equal(
    await reader.locator("main form[method='post']").count(),
    0,
    "reader has no device write forms",
  );
  assert.equal(
    await reader.getByRole("link", { name: "Freigaben verwalten" }).count(),
    0,
    "reader has no share management link",
  );
  await gotoRoute(
    reader,
    `de/geraete/${seed.device_public}/einstellungen`,
    403,
  );
  await assertTrackingPages(reader, seed.device_public);
  await gotoRoute(reader, `de/geraete/${seed.device_public}/telemetrie`);
  assert.equal(
    await reader.locator("main form[method='post']").count(),
    0,
    "reader has no telemetry write forms",
  );
  await gotoRoute(
    reader,
    `de/geraetetypen/${seed.device_type_public}/bearbeiten`,
    404,
  );

  const deviceManagerContext = await contextWithSession(
    browser,
    seed.device_manager_session,
  );
  contexts.push(deviceManagerContext);
  const deviceManager = await deviceManagerContext.newPage();
  await gotoRoute(
    deviceManager,
    `de/geraete/${seed.device_public}/einstellungen`,
  );
  assert.ok(
    (await deviceManager.locator("main form[method='post']").count()) > 0,
    "device manager can edit device",
  );
  assert.equal(
    await deviceManager
      .getByRole("link", { name: "Freigaben verwalten" })
      .count(),
    0,
    "device manager has no share management link",
  );
  assert.equal(
    await deviceManager.locator("select#device_type_public_id").count(),
    0,
    "device manager cannot edit owner device type assignment",
  );
  await deviceManager
    .locator("input#device-name")
    .fill("Scope manager renamed tracker");
  const managerEdit = deviceManager
    .locator("form")
    .filter({ has: deviceManager.locator("input#device-name") });
  await managerEdit
    .getByRole("button", { name: "Änderungen speichern" })
    .click();
  await deviceManager.waitForURL(
    (url) =>
      url.searchParams.get("route") ===
      `de/geraete/${seed.device_public}/einstellungen`,
  );
  await assert.doesNotReject(() =>
    deviceManager
      .getByRole("heading", { name: "Scope manager renamed tracker" })
      .waitFor(),
  );
  await gotoRoute(
    deviceManager,
    `de/geraete/${seed.foreign_device_public}`,
    404,
  );
  await gotoRoute(
    deviceManager,
    `de/geraete/${seed.device_public}/freigaben`,
    404,
  );
  await gotoRoute(
    deviceManager,
    `de/geraetetypen/${seed.device_type_public}/bearbeiten`,
    404,
  );
  await gotoRoute(deviceManager, "de/geraetetypen");
  assert.equal(
    await deviceManager.getByText("Scope smoke device type").count(),
    0,
    "device manager cannot see owner device type catalogue",
  );

  const accountManagerContext = await contextWithSession(
    browser,
    seed.account_manager_session,
  );
  contexts.push(accountManagerContext);
  const accountManager = await accountManagerContext.newPage();
  await gotoRoute(accountManager, "de/geraete");
  await assert.doesNotReject(() =>
    accountManager.getByText("Scope manager renamed tracker").waitFor(),
  );
  await gotoRoute(accountManager, "de/geraetetypen");
  await assert.doesNotReject(() =>
    accountManager.getByText("Scope smoke device type").waitFor(),
  );
  await gotoRoute(accountManager, "de/geraete/neu");
  await accountManager.locator("input#name").fill("Scope future tracker");
  await accountManager
    .locator("select#owner_email")
    .selectOption(seed.owner_email);
  await accountManager.getByRole("button", { name: "Speichern" }).click();
  await accountManager.waitForURL((url) =>
    (url.searchParams.get("route") ?? "").startsWith("de/geraete/dev_"),
  );
  const createdRoute = routeFromPage(accountManager);
  assert.match(createdRoute ?? "", /^de\/geraete\/dev_[^/]+$/);
  const createdPublicId = (createdRoute ?? "").slice("de/geraete/".length);
  await assert.doesNotReject(() =>
    accountManager
      .getByRole("heading", { name: "Scope future tracker" })
      .waitFor(),
  );
  await accountManager
    .getByRole("link", { name: "Einstellungen", exact: true })
    .click();
  await accountManager
    .locator("section.danger-zone form")
    .getByRole("button", { name: "Gerät löschen" })
    .click();
  await accountManager.waitForURL(
    (url) => url.searchParams.get("route") === "de/geraete",
  );
  assert.equal(
    await accountManager.getByText("Scope future tracker").count(),
    0,
    "account manager deleted created device",
  );
  await gotoRoute(accountManager, "de/geraete");
  assert.equal(
    await accountManager.getByText(createdPublicId).count(),
    0,
    "created public id is not rendered after deletion",
  );

  const operatorContext = await contextWithSession(
    browser,
    seed.operator_session,
  );
  contexts.push(operatorContext);
  const operator = await operatorContext.newPage();
  await gotoRoute(operator, "de/geraete");
  assert.equal(
    await operator.getByText("Scope owner tracker").count(),
    0,
    "operator without grant sees no foreign device",
  );
  await gotoRoute(operator, `de/geraete/${seed.device_public}`, 404);

  const noJsContext = await browser.newContext({ javaScriptEnabled: false });
  contexts.push(noJsContext);
  const noJs = await noJsContext.newPage();
  await gotoRoute(noJs, "de/anmelden");
  await noJs.getByRole("heading", { name: "Anmelden" }).waitFor();
  await noJs.locator("#email").fill(seed.owner_email);
  await noJs.locator("#password").fill(password);
  await noJs.getByRole("button", { name: "Anmelden" }).click();
  await noJs.waitForURL(
    (url) => url.searchParams.get("route") === "de/geraete",
  );
  await gotoRoute(noJs, "de/geraete");
  await noJs.getByText("Scope manager renamed tracker").waitFor();
  await noJs.getByRole("link", { name: "Gerät anlegen" }).click();
  await noJs.locator("#name").fill("Scope no-js tracker");
  await noJs.locator("#description").fill("Created without JavaScript");
  await noJs.getByRole("button", { name: "Speichern" }).click();
  await noJs.waitForURL((url) =>
    (url.searchParams.get("route") ?? "").startsWith("de/geraete/dev_"),
  );
  await noJs.getByRole("heading", { name: "Scope no-js tracker" }).waitFor();
  await noJs.getByRole("link", { name: "Einstellungen", exact: true }).click();
  await noJs.locator("#device-name").fill("Scope no-js edited tracker");
  await noJs
    .locator("form")
    .filter({ has: noJs.locator("#device-name") })
    .getByRole("button", { name: "Änderungen speichern" })
    .click();
  await noJs.waitForURL((url) =>
    (url.searchParams.get("route") ?? "").startsWith("de/geraete/dev_"),
  );
  await noJs
    .getByRole("heading", { name: "Scope no-js edited tracker" })
    .waitFor();
  await noJs
    .locator("section.danger-zone form")
    .getByRole("button", { name: "Gerät löschen" })
    .click();
  await noJs.waitForURL(
    (url) => url.searchParams.get("route") === "de/geraete",
  );
  assert.equal(await noJs.getByText("Scope no-js edited tracker").count(), 0);

  console.log(
    JSON.stringify({
      status: "ok",
      owner: {
        devices: true,
        map: true,
        telemetry: true,
        tracks: true,
        device_type_catalogue: true,
      },
      reader: {
        device_read: true,
        map: true,
        telemetry: true,
        tracks: true,
        writes_hidden: true,
      },
      device_manager: {
        device_write: true,
        foreign_device_denied: true,
        sharing_denied: true,
        owner_device_type_catalogue_denied: true,
      },
      account_manager: {
        future_device_create: true,
        future_device_delete: true,
        owner_device_type_catalogue: true,
      },
      operator_without_grant: { foreign_device_denied: true },
      no_js_forms: {
        login: true,
        device_read: true,
        device_create: true,
        device_edit: true,
        device_delete: true,
      },
    }),
  );
} finally {
  for (const context of contexts) await context.close();
  await browser.close();
  unlinkSync(seedFile);
}
