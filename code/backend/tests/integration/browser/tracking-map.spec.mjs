import { expect, test } from "@playwright/test";
import {
  installTranslations,
  installLocalTime,
} from "./translations-fixture.mjs";
import { execFileSync } from "node:child_process";
import { mkdirSync } from "node:fs";
import { resolve } from "node:path";

const backendRoot = process.cwd();
const mapSource = resolve(process.cwd(), "source/assets/tracking-map.js");
const reviewDirectory = resolve(process.cwd(), "tests/_artifacts/ui-review");

function phpString(value) {
  return "'" + value.replaceAll("\\", "\\\\").replaceAll("'", "\\'") + "'";
}

function renderDeviceDetailPage() {
  const templateDirectory = resolve(backendRoot, "source/templates");
  const autoload = resolve(backendRoot, "source/vendor/autoload.php");
  const php = [
    "require " + phpString(autoload) + ";",
    "$now = new \\DateTimeImmutable('2026-10-15T12:00:00+00:00');",
    "$device = new \\TrackingPlatform\\Devices\\DeviceRecord(1, 'dev_map_test', 1, null, 'bus', null, null, null, null, $now, $now, 'owner@example.test', null);",
    "$overview = ['voltage' => null, 'position' => ['latitude' => 47.8561, 'longitude' => 12.3468, 'measured_at' => '2026-10-15T12:00:00.000Z'], 'warnings' => [], 'warning_count' => 0, 'warning_rank' => 0];",
    "$data = ['device' => $device, 'status' => 'online', 'overview' => $overview, 'readings' => [], 'can_manage' => false, 'snapshot' => ['hardware' => null, 'firmware' => null, 'assignments' => []], 'refresh_action' => 'index.php?route=api%2Fv1%2Fweb%2Fdevices%2Fdev_map_test%2Fdetail', 'pending' => null];",
    "$view = new \\TrackingPlatform\\Shared\\View\\View(" +
      phpString(templateDirectory) +
      ", 'de');",
    "echo $view->page('Device detail', 'devices/detail', $data, ['authenticated' => true, 'operator' => false, 'csrf' => 'csrf-test', 'logout_action' => 'index.php?route=logout']);",
  ].join("\n");
  return execFileSync("php", ["-r", php], {
    cwd: backendRoot,
    encoding: "utf8",
  });
}

async function prepareRenderedDetailMap(page, viewportName) {
  const renderedPage = renderDeviceDetailPage();
  await page.setViewportSize(
    viewportName === "mobile"
      ? { width: 390, height: 844 }
      : { width: 1440, height: 900 },
  );
  await page.route("http://tracking.test/", async (route) => {
    await route.fulfill({
      status: 200,
      contentType: "text/html; charset=utf-8",
      body: renderedPage,
    });
  });
  await page.route("**/assets/**", async (route) => {
    const assetUrl = new URL(route.request().url());
    const relativeAsset = assetUrl.pathname.replace(/^\/+/, "");
    const assetPath = resolve(backendRoot, "source", relativeAsset);
    if (!assetPath.startsWith(resolve(backendRoot, "source/assets/"))) {
      await route.abort();
      return;
    }
    const contentType = relativeAsset.endsWith(".css")
      ? "text/css; charset=utf-8"
      : relativeAsset.endsWith(".js")
        ? "application/javascript; charset=utf-8"
        : undefined;
    await route.fulfill({ path: assetPath, contentType });
  });
  let detailRefreshRequests = 0;
  let tileRequests = 0;
  await page.route("**/index.php*", async (route) => {
    const routeName = new URL(route.request().url()).searchParams.get("route");
    if (routeName && routeName.endsWith("/detail")) {
      detailRefreshRequests += 1;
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
          status: "online",
          last_contact_at: "2026-10-15T12:00:00.000Z",
          pending: null,
          status_html: '<section class="page-intro"><h1>bus</h1></section>',
          content_html: "",
        }),
      });
      return;
    }
    if (routeName && routeName.endsWith("/history")) {
      await route.fulfill({
        status: 200,
        contentType: "application/json",
        body: JSON.stringify({
          success: true,
          positions: [],
          boundaries: [],
          timezone_valid: true,
        }),
      });
      return;
    }
    if (routeName && routeName.endsWith("/tracks")) {
      await route.fulfill({
        status: 200,
        contentType: "application/json",
        body: JSON.stringify({ success: true, tracks: [] }),
      });
      return;
    }
    await route.fulfill({
      status: 404,
      contentType: "application/json",
      body: "{}",
    });
  });
  await page.route("https://tile.openstreetmap.org/**", async (route) => {
    tileRequests += 1;
    await route.fulfill({
      status: 200,
      contentType: "image/png",
      body: Buffer.from(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=",
        "base64",
      ),
    });
  });
  await page.goto("http://tracking.test/");
  await page.waitForSelector("#tracking-map.leaflet-container");
  await expect(
    page.locator(
      ".device-detail-nav a[href*='%2Fmap'], .device-detail-nav a[href*='%2Fkarte']",
    ),
  ).toHaveCount(0);
  await expect(page.locator('script[src*="jquery.min.js"]')).toHaveCount(1);
  expect(await page.evaluate(() => globalThis.jQuery.fn.jquery)).toBe("4.0.0");
  await expect(page.locator("[data-follow-mode]")).toBeChecked();
  await expect(page.locator("[data-map-status]")).toContainText("Online");
  await page.waitForFunction(
    () =>
      globalThis.document.querySelectorAll(".leaflet-tile-loaded").length > 0,
  );
  return {
    detailRefreshRequests: () => detailRefreshRequests,
    tileRequests: () => tileRequests,
  };
}

