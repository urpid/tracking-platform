import assert from "node:assert/strict";
import { readFileSync, unlinkSync } from "node:fs";
import { chromium } from "@playwright/test";

const baseURL = process.argv[2];
const seedFile = process.argv[3];
if (!baseURL || !seedFile) {
  throw new Error(
    "Usage: node tests/integration/http/http-activities-browser-smoke.mjs BASE_URL SEED_FILE",
  );
}

const seed = JSON.parse(readFileSync(seedFile, "utf8"));
const browser = await chromium.launch();
try {
  const owner = await browser.newContext();
  await owner.addCookies([
    {
      name: "tracking_http_test_session",
      value: seed.owner_session,
      url: baseURL,
    },
  ]);
  const ownerPage = await owner.newPage();
  const listResponse = await ownerPage.goto(
    `${baseURL}?route=${encodeURIComponent(`de/geraete/${seed.device_public}/aktivitaeten`)}`,
  );
  assert.equal(listResponse?.status(), 200);
  await assert.doesNotReject(() =>
    ownerPage
      .getByRole("heading", { name: "Apache activity tracker" })
      .waitFor(),
  );
  await assert.doesNotReject(() =>
    ownerPage.getByText("training").first().waitFor(),
  );
  const detailLink = ownerPage.locator(`a[href*="${seed.activity_public}"]`);
  await detailLink.click();
  await assert.doesNotReject(() =>
    ownerPage.getByRole("heading", { name: "Positionen" }).waitFor(),
  );
  await assert.doesNotReject(() => ownerPage.getByText("47.8561").waitFor());

  const reader = await browser.newContext();
  await reader.addCookies([
    {
      name: "tracking_http_test_session",
      value: seed.reader_session,
      url: baseURL,
    },
  ]);
  const readerPage = await reader.newPage();
  const readerResponse = await readerPage.goto(
    `${baseURL}?route=${encodeURIComponent(`api/v1/web/devices/${seed.device_public}/activities/${seed.activity_public}`)}&limit=2&offset=0`,
  );
  assert.equal(readerResponse?.status(), 200);
  assert.match(await readerPage.locator("body").textContent(), /has_more/);

  const manager = await browser.newContext();
  await manager.addCookies([
    {
      name: "tracking_http_test_session",
      value: seed.manager_session,
      url: baseURL,
    },
  ]);
  const managerPage = await manager.newPage();
  const managerResponse = await managerPage.goto(
    `${baseURL}?route=${encodeURIComponent(`api/v1/web/devices/${seed.device_public}/activities`)}&limit=1`,
  );
  assert.equal(managerResponse?.status(), 200);

  const foreign = await browser.newContext();
  await foreign.addCookies([
    {
      name: "tracking_http_test_session",
      value: seed.foreign_session,
      url: baseURL,
    },
  ]);
  const foreignPage = await foreign.newPage();
  const foreignResponse = await foreignPage.goto(
    `${baseURL}?route=${encodeURIComponent(`api/v1/web/devices/${seed.device_public}/activities`)}`,
  );
  assert.equal(foreignResponse?.status(), 403);

  const operator = await browser.newContext();
  await operator.addCookies([
    {
      name: "tracking_http_test_session",
      value: seed.operator_session,
      url: baseURL,
    },
  ]);
  const operatorPage = await operator.newPage();
  const operatorResponse = await operatorPage.goto(
    `${baseURL}?route=${encodeURIComponent(`api/v1/web/devices/${seed.device_public}/activities`)}`,
  );
  assert.equal(operatorResponse?.status(), 403);

  const anonymous = await browser.newPage();
  const anonymousResponse = await anonymous.goto(
    `${baseURL}?route=${encodeURIComponent(`api/v1/web/devices/${seed.device_public}/activities`)}`,
  );
  assert.equal(anonymousResponse?.status(), 401);

  console.log(
    JSON.stringify({
      status: "ok",
      owner_list_status: listResponse?.status(),
      owner_detail_rendered: true,
      reader_detail_status: readerResponse?.status(),
      manager_list_status: managerResponse?.status(),
      foreign_status: foreignResponse?.status(),
      operator_status: operatorResponse?.status(),
      anonymous_status: anonymousResponse?.status(),
    }),
  );
} finally {
  await browser.close();
  unlinkSync(seedFile);
}
