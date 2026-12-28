import { test, expect } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

test("update assignments keep their serial refresh and previous rows on errors", async ({
  page,
}) => {
  const fixture = JSON.parse(
    execFileSync(
      "php",
      [
        "-r",
        String.raw`
require 'vendor/autoload.php';
$view = new TrackingPlatform\Shared\View\View(__DIR__ . '/source/templates', 'en');
$now = new DateTimeImmutable('2026-10-22T12:00:00Z');
$device = new TrackingPlatform\Devices\DeviceRecord(1, 'dev_updates', 1, null, 'Update tracker', null, $now, null, null, $now, $now);
$release = new TrackingPlatform\Firmware\FirmwareReleaseRecord(1, 'rel_test', '1.3.0', 'published', 'h707', 'rev_1', 'fw.gtfw', 'fw/key', 10, str_repeat('a', 64), 4, str_repeat('b', 64), null);
$data = ['device' => $device, 'snapshot' => ['assignments' => []], 'can_manage' => true, 'compatible_releases' => [$release], 'csrf' => 'csrf_test', 'firmware_action' => 'index.php?route=en%2Fdevices%2Fdev_updates%2Ffirmware', 'refresh_action' => 'index.php?route=api/v1/web/devices/dev_updates/detail&lang=en'];
$page = $view->page('Firmware update', 'devices/updates', $data);
$empty = $view->render('devices/updates-list', $data);
$data['snapshot']['assignments'][] = ['version' => '1.2.3', 'status' => 'downloading', 'update_policy' => 'wifi_only', 'created_at' => '2026-10-22T12:00:00.000Z'];
$downloading = $view->render('devices/updates-list', $data);
$data['snapshot']['assignments'][0]['status'] = 'successful';
echo json_encode(['page' => $page, 'empty' => $empty, 'downloading' => $downloading, 'successful' => $view->render('devices/updates-list', $data)], JSON_THROW_ON_ERROR);
`,
      ],
      { encoding: "utf8" },
    ),
  );
  let payload = { success: true, updates_html: fixture.empty };
  let status = 200;
  const calls = [];
  await page.clock.install({ time: new Date("2026-10-22T12:00:00Z") });
  await page.route("http://127.0.0.1/updates-audit/**", async (route) => {
    const url = new URL(route.request().url());
    const asset = url.pathname.replace("/updates-audit/", "");
    if (asset.startsWith("assets/")) {
      await route.fulfill({
        contentType: asset.endsWith(".css") ? "text/css" : "text/javascript",
        body: readFileSync(resolve("source", asset)),
      });
    } else if ((url.searchParams.get("route") || "").startsWith("api/")) {
      calls.push(url.searchParams.get("route"));
      await route.fulfill({
        status,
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
  await page.goto("http://127.0.0.1/updates-audit/");
  const root = page.locator("[data-device-updates]");
  await expect(root).toHaveAttribute("data-live-inflight", "false");
  await expect(root).toContainText("No update assignments yet.");
  await expect(page.locator(".device-detail-nav a")).toHaveCount(1);
  await expect(
    page.getByRole("link", { name: "Back", exact: true }),
  ).toHaveAttribute("href", /en%2Fdevices%2Fdev_updates%2Fsettings$/);
  await page.selectOption("#release_public_id", "rel_test");
  payload = { success: true, updates_html: fixture.downloading };
  await page.clock.runFor(10000);
  await expect(root).toContainText("Downloading");
  await expect(root).toContainText("Known Wi-Fi only");
  await expect(page.locator("#release_public_id")).toHaveValue("rel_test");
  payload = {
    success: true,
    updates_html:
      fixture.successful +
      "<script>window.fragmentScriptExecuted = true;</script>",
  };
  await page.clock.runFor(10000);
  await expect(root).toContainText("Successful");
  expect(
    await page.evaluate(() => globalThis.fragmentScriptExecuted),
  ).toBeUndefined();
  payload = { success: true, updates_html: null };
  await page.clock.runFor(10000);
  await expect(root.locator("[data-live-error]")).toBeVisible();
  await expect(root).toContainText("Successful");
  status = 500;
  await page.clock.runFor(10000);
  await expect(root.locator("[data-live-error]")).toBeVisible();
  await expect(root).toContainText("Successful");
  status = 200;
  payload = { success: true, updates_html: fixture.empty };
  await page.clock.runFor(10000);
  await expect(root.locator("[data-live-error]")).toBeHidden();
  await expect(root).toContainText("No update assignments yet.");
  expect(calls).toHaveLength(6);
  expect(new Set(calls)).toEqual(
    new Set(["api/v1/web/devices/dev_updates/detail"]),
  );
});