test("map follow ignores programmatic movement but stops after real drag or zoom", async ({
  page,
}) => {
  await page.route("http://tracking.test/", (route) =>
    route.fulfill({
      contentType: "text/html",
      body: "<!doctype html><html><body></body></html>",
    }),
  );
  await page.goto("http://tracking.test/");
  let resolvePosition = null;
  await page.route("http://tracking.test/position", async (route) => {
    await new Promise((resolve) => {
      resolvePosition = resolve;
    });
    await route.fulfill({
      contentType: "application/json",
      body: JSON.stringify({
        success: true,
        position: {
          latitude: 47,
          longitude: 12,
          measured_at: "2026-10-15T12:00:00.000Z",
        },
        status: "online",
        last_contact_at: "2026-10-15T12:00:00.000Z",
        pending: null,
      }),
    });
  });
  await page.setContent(`
    <section class="map-panel" data-position-endpoint="/position" data-history-endpoint="/history" data-tracks-endpoint="/tracks">
      <div id="tracking-map"></div>
      <input type="checkbox" data-follow-mode>
      <p data-map-position-info data-empty="empty"></p>
      <p data-map-status></p><p data-map-pending hidden></p><p data-map-error hidden></p><p data-map-tile-error hidden>tiles unavailable</p><p data-map-timezone-notice hidden></p><p data-map-limit-error hidden></p>
    </section>
  `);
  await page.evaluate(() => {
    class FakeMap {
      constructor() {
        this.handlers = {};
        globalThis.__map = this;
      }
      setView() {
        this.emit("zoomstart");
        return this;
      }
      panTo() {
        this.emit("zoomstart");
        return this;
      }
      fitBounds() {
        this.emit("zoomstart");
        return this;
      }
      getSize() {
        return { x: 800, y: 400 };
      }
      on(events, callback) {
        events.split(" ").forEach((event) => {
          this.handlers[event] = callback;
        });
        return this;
      }
      emit(event) {
        if (this.handlers[event]) this.handlers[event]();
      }
      removeLayer() {}
    }
    const tileLayer = {
      handlers: {},
      addTo() {
        return this;
      },
      on(events, callback) {
        events.split(" ").forEach((event) => {
          this.handlers[event] = callback;
        });
        return this;
      },
      emit(event, payload) {
        if (this.handlers[event]) this.handlers[event](payload);
      },
    };
    globalThis.__tiles = tileLayer;
    globalThis.L = {
      map: () => new FakeMap(),
      tileLayer: () => tileLayer,
      marker: (point) => ({
        addTo: () => ({ setLatLng: () => {}, point }),
        setLatLng: () => {},
      }),
      polyline: () => ({ addTo: () => ({ getBounds: () => ({}) }) }),
      divIcon: (options) => options,
    };
    const nativeSetTimeout = globalThis.setTimeout.bind(globalThis);
    globalThis.setTimeout = (callback, delay, ...args) => {
      if (delay === 10000) {
        globalThis.__refresh = callback;
        return 1;
      }
      return nativeSetTimeout(callback, delay, ...args);
    };
  });
  await installTranslations(page);
  await installLocalTime(page);
  await page.addScriptTag({ path: mapSource });
  await page.waitForFunction(() => globalThis.__map !== undefined);

  await page.evaluate(() => {
    const follow = globalThis.document.querySelector("[data-follow-mode]");
    follow.checked = true;
  });
  await expect.poll(() => typeof resolvePosition).toBe("function");
  resolvePosition();
  await page.waitForFunction(() =>
    globalThis.document
      .querySelector("[data-map-status]")
      .textContent.includes("online"),
  );
  await expect(page.locator("[data-follow-mode]")).toBeChecked();

  await page.evaluate(() => {
    globalThis.__tile = {};
    globalThis.__tiles.emit("tileerror", { tile: globalThis.__tile });
  });
  await expect(page.locator("[data-map-tile-error]")).toBeVisible();
  await page.waitForFunction(() => typeof globalThis.__refresh === "function");
  resolvePosition = null;
  const refreshing = page.evaluate(() => globalThis.__refresh());
  await expect.poll(() => typeof resolvePosition).toBe("function");
  resolvePosition();
  await refreshing;
  await expect(page.locator("[data-map-tile-error]")).toBeVisible();
  await page.evaluate(() => {
    globalThis.__tiles.emit("tileload", { tile: globalThis.__tile });
  });
  await expect(page.locator("[data-map-tile-error]")).toBeHidden();
  await page.evaluate(() => {
    globalThis.__tiles.emit("tileerror", { tile: globalThis.__tile });
    globalThis.__tiles.emit("tileunload", { tile: globalThis.__tile });
  });
  await expect(page.locator("[data-map-tile-error]")).toBeHidden();

  await page.evaluate(() => {
    const follow = globalThis.document.querySelector("[data-follow-mode]");
    follow.checked = true;
    globalThis.__map.emit("zoomstart");
  });
  await expect(page.locator("[data-follow-mode]")).not.toBeChecked();

  await page.evaluate(() => {
    const follow = globalThis.document.querySelector("[data-follow-mode]");
    follow.checked = true;
    globalThis.__map.emit("dragstart");
  });
  await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
});

