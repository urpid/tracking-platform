import { expect, test } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

const backendRoot = process.cwd();
const tinyPng = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==",
  "base64",
);

function phpString(value) {
  return "'" + value.replaceAll("\\", "\\\\").replaceAll("'", "\\'") + "'";
}

function renderPage(kind) {
  const templateDirectory = resolve(backendRoot, "source/templates");
  const autoload = resolve(backendRoot, "source/vendor/autoload.php");
  const common = [
    "require " + phpString(autoload) + ";",
    "$now = new \\DateTimeImmutable('2026-10-15T12:00:00+00:00');",
    "$device = new \\TrackingPlatform\\Devices\\DeviceRecord(1, 'dev_map_test', 1, null, 'bus', null, null, null, null, $now, $now, 'owner@example.test', null);",
    "$view = new \\TrackingPlatform\\Shared\\View\\View(" +
      phpString(templateDirectory) +
      ", 'de');",
  ];
  if (kind === "device") {
    common.push(
      "$overview = ['voltage' => null, 'position' => ['latitude' => 47.8561, 'longitude' => 12.3468, 'measured_at' => '2026-10-15T12:00:00.000Z'], 'warnings' => [], 'warning_count' => 0, 'warning_rank' => 0];",
      "$data = ['device' => $device, 'status' => 'online', 'overview' => $overview, 'readings' => [], 'can_manage' => false, 'snapshot' => ['hardware' => null, 'firmware' => null, 'assignments' => []], 'refresh_action' => 'index.php?route=api%2Fv1%2Fweb%2Fdevices%2Fdev_map_test%2Fdetail', 'pending' => null];",
      "echo $view->page('Device detail', 'devices/detail', $data, ['authenticated' => true, 'operator' => false, 'csrf' => 'csrf-test', 'logout_action' => 'index.php?route=logout']);",
    );
  } else if (kind === "tracks") {
    common.push(
      "$initial = ['id' => 'trk_1', 'revision' => 1, 'status' => 'confirmed', 'start_at' => '2026-10-15T10:00:00.000Z', 'end_at' => '2026-10-15T10:05:00.000Z', 'first_position_id' => 1, 'last_position_id' => 2];",
      "$data = ['device' => $device, 'can_manage' => false, 'csrf' => 'csrf-test', 'initial_track' => $initial];",
      "echo $view->page('Tracks', 'tracking/tracks', $data, ['authenticated' => true, 'operator' => false, 'csrf' => 'csrf-test', 'logout_action' => 'index.php?route=logout']);",
    );
  } else {
    common.push("echo $view->page('Share', 'sharing/public', []);");
  }
  return execFileSync("php", ["-r", common.join("\n")], {
    cwd: backendRoot,
    encoding: "utf8",
  });
}

