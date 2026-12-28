import { test, expect } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { readFileSync, mkdirSync } from "node:fs";
import { resolve } from "node:path";

test.use({ timezoneId: "UTC" });

const track = (id, hour) => ({
  id,
  start_at: `2026-10-22T${hour}:00:00.125Z`,
  end_at: `2026-10-22T${hour}:10:00.875Z`,
  status: "confirmed",
  revision: 1,
});

async function prepareNavigation(page, locale = "en") {
  const html = execFileSync(
    "php",
    [
      "-r",
      String.raw`
require 'vendor/autoload.php';
$view = new TrackingPlatform\Shared\View\View(__DIR__ . '/source/templates', $argv[1]);
$now = new DateTimeImmutable('2026-10-22T12:00:00Z');
$device = new TrackingPlatform\Devices\DeviceRecord(1, 'dev_navigation', 1, null, 'Navigation tracker', null, $now, null, null, $now, $now);
$overview = ['voltage' => null, 'position' => null, 'warnings' => [], 'warning_count' => 0, 'warning_rank' => 0];
echo $view->page('Navigation tracker', 'devices/detail', ['device' => $device, 'status' => 'online', 'overview' => $overview, 'can_manage' => false, 'pending' => null, 'refresh_action' => 'index.php?route=api/v1/web/devices/dev_navigation/detail']);
`,
      locale,
    ],
    { encoding: "utf8" },
  );
  const state = {
    latest: track("trp_latest", "11"),
    neighbor: track("trp_older", "10"),
    historyStatus: 200,
    detailStatus: 500,
    detailCalls: 0,
    emptyHistory: false,
    positions: [
      { id: "pos_a", latitude: 48, longitude: 13 },
      { id: "pos_b", latitude: 48.1, longitude: 13.1 },
    ],
    calls: [],
    historyCalls: [],
    hold: null,
    release: null,
  };
  await page.route("https://tile.openstreetmap.org/**", (route) =>
    route.abort(),
  );
  await page.route("http://tracking.test/**", async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname.replace(/^\//, "");
    if (path.startsWith("assets/")) {
      await route.fulfill({
        contentType: path.endsWith(".css")
          ? "text/css"
          : path.endsWith(".png")
            ? "image/png"
            : "text/javascript",
        body: readFileSync(resolve("source", path)),
      });
      return;
    }
    const name = url.searchParams.get("route") || "";
    if (name.endsWith("/tracks") || name.endsWith("/track-neighbor")) {
      state.calls.push({
        endpoint: name,
        anchor: url.searchParams.get("anchor"),
        direction: url.searchParams.get("direction"),
      });
      const payload = name.endsWith("/tracks")
        ? { success: true, tracks: state.latest ? [state.latest] : [] }
        : { success: true, track: state.neighbor };
      if (state.hold === "metadata") {
        await new Promise((done) => {
          state.release = done;
        });
        state.hold = null;
      }
      await route.fulfill({ json: payload });
      return;
    }
    if (name.endsWith("/history")) {
      state.historyCalls.push(Object.fromEntries(url.searchParams));
      const status = state.historyStatus;
      const empty = state.emptyHistory;
      if (state.hold === "history") {
        await new Promise((done) => {
          state.release = done;
        });
        state.hold = null;
      }
      await route.fulfill({
        status,
        json: {
          success: status === 200,
          positions: empty ? [] : state.positions,
          boundaries: [],
          timezone_valid: true,
        },
      });
      return;
    }
    if (name.endsWith("/detail")) {
      state.detailCalls += 1;
      await route.fulfill({
        status: state.detailStatus,
        json: {
          success: state.detailStatus === 200,
          status: "online",
          position: null,
          last_contact_at: null,
          pending: { state: "pending" },
          status_html: "",
          content_html: "",
        },
      });
      return;
    }
    await route.fulfill({ contentType: "text/html", body: html });
  });
  await page.goto("http://tracking.test/");
  await expect(page.locator("#tracking-map")).toHaveClass(/leaflet-container/);
  await expect(
    page.locator(
      ".device-detail-nav a[href*='%2Fmap'], .device-detail-nav a[href*='%2Fkarte']",
    ),
  ).toHaveCount(0);
  await expect(page.locator("[data-follow-mode]")).toBeChecked();
  return state;
}

