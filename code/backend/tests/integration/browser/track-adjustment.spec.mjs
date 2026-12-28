import { test, expect } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { readFileSync, mkdirSync } from "node:fs";
import { resolve } from "node:path";

async function prepare(page, locale = "en") {
  const html = execFileSync(
    "php",
    [
      "-r",
      String.raw`
require 'vendor/autoload.php';
$view = new TrackingPlatform\Shared\View\View(__DIR__ . '/source/templates', $argv[1]);
$now = new DateTimeImmutable('2026-10-26T12:00:00Z');
$device = new TrackingPlatform\Devices\DeviceRecord(1, 'dev_adjustment', 1, null, 'Adjustment fixture', null, $now, null, null, $now, $now);
echo $view->page('Adjustment fixture', 'tracking/adjustment', ['device' => $device, 'job' => ['state' => 'pending', 'complete' => false, 'processing_pending' => true, 'result_urls' => [], 'message' => $view->text('tracking.adjustment_queued'), 'result_url' => null], 'refresh_action' => 'index.php?route=api/v1/web/devices/dev_adjustment/track-adjustments/tja_fixture']);
`,
      locale,
    ],
    { encoding: "utf8" },
  );
  const state = {
    status: 200,
    calls: 0,
    job: {
      state: "pending",
      complete: false,
      processing_pending: true,
      result_urls: [],
      message:
        locale === "de"
          ? "Die Trackkorrektur wurde vorgemerkt."
          : "The track adjustment is queued.",
      result_url: null,
    },
  };
  await page.clock.install();
  await page.route("http://tracking.test/**", async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname.replace(/^\//, "");
    if (path.startsWith("assets/")) {
      await route.fulfill({
        contentType: path.endsWith(".css") ? "text/css" : "text/javascript",
        body: readFileSync(resolve("source", path)),
      });
    } else if ((url.searchParams.get("route") || "").startsWith("api/")) {
      state.calls++;
      await route.fulfill({
        status: state.status,
        json: { success: true, job: state.job },
      });
    } else {
      await route.fulfill({ contentType: "text/html", body: html });
    }
  });
  await page.goto("http://tracking.test/index.php?route=" + locale + "/job");
  await expect(page.locator("[data-track-adjustment]")).toHaveAttribute(
    "data-live-inflight",
    "false",
  );
  expect(state.calls).toBe(1);
  return state;
}

for (const locale of ["de", "en"]) {
  test(`queued adjustment shows its result and stops polling (${locale})`, async ({
    page,
  }) => {
    await page.setViewportSize(
      locale === "de"
        ? { width: 390, height: 844 }
        : { width: 1440, height: 900 },
    );
    const state = await prepare(page, locale);
    const message = page.locator("[data-adjustment-message]");
    const result = page.locator("[data-adjustment-result]");
    await expect(result).toBeHidden();
    state.job = {
      ...state.job,
      state: "running",
      message:
        locale === "de"
          ? "Die Trackkorrektur wird verarbeitet."
          : "The track adjustment is being processed.",
    };
    await page.clock.runFor(10000);
    await expect(message).toHaveText(state.job.message);
    await expect(result).toBeHidden();
    const prefix = locale === "de" ? "de/geraete/" : "en/devices/";
    state.job = {
      state: "published",
      complete: true,
      processing_pending: false,
      result_urls: [],
      message:
        locale === "de"
          ? "Die Trackkorrektur ist abgeschlossen."
          : "The track adjustment is complete.",
      result_url:
        "index.php?route=" + prefix + "dev_adjustment/tracks/trp_result",
    };
    state.job.result_urls = [state.job.result_url];
    await page.clock.runFor(10000);
    await expect(message).toHaveText(state.job.message);
    await expect(result).toBeVisible();
    await expect(result).toHaveAttribute(
      "href",
      "http://tracking.test/" + state.job.result_url,
    );
    await expect(page.locator("p[data-live-error]")).toBeHidden();
    const completedCalls = state.calls;
    await page.clock.runFor(30000);
    expect(state.calls).toBe(completedCalls);
    mkdirSync(resolve("tests/_artifacts/incremental"), { recursive: true });
    await page.screenshot({
      path: resolve(`tests/_artifacts/incremental/adjustment-${locale}.png`),
      fullPage: true,
    });
  });
}

