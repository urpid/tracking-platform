import { test, expect } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

test("device details render pending work and refresh through one serial request", async ({
  page,
  browser,
}) => {
  const fixture = JSON.parse(
    execFileSync(
      "php",
      [
        "-r",
        String.raw`
require 'vendor/autoload.php';
$view = new TrackingPlatform\Shared\View\View(__DIR__ . '/source/templates', 'en');
$now = new DateTimeImmutable('2026-10-16T12:00:00Z');
$device = new TrackingPlatform\Devices\DeviceRecord(1, 'dev_detail', 1, null, 'Live tracker', null, $now, null, null, $now, $now);
$overview = ['voltage' => null, 'position' => ['latitude' => 47.5, 'longitude' => 12.5, 'measured_at' => '2026-10-16T12:00:00.000Z'], 'warnings' => [], 'warning_count' => 0, 'warning_rank' => 0];
$data = ['device' => $device, 'status' => 'online', 'overview' => $overview, 'readings' => [], 'can_manage' => false, 'snapshot' => ['hardware' => null, 'firmware' => null, 'assignments' => []], 'refresh_action' => 'index.php?route=api/v1/web/devices/dev_detail/detail', 'pending' => (object) ['state' => 'pending']];
echo json_encode(['page' => $view->page('Live tracker', 'devices/detail', $data), 'payload' => ['success' => true, 'status' => 'online', 'last_contact_at' => '2026-10-16T12:00:00.000Z', 'pending' => null, 'position' => $overview['position'], 'status_html' => $view->render('devices/status', $data), 'content_html' => $view->render('devices/readings', $data) . '<a href="track-one">Track one</a>']], JSON_THROW_ON_ERROR);
`,
      ],
      { encoding: "utf8" },
    ),
  );
  const staticContext = await browser.newContext({ javaScriptEnabled: false });
  try {
    const staticPage = await staticContext.newPage();
    await staticPage.setContent(fixture.page);
    await expect(staticPage.locator("[data-map-pending]")).toBeVisible();
    await expect(staticPage.locator("[data-map-pending]")).toHaveText(
      "Track processing: Pending",
    );
  } finally {
    await staticContext.close();
  }
  let payload = fixture.payload;
  const calls = [];
  await page.clock.install({ time: new Date("2026-10-16T12:00:00Z") });
  await page.route("https://tile.openstreetmap.org/**", (route) =>
    route.abort(),
  );
  await page.route("http://127.0.0.1/detail-audit/**", async (route) => {
    const url = new URL(route.request().url());
    const asset = url.pathname.replace("/detail-audit/", "");
    if (asset.startsWith("assets/")) {
      await route.fulfill({
        contentType: asset.endsWith(".css")
          ? "text/css"
          : asset.endsWith(".png")
            ? "image/png"
            : "text/javascript",
        body: readFileSync(resolve("source", asset)),
      });
    } else if ((url.searchParams.get("route") || "").startsWith("api/")) {
      calls.push(url.searchParams.get("route"));
      await route.fulfill({
        contentType: "application/json",
        body: JSON.stringify(payload),
      });
    } else {
      await route.fulfill({
        contentType: "text/html; charset=utf-8",
        body: fixture.page,
      });
    }
  });
  await page.goto("http://127.0.0.1/detail-audit/");
  const root = page.locator("[data-device-live]");
  const detailSpacing = await root.evaluate((detail) => {
    const nav = detail.querySelector(".device-detail-nav");
    const map = detail.querySelector(".map-panel");
    return {
      navigationToMap:
        map.getBoundingClientRect().top - nav.getBoundingClientRect().bottom,
      contentRemoved: detail.querySelector("[data-device-content]") === null,
      mapIsLast:
        Array.from(detail.children)
          .filter((child) => child.getBoundingClientRect().height > 0)
          .at(-1) === map,
    };
  });
  expect(detailSpacing.navigationToMap).toBe(8);
  expect(detailSpacing.contentRemoved).toBe(true);
  expect(detailSpacing.mapIsLast).toBe(true);
  await expect(root).toHaveAttribute("data-live-inflight", "false");
  await expect(page.locator(".leaflet-marker-icon")).toHaveCount(1);
  await expect(page.locator("[data-map-pending]")).toBeHidden();
  await expect(
    page.getByText("Track processing: Pending", { exact: true }),
  ).toHaveCount(0);
  expect(calls).toEqual(["api/v1/web/devices/dev_detail/detail"]);
  await expect(
    page.getByRole("link", { name: "Update assignments", exact: true }),
  ).toHaveCount(0);
  const telemetryLink = page.getByRole("link", {
    name: "Telemetry",
    exact: true,
  });
  await expect(telemetryLink).toHaveAttribute(
    "href",
    /en%2Fdevices%2Fdev_detail%2Ftelemetry$/,
  );
  await telemetryLink.focus();
  const content = payload.content_html;
  payload = {
    ...fixture.payload,
    status_html:
      fixture.payload.status_html +
      '<p id="new-status">Status refreshed</p><script>window.fragmentScriptExecuted = true;</script>',
    content_html: content + '<p id="new-reading">New values</p>',
  };
  await page.clock.runFor(10000);
  await expect(page.locator("#new-status")).toHaveText("Status refreshed");
  expect(
    await page.evaluate(() => globalThis.fragmentScriptExecuted),
  ).toBeUndefined();
  await expect(page.locator("#new-reading")).toHaveCount(0);
  await expect(telemetryLink).toBeFocused();
  await expect(root).toHaveAttribute("data-live-inflight", "false");
  expect(calls).toHaveLength(2);
  const valid = payload;
  payload = {
    ...valid,
    status_html: "Invalid replacement",
    content_html: "Invalid replacement",
    position: { ...valid.position, latitude: 999 },
  };
  await page.clock.runFor(10000);
  await expect(root.locator("[data-live-error]")).toBeVisible();
  await expect(page.locator("#new-status")).toHaveText("Status refreshed");
  await expect(page.locator("[data-device-content]")).toHaveCount(0);
  await expect(root).not.toContainText("Invalid replacement");
  await expect(page.locator(".leaflet-marker-icon")).toHaveCount(1);
  payload = valid;
  await page.clock.runFor(10000);
  await expect(root.locator("[data-live-error]")).toBeHidden();
  await expect(root).toHaveAttribute("data-live-inflight", "false");
  expect(calls).toHaveLength(4);
  expect(new Set(calls)).toEqual(
    new Set(["api/v1/web/devices/dev_detail/detail"]),
  );
});