test("detail Home selects latest; left is newer and right older; edges retain selection", async ({
  page,
}) => {
  const state = await prepareNavigation(page);
  const group = page.getByRole("group", { name: "Track navigation" });
  expect(await group.getByRole("button").allTextContents()).toEqual([
    "<<",
    "⌂",
    ">>",
  ]);
  await expect(
    group.getByRole("button", { name: "Last track" }),
  ).toHaveAttribute("title", "Last track");
  await group.getByRole("button", { name: "Last track" }).click();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
  expect(state.historyCalls.at(-1).from).toBe(state.latest.start_at);
  expect(state.historyCalls.at(-1).to).toBe(state.latest.end_at);
  await group.getByRole("button", { name: "Older track" }).click();
  await expect(page.locator('[name="from"]')).toHaveValue(/T10:00:00.125$/);
  expect(state.calls.at(-1)).toMatchObject({
    anchor: "trp_latest",
    direction: "older",
  });
  state.neighbor = track("trp_latest", "11");
  await group.getByRole("button", { name: "Newer track" }).click();
  await expect(page.locator('[name="from"]')).toHaveValue(/T11:00:00.125$/);
  expect(state.calls.at(-1)).toMatchObject({
    anchor: "trp_older",
    direction: "newer",
  });
  state.neighbor = null;
  await group.getByRole("button", { name: "Newer track" }).click();
  await expect(page.locator("[data-map-track-navigation-empty]")).toHaveText(
    "No newer track available.",
  );
  await expect(page.locator("[data-map-track-navigation-empty]")).toBeVisible();
  await expect(page.locator('[name="from"]')).toHaveValue(/T11:00:00.125$/);
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  state.latest = track("trp_arrival", "12");
  await group.getByRole("button", { name: "Last track" }).click();
  await expect(page.locator('[name="from"]')).toHaveValue(/T12:00:00.125$/);
  await expect(page.locator("[data-map-track-navigation-empty]")).toBeHidden();
});

test("failed history cannot advance cursor; first arrow and successful custom ranges start from latest", async ({
  page,
}) => {
  const state = await prepareNavigation(page, "de");
  await page.getByRole("button", { name: "Älterer Track" }).click();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  expect(state.calls.at(-1)).toMatchObject({ anchor: null, direction: null });
  await page.locator("[data-follow-mode]").check();
  state.historyStatus = 500;
  await page.getByRole("button", { name: "Älterer Track" }).click();
  await expect(page.locator("[data-map-error]")).toBeVisible();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  await expect(page.locator('[name="from"]')).toHaveValue(/T11:00:00.125$/);
  await expect(page.locator('[name="to"]')).toHaveValue(/T11:10:00.875$/);
  await expect(page.locator("[data-follow-mode]")).toBeChecked();
  state.historyStatus = 200;
  await page.getByRole("button", { name: "Älterer Track" }).click();
  await expect(page.locator("[data-map-error]")).toBeHidden();
  await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
  expect(state.calls.at(-1)).toMatchObject({ anchor: "trp_latest" });
  state.emptyHistory = true;
  await page.getByRole("button", { name: "Heute", exact: true }).click();
  await expect(page.locator("[data-map-history-empty]")).toBeVisible();
  await expect(page.locator("[data-map-error]")).toBeHidden();
  state.emptyHistory = false;
  await page.getByRole("button", { name: "Neuerer Track" }).click();
  await expect(page.locator('[name="from"]')).toHaveValue(/T11:00:00.125$/);
  expect(state.calls.at(-1)).toMatchObject({ anchor: null, direction: null });
  state.neighbor = null;
  await page.getByRole("button", { name: "Älterer Track" }).click();
  await expect(page.locator("[data-map-track-navigation-empty]")).toHaveText(
    "Kein älterer Track vorhanden.",
  );
});

