import { expect, test } from "@playwright/test";
import {
  installTranslations,
  installJquery,
  installLocalTime,
} from "./translations-fixture.mjs";
import { resolve } from "node:path";
import { execFileSync } from "node:child_process";
import { readFileSync, mkdirSync } from "node:fs";

const liveRefreshSource = resolve(
  process.cwd(),
  "source/assets/live-refresh.js",
);

for (const locale of ["de", "en"]) {
  test(`device warning link opens localized details from the PHP template (${locale})`, async ({
    page,
  }) => {
    const fixture = JSON.parse(
      execFileSync(
        "php",
        [
          "-r",
          `
require 'vendor/autoload.php';
$locale = $argv[1];
$view = new TrackingPlatform\\Shared\\View\\View(__DIR__ . '/source/templates', $locale);
$now = new DateTimeImmutable('2026-10-16T12:00:00Z');
$device = new TrackingPlatform\\Devices\\DeviceRecord(1, 'dev_warning', 1, null, 'Tracker', null, null, null, null, $now, $now);
$warnings = [
    ['level' => 'critical', 'key' => 'firmware_update_failed', 'label' => $locale === 'de' ? 'Firmwareupdate fehlgeschlagen' : 'Firmware update failed'],
    ['level' => 'warning', 'key' => 'hardware_report_pending', 'label' => $locale === 'de' ? 'Hardwarebericht ausstehend' : 'Hardware report pending'],
];
$overview = ['voltage' => null, 'voltage_display' => null, 'position' => null, 'warnings' => $warnings, 'warning_count' => 2, 'warning_rank' => 3];
$emptyOverview = array_replace($overview, ['warnings' => [], 'warning_count' => 0, 'warning_rank' => 0]);
$empty = new TrackingPlatform\\Devices\\DeviceRecord(2, 'dev_empty', 1, null, 'Second tracker', null, null, null, null, $now, $now);
$rows = [['device' => $device, 'status' => 'offline', 'manage' => false, 'overview' => $overview], ['device' => $empty, 'status' => 'offline', 'manage' => false, 'overview' => $emptyOverview]];
$detailData = ['device' => $device, 'status' => 'offline', 'overview' => $overview, 'readings' => [], 'refresh_action' => 'refresh-detail', 'can_manage' => false, 'snapshot' => ['hardware' => null, 'firmware' => null, 'assignments' => []]];
echo json_encode([
    'list' => $view->page('Devices', 'devices/list', ['devices' => $rows, 'csrf' => 'synthetic', 'new_action' => '#', 'refresh_action' => 'refresh']),
    'detail' => $view->page('Tracker', 'devices/detail', $detailData),
    'detail_refresh' => ['success' => true, 'position' => null, 'status' => 'offline', 'last_contact_at' => null, 'pending' => null, 'status_html' => $view->render('devices/status', $detailData), 'content_html' => $view->render('devices/readings', $detailData)],
    'refresh' => ['success' => true, 'devices' => array_map(fn($row) => ['id' => $row['device']->publicId, 'name' => $row['device']->name, 'status' => $row['status'], 'owner_email' => null, 'device_type_name' => null, 'last_contact_at' => null, 'overview' => $row['overview']], $rows)],
    'warnings' => array_column($warnings, 'label'),
], JSON_THROW_ON_ERROR);
`,
          locale,
        ],
        { encoding: "utf8" },
      ),
    );
    await page.route("http://127.0.0.1/warning-audit/**", async (route) => {
      const url = new URL(route.request().url());
      const asset = url.pathname.replace("/warning-audit/", "");
      if (
        [
          "assets/app.css",
          "assets/devices.js",
          "assets/device-detail.js",
          "assets/tracking-map.js",
          "assets/vendor/leaflet/leaflet.js",
          "assets/vendor/leaflet/leaflet.css",
          "assets/vendor/jquery/jquery.min.js",
          "assets/local-time.js",
          "assets/live-refresh.js",
          "assets/form-feedback.js",
          "assets/translations.js",
        ].includes(asset)
      ) {
        await route.fulfill({
          contentType: asset.endsWith(".css") ? "text/css" : "text/javascript",
          body: readFileSync(resolve("source", asset)),
        });
      } else if (asset === "refresh-detail") {
        await route.fulfill({
          contentType: "application/json",
          body: JSON.stringify(fixture.detail_refresh),
        });
      } else if (asset === "refresh") {
        await route.fulfill({
          contentType: "application/json",
          body: JSON.stringify(fixture.refresh),
        });
      } else {
        await route.fulfill({
          contentType: "text/html; charset=utf-8",
          body: url.searchParams.has("route") ? fixture.detail : fixture.list,
        });
      }
    });
    await page.setViewportSize({
      width: locale === "de" ? 390 : 1440,
      height: 900,
    });
    await page.goto("http://127.0.0.1/warning-audit/");
    await expect(page.locator("[data-device-overview]")).toHaveAttribute(
      "data-live-inflight",
      "false",
    );
    const link = page.getByRole("link", {
      name: locale === "de" ? "Warnungen anzeigen" : "View warnings",
      exact: true,
    });
    await expect(link).toHaveCount(1);
    await expect(link).toHaveText("⚠");
    await expect(
      page.locator('[data-device-id="dev_empty"] [data-device-warning]'),
    ).toBeHidden();
    for (const message of fixture.warnings)
      await expect(page.locator("[data-device-cards]")).not.toContainText(
        message,
      );
    await link.focus();
    await expect(link).toBeFocused();
    const screenshots = resolve("tests/_artifacts/backend-audit/ui-current");
    mkdirSync(screenshots, { recursive: true });
    await page.screenshot({
      path: resolve(screenshots, `warning-card-${locale}.png`),
      fullPage: true,
    });
    await link.press("Enter");
    await expect(page).toHaveURL(/#device-warnings$/);
    await expect(page.locator("[data-device-live]")).toHaveAttribute(
      "data-live-inflight",
      "false",
    );
    await expect(page.locator("#device-warnings li")).toHaveText(
      fixture.warnings.map((message) => "⚠ " + message),
    );
    await page.screenshot({
      path: resolve(screenshots, `warning-detail-${locale}.png`),
      fullPage: true,
    });
  });
}

test("live refresh reports a visible timeout without overlapping requests", async ({
  page,
}) => {
  test.setTimeout(30000);
  await page.goto("http://127.0.0.1/", { waitUntil: "commit" }).catch(() => {});
  await page.setContent(
    '<section data-live-root data-refresh-endpoint="/index.php?route=live-test"><p data-live-error hidden>refresh error</p><p data-rendered>0</p></section>',
  );
  let requestCount = 0;
  let inFlight = 0;
  let maxInFlight = 0;
  await page.route("**/index.php?route=live-test", async (route) => {
    requestCount += 1;
    inFlight += 1;
    maxInFlight = Math.max(maxInFlight, inFlight);
    if (requestCount === 1) {
      await route.fulfill({
        status: 200,
        contentType: "application/json",
        body: JSON.stringify({ success: true, value: 1 }),
      });
      inFlight -= 1;
      return;
    }
    await new Promise((resolveDelay) => setTimeout(resolveDelay, 11000));
    try {
      await route.fulfill({
        status: 200,
        contentType: "application/json",
        body: JSON.stringify({ success: true, value: 2 }),
      });
    } catch {
      // The browser timeout intentionally aborts this response.
    }
    inFlight -= 1;
  });
  await installJquery(page);
  await installLocalTime(page);
  await page.addScriptTag({ path: liveRefreshSource });
  await page.evaluate(() => {
    globalThis.TrackingLiveRefresh.start(
      globalThis.document.querySelector("[data-live-root]"),
      async (data, root) => {
        await new Promise((resolveRender) => setTimeout(resolveRender, 100));
        root.querySelector("[data-rendered]").textContent = String(data.value);
      },
    );
  });
  await expect(page.locator("[data-rendered]")).toHaveText("1");
  await expect(page.locator("[data-live-root] [data-live-error]")).toBeVisible({
    timeout: 22000,
  });
  expect(maxInFlight).toBe(1);
});

test("live refresh pauses while hidden and starts immediately when visible", async ({
  page,
}) => {
  await page.goto("http://127.0.0.1/", { waitUntil: "commit" }).catch(() => {});
  await page.setContent(
    '<section data-live-root data-refresh-endpoint="/index.php?route=live-visibility"><p data-live-error hidden>refresh error</p><p data-rendered>0</p></section>',
  );
  let requestCount = 0;
  await page.route("**/index.php?route=live-visibility", async (route) => {
    requestCount += 1;
    await route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({ success: true, value: requestCount }),
    });
  });
  await installJquery(page);
  await installLocalTime(page);
  await page.addScriptTag({ path: liveRefreshSource });
  await page.evaluate(() => {
    globalThis.TrackingLiveRefresh.start(
      globalThis.document.querySelector("[data-live-root]"),
      (data, root) => {
        root.querySelector("[data-rendered]").textContent = String(data.value);
      },
    );
  });
  await expect(page.locator("[data-rendered]")).toHaveText("1");
  await page.evaluate(() => {
    Object.defineProperty(globalThis.document, "visibilityState", {
      configurable: true,
      value: "hidden",
    });
    globalThis.document.dispatchEvent(new globalThis.Event("visibilitychange"));
  });
  await page.waitForTimeout(500);
  expect(requestCount).toBe(1);
  await page.evaluate(() => {
    Object.defineProperty(globalThis.document, "visibilityState", {
      configurable: true,
      value: "visible",
    });
    globalThis.document.dispatchEvent(new globalThis.Event("visibilitychange"));
  });
  await expect(page.locator("[data-rendered]")).toHaveText("2", {
    timeout: 2000,
  });
  expect(requestCount).toBe(2);
});