test("a terminal rejection clears a prior refresh error and keeps its result hidden", async ({
  page,
}) => {
  const state = await prepare(page);
  state.status = 500;
  await page.clock.runFor(10000);
  await expect(page.locator("p[data-live-error]")).toBeVisible();
  state.status = 200;
  state.job = {
    state: "published",
    complete: true,
    processing_pending: false,
    result_urls: [],
    message: "The track changed meanwhile. Reload before trying again.",
    result_url: null,
  };
  await page.clock.runFor(10000);
  await expect(page.locator("[data-adjustment-message]")).toHaveText(
    state.job.message,
  );
  await expect(page.locator("[data-adjustment-result]")).toBeHidden();
  await expect(page.locator("p[data-live-error]")).toBeHidden();
  const completedCalls = state.calls;
  await page.clock.runFor(30000);
  expect(state.calls).toBe(completedCalls);
});

test("an invalid cross-origin result preserves the previous display and can recover", async ({
  page,
}) => {
  const state = await prepare(page);
  const queued = state.job.message;
  state.job = {
    state: "published",
    complete: true,
    processing_pending: false,
    result_urls: [],
    message: "<img src=x onerror=alert(1)>",
    result_url: "https://outside.invalid/result",
  };
  state.job.result_urls = [state.job.result_url];
  await page.clock.runFor(10000);
  await expect(page.locator("p[data-live-error]")).toBeVisible();
  await expect(page.locator("[data-adjustment-message]")).toHaveText(queued);
  await expect(page.locator("[data-adjustment-result]")).toBeHidden();
  state.job.result_url = "index.php?route=en/devices/dev_adjustment/tracks";
  state.job.result_urls = [state.job.result_url];
  await page.clock.runFor(10000);
  await expect(page.locator("[data-adjustment-message]")).toHaveText(
    state.job.message,
  );
  await expect(page.locator("[data-adjustment-message] img")).toHaveCount(0);
  await expect(page.locator("[data-adjustment-result]")).toBeVisible();
  await expect(page.locator("p[data-live-error]")).toBeHidden();
});

test("both split results remain usable while downstream processing is pending", async ({
  page,
}) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const state = await prepare(page, "de");
  const urls = [
    "index.php?route=de/geraete/dev_adjustment/tracks/trp_first",
    "index.php?route=de/geraete/dev_adjustment/tracks/trp_second",
  ];
  state.job = {
    state: "published",
    complete: true,
    processing_pending: true,
    message:
      "Die Trackkorrektur ist gespeichert. Weitere Trackverarbeitung steht noch aus.",
    result_url: urls[0],
    result_urls: urls,
  };
  await page.clock.runFor(10000);
  await expect(page.locator("[data-adjustment-result]")).toHaveText(
    "Ersten Track anzeigen",
  );
  await expect(page.locator("[data-adjustment-secondary]")).toHaveText(
    "Zweiten Track anzeigen",
  );
  await expect(page.locator("[data-adjustment-result]")).toHaveAttribute(
    "href",
    "http://tracking.test/" + urls[0],
  );
  await expect(page.locator("[data-adjustment-secondary]")).toHaveAttribute(
    "href",
    "http://tracking.test/" + urls[1],
  );
  await expect(page.locator("[data-track-adjustment]")).toHaveAttribute(
    "data-live-inflight",
    "false",
  );
  const calls = state.calls;
  state.job.processing_pending = false;
  state.job.message = "Die Trackkorrektur ist abgeschlossen.";
  await page.clock.runFor(10000);
  await expect(page.locator("[data-adjustment-message]")).toHaveText(
    state.job.message,
  );
  expect(state.calls).toBe(calls + 1);
  await page.clock.runFor(30000);
  expect(state.calls).toBe(calls + 1);
  mkdirSync(resolve("tests/_artifacts/incremental"), { recursive: true });
  await page.screenshot({
    path: resolve("tests/_artifacts/incremental/adjustment-split-de.png"),
    fullPage: true,
  });
});