for (const locale of ["de", "en"]) {
  test(`incomplete tracks show a localized empty state and remain navigable (${locale})`, async ({
    page,
  }) => {
    const state = await prepareNavigation(page, locale);
    const home = page.locator("[data-history-last-track]");
    const older = page.locator("[data-history-track-older]");
    const empty = page.locator("[data-map-track-range-empty]");
    const cases = [
      { id: "trp_null_both", start_at: null, end_at: null },
      { ...track("trp_null_start", "10"), start_at: null },
      { ...track("trp_null_end", "10"), end_at: null },
    ];
    for (const incomplete of cases) {
      await home.click();
      await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
      await page.locator("[data-follow-mode]").check();
      const requestsBefore = state.historyCalls.length;
      // Home and the arrows use the same nullable-track display rule.
      if (incomplete.start_at === null && incomplete.end_at === null) {
        state.latest = incomplete;
        await home.click();
      } else {
        state.neighbor = incomplete;
        await older.click();
      }
      await expect(empty).toBeVisible();
      await expect(empty).toContainText(
        locale === "de" ? "Weiterblättern ist möglich." : "continue browsing.",
      );
      await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
      await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(0);
      await expect(page.locator(".map-boundary-icon")).toHaveCount(0);
      await expect(page.locator("[data-map-error]")).toBeHidden();
      await expect(page.locator("[data-map-history-empty]")).toBeHidden();
      expect(state.historyCalls).toHaveLength(requestsBefore);
      await expect(page.locator('[name="from"]')).toHaveValue(
        incomplete.start_at === null ? "" : "2026-10-22T10:00:00.125",
      );
      await expect(page.locator('[name="to"]')).toHaveValue(
        incomplete.end_at === null ? "" : "2026-10-22T10:10:00.875",
      );
      state.neighbor = track("trp_after_empty", "09");
      await older.click();
      await expect(page.locator('[name="from"]')).toHaveValue(/T09:00:00.125$/);
      await expect(empty).toBeHidden();
      await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
      expect(state.calls.at(-1)).toMatchObject({
        anchor: incomplete.id,
        direction: "older",
      });
      state.latest = track("trp_latest", "11");
    }
    state.neighbor = { ...track("trp_bad_date", "10"), start_at: "invalid" };
    await older.click();
    await expect(page.locator("[data-map-error]")).toBeVisible();
    await expect(page.locator('[name="from"]')).toHaveValue(/T09:00:00.125$/);
    await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
    state.neighbor = track("trp_older_valid", "08");
    await older.click();
    await expect(page.locator('[name="from"]')).toHaveValue(/T08:00:00.125$/);
    expect(state.calls.at(-1).anchor).toBe("trp_after_empty");
  });
}

test("track selection fits after manual movement and live positions do not steal its view", async ({
  page,
}) => {
  await prepareNavigation(page);
  const boundariesInsideMap = () =>
    page.locator(".map-boundary-icon").evaluateAll((markers) => {
      const map = globalThis.document
        .querySelector("#tracking-map")
        .getBoundingClientRect();
      return markers.map((marker) => {
        const rect = marker.getBoundingClientRect();
        return (
          rect.left >= map.left &&
          rect.right <= map.right &&
          rect.top >= map.top &&
          rect.bottom <= map.bottom
        );
      });
    });
  await page.locator("[data-history-last-track]").click();
  await expect.poll(boundariesInsideMap).toEqual([true, true]);
  await page.evaluate(() => {
    globalThis.TrackingMap.updateLatest({
      status: "online",
      last_contact_at: null,
      pending: null,
      position: {
        latitude: -33,
        longitude: 151,
        measured_at: "2026-10-22T12:00:00.000Z",
      },
    });
  });
  await expect.poll(boundariesInsideMap).toEqual([true, true]);
  await page.locator("[data-follow-mode]").check();
  await page.evaluate(() => {
    globalThis.TrackingMap.updateLatest({
      status: "online",
      last_contact_at: null,
      pending: null,
      position: {
        latitude: -33.1,
        longitude: 151.1,
        measured_at: "2026-10-22T12:00:10.000Z",
      },
    });
  });
  await expect.poll(boundariesInsideMap).toEqual([false, false]);
  await page.locator("#tracking-map").scrollIntoViewIfNeeded();
  const map = await page.locator("#tracking-map").boundingBox();
  await page.mouse.move(map.x + map.width / 2, map.y + map.height / 2);
  await page.mouse.down();
  await page.mouse.move(map.x + map.width / 2 + 80, map.y + map.height / 2, {
    steps: 8,
  });
  await page.mouse.up();
  await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
  await page.locator("[data-history-track-older]").click();
  await expect(page.locator('[name="from"]')).toHaveValue(/T10:00:00.125$/);
  await expect.poll(boundariesInsideMap).toEqual([true, true]);
  await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
});