test("malformed history preserves the displayed line and boundary markers", async ({
  page,
}) => {
  await prepareRenderedDetailMap(page, "desktop");
  const positions = [
    { id: 1, latitude: 47.8561, longitude: 12.3468 },
    { id: 2, latitude: 47.8571, longitude: 12.3478 },
  ];
  let history = {
    success: true,
    positions,
    boundaries: [],
    timezone_valid: true,
  };
  await page.route("**/index.php*", async (route) => {
    const name = new URL(route.request().url()).searchParams.get("route") || "";
    if (name.endsWith("/history")) await route.fulfill({ json: history });
    else await route.fallback();
  });
  await page.locator("[data-history-today]").click();
  const line = page.locator(".leaflet-overlay-pane path");
  await expect(line).toBeVisible();
  await expect(page.locator(".map-boundary-icon")).toHaveCount(2);
  // Wait for Leaflet's fitBounds animation to finish before comparing geometry.
  await page.waitForTimeout(300);
  const displayed = await line.getAttribute("d");
  for (const invalid of [
    { success: false, positions: [], boundaries: [] },
    { success: true, positions: {}, boundaries: [] },
    {
      success: true,
      positions: [positions[0], { ...positions[1], latitude: "invalid" }],
      boundaries: [],
    },
    { success: true, positions, boundaries: [null] },
  ]) {
    history = invalid;
    await page.locator("[data-history-today]").click();
    await expect(page.locator("[data-map-error]")).toBeVisible();
    await expect(line).toHaveAttribute("d", displayed);
    await expect(page.locator(".map-boundary-icon")).toHaveCount(2);
  }
  history = {
    success: true,
    positions: [],
    boundaries: [],
    timezone_valid: true,
  };
  await page.locator("[data-history-today]").click();
  await expect(line).toHaveCount(0);
  await expect(page.locator("[data-map-error]")).toBeHidden();
});

