import { expect, test } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { mkdirSync, unlinkSync, writeFileSync } from "node:fs";
import { createHash } from "node:crypto";
import { join, resolve } from "node:path";
import { URL } from "node:url";

test("isolated shared-host setup, lock, legal consent, login and device creation", async ({
  page,
}) => {
  test.setTimeout(180000);
  const suffix = String(Date.now()) + String(Math.floor(Math.random() * 1000));
  const prefix = "h" + suffix.slice(-10) + "_";
  const email = "operator-" + suffix + "@example.invalid";
  const password = "Setup-" + suffix + "-Password!";
  const database = JSON.parse(
    execFileSync(
      "php",
      ["tests/integration/browser/read-database-config.php"],
      {
        encoding: "utf8",
        stdio: ["ignore", "pipe", "ignore"],
      },
    ),
  );
  const baseURL = test.info().project.use.baseURL;
  const documentRoot =
    process.env.TRACKING_HTTP_DOCUMENT_ROOT || "/srv/docker/lamp/www";
  const serverDirectory =
    documentRoot.replace(/\/$/, "") + new URL(baseURL).pathname;
  execFileSync(
    "php",
    [
      "tests/integration/browser/prepare-setup-copy.php",
      serverDirectory.replace(/\/$/, ""),
    ],
    { stdio: "ignore" },
  );

  const installer = await page.goto("index.php?route=installer&lang=de");
  expect(installer?.status()).toBe(200);
  await page.selectOption("#environment", "development");
  await page.fill("#base_url", baseURL);
  await page.fill("#mail_from", "noreply@example.invalid");
  await page.fill(
    "#database_host",
    process.env.TRACKING_HTTP_DATABASE_HOST || "lamp-db",
  );
  await page.fill("#database_port", "3306");
  await page.fill("#database_name", database.database);
  await page.fill("#database_user", database.user);
  await page.fill("#database_password", database.password);
  await page.fill("#table_prefix", prefix);
  await page.fill("#operator_email", email);
  const unicodePassword = "😀".repeat(1024);
  await page.locator("#operator_password").focus();
  await page.keyboard.insertText(unicodePassword);
  expect(
    await page
      .locator("#operator_password")
      .evaluate((input) => Array.from(input.value).length),
  ).toBe(1024);
  await page.fill("#operator_password", password);
  await page.fill("#operator_password_repeat", password);
  await page.check('input[name="terms_accepted"]');
  await page.check('input[name="privacy_accepted"]');
  const setupResponse = page.waitForResponse(
    (response) =>
      response.request().method() === "POST" &&
      response.url().includes("route=installer"),
    { timeout: 60000 },
  );
  await page.getByRole("button", { name: "Plattform einrichten" }).click();
  expect((await setupResponse).status()).toBe(303);

  await expect(page).toHaveURL(/route=de(?:%2F|\/)anmelden/);
  await expect(page.getByRole("link", { name: "English" })).toBeVisible();
  await page.fill("#email", email);
  await page.fill("#password", password);
  await page.getByRole("button", { name: "Anmelden" }).click();
  await expect(page).toHaveURL(/route=de(?:%2F|\/)geraete/);
  await page.getByRole("link", { name: "Konto" }).click();
  await expect(page).toHaveURL(/route=de(?:%2F|\/)konto/);
  await expect(page.getByText("Aktuelle Rechtstexte bestätigen")).toHaveCount(
    0,
  );

  const localeForm = page
    .locator("form")
    .filter({ has: page.locator("#preferred_locale") });
  await localeForm.evaluate((form) => {
    const target = new globalThis.URL(
      form.getAttribute("action"),
      globalThis.location.href,
    );
    target.searchParams.set("notice", "locale_change");
    form.setAttribute("action", target.href);
  });
  const redirectedGet = page.waitForResponse(
    (response) =>
      response.request().resourceType() === "xhr" &&
      response.request().method() === "GET" &&
      response.url().includes("notice=locale_change"),
  );
  await localeForm.getByRole("button").click();
  expect((await redirectedGet).headers()["x-tracking-request-method"]).toBe(
    "GET",
  );
  await expect(page).toHaveURL(/notice=locale_change/);
  await expect(page.locator('script[src*="jquery.min.js"]')).toHaveCount(1);

  await page.getByRole("link", { name: "Systemupdate" }).click();
  await expect(
    page.getByRole("heading", { name: "Systemaktualisierung" }),
  ).toBeVisible();
  await expect(
    page.getByText("Die Datenbank ist auf dem aktuellen Stand."),
  ).toBeVisible();
  const devicesAfterUpdate = await page.goto("index.php?route=de/geraete");
  expect(devicesAfterUpdate?.status()).toBe(200);

  const locked = await page.goto("index.php?route=installer");
  expect(locked?.status()).toBe(403);
  await expect(
    page.getByText(/Einrichtung ist bereits abgeschlossen.*gesperrt/),
  ).toBeVisible();

  const devices = await page.goto("index.php?route=de/geraete");
  expect(devices?.status()).toBe(200);
  await expect(page.getByRole("heading", { name: "Geräte" })).toBeVisible();

  await expect(page.getByRole("link", { name: "Gerätetypen" })).toBeVisible();
  await expect(page.getByRole("link", { name: "Firmware" })).toBeVisible();
  await expect(page.getByRole("link", { name: "Benutzer" })).toBeVisible();

  await page.getByRole("link", { name: "Gerätetypen" }).click();
  await page.getByRole("link", { name: "Gerätetyp anlegen" }).click();
  await page.fill("#device-type-name", "Browser-Testtyp");
  await page.fill("#device-type-description", "isolierter Gerätetyp");
  await page.selectOption("#device-type-owner", email);
  await page.getByRole("button", { name: "Speichern" }).click();
  await expect(page.getByText("Browser-Testtyp")).toBeVisible();

  await page.goto("index.php?route=de/geraete");
  await page.getByRole("link", { name: "Gerät anlegen" }).click();
  await page.fill("#name", "Browser-Testgerät");
  await page.fill("#description", "isolierter Apache-Test");
  await expect(page.locator("#owner_email")).toHaveValue(email);
  await page.selectOption("#device_type_public_id", {
    label: "Browser-Testtyp",
  });
  await page.getByRole("button", { name: "Speichern" }).click();
  await expect(page).toHaveURL(/route=de(?:%2F|\/)geraete(?:%2F|\/)dev_/);
  await expect(page.getByText("Browser-Testgerät")).toBeVisible();
  await expect(
    page
      .locator(".device-meta > div")
      .filter({ has: page.locator("dt", { hasText: "Gerätetyp" }) })
      .locator("dd"),
  ).toHaveText("Browser-Testtyp");

  const deviceDetailUrl = new URL(page.url());
  const deviceRoute = deviceDetailUrl.searchParams.get("route");
  expect(deviceRoute).toMatch(/^de\/geraete\/dev_/);
  execFileSync(
    "php",
    [
      "tests/integration/browser/seed-hardware.php",
      serverDirectory.replace(/\/$/, ""),
      deviceRoute.split("/").at(-1) ?? "",
    ],
    { stdio: "ignore" },
  );
  await page.getByRole("link", { name: "Einstellungen", exact: true }).click();
  await expect(page.locator("#device_type_public_id")).toHaveValue(/^dty_/);
  await expect(
    page.getByRole("link", { name: "Freigaben verwalten" }),
  ).toHaveCount(0);
  await page.getByRole("link", { name: "Freigaben", exact: true }).click();
  await expect(
    page.getByRole("heading", { name: "Freigaben", exact: true }),
  ).toBeVisible();
  await page.getByRole("link", { name: "Freigabe hinzufügen" }).click();
  await page.fill("#share_name", "Browser-Link");
  await page.getByRole("button", { name: "Link erstellen" }).click();
  await expect(page.getByText("Freigabelink erstellt")).toBeVisible();
  const shareHref = await page.locator("#share-link").getAttribute("href");
  expect(shareHref).toBeTruthy();
  const sharingManagementUrl = "index.php?route=de%2Ffreigaben";
  await page.goto(sharingManagementUrl);
  await expect(page.getByText("Browser-Link")).toBeVisible();

  await page.getByRole("link", { name: "Firmware" }).click();
  await expect(
    page.getByRole("heading", { name: "Firmwarekatalog" }),
  ).toBeVisible();
  const firmwarePayload = Buffer.from("browser-h707-payload");
  const firmwareManifest = Buffer.from(
    JSON.stringify({
      format_version: 3,
      icu_size: 4,
      icu_sha256: createHash("sha256").update("icu!").digest("hex"),
      firmware_version: "1.2.3",
      board_target: "h707",
      board_revision: null,
      payload_size: firmwarePayload.length,
      payload_sha256: createHash("sha256")
        .update(firmwarePayload)
        .digest("hex"),
    }),
  );
  const firmwareHeader = Buffer.alloc(16);
  firmwareHeader.write("GTFW", 0, "ascii");
  firmwareHeader.writeUInt8(3, 4);
  firmwareHeader.writeUInt32LE(firmwareManifest.length, 8);
  firmwareHeader.writeUInt32LE(firmwarePayload.length, 12);
  const firmwareFile = `/tmp/tracking-browser-${suffix}.gtfw`;
  writeFileSync(
    firmwareFile,
    Buffer.concat([firmwareHeader, firmwareManifest, firmwarePayload]),
  );
  await page.setInputFiles("#package", firmwareFile);
  await page.fill("#build_reference", "0");
  await page.fill("#release_notes", "0");
  await page.getByRole("button", { name: "Als Entwurf speichern" }).click();
  unlinkSync(firmwareFile);
  await expect(page.getByText("1.2.3")).toBeVisible();
  const storedMetadata = JSON.parse(
    execFileSync(
      "php",
      [
        "-r",
        String.raw`
require 'vendor/autoload.php';
$root = realpath(getenv('TRACKING_SETUP_ARTIFACT_ROOT') ?: 'tests/_artifacts/http');
$server = realpath($argv[1]);
if ($root === false || $server === false || !str_starts_with($server . '/', $root . '/')) { exit(2); }
$config = (new TrackingPlatform\Shared\Config\RuntimeConfigLoader())->load($server . '/config/runtime.php', 'development');
$database = $config->database;
if (!str_ends_with($database->name, '_test')) { exit(3); }
$pdo = (new TrackingPlatform\Shared\Database\PdoConnectionFactory())->connect('mysql:host=127.0.0.1;port=3306;dbname=' . $database->name . ';charset=utf8mb4', $database->user, $database->password);
$query = $pdo->prepare('SELECT build_reference, release_notes FROM ' . $database->tablePrefix . 'firmware_releases WHERE version = ?');
$query->execute(['1.2.3']);
echo json_encode($query->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
`,
        serverDirectory.replace(/\/$/, ""),
      ],
      { encoding: "utf8", stdio: ["ignore", "pipe", "ignore"] },
    ),
  );
  expect(storedMetadata).toEqual({ build_reference: "0", release_notes: "0" });
  await page.getByRole("button", { name: "Veröffentlichen" }).click();
  await expect(
    page.getByRole("cell", { name: "Veröffentlicht" }),
  ).toBeVisible();
  await page.goto(`index.php?route=${deviceRoute}/einstellungen`);
  await page.getByRole("link", { name: "Firmwarestand und Updates" }).click();
  await expect(
    page.locator("#release_public_id option", { hasText: "1.2.3" }),
  ).toHaveCount(1);
  await page.selectOption("#release_public_id", { label: "1.2.3 · h707" });
  await page.getByRole("button", { name: "Updateauftrag erstellen" }).click();
  await expect(page).toHaveURL(/%2Ffirmware$/);
  await expect(
    page.getByRole("heading", { name: "Updateaufträge" }),
  ).toBeVisible();
  await expect(page.getByRole("cell", { name: "1.2.3" })).toBeVisible();

  await page.getByRole("link", { name: "Benutzer" }).click();
  await expect(
    page.getByRole("heading", { name: "Benutzerverwaltung" }),
  ).toBeVisible();
  await expect(page.getByText(email)).toBeVisible();

  const devicesForScreenshots = await page.goto("index.php?route=de/geraete");
  expect(devicesForScreenshots?.status()).toBe(200);
  const screenshotDirectory = resolve(
    process.cwd(),
    "tests/_artifacts/ui-review",
  );
  mkdirSync(screenshotDirectory, { recursive: true });
  await page.screenshot({
    path: join(screenshotDirectory, "devices-desktop.png"),
    fullPage: true,
  });
  await page.locator("[data-device-details]").first().focus();
  await page.screenshot({
    path: join(screenshotDirectory, "devices-keyboard-focus.png"),
    fullPage: true,
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.reload({ waitUntil: "domcontentloaded" });
  await page.screenshot({
    path: join(screenshotDirectory, "devices-mobile.png"),
    fullPage: true,
  });
  await page.setViewportSize({ width: 1280, height: 720 });
  await page.goto(`index.php?route=${deviceRoute}`);
  await page.screenshot({
    path: join(screenshotDirectory, "device-detail-desktop.png"),
    fullPage: true,
  });

  const trackingSeed = JSON.parse(
    execFileSync(
      "php",
      [
        "tests/integration/browser/seed-tracking.php",
        serverDirectory.replace(/\/$/, ""),
        deviceRoute.split("/").at(-1) ?? "",
      ],
      { encoding: "utf8", stdio: ["ignore", "pipe", "inherit"] },
    ),
  );
  expect(trackingSeed.track_public_id).toMatch(/^trp_browser_[a-f0-9]{14}$/);

  const detail = await page.goto(`index.php?route=${deviceRoute}`);
  expect(detail?.status()).toBe(200);
  await expect(page.locator("#tracking-map")).toBeVisible();
  await expect(
    page.locator(
      ".device-detail-nav a[href*='%2Fmap'], .device-detail-nav a[href*='%2Fkarte']",
    ),
  ).toHaveCount(0);
  await expect(page.locator("[data-map-position-info]")).not.toHaveText(
    /Noch keine gültige Position/,
    { timeout: 5000 },
  );
  await expect(page.locator("[data-follow-mode]")).toBeVisible();
  await page.check("[data-follow-mode]");
  await expect(page.locator("[data-follow-mode]")).toBeChecked();
  const removedMapRoute = new URL(
    `index.php?route=${deviceRoute}/karte`,
    page.url(),
  );
  expect((await page.request.get(removedMapRoute.toString())).status()).toBe(
    404,
  );
  await page.getByRole("button", { name: "Heute" }).click();
  await expect(page.locator("[data-history-empty]")).toHaveAttribute(
    "data-history-empty",
    "false",
  );
  const historyEndpoint = await page
    .locator("[data-history-endpoint]")
    .getAttribute("data-history-endpoint");
  expect(historyEndpoint).toBeTruthy();
  const historyPayload = await page.evaluate(
    async (url) => {
      const response = await globalThis.fetch(url, {
        headers: { Accept: "application/json" },
      });
      return { status: response.status, body: await response.json() };
    },
    new URL(historyEndpoint ?? "", page.url()).toString(),
  );
  expect(historyPayload.status).toBe(200);
  expect(historyPayload.body).toEqual(
    expect.objectContaining({
      success: true,
      positions: expect.any(Array),
      boundaries: expect.arrayContaining([
        expect.objectContaining({ role: "track_start" }),
        expect.objectContaining({ role: "track_end" }),
      ]),
      has_more: expect.any(Boolean),
      reduced: expect.any(Boolean),
      source_count: expect.any(Number),
    }),
  );
  const tracksEndpoint = await page
    .locator("[data-tracks-endpoint]")
    .getAttribute("data-tracks-endpoint");
  expect(tracksEndpoint).toBeTruthy();
  const tracksPayload = await page.evaluate(
    async (url) => {
      const response = await globalThis.fetch(url, {
        headers: { Accept: "application/json" },
      });
      return { status: response.status, body: await response.json() };
    },
    new URL(tracksEndpoint ?? "", page.url()).toString(),
  );
  expect(tracksPayload.status).toBe(200);
  expect(tracksPayload.body).toEqual(
    expect.objectContaining({
      success: true,
      tracks: expect.arrayContaining([
        expect.objectContaining({
          id: trackingSeed.track_public_id,
          start_at: expect.any(String),
          end_at: expect.any(String),
          status: "confirmed",
          revision: 1,
          manually_edited: false,
        }),
      ]),
      has_more: expect.any(Boolean),
      recompute: null,
    }),
  );
  const trackDetailUrl = new URL(
    `${tracksEndpoint ?? ""}/${trackingSeed.track_public_id}`,
    page.url(),
  );
  const trackDetailPayload = await page.evaluate(async (url) => {
    const response = await globalThis.fetch(url, {
      headers: { Accept: "application/json" },
    });
    return { status: response.status, body: await response.json() };
  }, trackDetailUrl.toString());
  expect(trackDetailPayload.status).toBe(200);
  expect(trackDetailPayload.body).toEqual(
    expect.objectContaining({
      success: true,
      track: expect.objectContaining({ id: trackingSeed.track_public_id }),
      positions: expect.any(Array),
      has_more: expect.any(Boolean),
      recompute: null,
    }),
  );
  const aliasUrl = new URL(historyEndpoint ?? "", page.url());
  aliasUrl.searchParams.set("today", "1");
  aliasUrl.searchParams.set("timezone", "Asia/Calcutta");
  aliasUrl.searchParams.set("target", "128");
  const aliasResponse = await page.evaluate(async (url) => {
    const response = await globalThis.fetch(url, {
      headers: { Accept: "application/json" },
    });
    return { status: response.status, body: await response.text() };
  }, aliasUrl.toString());
  expect(aliasResponse.status).toBe(200);
  expect(JSON.parse(aliasResponse.body).timezone_valid).toBe(true);

  const invalidDateUrl = new URL(historyEndpoint ?? "", page.url());
  invalidDateUrl.searchParams.set("from", "2026-02-31T00:00:00.000Z");
  invalidDateUrl.searchParams.set("to", "2026-03-01T00:00:00.000Z");
  invalidDateUrl.searchParams.set("target", "128");
  const invalidDateResponse = await page.evaluate(async (url) => {
    const response = await globalThis.fetch(url, {
      headers: { Accept: "application/json" },
    });
    return response.status;
  }, invalidDateUrl.toString());
  expect(invalidDateResponse).toBe(422);

  const hugeOffsetUrl = new URL(historyEndpoint ?? "", page.url());
  hugeOffsetUrl.searchParams.set("offset", "9223372036854775808");
  hugeOffsetUrl.searchParams.set("target", "128");
  const hugeOffsetResponse = await page.evaluate(async (url) => {
    const response = await globalThis.fetch(url, {
      headers: { Accept: "application/json" },
    });
    return response.status;
  }, hugeOffsetUrl.toString());
  expect(hugeOffsetResponse).toBe(422);

  await page.getByRole("button", { name: "Letzter Track" }).click();
  await expect(page.locator('input[name="from"]')).not.toHaveValue("");
  await expect(page.locator('input[name="to"]')).not.toHaveValue("");
  await expect(page.locator("[data-history-empty]")).toHaveAttribute(
    "data-history-empty",
    "false",
  );

  const tracks = await page.goto(`index.php?route=${deviceRoute}/tracks`);
  expect(tracks?.status()).toBe(200);
  await expect(
    page.locator(`[data-track-id="${trackingSeed.track_public_id}"]`),
  ).toBeVisible();
  await page.evaluate(() => {
    const createMap = globalThis.L.map;
    globalThis.L.map = function (...args) {
      const map = createMap(...args);
      globalThis.__setupTrackMap = map;
      return map;
    };
  });
  await page
    .locator(`[data-track-id="${trackingSeed.track_public_id}"]`)
    .click();
  await expect(page.locator("[data-track-map-panel]")).toBeVisible();
  await expect(page.locator("[data-track-map-info]")).toContainText("3");
  const middlePosition = trackDetailPayload.body.positions[1];
  expect(middlePosition.id).toEqual(expect.any(Number));
  const middleMarker = await page.evaluate((point) => {
    const position = globalThis.__setupTrackMap.latLngToContainerPoint([
      point.latitude,
      point.longitude,
    ]);
    return { x: position.x, y: position.y };
  }, middlePosition);
  await page.locator("#track-browser-map").click({ position: middleMarker });
  const splitPointChoice = page.locator("select[data-track-point-choice]");
  await expect(splitPointChoice).toBeVisible();
  await expect(splitPointChoice.locator("option")).toHaveCount(1);
  await splitPointChoice.selectOption(String(middlePosition.id));

  const editUrl = new URL("index.php", page.url());
  const apiBase = await page
    .locator("[data-track-browser]")
    .getAttribute("data-track-api-base");
  const csrf = await page
    .locator("[data-track-browser]")
    .getAttribute("data-csrf");
  expect(apiBase).toBeTruthy();
  expect(csrf).toBeTruthy();
  const splitRoute = `${apiBase}/${trackingSeed.track_public_id}/edit`;
  editUrl.searchParams.set("route", splitRoute);
  const splitResponse = page.waitForResponse(
    (response) =>
      response.request().method() === "POST" &&
      new URL(response.url()).searchParams.get("route") === splitRoute,
  );
  page.once("dialog", (dialog) => dialog.accept());
  await page.locator("[data-track-split]").click();
  const splitResult = await splitResponse;
  expect(splitResult.status()).toBe(200);
  const splitPayload = await splitResult.json();
  expect(splitPayload).toEqual(
    expect.objectContaining({
      success: true,
      created_track_ids: expect.arrayContaining([
        expect.any(String),
        expect.any(String),
      ]),
    }),
  );
  await expect(page.locator("[data-track-map-panel]")).toBeHidden();
  for (const trackId of splitPayload.created_track_ids) {
    await expect(page.locator(`[data-track-id="${trackId}"]`)).toBeVisible();
  }

  for (const body of [
    { action: "split", position_id: middlePosition.id },
    { action: "split", expected_revision: 0, position_id: middlePosition.id },
  ]) {
    const status = await page.evaluate(
      async ({ url, token, payload }) => {
        const response = await globalThis.fetch(url, {
          method: "POST",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-CSRF-Token": token,
          },
          body: JSON.stringify(payload),
        });
        return response.status;
      },
      { url: editUrl.toString(), token: csrf, payload: body },
    );
    expect(status).toBe(422);
  }

  const telemetry = await page.goto(
    `index.php?route=${deviceRoute}/telemetrie`,
  );
  expect(telemetry?.status()).toBe(200);
  const settingsForm = page.locator("form.telemetry-setting").first();
  await expect(page.locator("form.telemetry-setting")).toHaveCount(1);
  await expect(
    settingsForm.getByRole("button", { name: "Speichern" }),
  ).toHaveCount(1);
  await expect(settingsForm).toBeVisible();
  await settingsForm.getByRole("button", { name: "Speichern" }).click();
  await expect(page).toHaveURL(
    /route=de(?:%2F|\/)geraete(?:%2F|\/)dev_[^&]+(?:%2F|\/)telemetrie(?:$|&)/,
  );
  await expect(page.locator("#telemetry-settings")).toBeVisible();

  let deviceInFlight = 0;
  let deviceMaxInFlight = 0;
  await page.route("**/index.php**", async (route) => {
    const requestUrl = new URL(route.request().url());
    if (requestUrl.searchParams.get("route") !== "api/v1/web/devices") {
      await route.continue();
      return;
    }
    deviceInFlight += 1;
    deviceMaxInFlight = Math.max(deviceMaxInFlight, deviceInFlight);
    await new Promise((resolveDelay) => setTimeout(resolveDelay, 9000));
    await route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({ success: true, devices: [] }),
    });
    deviceInFlight -= 1;
  });
  await page.goto("index.php?route=de/geraete");
  await page.waitForTimeout(20500);
  expect(deviceMaxInFlight).toBe(1);
  while (deviceInFlight !== 0) await page.waitForTimeout(100);
  await page.unroute("**/index.php**");

  let shareInFlight = 0;
  let shareMaxInFlight = 0;
  await page.route("**/index.php**", async (route) => {
    const requestUrl = new URL(route.request().url());
    if (
      requestUrl.searchParams.get("route") !== "api/v1/public/share-position"
    ) {
      await route.continue();
      return;
    }
    shareInFlight += 1;
    shareMaxInFlight = Math.max(shareMaxInFlight, shareInFlight);
    await new Promise((resolveDelay) => setTimeout(resolveDelay, 9000));
    await route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({
        success: true,
        position: {
          latitude: 47.8561,
          longitude: 12.3468,
          measured_at: "2026-10-15T12:00:00.000Z",
        },
      }),
    });
    shareInFlight -= 1;
  });
  await page.goto(shareHref);
  await page.waitForTimeout(20500);
  expect(shareMaxInFlight).toBe(1);
  await expect(page.locator("[data-share-latitude]")).toHaveText("47.8561");
  while (shareInFlight !== 0) await page.waitForTimeout(100);
  await page.unroute("**/index.php**");
  await page.goto(sharingManagementUrl);
  await page.getByRole("button", { name: "Widerrufen" }).click();
  await expect(page.getByText("Keine aktiven Freigaben.")).toBeVisible();
  await expect(page.getByText("Browser-Link")).toHaveCount(0);
});