test("a late failed track request cannot replace a newer successful Today selection", async ({
  page,
}) => {
  const state = await prepareNavigation(page);
  await page.getByRole("button", { name: "Last track" }).click();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  state.historyStatus = 500;
  state.hold = "history";
  await page.getByRole("button", { name: "Older track" }).click();
  await expect.poll(() => typeof state.release).toBe("function");
  state.historyStatus = 200;
  state.emptyHistory = true;
  state.hold = null;
  await page.getByRole("button", { name: "Today", exact: true }).click();
  await expect(page.locator("[data-map-history-empty]")).toBeVisible();
  state.release();
  await expect(page.locator("[data-map-error]")).toBeHidden();
  state.emptyHistory = false;
  await page.getByRole("button", { name: "Newer track" }).click();
  await expect(page.locator('[name="from"]')).toHaveValue(/T11:00:00.125$/);
  expect(state.calls.at(-1)).toMatchObject({ anchor: null, direction: null });
});

const refreshDetailMap = (page) =>
  page.evaluate(() =>
    globalThis.TrackingMap.updateLatest({
      status: "online",
      last_contact_at: null,
      pending: { state: "pending" },
      position: null,
    }),
  );

for (const locale of ["de", "en"]) {
  test(`growing provisional track refreshes without stealing camera or follow mode (${locale})`, async ({
    page,
  }) => {
    await page.setViewportSize(
      locale === "de"
        ? { width: 390, height: 844 }
        : { width: 1440, height: 900 },
    );
    const state = await prepareNavigation(page, locale);
    state.latest = { ...state.latest, revision: 1, status: "provisional" };
    await page.locator("[data-history-last-track]").click();
    await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
    await page.locator("#tracking-map").scrollIntoViewIfNeeded();
    const box = await page.locator("#tracking-map").boundingBox();
    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width / 2 + 70, box.y + box.height / 2, {
      steps: 10,
    });
    await page.mouse.up();
    await page.waitForTimeout(600);
    await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
    const before = await page
      .locator(".map-boundary-icon")
      .first()
      .boundingBox();
    const beforeMap = await page.locator("#tracking-map").boundingBox();
    state.latest = {
      ...state.latest,
      revision: 2,
      end_at: "2026-10-22T11:11:00.875Z",
    };
    state.positions.push({ id: "pos_c", latitude: 48.2, longitude: 13.2 });
    const count = state.historyCalls.length;
    await refreshDetailMap(page);
    expect(state.historyCalls.length).toBe(count + 1);
    expect(state.historyCalls.at(-1).to).toBe(state.latest.end_at);
    await expect(page.locator('[name="to"]')).toHaveValue(
      "2026-10-22T11:11:00.875",
    );
    const after = await page
      .locator(".map-boundary-icon")
      .first()
      .boundingBox();
    const afterMap = await page.locator("#tracking-map").boundingBox();
    expect(
      Math.abs(after.x - afterMap.x - (before.x - beforeMap.x)),
    ).toBeLessThanOrEqual(1);
    expect(
      Math.abs(after.y - afterMap.y - (before.y - beforeMap.y)),
    ).toBeLessThanOrEqual(1);
    await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
    await page.locator("[data-follow-mode]").check();
    state.latest = {
      ...state.latest,
      revision: 3,
      end_at: "2026-10-22T11:12:00.875Z",
    };
    state.positions.push({ id: "pos_d", latitude: 48.3, longitude: 13.3 });
    await refreshDetailMap(page);
    await expect(page.locator("[data-follow-mode]")).toBeChecked();
    await expect(page.locator('[name="to"]')).toHaveValue(
      "2026-10-22T11:12:00.875",
    );
    await expect(page.locator("[data-map-error]")).toBeHidden();
    mkdirSync(resolve("tests/_artifacts/incremental"), { recursive: true });
    await page.screenshot({
      path: resolve(`tests/_artifacts/incremental/growing-track-${locale}.png`),
      fullPage: true,
    });
  });
}