test("latest position preserves valid state on errors and displays its empty notice inside the map", async ({
  page,
}) => {
  await prepareRenderedDetailMap(page, "desktop");
  const displayed = await page.locator("[data-map-position-info]").innerText();
  const status = await page.locator("[data-map-status]").innerText();
  let position = {
    latitude: "invalid",
    longitude: 12,
    measured_at: "2026-10-01T10:00:00.000Z",
  };
  await page.route("**/index.php*", async (route) => {
    const name = new URL(route.request().url()).searchParams.get("route") || "";
    if (name.endsWith("/detail")) {
      await route.fulfill({
        json: {
          success: true,
          position,
          status: "offline",
          last_contact_at: null,
          pending: null,
          status_html: '<section class="page-intro"><h1>bus</h1></section>',
          content_html: "",
        },
      });
    } else await route.fallback();
  });
  await page.evaluate(() =>
    globalThis.document.dispatchEvent(new globalThis.Event("visibilitychange")),
  );
  await expect(page.locator("p.error-hint[data-live-error]")).toBeVisible();
  await expect(page.locator("[data-map-position-info]")).toHaveText(displayed);
  await expect(page.locator("[data-map-status]")).toHaveText(status);
  position = null;
  await page.evaluate(() =>
    globalThis.document.dispatchEvent(new globalThis.Event("visibilitychange")),
  );
  await expect(
    page.locator(".map-messages [data-map-position-empty]"),
  ).toBeVisible();
  await expect(page.locator("[data-map-position-info]")).toBeHidden();
  position = {
    latitude: 47.5,
    longitude: 12,
    measured_at: "2026-10-15T12:00:00.000Z",
  };
  await page.evaluate(() =>
    globalThis.document.dispatchEvent(new globalThis.Event("visibilitychange")),
  );
  await expect(page.locator("[data-map-position-empty]")).toBeHidden();
  await expect(page.locator("[data-map-position-info]")).toBeVisible();
  const expectedLocalTime = await page.evaluate(
    (timestamp) => globalThis.TrackingTime.format(timestamp),
    position.measured_at,
  );
  await expect(page.locator("[data-map-position-info]")).toContainText(
    expectedLocalTime,
  );
});

test("history errors survive a successful position refresh and empty results have specific messages", async ({
  page,
}) => {
  await prepareRenderedDetailMap(page, "desktop");
  let historyFails = true;
  await page.route("**/index.php*", async (route) => {
    const name = new URL(route.request().url()).searchParams.get("route") || "";
    if (name.endsWith("/history")) {
      await route.fulfill({
        status: historyFails ? 500 : 200,
        json: historyFails
          ? { success: false, error: "temporary_error" }
          : {
              success: true,
              positions: [],
              boundaries: [],
              timezone_valid: true,
            },
      });
    } else await route.fallback();
  });
  await page.locator("[data-history-today]").click();
  await expect(page.locator("[data-map-error]")).toBeVisible();
  const detailResponse = page.waitForResponse((response) =>
    (new URL(response.url()).searchParams.get("route") || "").endsWith(
      "/detail",
    ),
  );
  await page.evaluate(() =>
    globalThis.document.dispatchEvent(new globalThis.Event("visibilitychange")),
  );
  await detailResponse;
  await page.waitForTimeout(50);
  await expect(page.locator("[data-map-error]")).toBeVisible();
  historyFails = false;
  await page.locator("[data-history-today]").click();
  await expect(page.locator("[data-map-error]")).toBeHidden();
  await expect(page.locator("[data-map-history-empty]")).toBeVisible();
  await expect(page.locator("[data-map-history-empty]")).toContainText(
    "Keine gültigen Positionen",
  );
  await page.locator("[data-history-last-track]").click();
  await expect(page.locator("[data-map-track-empty]")).toBeVisible();
  await expect(page.locator("[data-map-track-empty]")).toContainText(
    "Noch kein Track",
  );
  await expect(page.locator("[data-map-error]")).toBeHidden();
});