async function setupRoutes(page, { basePath = "/tracking-test/" } = {}) {
  const pages = {
    device: renderPage("device"),
    tracks: renderPage("tracks"),
    share: renderPage("share"),
  };
  const requestedTileZooms = [];
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.route("https://tile.openstreetmap.org/**", async (route) => {
    const match = /\/(\d+)\/\d+\/\d+\.png/.exec(route.request().url());
    if (match) requestedTileZooms.push(Number(match[1]));
    await route.fulfill({
      status: 200,
      contentType: "image/png",
      body: tinyPng,
    });
  });

  await page.route("http://tracking.test/**", async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname;
    if (pathname.startsWith(basePath + "assets/")) {
      const relativeAsset = pathname.slice(basePath.length);
      const assetPath = resolve(backendRoot, "source", relativeAsset);
      if (!assetPath.startsWith(resolve(backendRoot, "source/assets/"))) {
        await route.abort();
        return;
      }
      let body = readFileSync(assetPath);
      if (relativeAsset === "assets/map-view.js") {
        body = Buffer.concat([
          body,
          Buffer.from(
            "\nwindow.__testMapViews = {};\nwindow.TrackingMapView.create = ((orig) => function (el, opts) { const res = orig(el, opts); if (res && opts && opts.key) window.__testMapViews[opts.key] = res; return res; })(window.TrackingMapView.create);\n",
          ),
        ]);
      }
      const contentType = relativeAsset.endsWith(".css")
        ? "text/css; charset=utf-8"
        : relativeAsset.endsWith(".js")
          ? "application/javascript; charset=utf-8"
          : undefined;
      await route.fulfill({ status: 200, contentType, body });
      return;
    }

    const routeName = url.searchParams.get("route") ?? "";
    if (routeName === "device") {
      await route.fulfill({
        status: 200,
        contentType: "text/html; charset=utf-8",
        body: pages.device,
      });
      return;
    }
    if (routeName === "tracks") {
      await route.fulfill({
        status: 200,
        contentType: "text/html; charset=utf-8",
        body: pages.tracks,
      });
      return;
    }
    if (routeName === "share") {
      await route.fulfill({
        status: 200,
        contentType: "text/html; charset=utf-8",
        body: pages.share,
      });
      return;
    }
    if (routeName.endsWith("/position") || routeName.endsWith("/detail")) {
      await route.fulfill({
        json: {
          success: true,
          position: {
            latitude: 47.8561,
            longitude: 12.3468,
            measured_at: "2026-10-15T12:00:00.000Z",
          },
          status: "online",
          last_contact_at: "2026-10-15T12:00:00.000Z",
          pending: null,
        },
      });
      return;
    }
    if (routeName.endsWith("/history")) {
      await route.fulfill({
        json: {
          success: true,
          positions: [],
          boundaries: [],
          timezone_valid: true,
        },
      });
      return;
    }
    if (routeName.endsWith("/tracks")) {
      await route.fulfill({ json: { success: true, tracks: [] } });
      return;
    }
    if (routeName.endsWith("/track-day")) {
      await route.fulfill({
        json: {
          success: true,
          day: "2026-10-15",
          previous_day: null,
          next_day: null,
          total: 1,
          offset: 0,
          tracks: [
            {
              id: "trk_1",
              revision: 1,
              status: "confirmed",
              start_at: "2026-10-15T10:00:00.000Z",
              end_at: "2026-10-15T10:05:00.000Z",
              first_position_id: 1,
              last_position_id: 2,
            },
          ],
        },
      });
      return;
    }
    if (routeName.endsWith("/tracks/trk_1/map")) {
      await route.fulfill({
        json: {
          success: true,
          track: {
            id: "trk_1",
            revision: 1,
            status: "confirmed",
            start_at: "2026-10-15T10:00:00.000Z",
            end_at: "2026-10-15T10:05:00.000Z",
          },
          previous: null,
          can_manage: false,
          delete_protected: true,
          source_count: 2,
          bounds: { south: 47.855, west: 12.345, north: 47.857, east: 12.348 },
          order: [1, 2],
          segments: [[1, 2]],
          points: [
            {
              id: 1,
              latitude: 47.8555,
              longitude: 12.346,
              measured_at: "2026-10-15T10:00:00.000Z",
            },
            {
              id: 2,
              latitude: 47.8565,
              longitude: 12.347,
              measured_at: "2026-10-15T10:05:00.000Z",
            },
          ],
        },
      });
      return;
    }
    if (routeName.endsWith("/share-position")) {
      await route.fulfill({
        json: {
          success: true,
          position: {
            latitude: 47.8561,
            longitude: 12.3468,
            measured_at: "2026-10-15T12:00:00.000Z",
          },
        },
      });
      return;
    }
    await route.fulfill({ status: 404, json: { success: false } });
  });

  return {
    basePath,
    url: (routeName) =>
      `http://tracking.test${basePath}index.php?route=${routeName}`,
    requestedTileZooms,
  };
}

test("all three maps zoom to 22 with native tiles capped at 19", async ({
  page,
}) => {
  const env = await setupRoutes(page);
  for (const [routeName, key, selector] of [
    ["device", "device", "#tracking-map"],
    ["tracks", "tracks", "#track-browser-map"],
    ["share", "share", "#public-share-map"],
  ]) {
    env.requestedTileZooms.length = 0;
    await page.goto(env.url(routeName));
    await expect(page.locator(selector)).toHaveClass(/leaflet-container/);
    const info = await page.evaluate((mapKey) => {
      const view = globalThis.__testMapViews[mapKey];
      view.map.setView([47.8561, 12.3468], 22, { animate: false });
      return {
        maxZoom: view.map.getMaxZoom(),
        zoom: view.map.getZoom(),
        tileMaxNative: view.tiles.options.maxNativeZoom,
        tileMaxZoom: view.tiles.options.maxZoom,
      };
    }, key);
    expect(info).toEqual({
      maxZoom: 22,
      zoom: 22,
      tileMaxNative: 19,
      tileMaxZoom: 22,
    });
    expect(env.requestedTileZooms.length).toBeGreaterThan(0);
    expect(Math.max(...env.requestedTileZooms)).toBeLessThanOrEqual(19);
  }
});