test("one automatic track request stays serial and cannot replace a newer Today selection", async ({
  page,
}) => {
  const state = await prepareNavigation(page);
  state.latest = { ...state.latest, revision: 1, status: "provisional" };
  await page.locator("[data-history-last-track]").click();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  state.latest = {
    ...state.latest,
    revision: 2,
    end_at: "2026-10-22T11:11:00.875Z",
  };
  state.hold = "metadata";
  const calls = state.calls.length;
  const first = refreshDetailMap(page);
  await expect.poll(() => typeof state.release).toBe("function");
  await refreshDetailMap(page);
  expect(state.calls.length).toBe(calls + 1);
  const release = state.release;
  state.hold = null;
  state.emptyHistory = true;
  await page.getByRole("button", { name: "Today", exact: true }).click();
  await expect(page.locator("[data-map-history-empty]")).toBeVisible();
  const to = await page.locator('[name="to"]').inputValue();
  release();
  await first;
  await expect(page.locator('[name="to"]')).toHaveValue(to);
  await expect(page.locator("[data-map-history-empty]")).toBeVisible();
  await expect(page.locator("[data-map-error]")).toBeHidden();
});

test("editing a custom range cancels an automatic growing-track response", async ({
  page,
}) => {
  const state = await prepareNavigation(page);
  state.latest = { ...state.latest, revision: 1, status: "provisional" };
  await page.locator("[data-history-last-track]").click();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  state.latest = {
    ...state.latest,
    revision: 2,
    end_at: "2026-10-22T11:11:00.875Z",
  };
  state.hold = "history";
  const refreshing = refreshDetailMap(page);
  await expect.poll(() => typeof state.release).toBe("function");
  const release = state.release;
  await page.locator('[name="from"]').fill("2026-10-22T09:00:00.125");
  state.hold = null;
  release();
  await refreshing;
  await expect(page.locator('[name="from"]')).toHaveValue(
    "2026-10-22T09:00:00.125",
  );
  await expect(page.locator('[name="to"]')).toHaveValue(
    "2026-10-22T11:10:00.875",
  );
  const calls = state.calls.length;
  await refreshDetailMap(page);
  expect(state.calls.length).toBe(calls);
  await expect(page.locator("[data-map-error]")).toBeHidden();
});

test("detail refresh waits for growing-track requests before scheduling the next cycle", async ({
  page,
}) => {
  await page.clock.install();
  const state = await prepareNavigation(page);
  state.latest = { ...state.latest, revision: 1, status: "provisional" };
  await page.locator("[data-history-last-track]").click();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  state.detailStatus = 200;
  state.latest = {
    ...state.latest,
    revision: 2,
    end_at: "2026-10-22T11:11:00.875Z",
  };
  state.hold = "metadata";
  await page.clock.runFor(10000);
  await expect.poll(() => typeof state.release).toBe("function");
  const count = state.detailCalls;
  await expect(page.locator("[data-device-live]")).toHaveAttribute(
    "data-live-inflight",
    "true",
  );
  await page.clock.runFor(5000);
  expect(state.detailCalls).toBe(count);
  state.hold = null;
  state.release();
  await expect(page.locator("[data-device-live]")).toHaveAttribute(
    "data-live-inflight",
    "false",
  );
  await expect(page.locator('[name="to"]')).toHaveValue(
    "2026-10-22T11:11:00.875",
  );
  await page.clock.runFor(10000);
  await expect.poll(() => state.detailCalls).toBe(count + 1);
});

test("automatic latest metadata keeps a deliberately selected historical track", async ({
  page,
}) => {
  const state = await prepareNavigation(page);
  state.latest = { ...state.latest, revision: 1, status: "provisional" };
  state.neighbor = { ...state.neighbor, revision: 1, status: "provisional" };
  await page.locator("[data-history-last-track]").click();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  await page.getByRole("button", { name: "Older track" }).click();
  await expect(page.locator('[name="from"]')).toHaveValue(
    "2026-10-22T10:00:00.125",
  );
  const histories = state.historyCalls.length;
  state.latest = {
    ...state.latest,
    revision: 2,
    end_at: "2026-10-22T11:11:00.875Z",
  };
  await refreshDetailMap(page);
  expect(state.historyCalls.length).toBe(histories);
  await expect(page.locator('[name="from"]')).toHaveValue(
    "2026-10-22T10:00:00.125",
  );
});