test.describe("last-track range", () => {
  test.use({ timezoneId: "Europe/Berlin" });

  test("preserves milliseconds and UTC during the repeated local hour", async ({
    page,
  }) => {
    await prepareRenderedDetailMap(page, "desktop");
    const track = {
      id: "trp_date_range",
      start_at: "2026-10-25T01:10:00.125Z",
      end_at: "2026-10-25T01:20:00.875Z",
      status: "confirmed",
      revision: 1,
    };
    let historyQuery = null;
    await page.route("**/index.php*", async (route) => {
      const query = new URL(route.request().url()).searchParams;
      const name = query.get("route") || "";
      if (name.endsWith("/tracks")) {
        await route.fulfill({ json: { success: true, tracks: [track] } });
      } else if (name.endsWith("/history")) {
        historyQuery = Object.fromEntries(query);
        await route.fulfill({
          json: {
            success: true,
            positions: [],
            boundaries: [],
            timezone_valid: true,
          },
        });
      } else {
        await route.fallback();
      }
    });
    await page.locator("[data-history-last-track]").click();
    await expect.poll(() => historyQuery).not.toBeNull();
    expect(historyQuery.from).toBe(track.start_at);
    expect(historyQuery.to).toBe(track.end_at);
    await expect(page.locator('input[name="from"]')).toHaveValue(
      "2026-10-25T02:10:00.125",
    );
    await expect(page.locator('input[name="to"]')).toHaveValue(
      "2026-10-25T02:20:00.875",
    );
  });

  test("a late last-track response cannot replace a newer Today selection", async ({
    page,
  }) => {
    await prepareRenderedDetailMap(page, "desktop");
    let releaseTrack;
    const delayTrack = new Promise((resolve) => {
      releaseTrack = resolve;
    });
    let trackRequested = false;
    let trackFinished = false;
    const historyQueries = [];
    await page.route("**/index.php*", async (route) => {
      const query = new URL(route.request().url()).searchParams;
      const name = query.get("route") || "";
      if (name.endsWith("/tracks")) {
        trackRequested = true;
        await delayTrack;
        await route
          .fulfill({
            json: {
              success: true,
              tracks: [
                {
                  id: "trp_late_track",
                  start_at: "2026-10-01T10:00:00.000Z",
                  end_at: "2026-10-01T11:00:00.000Z",
                  status: "confirmed",
                  revision: 1,
                },
              ],
            },
          })
          .catch(() => {});
        trackFinished = true;
      } else if (name.endsWith("/history")) {
        historyQueries.push(Object.fromEntries(query));
        await route.fulfill({
          json: {
            success: true,
            positions: [],
            boundaries: [],
            timezone_valid: true,
          },
        });
      } else {
        await route.fallback();
      }
    });
    await page.locator("[data-history-last-track]").click();
    await expect.poll(() => trackRequested).toBe(true);
    await page.locator("[data-history-today]").click();
    await expect.poll(() => historyQueries.length).toBe(1);
    const currentFrom = await page.locator('input[name="from"]').inputValue();
    releaseTrack();
    await expect.poll(() => trackFinished).toBe(true);
    await page.waitForTimeout(100);
    expect(historyQueries).toHaveLength(1);
    expect(historyQueries[0].today).toBe("1");
    await expect(page.locator('input[name="from"]')).toHaveValue(currentFrom);
    await expect(page.locator("[data-map-error]")).toBeHidden();
  });
});