test("hiding aborts the active XHR without an error and replacement stops later refreshes", async ({
  page,
}) => {
  await page.clock.install();
  await page.route("http://tracking.test/", (route) =>
    route.fulfill({
      contentType: "text/html",
      body: '<section data-live-root data-refresh-endpoint="/poll"><p data-live-error hidden>Error</p><p data-rendered>0</p></section>',
    }),
  );
  await page.goto("http://tracking.test/");
  let requests = 0;
  let releaseFirst;
  await page.route("http://tracking.test/poll", async (route) => {
    const number = ++requests;
    if (number === 1)
      await new Promise((resolve) => {
        releaseFirst = resolve;
      });
    try {
      await route.fulfill({
        contentType: "application/json",
        body: JSON.stringify({ success: true, value: number }),
      });
    } catch {
      /* First XHR was deliberately aborted. */
    }
  });
  await installJquery(page);
  await installLocalTime(page);
  await page.addScriptTag({ path: liveRefreshSource });
  await page.evaluate(() => {
    const root = globalThis.document.querySelector("[data-live-root]");
    globalThis.TrackingLiveRefresh.start(root, (data) => {
      root.querySelector("[data-rendered]").textContent = data.value;
    });
  });
  await expect.poll(() => requests).toBe(1);
  await page.evaluate(() => {
    Object.defineProperty(globalThis.document, "visibilityState", {
      configurable: true,
      value: "hidden",
    });
    globalThis.document.dispatchEvent(new globalThis.Event("visibilitychange"));
  });
  await expect(page.locator("[data-live-root]")).toHaveAttribute(
    "data-live-inflight",
    "false",
  );
  await expect(page.locator("[data-live-error]")).toBeHidden();
  releaseFirst();
  await page.evaluate(() => {
    Object.defineProperty(globalThis.document, "visibilityState", {
      configurable: true,
      value: "visible",
    });
    globalThis.document.dispatchEvent(new globalThis.Event("visibilitychange"));
  });
  await expect(page.locator("[data-rendered]")).toHaveText("2");
  await page.evaluate(() =>
    globalThis.dispatchEvent(new globalThis.Event("tracking:document-replace")),
  );
  await page.clock.runFor(30000);
  expect(requests).toBe(2);
});