for (const [locale, expectedLabel, todayLabel] of [
  ["de", "Folgen", "Heute"],
  ["en", "Follow", "Today"],
]) {
  test(`follow checkbox sits right of Today with concise label (${locale})`, async ({
    page,
  }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await prepareNavigation(page, locale);
    const todayBtn = page.getByRole("button", {
      name: todayLabel,
      exact: true,
    });
    const followLabel = page.locator("label.checkbox-row", {
      has: page.locator("[data-follow-mode]"),
    });
    await expect(followLabel).toHaveText(
      new RegExp(`^\\s*${expectedLabel}\\s*$`),
    );
    const orderOk = await page.evaluate(() => {
      const today = globalThis.document.querySelector("[data-history-today]");
      const label = globalThis.document
        .querySelector("[data-follow-mode]")
        ?.closest("label.checkbox-row");
      return Boolean(today && label && today.nextElementSibling === label);
    });
    await expect(followLabel).toHaveClass(/\bbutton\b/);
    await expect(followLabel).toHaveClass(/\bdanger\b/);
    expect(orderOk).toBe(true);
    for (const width of [1440, 768, 390]) {
      await page.setViewportSize({ width, height: 900 });
      const todayBox = await todayBtn.boundingBox();
      const followBox = await followLabel.boundingBox();
      expect(followBox.x).toBeGreaterThanOrEqual(
        todayBox.x + todayBox.width - 1,
      );
      expect(Math.abs(followBox.height - todayBox.height)).toBeLessThanOrEqual(
        2,
      );
      expect(
        Math.abs(
          followBox.y +
            followBox.height / 2 -
            (todayBox.y + todayBox.height / 2),
        ),
      ).toBeLessThanOrEqual(4);
    }
  });
}

test("initial position uses zoom 18 and follow extends only provisional tracks to live position", async ({
  page,
}) => {
  await page.addInitScript(() => {
    let leaflet;
    Object.defineProperty(globalThis, "L", {
      configurable: true,
      get: () => leaflet,
      set: (value) => {
        leaflet = value;
        const create = value.map;
        value.map = (...args) => {
          const map = create(...args);
          globalThis.__auditMap = map;
          return map;
        };
      },
    });
  });
  const state = await prepareNavigation(page, "en");
  // Confirmed track initially on page load; live position arrives after track.end_at.
  const confirmedEnd = state.latest.end_at;
  const livePos1 = {
    latitude: 48.105,
    longitude: 13.105,
    measured_at: "2026-10-22T11:15:00.000Z",
  };
  await page.evaluate(
    (pos) =>
      globalThis.TrackingMap.updateLatest({
        status: "online",
        last_contact_at: pos.measured_at,
        pending: null,
        position: pos,
      }),
    livePos1,
  );
  await expect
    .poll(() => page.evaluate(() => globalThis.__auditMap.getZoom()))
    .toBe(18);
  await expect(page.locator("[data-follow-mode]")).toBeChecked();
  // Confirmed track must NOT be extended to livePos1.measured_at.
  expect(state.historyCalls.at(-1).to).toBe(confirmedEnd);
  await expect(page.locator('[name="to"]')).toHaveValue(
    "2026-10-22T11:10:00.875",
  );

  // Switch to a new provisional track; follow automatically picks it up and extends to livePos2.
  const provisionalTrack = {
    id: "trp_live",
    start_at: "2026-10-22T11:20:00.000Z",
    end_at: "2026-10-22T11:25:00.000Z",
    status: "provisional",
    revision: 1,
  };
  const livePos2 = {
    latitude: 48.11,
    longitude: 13.11,
    measured_at: "2026-10-22T11:27:30.000Z",
  };
  state.latest = provisionalTrack;
  state.positions = [
    { id: "pos_1", latitude: 48.108, longitude: 13.108 },
    { id: "pos_2", latitude: 48.11, longitude: 13.11 },
  ];
  await page.evaluate(
    (pos) =>
      globalThis.TrackingMap.updateLatest({
        status: "online",
        last_contact_at: pos.measured_at,
        pending: { state: "pending" },
        position: pos,
      }),
    livePos2,
  );
  await expect
    .poll(() => state.historyCalls.at(-1)?.to)
    .toBe(livePos2.measured_at);
  await expect(page.locator('[name="from"]')).toHaveValue(
    /^2026-10-22T11:20(:00(\.000)?)?$/,
  );
  await expect(page.locator('[name="to"]')).toHaveValue(
    /^2026-10-22T11:27:30(\.000)?$/,
  );
  await expect
    .poll(() => page.evaluate(() => globalThis.__auditMap.getZoom()))
    .toBe(18);

  // Pan away manually (unchecks follow), then re-check follow -> centers immediately and picks up newer track.
  await page.evaluate(() => {
    globalThis.__auditMap.panTo([48.0, 13.0], { animate: false });
  });
  await page.locator("#tracking-map").scrollIntoViewIfNeeded();
  const box = await page.locator("#tracking-map").boundingBox();
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await page.mouse.down();
  await page.mouse.move(box.x + box.width / 2 + 80, box.y + box.height / 2, {
    steps: 8,
  });
  await page.mouse.up();
  await expect(page.locator("[data-follow-mode]")).not.toBeChecked();
  const movedCenter = await page.evaluate(() => {
    const c = globalThis.__auditMap.getCenter();
    return { lat: c.lat, lng: c.lng };
  });
  expect(Math.abs(movedCenter.lat - livePos2.latitude)).toBeGreaterThan(0.001);

  state.latest = {
    ...provisionalTrack,
    revision: 2,
    end_at: "2026-10-22T11:26:00.000Z",
  };
  await page.locator("[data-follow-mode]").check();
  await expect
    .poll(() =>
      page.evaluate(() => {
        const c = globalThis.__auditMap.getCenter();
        return Math.abs(c.lat - 48.11) + Math.abs(c.lng - 13.11);
      }),
    )
    .toBeLessThan(0.0005);
  await expect(page.locator('[name="to"]')).toHaveValue(
    /^2026-10-22T11:27:30(\.000)?$/,
  );
  await expect(page.locator("[data-map-error]")).toBeHidden();
});