for (const viewport of ["desktop", "mobile"]) {
  test("rendered map layout is contained on " + viewport, async ({ page }) => {
    mkdirSync(reviewDirectory, { recursive: true });
    const requests = await prepareRenderedDetailMap(page, viewport);
    const metrics = await page.locator(".map-panel").evaluate((panel) => {
      const map = panel.querySelector("#tracking-map");
      const controls = [...panel.querySelectorAll(".leaflet-control")];
      const history = panel.querySelector("[data-history-form]");
      const panelRect = panel.getBoundingClientRect();
      const mapRect = map.getBoundingClientRect();
      const historyRect = history.getBoundingClientRect();
      const mapStyle = globalThis.getComputedStyle(map);
      const firstTile = map.querySelector(".leaflet-tile");
      const tileStyle = firstTile
        ? globalThis.getComputedStyle(firstTile)
        : null;
      const controlRects = controls.map((control) => {
        const rect = control.getBoundingClientRect();
        return {
          left: rect.left,
          right: rect.right,
          top: rect.top,
          bottom: rect.bottom,
        };
      });
      return {
        panel: {
          left: panelRect.left,
          right: panelRect.right,
          top: panelRect.top,
          bottom: panelRect.bottom,
        },
        map: {
          left: mapRect.left,
          right: mapRect.right,
          top: mapRect.top,
          bottom: mapRect.bottom,
          width: mapRect.width,
          height: mapRect.height,
          overflow: mapStyle.overflow,
        },
        history: {
          top: historyRect.top,
          bottom: historyRect.bottom,
        },
        tilePosition: tileStyle ? tileStyle.position : null,
        controlRects,
        tileCount: map.querySelectorAll(".leaflet-tile-loaded").length,
        loadingParagraphs: map.querySelectorAll("p").length,
        pageWidth: Math.max(
          globalThis.document.documentElement.scrollWidth,
          globalThis.document.body.scrollWidth,
        ),
        viewportWidth: globalThis.window.innerWidth,
      };
    });
    expect(requests.detailRefreshRequests()).toBe(1);
    expect(requests.tileRequests()).toBeGreaterThan(0);
    expect(metrics.map.width).toBeGreaterThan(0);
    expect(metrics.map.height).toBeGreaterThan(0);
    expect(metrics.map.height).toBeCloseTo((metrics.map.width * 2) / 3, 1);
    expect(metrics.map.overflow).toBe("hidden");
    expect(metrics.tilePosition).toBe("absolute");
    expect(metrics.tileCount).toBeGreaterThan(0);
    expect(metrics.loadingParagraphs).toBe(0);
    expect(metrics.pageWidth).toBeLessThanOrEqual(metrics.viewportWidth);
    expect(metrics.map.left).toBeGreaterThanOrEqual(metrics.panel.left);
    expect(metrics.map.right).toBeLessThanOrEqual(metrics.panel.right);
    expect(metrics.map.top).toBeGreaterThanOrEqual(metrics.panel.top);
    expect(metrics.map.bottom).toBeLessThanOrEqual(metrics.panel.bottom);
    expect(metrics.history.top).toBeGreaterThanOrEqual(metrics.map.bottom);
    for (const control of metrics.controlRects) {
      expect(control.left).toBeGreaterThanOrEqual(metrics.panel.left);
      expect(control.right).toBeLessThanOrEqual(metrics.panel.right);
      expect(control.top).toBeGreaterThanOrEqual(metrics.panel.top);
      expect(control.bottom).toBeLessThanOrEqual(metrics.panel.bottom);
    }
    await expect(page.locator(".map-messages")).toHaveJSProperty(
      "clientHeight",
      0,
    );
    await expect(
      page.getByRole("region", { name: "Kartenmeldungen" }),
    ).toBeHidden();
    await page.locator("[data-history-last-track]").click();
    await expect(
      page.locator(".map-messages [data-map-track-empty]"),
    ).toBeVisible();
    await page.route("https://tile.openstreetmap.org/**", (route) =>
      route.abort(),
    );
    await page.locator(".leaflet-control-zoom-in").click();
    await expect(
      page.locator(".map-messages [data-map-tile-error]"),
    ).toBeVisible();
    const messageRegion = page.getByRole("region", { name: "Kartenmeldungen" });
    await messageRegion.focus();
    await expect(messageRegion).toBeFocused();
    const overlay = await page.locator(".map-panel").evaluate((panel) => {
      const map = panel.querySelector("#tracking-map").getBoundingClientRect();
      const box = panel.querySelector(".map-messages").getBoundingClientRect();
      const attribution = panel
        .querySelector(".leaflet-control-attribution")
        .getBoundingClientRect();
      const notice = panel.querySelector("[data-map-track-empty]");
      const style = globalThis.getComputedStyle(notice);
      return {
        left: box.left - map.left,
        bottom: map.bottom - box.bottom,
        withinMap:
          box.left >= map.left &&
          box.right <= map.right &&
          box.top >= map.top &&
          box.bottom <= map.bottom,
        color: style.color,
        background: style.backgroundColor,
        fontSize: parseFloat(style.fontSize),
        mapHeight: map.height,
        controlsGap:
          panel.querySelector("[data-history-form]").getBoundingClientRect()
            .top - map.bottom,
        coversAttribution:
          Math.max(box.left, attribution.left) <
            Math.min(box.right, attribution.right) &&
          Math.max(box.top, attribution.top) <
            Math.min(box.bottom, attribution.bottom),
      };
    });
    expect(overlay).toMatchObject({
      left: 8,
      bottom: 24,
      withinMap: true,
      color: "rgb(255, 255, 255)",
      background: "rgba(19, 43, 62, 0.9)",
      coversAttribution: false,
    });
    expect(overlay.fontSize).toBeCloseTo(12.8, 1);
    expect(overlay.mapHeight).toBe(metrics.map.height);
    expect(overlay.controlsGap).toBeCloseTo(
      metrics.history.top - metrics.map.bottom,
      1,
    );
    await page.screenshot({
      path: resolve(reviewDirectory, "tracking-map-" + viewport + ".png"),
      fullPage: true,
    });
    await page.locator(".map-frame").screenshot({
      path: resolve(
        reviewDirectory,
        "tracking-map-overlay-" + viewport + ".png",
      ),
    });
  });
}