test("single cookie stores independent heights per map and resets selectively", async ({
  page,
}) => {
  const env = await setupRoutes(page);

  await page.goto(env.url("device"));
  await expect(page.locator("#tracking-map")).toHaveClass(/leaflet-container/);
  const handle = page.locator('[data-map-resize-for="tracking-map"]');
  await handle.scrollIntoViewIfNeeded();
  const initialBox = await page.locator("#tracking-map").boundingBox();
  const handleBox = await handle.boundingBox();
  await page.mouse.move(
    handleBox.x + handleBox.width / 2,
    handleBox.y + handleBox.height / 2,
  );
  await page.mouse.down();
  await page.mouse.move(
    handleBox.x + handleBox.width / 2,
    handleBox.y + handleBox.height / 2 - 160,
    { steps: 5 },
  );
  await page.mouse.up();
  const resizedDeviceBox = await page.locator("#tracking-map").boundingBox();
  const expectedDeviceHeight = Math.round(resizedDeviceBox.height);
  expect(expectedDeviceHeight).toBeLessThan(Math.round(initialBox.height));
  expect(expectedDeviceHeight).toBeGreaterThanOrEqual(220);

  let cookies = await page.context().cookies();
  let mapCookie = cookies.find((c) => c.name === "tracking_map_heights");
  expect(mapCookie).toBeTruthy();
  expect(mapCookie.path).toBe("/tracking-test/");
  expect(mapCookie.value).toBe(`device:${expectedDeviceHeight}`);

  await page.reload();
  await expect(page.locator("#tracking-map")).toHaveClass(/leaflet-container/);
  const reloadedDeviceBox = await page.locator("#tracking-map").boundingBox();
  expect(Math.round(reloadedDeviceBox.height)).toBe(expectedDeviceHeight);

  await page.goto(env.url("tracks"));
  await expect(page.locator("#track-browser-map")).toHaveClass(
    /leaflet-container/,
  );
  const tracksHandle = page.locator(
    '[data-map-resize-for="track-browser-map"]',
  );
  await tracksHandle.focus();
  await tracksHandle.press("ArrowDown");
  await tracksHandle.press("ArrowDown");
  const resizedTracksBox = await page
    .locator("#track-browser-map")
    .boundingBox();
  const expectedTracksHeight = Math.round(resizedTracksBox.height);

  cookies = await page.context().cookies();
  mapCookie = cookies.find((c) => c.name === "tracking_map_heights");
  expect(mapCookie.value).toBe(
    `device:${expectedDeviceHeight}|tracks:${expectedTracksHeight}`,
  );

  await page.goto(env.url("share"));
  await expect(page.locator("#public-share-map")).toHaveClass(
    /leaflet-container/,
  );
  const shareHandle = page.locator('[data-map-resize-for="public-share-map"]');
  await shareHandle.focus();
  await shareHandle.press("ArrowUp");
  const resizedShareBox = await page.locator("#public-share-map").boundingBox();
  const expectedShareHeight = Math.round(resizedShareBox.height);
  cookies = await page.context().cookies();
  mapCookie = cookies.find((c) => c.name === "tracking_map_heights");
  expect(mapCookie.value).toBe(
    `device:${expectedDeviceHeight}|share:${expectedShareHeight}|tracks:${expectedTracksHeight}`,
  );

  await page.goto(env.url("device"));
  await expect(page.locator("#tracking-map")).toHaveClass(/leaflet-container/);
  await page.locator('[data-map-resize-for="tracking-map"]').dblclick();
  const resetDeviceBox = await page.locator("#tracking-map").boundingBox();
  expect(Math.round(resetDeviceBox.height)).toBeCloseTo(
    Math.round(initialBox.height),
    0,
  );
  cookies = await page.context().cookies();
  mapCookie = cookies.find((c) => c.name === "tracking_map_heights");
  expect(mapCookie.value).toBe(
    `share:${expectedShareHeight}|tracks:${expectedTracksHeight}`,
  );

  await page.goto(env.url("tracks"));
  await expect(page.locator("#track-browser-map")).toHaveClass(
    /leaflet-container/,
  );
  await page.locator('[data-map-resize-for="track-browser-map"]').press("Home");
  await page.goto(env.url("share"));
  await expect(page.locator("#public-share-map")).toHaveClass(
    /leaflet-container/,
  );
  await page.locator('[data-map-resize-for="public-share-map"]').dblclick();
  cookies = await page.context().cookies();
  expect(
    cookies.find((c) => c.name === "tracking_map_heights"),
  ).toBeUndefined();
});

test("ignores malformed or out-of-range cookie entries without recovery", async ({
  page,
}) => {
  const env = await setupRoutes(page);
  await page.context().addCookies([
    {
      name: "tracking_map_heights",
      value: "device:abc|tracks:99999|share:50|bad!key:400",
      domain: "tracking.test",
      path: "/tracking-test/",
    },
  ]);
  await page.goto(env.url("device"));
  await expect(page.locator("#tracking-map")).toHaveClass(/leaflet-container/);
  const inlineStyle = await page
    .locator("#tracking-map")
    .evaluate((el) => el.style.height);
  expect(inlineStyle).toBe("");
});