test("fullscreen overlay preserves track, zoom, and bidirectionally syncs Follow", async ({
  page,
}) => {
  await page.addInitScript(() => {
    let leaflet;
    Object.defineProperty(globalThis, "L", {
      configurable: true,
      get: () => leaflet,
      set: (value) => {
        leaflet = value;
        const create = value.map;
        value.map = (...args) => {
          const map = create(...args);
          globalThis.__fsAuditMap = map;
          return map;
        };
      },
    });
  });
  await page.setViewportSize({ width: 1280, height: 800 });
  await prepareNavigation(page, "de");
  const livePos = {
    latitude: 48.105,
    longitude: 13.105,
    measured_at: "2026-10-22T11:15:00.000Z",
  };
  await page.evaluate(
    (pos) =>
      globalThis.TrackingMap.updateLatest({
        status: "online",
        last_contact_at: pos.measured_at,
        pending: null,
        position: pos,
      }),
    livePos,
  );
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  await expect
    .poll(() => page.evaluate(() => globalThis.__fsAuditMap.getZoom()))
    .toBe(18);
  await expect(page.locator("[data-follow-mode]")).toBeChecked();

  const toggle = page.locator("[data-map-fullscreen-toggle]");
  const fsFollow = page.locator("[data-map-fullscreen-follow]");
  await toggle.click();
  await expect(toggle).toHaveAttribute("aria-pressed", "true");
  await expect(fsFollow).toBeVisible();
  await expect(fsFollow).toBeChecked();
  await expect(page.locator("[data-follow-mode]")).toBeChecked();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
  await expect
    .poll(() => page.evaluate(() => globalThis.__fsAuditMap.getZoom()))
    .toBe(18);

  // Dragging inside fullscreen disables BOTH Follow checkboxes.
  await page.mouse.move(640, 400);
  await page.mouse.down();
  await page.mouse.move(740, 400, { steps: 8 });
  await page.mouse.up();
  await expect(fsFollow).not.toBeChecked();
  await expect(page.locator("[data-follow-mode]")).not.toBeChecked();

  // Re-checking Follow inside fullscreen syncs main checkbox and re-centers immediately.
  await fsFollow.check();
  await expect(page.locator("[data-follow-mode]")).toBeChecked();
  await expect
    .poll(() =>
      page.evaluate(() => {
        const c = globalThis.__fsAuditMap.getCenter();
        return Math.abs(c.lat - 48.105) + Math.abs(c.lng - 13.105);
      }),
    )
    .toBeLessThan(0.0005);

  // Closing via Escape retains Follow and displayed track.
  await page.keyboard.press("Escape");
  await expect(toggle).toHaveAttribute("aria-pressed", "false");
  await expect(page.locator("[data-follow-mode]")).toBeChecked();
  await expect(page.locator(".leaflet-overlay-pane path")).toHaveCount(1);
});