test("device refresh reconciles additions/removals without disturbing unchanged focus", async ({
  page,
}) => {
  await page.goto("http://127.0.0.1/", { waitUntil: "commit" }).catch(() => {});
  await page.setContent(
    '<section data-device-overview data-device-detail-prefix="de/geraete/" data-details-label="Details" data-no-contact="No contact" data-no-position="No position" data-warnings-label="Warnings" data-voltage-label="Voltage: " data-position-label="Position: "><section data-device-cards><article class="panel device-card" data-device-id="dev_a"><p data-device-status>online</p><h2 data-device-name>Alpha</h2><p data-device-last-contact data-no-contact="No contact">now</p><p data-device-position>No position</p><a data-device-details href="#a">Details</a><a data-device-warning hidden aria-label="Warnings"><span aria-hidden="true">⚠</span></a></article><article class="panel device-card" data-device-id="dev_b"><p data-device-status>online</p><h2 data-device-name>Bravo</h2><p data-device-last-contact data-no-contact="No contact">now</p><p data-device-position>No position</p><a data-device-details href="#b">Details</a><a data-device-warning hidden aria-label="Warnings"><span aria-hidden="true">⚠</span></a></article></section><section data-device-empty hidden>No devices</section></section>',
  );
  await page.locator('[data-device-id="dev_a"]').evaluate((card) => {
    const obsoleteMapLink = globalThis.document.createElement("a");
    obsoleteMapLink.dataset.deviceMap = "true";
    obsoleteMapLink.textContent = "Map";
    card.append(obsoleteMapLink);
  });
  await page.evaluate(() => {
    globalThis.document.querySelector(
      "[data-device-overview]",
    ).dataset.statusInaktiv = "Inactive";
    globalThis.TrackingLiveRefresh = {
      start: (root, render) => {
        globalThis.renderDeviceRefresh = (data) => render(data, root);
      },
    };
  });
  await installTranslations(page);
  await installLocalTime(page);
  await page.addScriptTag({
    path: resolve(process.cwd(), "source/assets/devices.js"),
  });
  const device = (id, name) => ({
    id,
    name,
    status: "inaktiv",
    owner_email: "owner@example.test",
    device_type_name: null,
    last_contact_at: "2026-10-15T12:00:00.000Z",
    overview: {
      voltage: null,
      voltage_display: null,
      position: null,
      warnings: [],
    },
  });
  await page.evaluate((data) => globalThis.renderDeviceRefresh(data), {
    devices: [device("dev_a", "Alpha"), device("dev_b", "Bravo")],
  });
  await expect(page.locator("[data-device-map]")).toHaveCount(0);
  await expect(
    page.locator('[data-device-id="dev_b"] [data-device-owner]'),
  ).toHaveText("Owner: owner@example.test");
  await expect(
    page.locator('[data-device-id="dev_b"] [data-device-status]'),
  ).toHaveText("Inactive");
  await page.locator('[data-device-id="dev_b"] [data-device-details]').focus();
  await page.evaluate((data) => globalThis.renderDeviceRefresh(data), {
    devices: [device("dev_a", "Alpha"), device("dev_b", "Bravo")],
  });
  await expect(
    page.locator('[data-device-id="dev_b"] [data-device-details]'),
  ).toBeFocused();
  await page.evaluate((data) => globalThis.renderDeviceRefresh(data), {
    devices: [device("dev_b", "Bravo"), device("dev_c", "Charlie")],
  });
  await expect(page.locator('[data-device-id="dev_a"]')).toHaveCount(0);
  await expect(page.locator('[data-device-id="dev_c"]')).toHaveCount(1);
  await expect(
    page.locator('[data-device-id="dev_b"] [data-device-details]'),
  ).toBeFocused();
  await expect(page.locator("[data-device-id]").first()).toHaveAttribute(
    "data-device-id",
    "dev_b",
  );
  await page.locator('[data-device-id="dev_c"] [data-device-details]').focus();
  await page.evaluate((data) => globalThis.renderDeviceRefresh(data), {
    devices: [device("dev_c", "Charlie"), device("dev_b", "Bravo")],
  });
  await expect(
    page.locator('[data-device-id="dev_c"] [data-device-details]'),
  ).toBeFocused();
  await expect(page.locator("[data-device-id]").first()).toHaveAttribute(
    "data-device-id",
    "dev_c",
  );
  await expect(
    page.locator('[data-device-id="dev_c"] [data-device-map]'),
  ).toHaveCount(0);
  await expect(
    page.locator('[data-device-id="dev_c"] [data-device-details]'),
  ).toHaveText("Details");
  await expect(page.locator('[data-device-id="dev_c"] a.button')).toHaveCount(
    1,
  );
  const warningLink = page.locator(
    '[data-device-id="dev_c"] [data-device-warning]',
  );
  for (const count of [2, 1, 0]) {
    await page.evaluate((data) => globalThis.renderDeviceRefresh(data), {
      devices: [
        device("dev_b", "Bravo"),
        {
          ...device("dev_c", "Charlie"),
          overview: {
            voltage: null,
            voltage_display: null,
            position: null,
            warnings: Array.from({ length: count }, (_, index) => ({
              level: "warning",
              label: "Detailed warning " + index,
            })),
          },
        },
      ],
    });
    if (count === 0) await expect(warningLink).toBeHidden();
    else {
      await expect(warningLink).toBeVisible();
      await expect(warningLink).toHaveAccessibleName("Warnings");
      await expect(warningLink).toHaveAttribute(
        "href",
        "index.php?route=de%2Fgeraete%2Fdev_c#device-warnings",
      );
      await expect(warningLink.locator("span")).toHaveCount(1);
      await warningLink.focus();
      await expect(warningLink).toBeFocused();
    }
    await expect(page.locator('[data-device-id="dev_c"]')).not.toContainText(
      "Detailed warning",
    );
  }
  for (const typeName of ["First type", "0", null]) {
    await page.evaluate((data) => globalThis.renderDeviceRefresh(data), {
      devices: [
        device("dev_b", "Bravo"),
        { ...device("dev_c", "Charlie"), device_type_name: typeName },
      ],
    });
    const label = page.locator('[data-device-id="dev_c"] [data-device-type]');
    if (typeName === null) await expect(label).toBeHidden();
    else await expect(label).toHaveText("Device type: " + typeName);
  }
  await page.evaluate((data) => globalThis.renderDeviceRefresh(data), {
    devices: [
      {
        ...device("dev_c", "Charlie"),
        overview: {
          voltage: 3.7,
          voltage_display: "Audit: 3,7",
          position: null,
          warnings: [],
        },
      },
    ],
  });
  await expect(page.locator("[data-device-voltage]")).toHaveText("Audit: 3,7");
  const expectedLocalContact = await page.evaluate(() =>
    globalThis.TrackingTime.format("2026-10-15T12:00:00.000Z"),
  );
  await expect(page.locator("[data-device-last-contact]")).toHaveText(
    expectedLocalContact,
  );
  const originalCards = await page.locator("[data-device-cards]").innerHTML();
  for (const invalid of [
    {},
    { devices: {} },
    {
      devices: [
        {
          ...device("dev_c", "Changed name"),
          overview: {
            voltage: 3.7,
            voltage_display: null,
            position: null,
            warnings: [],
          },
        },
      ],
    },
    { devices: [device("dev_b", "Changed name"), null] },
    {
      devices: [
        device("dev_b", "Changed name"),
        {
          ...device("dev_c", "Charlie"),
          overview: {
            voltage: null,
            voltage_display: null,
            position: null,
            warnings: {},
          },
        },
      ],
    },
    {
      devices: [device("dev_b", "Changed name"), device("dev_b", "Duplicate")],
    },
  ]) {
    const rejected = await page.evaluate((data) => {
      try {
        globalThis.renderDeviceRefresh(data);
        return false;
      } catch {
        return true;
      }
    }, invalid);
    expect(rejected).toBe(true);
    expect(await page.locator("[data-device-cards]").innerHTML()).toBe(
      originalCards,
    );
  }
  await page.evaluate(() => globalThis.renderDeviceRefresh({ devices: [] }));
  await expect(page.locator("[data-device-id]")).toHaveCount(0);
  await expect(page.locator("[data-device-empty]")).toBeVisible();
});