test("all three maps toggle fullscreen overlay, restore height, and only device map shows Follow", async ({
  page,
}) => {
  const env = await setupRoutes(page);
  const assertFullscreenBounds = async (selector) => {
    const metrics = await page.evaluate((sel) => {
      const el = globalThis.document.querySelector(sel);
      const host = el.closest(".map-frame") || el;
      const toRect = (node) => {
        const r = node.getBoundingClientRect();
        return {
          x: Math.round(r.x),
          y: Math.round(r.y),
          left: Math.round(r.left),
          top: Math.round(r.top),
          right: Math.round(r.right),
          bottom: Math.round(r.bottom),
          width: Math.round(r.width),
          height: Math.round(r.height),
        };
      };
      const toggleEl = globalThis.document.querySelector(
        "[data-map-fullscreen-toggle]",
      );
      return {
        hostPosition: globalThis.getComputedStyle(host).position,
        hostRect: toRect(host),
        mapRect: toRect(el),
        toggleRect: toRect(toggleEl),
        viewport: {
          width: globalThis.window.innerWidth,
          height: globalThis.window.innerHeight,
        },
      };
    }, selector);

    const expectedRect = {
      x: 0,
      y: 0,
      left: 0,
      top: 0,
      right: metrics.viewport.width,
      bottom: metrics.viewport.height,
      width: metrics.viewport.width,
      height: metrics.viewport.height,
    };
    expect(metrics.hostPosition).toBe("fixed");
    expect(metrics.hostRect).toEqual(expectedRect);
    expect(metrics.mapRect).toEqual(expectedRect);
    expect(metrics.toggleRect.x).toBeGreaterThanOrEqual(0);
    expect(metrics.toggleRect.y).toBeGreaterThanOrEqual(0);
    expect(metrics.toggleRect.x + metrics.toggleRect.width).toBeLessThanOrEqual(
      metrics.viewport.width,
    );
    expect(
      metrics.toggleRect.y + metrics.toggleRect.height,
    ).toBeLessThanOrEqual(metrics.viewport.height);
  };

  for (const [routeName, key, selector, hasFollow] of [
    ["device", "device", "#tracking-map", true],
    ["tracks", "tracks", "#track-browser-map", false],
    ["share", "share", "#public-share-map", false],
  ]) {
    await page.goto(env.url(routeName));
    await expect(page.locator(selector)).toHaveClass(/leaflet-container/);

    const handle = page.locator(`[data-map-resize-for="${selector.slice(1)}"]`);
    await handle.focus();
    await handle.press("ArrowDown");
    const beforeBox = await page.locator(selector).boundingBox();
    const expectedHeight = Math.round(beforeBox.height);
    const cookieBefore = (await page.context().cookies()).find(
      (c) => c.name === "tracking_map_heights",
    )?.value;
    expect(cookieBefore).toContain(`${key}:${expectedHeight}`);

    await page.evaluate(() => globalThis.window.scrollTo(0, 200));

    const toggle = page.locator("[data-map-fullscreen-toggle]");
    await expect(toggle).toBeVisible();
    await expect(toggle).toHaveAttribute("aria-pressed", "false");
    await expect(page.locator("[data-map-fullscreen-follow]")).toHaveCount(
      hasFollow ? 1 : 0,
    );
    if (hasFollow) {
      await expect(page.locator("[data-map-fullscreen-follow]")).toBeHidden();
    }

    // Open and close via toggle button click.
    await toggle.click();
    await expect(toggle).toHaveAttribute("aria-pressed", "true");
    await expect(page.locator("body")).toHaveClass(/\bhas-map-fullscreen\b/);
    await assertFullscreenBounds(selector);
    if (hasFollow) {
      await expect(page.locator("[data-map-fullscreen-follow]")).toBeVisible();
    } else {
      await expect(page.locator("[data-map-fullscreen-follow]")).toHaveCount(0);
    }

    await toggle.click();
    await expect(toggle).toHaveAttribute("aria-pressed", "false");
    await expect(page.locator("body")).not.toHaveClass(
      /\bhas-map-fullscreen\b/,
    );
    const afterClickBox = await page.locator(selector).boundingBox();
    expect(Math.round(afterClickBox.height)).toBe(expectedHeight);
    expect(
      (await page.context().cookies()).find(
        (c) => c.name === "tracking_map_heights",
      )?.value,
    ).toBe(cookieBefore);

    // Re-open and close via Escape.
    await toggle.click();
    await expect(toggle).toHaveAttribute("aria-pressed", "true");
    await assertFullscreenBounds(selector);

    await page.keyboard.press("Escape");
    await expect(toggle).toHaveAttribute("aria-pressed", "false");
    await expect(page.locator("body")).not.toHaveClass(
      /\bhas-map-fullscreen\b/,
    );
    const afterEscapeBox = await page.locator(selector).boundingBox();
    expect(Math.round(afterEscapeBox.height)).toBe(expectedHeight);
    expect(
      (await page.context().cookies()).find(
        (c) => c.name === "tracking_map_heights",
      )?.value,
    ).toBe(cookieBefore);
  }
});