test("real Leaflet keeps automatic history zoom separate from user zoom", async ({
  page,
}) => {
  await page.addInitScript(() => {
    globalThis.requestAnimationFrame = (callback) =>
      globalThis.setTimeout(() => callback(globalThis.performance.now()), 30);
    globalThis.cancelAnimationFrame = (handle) =>
      globalThis.clearTimeout(handle);
    let leaflet;
    Object.defineProperty(globalThis, "L", {
      configurable: true,
      get: () => leaflet,
      set: (value) => {
        leaflet = value;
        const create = value.map;
        value.map = (...args) => {
          const map = create(...args);
          globalThis.auditRealMap = map;
          globalThis.auditFitCalls = 0;
          globalThis.auditZoomEnds = 0;
          const fit = map.fitBounds;
          map.fitBounds = (...fitArgs) => {
            globalThis.auditFitCalls++;
            return fit.apply(map, fitArgs);
          };
          map.on("zoomend", () => globalThis.auditZoomEnds++);
          return map;
        };
      },
    });
  });
  await prepareRenderedDetailMap(page, "desktop");
  await page.locator("[data-follow-mode]").uncheck();
  expect(await page.evaluate(() => globalThis.auditRealMap._zoomAnimated)).toBe(
    true,
  );
  let extent = 0.01;
  let historyRequests = 0;
  await page.route("**/index.php*", async (route) => {
    const path = new URL(route.request().url()).searchParams.get("route");
    if (!path?.endsWith("/history")) return route.fallback();
    historyRequests++;
    await route.fulfill({
      contentType: "application/json",
      body: JSON.stringify({
        success: true,
        positions: [
          { id: "1", latitude: 47.8561, longitude: 12.3468 },
          { id: "2", latitude: 47.8561 + extent, longitude: 12.3468 + extent },
        ],
        boundaries: [],
        timezone_valid: true,
      }),
    });
  });
  const initialZoomEnds = await page.evaluate(() => globalThis.auditZoomEnds);
  await page.getByRole("button", { name: "Heute", exact: true }).click();
  await expect
    .poll(() => page.evaluate(() => globalThis.auditZoomEnds))
    .toBeGreaterThan(initialZoomEnds);
  expect(await page.evaluate(() => globalThis.auditFitCalls)).toBe(1);
  extent = 0.02;
  await page.getByRole("button", { name: "Heute", exact: true }).click();
  await expect
    .poll(() => page.evaluate(() => globalThis.auditFitCalls))
    .toBe(2);
  await expect
    .poll(() => page.evaluate(() => globalThis.auditRealMap._animatingZoom))
    .toBeFalsy();
  const beforeUserZoom = await page.evaluate(() => globalThis.auditZoomEnds);
  await page.locator(".leaflet-control-zoom-in").click();
  await expect
    .poll(() => page.evaluate(() => globalThis.auditZoomEnds))
    .toBeGreaterThan(beforeUserZoom);
  await expect
    .poll(() => page.evaluate(() => globalThis.auditRealMap._animatingZoom))
    .toBeFalsy();
  extent = 0.2;
  await page.getByRole("button", { name: "Heute", exact: true }).click();
  await expect.poll(() => historyRequests).toBe(3);
  await expect(page.locator("[data-map-error]")).toBeHidden();
  expect(await page.evaluate(() => globalThis.auditFitCalls)).toBe(2);
});
