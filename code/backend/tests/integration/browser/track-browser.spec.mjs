import { expect, test } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { mkdirSync, readFileSync } from "node:fs";
import { resolve } from "node:path";

const backendRoot = process.cwd();
const deviceId = "dev_track_browser_test";
const localDate = "2026-11-14";

test.use({ locale: "en-US", timezoneId: "Europe/Berlin" });

function phpString(value) {
  return "'" + value.replaceAll("\\", "\\\\").replaceAll("'", "\\'") + "'";
}

function renderTracksPage() {
  const autoload = resolve(backendRoot, "vendor/autoload.php");
  const templates = resolve(backendRoot, "source/templates");
  const lines = [
    "require " + phpString(autoload) + ";",
    "$now = new \\DateTimeImmutable('2026-11-14T12:00:00Z');",
    "$device = new \\TrackingPlatform\\Devices\\DeviceRecord(1, " +
      phpString(deviceId) +
      ", 1, null, 'Track browser test', null, $now, null, null, $now, $now);",
    "$view = new \\TrackingPlatform\\Shared\\View\\View(" +
      phpString(templates) +
      ", 'en');",
    "$data = ['device' => $device, 'tracks' => [], 'has_more' => false, 'offset' => 0, 'page_action' => 'en/devices/' . " +
      phpString(deviceId) +
      " . '/tracks', 'pending' => null, 'csrf' => 'csrf-track-test', 'can_manage' => true, 'initial_day' => '2026-11-14', 'initial_track' => null, 'initial_start' => null];",
    "echo $view->page('Tracks', 'tracking/tracks', $data, ['authenticated' => true, 'operator' => false, 'csrf' => 'csrf-track-test', 'logout_action' => 'index.php?route=logout']);",
  ];
  return execFileSync("php", ["-r", lines.join("\n")], {
    cwd: backendRoot,
    encoding: "utf8",
  });
}

function makeTrack(id, start, end, revision = 1) {
  return {
    id,
    start_at: start,
    end_at: end,
    status: "confirmed",
    revision,
    first_position_id: pointId(id, 1),
    last_position_id: pointId(id, 4),
  };
}

function pointId(trackId, index) {
  let seed = 1;
  for (const character of trackId) {
    seed = (seed * 31 + character.charCodeAt(0)) % 100_000_000;
  }
  return seed * 10 + index;
}

function makePoints(trackId, rows = 4) {
  return Array.from({ length: rows }, (_, index) => ({
    id: pointId(trackId, index + 1),
    latitude: 48 + index * 0.01,
    longitude: 13 + index * 0.01,
    measured_at: `2026-11-14T12:0${index}:00.000Z`,
  }));
}

function makeState() {
  const tracksByDay = new Map([
    [
      "2026-11-12",
      [
        makeTrack(
          "trp_dec12",
          "2026-11-12T23:50:00.000Z",
          "2026-11-13T00:10:00.000Z",
        ),
      ],
    ],
    [
      localDate,
      [
        makeTrack(
          "trp_open",
          "2026-11-14T12:00:00.000Z",
          "2026-11-14T12:10:00.000Z",
        ),
        ...Array.from({ length: 119 }, (_, index) =>
          makeTrack(
            `trp_${String(index + 1).padStart(3, "0")}`,
            `2026-11-14T${String(10 + Math.floor(index / 60)).padStart(2, "0")}:${String(index % 60).padStart(2, "0")}:00.000Z`,
            `2026-11-14T${String(10 + Math.floor(index / 60)).padStart(2, "0")}:${String(index % 60).padStart(2, "0")}:30.000Z`,
          ),
        ),
      ],
    ],
  ]);
  return {
    tracksByDay,
    pointsByTrack: new Map(),
    calendarDays: ["2026-11-12", localDate],
    dayCalls: [],
    dayBlocks: new Set(),
    dayReleases: new Map(),
    dayInFlight: 0,
    maxDayInFlight: 0,
    calendarCalls: [],
    mapCalls: [],
    mapResponses: [],
    mapBlocks: new Set(),
    mapReleases: new Map(),
    mapInFlight: 0,
    maxMapInFlight: 0,
    mapSourceCountByCall: new Map(),
    mapStatus: 200,
    editCalls: [],
    editStatus: 200,
    selectedOrderByMapCall: null,
    mapDeleteProtected: new Set(["trp_open"]),
  };
}

function visibleTracks(state, day) {
  return (state.tracksByDay.get(day) ?? [])
    .filter((track) => track.status !== "invalid")
    .sort(
      (a, b) =>
        b.start_at.localeCompare(a.start_at) || b.id.localeCompare(a.id),
    );
}

function precedingDay(state, day) {
  return (
    state.calendarDays
      .filter((value) => value < day && visibleTracks(state, value).length > 0)
      .at(-1) ?? null
  );
}

function followingDay(state, day) {
  return (
    state.calendarDays.find(
      (value) => value > day && visibleTracks(state, value).length > 0,
    ) ?? null
  );
}

async function prepare(page, options = {}) {
  const state = makeState();
  if (options.tracksByDay) state.tracksByDay = options.tracksByDay;
  if (options.calendarDays) state.calendarDays = options.calendarDays;
  if (options.pointsByTrack) state.pointsByTrack = options.pointsByTrack;
  if (options.mapDeleteProtected) {
    state.mapDeleteProtected = new Set(options.mapDeleteProtected);
  }

  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.route("https://tile.openstreetmap.org/**", (route) =>
    route.abort(),
  );
  await page.route("http://tracking.test/**", async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    const path = url.pathname.replace(/^\//, "");

    if (path.startsWith("assets/")) {
      const assetPath = resolve(backendRoot, "source", path);
      if (!assetPath.startsWith(resolve(backendRoot, "source/assets/"))) {
        await route.abort();
        return;
      }
      try {
        let body = readFileSync(assetPath);
        if (path.endsWith("track-browser.js")) {
          body = Buffer.concat([
            Buffer.from(
              "globalThis.L.map = ((factory) => function (...args) { const map = factory(...args); globalThis.__testTrackMap = map; return map; })(globalThis.L.map);\n",
            ),
            body,
          ]);
        }
        const contentType = path.endsWith(".css")
          ? "text/css; charset=utf-8"
          : path.endsWith(".js")
            ? "application/javascript; charset=utf-8"
            : undefined;
        await route.fulfill({ body, contentType });
      } catch {
        await route.fulfill({ status: 404, body: "not found" });
      }
      return;
    }

    if (path === "" || path === "index.php") {
      const routeName = url.searchParams.get("route") ?? "";
      const method = request.method();
      if (method === "GET" && url.searchParams.has("month")) {
        const requestedMonth = url.searchParams.get("month");
        state.calendarCalls.push(Object.fromEntries(url.searchParams));
        const activeDays = state.calendarDays.filter(
          (day) => visibleTracks(state, day).length > 0,
        );
        let month = requestedMonth;
        let monthDays = activeDays.filter((day) => day.startsWith(`${month}-`));
        if (monthDays.length === 0) {
          const fallbackDay =
            activeDays.filter((day) => day.slice(0, 7) <= month).at(-1) ??
            activeDays.find((day) => day.slice(0, 7) >= month) ??
            null;
          month = fallbackDay ? fallbackDay.slice(0, 7) : null;
          monthDays = month
            ? activeDays.filter((day) => day.startsWith(`${month}-`))
            : [];
        }
        const activeMonths = [
          ...new Set(activeDays.map((day) => day.slice(0, 7))),
        ].sort();
        const previousMonth = month
          ? (activeMonths.filter((entry) => entry < month).at(-1) ?? null)
          : null;
        const nextMonth = month
          ? (activeMonths.find((entry) => entry > month) ?? null)
          : null;
        await route.fulfill({
          json: {
            success: true,
            month,
            days: monthDays,
            previous_month: previousMonth,
            next_month: nextMonth,
          },
        });
        return;
      }
      if (
        method === "GET" &&
        (url.searchParams.has("date") ||
          routeName.endsWith("/day") ||
          routeName.endsWith("/track-day") ||
          routeName.endsWith("/tracks"))
      ) {
        const requestedDate = url.searchParams.get("date") ?? localDate;
        const offset = Number(url.searchParams.get("offset") ?? 0);
        const callNumber = state.dayCalls.length + 1;
        state.dayInFlight += 1;
        state.maxDayInFlight = Math.max(
          state.maxDayInFlight,
          state.dayInFlight,
        );
        state.dayCalls.push({
          date: requestedDate,
          offset,
          timezone: url.searchParams.get("timezone"),
        });
        try {
          if (state.dayBlocks.has(callNumber)) {
            await new Promise((release) => {
              state.dayReleases.set(callNumber, release);
            });
          }
          const activeDays = state.calendarDays.filter(
            (candidate) => visibleTracks(state, candidate).length > 0,
          );
          let date = requestedDate;
          let tracks = visibleTracks(state, date);
          if (tracks.length === 0) {
            date =
              activeDays
                .filter((candidate) => candidate < requestedDate)
                .at(-1) ??
              activeDays.find((candidate) => candidate >= requestedDate) ??
              null;
            tracks = date === null ? [] : visibleTracks(state, date);
          }
          const actualOffset = date === requestedDate ? offset : 0;
          await route.fulfill({
            json: {
              success: true,
              date,
              previous_day: date === null ? null : precedingDay(state, date),
              next_day: date === null ? null : followingDay(state, date),
              tracks: tracks.slice(actualOffset, actualOffset + 100),
              total: tracks.length,
              has_more: actualOffset + 100 < tracks.length,
              offset: actualOffset,
              invalid_tracks: 0,
            },
          });
        } finally {
          state.dayInFlight -= 1;
        }
        return;
      }
      if (method === "POST" && routeName.endsWith("/map")) {
        const body = request.postDataJSON();
        const id = routeName.split("/").at(-2);
        const callNumber = state.mapCalls.length + 1;
        state.mapInFlight += 1;
        state.maxMapInFlight = Math.max(
          state.maxMapInFlight,
          state.mapInFlight,
        );
        state.mapCalls.push({ id, body, order: null });
        try {
          if (state.mapBlocks.has(callNumber)) {
            await new Promise((release) => {
              state.mapReleases.set(callNumber, release);
            });
          }
          if (state.mapStatus !== 200) {
            await route.fulfill({
              status: state.mapStatus,
              json: { success: false, error: "request_failed" },
            });
            return;
          }
          const track = [...state.tracksByDay.values()]
            .flat()
            .find((entry) => entry.id === id);
          const allPoints = state.pointsByTrack.get(id) ?? makePoints(id);
          const order =
            state.selectedOrderByMapCall ?? allPoints.map((point) => point.id);
          const known = new Set(body.known_ids ?? []);
          const points = allPoints.filter(
            (point) => order.includes(point.id) && !known.has(point.id),
          );
          const selectedPoints = allPoints.filter((point) =>
            order.includes(point.id),
          );
          state.mapCalls[callNumber - 1].order = order;
          const allTracks = [...state.tracksByDay.values()]
            .flat()
            .filter((entry) => entry.status !== "invalid")
            .sort((a, b) => a.start_at.localeCompare(b.start_at));
          const trackIndex = allTracks.findIndex((entry) => entry.id === id);
          const previous = trackIndex > 0 ? allTracks[trackIndex - 1] : null;
          const date = track?.start_at?.slice(0, 10) ?? localDate;
          const mapResponse = {
            success: true,
            track:
              track ??
              makeTrack(id, `${date}T12:00:00.000Z`, `${date}T12:10:00.000Z`),
            revision: track?.revision ?? 1,
            bounds:
              body.bounds ??
              (selectedPoints.length > 0
                ? {
                    south: Math.min(
                      ...selectedPoints.map((point) => point.latitude),
                    ),
                    west: Math.min(
                      ...selectedPoints.map((point) => point.longitude),
                    ),
                    north: Math.max(
                      ...selectedPoints.map((point) => point.latitude),
                    ),
                    east: Math.max(
                      ...selectedPoints.map((point) => point.longitude),
                    ),
                  }
                : null),
            order,
            segments: order.length > 0 ? [order] : [],
            points,
            source_count:
              state.mapSourceCountByCall.get(callNumber) ?? allPoints.length,
            delete_protected: state.mapDeleteProtected.has(id),
            previous,
            can_manage: true,
          };
          state.mapResponses.push(mapResponse);
          await route.fulfill({ json: mapResponse });
        } finally {
          state.mapInFlight -= 1;
        }
        return;
      }
      if (
        method === "GET" &&
        routeName.startsWith(`api/v1/web/devices/${deviceId}/tracks/`)
      ) {
        const id = routeName.split("/").at(-1);
        const track = [...state.tracksByDay.values()]
          .flat()
          .find((entry) => entry.id === id && entry.status !== "invalid");
        await route.fulfill({
          status: track ? 200 : 404,
          json: track
            ? { success: true, track }
            : { success: false, error: "track_not_found" },
        });
        return;
      }
      if (method === "POST" && routeName.endsWith("/edit")) {
        const body = request.postDataJSON();
        const id = routeName.split("/").at(-2);
        state.editCalls.push({ id, body });
        if (state.editStatus !== 200) {
          await route.fulfill({
            status: state.editStatus,
            json: { success: false, error: "revision_conflict" },
          });
          return;
        }
        if (body.action === "invalidate") {
          for (const [day, tracks] of state.tracksByDay) {
            state.tracksByDay.set(
              day,
              tracks.map((track) =>
                track.id === id ? { ...track, status: "invalid" } : track,
              ),
            );
          }
        }
        if (body.action === "merge") {
          const priorId = body.previous_id;
          const entries = [...state.tracksByDay.entries()];
          const prior = entries
            .flatMap(([, tracks]) => tracks)
            .find((track) => track.id === priorId);
          const current = entries
            .flatMap(([, tracks]) => tracks)
            .find((track) => track.id === id);
          if (prior && current) {
            for (const [day, tracks] of state.tracksByDay) {
              state.tracksByDay.set(
                day,
                tracks
                  .filter((track) => track.id !== id && track.id !== priorId)
                  .concat(
                    day === prior.start_at.slice(0, 10)
                      ? [
                          {
                            ...prior,
                            id: "trp_merged",
                            end_at: current.end_at,
                            revision: 1,
                          },
                        ]
                      : [],
                  ),
              );
            }
          }
        }
        if (body.action === "split") {
          for (const [day, tracks] of state.tracksByDay) {
            const current = tracks.find((track) => track.id === id);
            if (current) {
              state.tracksByDay.set(day, [
                ...tracks.filter((track) => track.id !== id),
                {
                  ...current,
                  id: "trp_split_a",
                  end_at: "2026-11-14T12:01:00.000Z",
                  revision: 1,
                },
                {
                  ...current,
                  id: "trp_split_b",
                  start_at: "2026-11-14T12:02:00.000Z",
                  revision: 1,
                },
              ]);
            }
          }
        }
        await route.fulfill({ json: { success: true, created_track_ids: [] } });
        return;
      }
      if (routeName.endsWith("/detail")) {
        await route.fulfill({ json: { success: true } });
        return;
      }
    }

    await route.fulfill({ status: 404, json: { success: false } });
  });

  await page.route("http://tracking.test/", (route) =>
    route.fulfill({
      contentType: "text/html; charset=utf-8",
      body: renderTracksPage(),
    }),
  );
  await page.goto("http://tracking.test/");
  await expect(page.locator("[data-track-browser]")).toBeVisible();
  await expect(
    page.locator("[data-track-list] [data-track-id]").first(),
  ).toBeVisible();
  return state;
}

test("day navigation skips empty days, calendar lists occupied days, and list scrolls after 15 rows", async ({
  page,
}) => {
  const state = await prepare(page);
  const list = page.locator("[data-track-list]");
  const firstRow = list.locator("[data-track-id]").first();
  const rowHeight = await firstRow.evaluate(
    (node) => node.getBoundingClientRect().height,
  );
  const listMetrics = await list.evaluate((node) => ({
    clientHeight: node.clientHeight,
    scrollHeight: node.scrollHeight,
    overflowY: globalThis.getComputedStyle(node).overflowY,
  }));
  expect(listMetrics.overflowY).toMatch(/auto|scroll/);
  expect(listMetrics.clientHeight).toBeLessThanOrEqual(rowHeight * 15 + 2);
  expect(listMetrics.scrollHeight).toBeGreaterThan(listMetrics.clientHeight);
  await expect(list.locator("[data-track-id]")).toHaveCount(100);
  await expect(firstRow).toHaveAttribute("data-track-id", "trp_open");

  const dayButtons = page.locator(
    "[data-track-browser] > .track-day-controls button",
  );
  await expect(dayButtons).toHaveCount(3);
  await expect(dayButtons.nth(0)).toHaveAttribute("data-track-day-next", "");
  await expect(dayButtons.nth(0)).toHaveText("‹");
  await expect(dayButtons.nth(0)).toBeDisabled();
  await expect(dayButtons.nth(1)).toHaveAttribute("data-track-day", "");
  await expect(dayButtons.nth(2)).toHaveAttribute(
    "data-track-day-previous",
    "",
  );
  await expect(dayButtons.nth(2)).toHaveText("›");
  await expect(dayButtons.nth(2)).toBeEnabled();

  await page.locator("[data-track-day-previous]").click();
  await expect(page.locator("[data-track-day]")).toContainText("11/12/2026");
  expect(state.dayCalls.at(-1).date).toBe("2026-11-12");
  await page.locator("[data-track-day-next]").click();
  await expect(page.locator("[data-track-day]")).toContainText("11/14/2026");
  await page.locator("[data-track-day]").click();
  await expect(page.locator("[data-track-calendar]")).toBeVisible();
  const monthButtons = page.locator(
    "[data-track-calendar] .track-day-controls button",
  );
  await expect(monthButtons.nth(0)).toHaveAttribute(
    "data-track-month-next",
    "",
  );
  await expect(monthButtons.nth(0)).toHaveText("‹");
  await expect(monthButtons.nth(0)).toBeDisabled();
  await expect(monthButtons.nth(1)).toHaveAttribute(
    "data-track-month-previous",
    "",
  );
  await expect(monthButtons.nth(1)).toHaveText("›");
  await expect(monthButtons.nth(1)).toBeDisabled();
  await expect(page.locator(".track-calendar-weekdays span")).toHaveText([
    "Mon",
    "Tue",
    "Wed",
    "Thu",
    "Fri",
    "Sat",
    "Sun",
  ]);
  await expect(
    page.locator("[data-track-calendar-days] .track-calendar-day"),
  ).toHaveCount(30);
  await expect(
    page.locator("[data-track-calendar-days] > *").first(),
  ).toHaveClass(/track-calendar-spacer/);
  await expect(
    page.locator('[data-track-date="2026-11-12"] .track-calendar-dot'),
  ).toBeVisible();
  await expect(page.locator('[data-track-date="2026-11-13"]')).toHaveCount(0);
  await expect(
    page.locator('[data-track-calendar-empty="2026-11-13"]'),
  ).toHaveText("13");
  await expect(page.locator('[data-track-date="2026-11-14"]')).toHaveAttribute(
    "aria-current",
    "date",
  );
  expect(state.calendarCalls.at(-1).month).toBe("2026-11");
  await page.locator('[data-track-date="2026-11-14"]').click();
  await expect(page.locator("[data-track-calendar]")).toBeHidden();

  const scrollTopBefore = await list.evaluate((node) => node.scrollTop);
  const scrollState = await list.evaluate((node) => {
    node.scrollTop = node.scrollHeight;
    node.dispatchEvent(new globalThis.Event("scroll"));
    return {
      clientHeight: node.clientHeight,
      scrollHeight: node.scrollHeight,
      rowHeight:
        3.25 *
        parseFloat(
          globalThis.getComputedStyle(globalThis.document.documentElement)
            .fontSize,
        ),
    };
  });
  const firstVisibleAtBottom = Math.floor(
    (scrollState.scrollHeight - scrollState.clientHeight) /
      scrollState.rowHeight,
  );
  const expectedOffset = Math.max(0, firstVisibleAtBottom - 15);
  await expect
    .poll(() => state.dayCalls.some((call) => call.offset === expectedOffset))
    .toBe(true);
  const secondWindow = state.dayCalls.find(
    (call) => call.offset === expectedOffset,
  );
  expect(secondWindow.offset).toBe(expectedOffset);
  await expect(list.locator('[data-track-id="trp_001"]')).toBeVisible();
  await expect(list.locator("[data-track-id]").last()).toHaveAttribute(
    "data-track-id",
    "trp_001",
  );
  expect(await list.evaluate((node) => node.scrollTop)).toBeGreaterThan(
    scrollTopBefore,
  );
  const retainedButtons = await list.locator("[data-track-id]").count();
  expect(retainedButtons).toBeLessThanOrEqual(100);
  expect(retainedButtons).toBeGreaterThan(15);
  const maxVisibleRows = await list.evaluate((node) => {
    const bounds = node.getBoundingClientRect();
    const rows = [...node.querySelectorAll("[data-track-id]")];
    return rows.filter((row) => {
      const rect = row.getBoundingClientRect();
      return rect.bottom > bounds.top && rect.top < bounds.bottom;
    }).length;
  });
  expect(maxVisibleRows).toBeLessThanOrEqual(15);
  const spacerHeight = await list
    .locator('[aria-hidden="true"]')
    .first()
    .evaluate((node) => node.getBoundingClientRect().height);
  expect(spacerHeight).toBeGreaterThan(0);
});

test("map requests keep the width-based target after zoom and transfer only missing point data", async ({
  page,
}) => {
  const state = await prepare(page, {
    tracksByDay: new Map([
      [
        localDate,
        [
          makeTrack(
            "trp_zoom",
            `${localDate}T12:00:00.000Z`,
            `${localDate}T12:10:00.000Z`,
          ),
        ],
      ],
    ]),
    calendarDays: [localDate],
  });
  const points = makePoints("trp_zoom", 4);
  state.pointsByTrack.set("trp_zoom", points);
  state.selectedOrderByMapCall = points.slice(0, 3).map((point) => point.id);
  await page.locator('[data-track-id="trp_zoom"]').click();
  await expect(page.locator("[data-track-map-panel]")).toBeVisible();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  const mapWidth = await page
    .locator("#track-browser-map")
    .evaluate((node) => node.clientWidth);
  const expectedTarget = Math.max(128, Math.min(5000, mapWidth * 2));
  expect(state.mapCalls[0].body.target).toBe(expectedTarget);
  expect(state.mapCalls[0].body.known_ids).toEqual([]);
  expect(state.mapResponses[0].points.map((point) => point.id)).toEqual(
    points.slice(0, 3).map((point) => point.id),
  );

  state.selectedOrderByMapCall = [points[1].id, points[2].id, points[3].id];
  await page.evaluate(() =>
    globalThis.__testTrackMap.setZoom(globalThis.__testTrackMap.getZoom() + 1, {
      animate: false,
    }),
  );
  await expect.poll(() => state.mapCalls.length).toBe(2);
  expect(state.mapCalls[1].body.target).toBe(expectedTarget);
  expect(state.mapCalls[1].body.known_ids).toEqual(
    points.slice(0, 3).map((point) => point.id),
  );
  expect(state.mapCalls[1].body.bounds).toEqual(
    expect.objectContaining({
      south: expect.any(Number),
      west: expect.any(Number),
      north: expect.any(Number),
      east: expect.any(Number),
    }),
  );
  expect(state.mapResponses[1].points.map((point) => point.id)).toEqual([
    points[3].id,
  ]);
  const activePointMarkers = await page.evaluate(() => {
    const markerIds = new Set();
    globalThis.__testTrackMap.eachLayer((layer) => {
      if (layer instanceof globalThis.L.CircleMarker)
        markerIds.add(layer._leaflet_id);
      if (typeof layer.eachLayer === "function") {
        layer.eachLayer((child) => {
          if (child instanceof globalThis.L.CircleMarker)
            markerIds.add(child._leaflet_id);
        });
      }
    });
    return markerIds.size;
  });
  expect(activePointMarkers).toBe(3);
});

test("a blocked map request coalesces viewport changes and discards its stale response", async ({
  page,
}) => {
  const track = makeTrack(
    "trp_latest_view",
    `${localDate}T12:00:00.000Z`,
    `${localDate}T12:10:00.000Z`,
  );
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, [track]]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[track.id, makePoints(track.id, 4)]]),
    mapDeleteProtected: [],
  });
  await page.locator(`[data-track-id="${track.id}"]`).click();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  const originalInfo = await page
    .locator("[data-track-map-info]")
    .textContent();

  state.mapBlocks.add(2);
  state.mapBlocks.add(3);
  state.mapSourceCountByCall.set(2, 99);
  state.mapSourceCountByCall.set(3, 88);
  await page.evaluate(() =>
    globalThis.__testTrackMap.setZoom(globalThis.__testTrackMap.getZoom() + 1, {
      animate: false,
    }),
  );
  await expect.poll(() => state.mapCalls.length).toBe(2);
  await expect.poll(() => state.mapReleases.has(2)).toBe(true);

  await page.evaluate(() => {
    const map = globalThis.__testTrackMap;
    map.setZoom(map.getZoom() + 1, { animate: false });
    map.setZoom(map.getZoom() + 1, { animate: false });
  });
  expect(state.mapCalls).toHaveLength(2);
  expect(state.maxMapInFlight).toBe(1);
  state.mapReleases.get(2)();
  await expect.poll(() => state.mapCalls.length).toBe(3);
  await expect.poll(() => state.mapReleases.has(3)).toBe(true);
  expect(state.mapCalls[2].body.bounds).not.toEqual(
    state.mapCalls[1].body.bounds,
  );
  await expect(page.locator("[data-track-map-info]")).toHaveText(originalInfo);
  expect(state.maxMapInFlight).toBe(1);

  state.mapReleases.get(3)();
  await expect(page.locator("[data-track-map-info]")).toContainText("88");
  expect(state.maxMapInFlight).toBe(1);
});

test("a point selected during a map request is sent by the follow-up view request", async ({
  page,
}) => {
  const track = makeTrack(
    "trp_point_while_busy",
    `${localDate}T12:00:00.000Z`,
    `${localDate}T12:10:00.000Z`,
  );
  const points = makePoints(track.id, 4);
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, [track]]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[track.id, points]]),
    mapDeleteProtected: [],
  });
  await page.locator(`[data-track-id="${track.id}"]`).click();
  await expect.poll(() => state.mapCalls.length).toBe(1);

  state.mapBlocks.add(2);
  state.mapBlocks.add(3);
  await page.evaluate(() =>
    globalThis.__testTrackMap.setZoom(globalThis.__testTrackMap.getZoom() + 1, {
      animate: false,
    }),
  );
  await expect.poll(() => state.mapCalls.length).toBe(2);
  await expect.poll(() => state.mapReleases.has(2)).toBe(true);
  expect(state.mapCalls[1].body.selected_id).toBeNull();

  const point = points[1];
  const location = await page.evaluate((coords) => {
    const position = globalThis.__testTrackMap.latLngToContainerPoint([
      coords.latitude,
      coords.longitude,
    ]);
    return { x: position.x, y: position.y };
  }, point);
  await page.locator("#track-browser-map").click({ position: location });
  const choice = page.locator("select[data-track-point-choice]");
  await expect(choice).toBeVisible();
  await expect(choice).toHaveValue(String(point.id));
  expect(state.mapCalls).toHaveLength(2);
  state.mapReleases.get(2)();

  await expect.poll(() => state.mapCalls.length).toBe(3);
  await expect.poll(() => state.mapReleases.has(3)).toBe(true);
  expect(state.mapCalls[2].body.selected_id).toBe(point.id);
  expect(state.maxMapInFlight).toBe(1);
  state.mapReleases.get(3)();
  await expect(page.locator("[data-track-map-info]")).toContainText("4");
});

test("rapid day changes keep one request active and render only the latest day", async ({
  page,
}) => {
  const state = await prepare(page);
  state.dayBlocks.add(2);
  state.dayBlocks.add(3);
  await page.locator("[data-track-day-previous]").click();
  await expect.poll(() => state.dayCalls.length).toBe(2);
  await expect.poll(() => state.dayReleases.has(2)).toBe(true);
  expect(state.dayCalls[1].date).toBe("2026-11-12");

  await page.locator("[data-track-day]").click();
  await expect(page.locator("[data-track-calendar]")).toBeVisible();
  await page.locator('[data-track-date="2026-11-14"]').click();
  expect(state.dayCalls).toHaveLength(2);

  state.dayReleases.get(2)();
  await expect.poll(() => state.dayCalls.length).toBe(3);
  await expect.poll(() => state.dayReleases.has(3)).toBe(true);
  expect(state.dayCalls[2].date).toBe("2026-11-14");
  expect(state.maxDayInFlight).toBe(1);
  await expect(page.locator("[data-track-day]")).toContainText("11/14/2026");
  await expect(page.locator('[data-track-id="trp_dec12"]')).toHaveCount(0);
  await expect(page.locator('[data-track-id="trp_open"]')).toBeVisible();

  state.dayReleases.get(3)();
  await expect(page.locator("[data-track-day]")).toContainText("11/14/2026");
  await expect(page.locator('[data-track-id="trp_dec12"]')).toHaveCount(0);
  expect(state.maxDayInFlight).toBe(1);
});

test("map target is clamped at 128 and 5,000 for narrow and wide maps", async ({
  page,
}) => {
  const track = makeTrack(
    "trp_budget",
    `${localDate}T12:00:00.000Z`,
    `${localDate}T12:10:00.000Z`,
  );
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, [track]]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[track.id, makePoints(track.id, 2)]]),
    mapDeleteProtected: [],
  });
  await page.locator(`[data-track-id="${track.id}"]`).click();
  await expect.poll(() => state.mapCalls.length).toBe(1);

  await page.evaluate(() => {
    const container = globalThis.__testTrackMap.getContainer();
    container.style.width = "3200px";
    globalThis.__testTrackMap.invalidateSize({ animate: false, pan: false });
    globalThis.__testTrackMap.fire("resize");
  });
  await expect.poll(() => state.mapCalls.length).toBe(2);
  expect(state.mapCalls[1].body.target).toBe(5000);

  await page.evaluate(() => {
    const container = globalThis.__testTrackMap.getContainer();
    container.style.width = "20px";
    globalThis.__testTrackMap.invalidateSize({ animate: false, pan: false });
    globalThis.__testTrackMap.fire("resize");
  });
  await expect.poll(() => state.mapCalls.length).toBe(3);
  expect(state.mapCalls[2].body.target).toBe(128);
});

test("failed viewport response keeps the current points and map selection", async ({
  page,
}) => {
  const track = makeTrack(
    "trp_view_error",
    `${localDate}T12:00:00.000Z`,
    `${localDate}T12:10:00.000Z`,
  );
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, [track]]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[track.id, makePoints(track.id, 3)]]),
    mapDeleteProtected: [],
  });
  await page.locator(`[data-track-id="${track.id}"]`).click();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  const originalInfo = await page
    .locator("[data-track-map-info]")
    .textContent();
  state.mapStatus = 503;
  await page.evaluate(() =>
    globalThis.__testTrackMap.setZoom(globalThis.__testTrackMap.getZoom() + 1, {
      animate: false,
    }),
  );
  await expect.poll(() => state.mapCalls.length).toBe(2);
  await expect(page.locator("[data-track-error]")).toBeVisible();
  await expect(page.locator("[data-track-map-panel]")).toBeVisible();
  await expect(page.locator(`[data-track-id="${track.id}"]`)).toHaveAttribute(
    "aria-current",
    "true",
  );
  await expect(page.locator("[data-track-map-info]")).toHaveText(originalInfo);
  const retainedMarkers = await page.evaluate(() => {
    const markerIds = new Set();
    globalThis.__testTrackMap.eachLayer((layer) => {
      if (layer instanceof globalThis.L.CircleMarker)
        markerIds.add(layer._leaflet_id);
      if (typeof layer.eachLayer === "function") {
        layer.eachLayer((child) => {
          if (child instanceof globalThis.L.CircleMarker)
            markerIds.add(child._leaflet_id);
        });
      }
    });
    return markerIds.size;
  });
  expect(retainedMarkers).toBe(3);
});

test("split popup selects a GNSS point by timestamp and refreshes the day after success", async ({
  page,
}) => {
  const trackId = "trp_split";
  const duplicatePoints = [
    {
      id: pointId(trackId, 1),
      latitude: 48.1,
      longitude: 13.1,
      measured_at: `${localDate}T12:03:00.000Z`,
    },
    {
      id: pointId(trackId, 2),
      latitude: 48.1,
      longitude: 13.1,
      measured_at: `${localDate}T12:04:00.000Z`,
    },
    {
      id: pointId(trackId, 3),
      latitude: 48.2,
      longitude: 13.2,
      measured_at: `${localDate}T12:10:00.000Z`,
    },
  ];
  const track = {
    ...makeTrack(
      trackId,
      `${localDate}T12:00:00.000Z`,
      `${localDate}T12:10:00.000Z`,
    ),
    first_position_id: duplicatePoints[0].id,
    last_position_id: duplicatePoints[2].id,
  };
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, [track]]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[track.id, duplicatePoints]]),
    mapDeleteProtected: [],
  });
  await page.locator('[data-track-id="trp_split"]').click();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  const duplicatePoint = duplicatePoints[0];
  const point = await page.evaluate((coords) => {
    const container = globalThis.__testTrackMap.latLngToContainerPoint([
      coords.latitude,
      coords.longitude,
    ]);
    return { x: container.x, y: container.y };
  }, duplicatePoint);
  await page.locator("#track-browser-map").click({ position: point });
  await expect(page.locator("select[data-track-point-choice]")).toBeVisible();
  await expect(
    page.locator(
      `select[data-track-point-choice] option[value="${duplicatePoints[0].id}"]`,
    ),
  ).toContainText("01:03");
  await expect(
    page.locator(
      `select[data-track-point-choice] option[value="${duplicatePoints[1].id}"]`,
    ),
  ).toContainText("01:04");
  await page
    .locator("select[data-track-point-choice]")
    .selectOption(String(duplicatePoints[1].id));
  page.once("dialog", (dialog) => dialog.accept());
  await page.locator("button[data-track-split]").click();
  await expect.poll(() => state.editCalls.length).toBe(1);
  expect(state.editCalls[0]).toMatchObject({
    id: "trp_split",
    body: {
      action: "split",
      expected_revision: 1,
      position_id: duplicatePoints[1].id,
    },
  });
  await expect(page.locator("[data-track-map-panel]")).toBeHidden();
  await expect(page.locator('[data-track-id="trp_split_a"]')).toBeVisible();
  await expect(page.locator('[data-track-id="trp_split_b"]')).toBeVisible();
  expect(state.dayCalls.length).toBeGreaterThan(1);
});

test("split popup distinguishes same-coordinate points with the same timestamp by ID", async ({
  page,
}) => {
  const trackId = "trp_same_timestamp";
  const points = [
    {
      id: pointId(trackId, 1),
      latitude: 48.0,
      longitude: 13.0,
      measured_at: `${localDate}T12:00:00.000Z`,
    },
    {
      id: pointId(trackId, 2),
      latitude: 48.1,
      longitude: 13.1,
      measured_at: `${localDate}T12:04:00.000Z`,
    },
    {
      id: pointId(trackId, 3),
      latitude: 48.1,
      longitude: 13.1,
      measured_at: `${localDate}T12:04:00.000Z`,
    },
    {
      id: pointId(trackId, 4),
      latitude: 48.2,
      longitude: 13.2,
      measured_at: `${localDate}T12:10:00.000Z`,
    },
  ];
  const track = {
    ...makeTrack(
      trackId,
      `${localDate}T12:00:00.000Z`,
      `${localDate}T12:10:00.000Z`,
    ),
    first_position_id: points[0].id,
    last_position_id: points[3].id,
  };
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, [track]]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[trackId, points]]),
    mapDeleteProtected: [],
  });
  await page.locator(`[data-track-id="${trackId}"]`).click();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  const location = await page.evaluate((point) => {
    const position = globalThis.__testTrackMap.latLngToContainerPoint([
      point.latitude,
      point.longitude,
    ]);
    return { x: position.x, y: position.y };
  }, points[1]);
  await page.locator("#track-browser-map").click({ position: location });

  const choice = page.locator("select[data-track-point-choice]");
  await expect(choice).toBeVisible();
  const duplicateIds = points.slice(1, 3).map((point) => String(point.id));
  const duplicateLabels = await choice
    .locator("option")
    .evaluateAll(
      (options, ids) =>
        options
          .filter((option) => ids.includes(option.value))
          .map((option) => ({ id: option.value, label: option.textContent })),
      duplicateIds,
    );
  expect(duplicateLabels).toEqual([
    expect.objectContaining({
      id: String(points[1].id),
      label: expect.stringContaining(`#${points[1].id}`),
    }),
    expect.objectContaining({
      id: String(points[2].id),
      label: expect.stringContaining(`#${points[2].id}`),
    }),
  ]);
  expect(duplicateLabels[0].label).not.toBe(duplicateLabels[1].label);

  await choice.selectOption(String(points[2].id));
  page.once("dialog", (dialog) => dialog.accept());
  await page.locator("button[data-track-split]").click();
  await expect.poll(() => state.editCalls.length).toBe(1);
  expect(state.editCalls[0].body).toMatchObject({
    action: "split",
    expected_revision: 1,
    position_id: points[2].id,
  });
});

test("merge uses the previous visible track across the day boundary and moves result to its start day", async ({
  page,
}) => {
  const previous = makeTrack(
    "trp_dec12",
    "2026-11-12T22:50:00.000Z",
    "2026-11-12T23:10:00.000Z",
  );
  const current = makeTrack(
    "trp_nov14",
    `${localDate}T12:00:00.000Z`,
    `${localDate}T12:10:00.000Z`,
  );
  const state = await prepare(page, {
    tracksByDay: new Map([
      ["2026-11-12", [previous]],
      [localDate, [current]],
    ]),
    calendarDays: ["2026-11-12", localDate],
    pointsByTrack: new Map([[current.id, makePoints(current.id, 2)]]),
    mapDeleteProtected: [],
  });
  await page.locator('[data-track-id="trp_nov14"]').click();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  await expect(page.locator("[data-track-merge]")).toBeEnabled();
  expect(state.mapCalls[0].id).toBe("trp_nov14");
  let confirmation = "";
  page.once("dialog", async (dialog) => {
    confirmation = dialog.message();
    await dialog.accept();
  });
  await page.locator("[data-track-merge]").click();
  await expect.poll(() => state.editCalls.length).toBe(1);
  expect(confirmation).toContain("11/12/2026");
  expect(state.editCalls[0]).toMatchObject({
    id: "trp_nov14",
    body: { action: "merge", previous_id: "trp_dec12", previous_revision: 1 },
  });
  await expect(page.locator("[data-track-map-panel]")).toBeHidden();
  await expect(page.locator("[data-track-day]")).toContainText("11/12/2026");
  await expect(page.locator('[data-track-id="trp_merged"]')).toBeVisible();
});

test("protected open track cannot be deleted; edit conflict keeps selection and supports reload", async ({
  page,
}) => {
  const track = makeTrack(
    "trp_open",
    `${localDate}T12:00:00.000Z`,
    `${localDate}T12:10:00.000Z`,
  );
  const state = await prepare(page, {
    tracksByDay: new Map([
      [
        localDate,
        [
          track,
          makeTrack(
            "trp_regular",
            `${localDate}T12:20:00.000Z`,
            `${localDate}T12:30:00.000Z`,
          ),
        ],
      ],
    ]),
    calendarDays: [localDate],
    pointsByTrack: new Map([
      [track.id, makePoints(track.id, 2)],
      ["trp_regular", makePoints("trp_regular", 2)],
    ]),
    mapDeleteProtected: [track.id],
  });
  await page.locator('[data-track-id="trp_open"]').click();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  await expect(page.locator("[data-track-delete]")).toBeDisabled();

  await page.locator('[data-track-id="trp_regular"]').click();
  await expect.poll(() => state.mapCalls.length).toBe(2);
  await expect(page.locator("[data-track-delete]")).toBeEnabled();
  state.editStatus = 409;
  page.once("dialog", (dialog) => dialog.accept());
  await page.locator("[data-track-delete]").click();
  await expect(page.locator("[data-track-error]")).toBeVisible();
  await expect(page.locator("[data-track-map-panel]")).toBeVisible();
  await expect(page.locator('[data-track-id="trp_regular"]')).toHaveAttribute(
    "aria-current",
    "true",
  );
  expect(state.editCalls[0].body.action).toBe("invalidate");

  state.editStatus = 200;
  await page.locator("[data-track-reload]").click();
  await expect.poll(() => state.mapCalls.length).toBe(3);
  await expect(page.locator("[data-track-error]")).toBeHidden();
});

test("delete hides the track, closes the map, and refreshes the day list immediately", async ({
  page,
}) => {
  const track = makeTrack(
    "trp_delete",
    `${localDate}T12:00:00.000Z`,
    `${localDate}T12:10:00.000Z`,
  );
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, [track]]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[track.id, makePoints(track.id, 2)]]),
    mapDeleteProtected: [],
  });
  await page.locator('[data-track-id="trp_delete"]').click();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  page.once("dialog", (dialog) => dialog.accept());
  await page.locator("[data-track-delete]").click();
  await expect.poll(() => state.editCalls.length).toBe(1);
  expect(state.editCalls[0].body).toMatchObject({
    action: "invalidate",
    expected_revision: 1,
  });
  await expect(page.locator("[data-track-map-panel]")).toBeHidden();
  await expect(page.locator('[data-track-id="trp_delete"]')).toHaveCount(0);
  await expect(page.locator("[data-track-pending]")).toBeHidden();
  expect(state.dayCalls.length).toBeGreaterThan(1);
});

test("desktop and mobile track workspace renders without horizontal overflow", async ({
  page,
}) => {
  const tracks = Array.from({ length: 18 }, (_, index) => {
    const minute = String(index).padStart(2, "0");
    return makeTrack(
      `trp_screenshot_${String(index + 1).padStart(2, "0")}`,
      `${localDate}T10:${minute}:00.000Z`,
      `${localDate}T10:${minute}:30.000Z`,
    );
  });
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, tracks]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[tracks[0].id, makePoints(tracks[0].id, 3)]]),
    mapDeleteProtected: [],
  });
  await page.locator(`[data-track-id="${tracks[0].id}"]`).click();
  await expect.poll(() => state.mapCalls.length).toBe(1);
  await expect(page.locator("[data-track-map-info]")).toContainText("3");
  const artifactDirectory = resolve(backendRoot, "tests/_artifacts/ui-review");
  mkdirSync(artifactDirectory, { recursive: true });
  await page.screenshot({
    path: resolve(artifactDirectory, "track-browser-desktop.png"),
    fullPage: true,
  });

  await page.setViewportSize({ width: 390, height: 844 });
  await page.evaluate(() => {
    globalThis.__testTrackMap.invalidateSize({ animate: false, pan: false });
    globalThis.__testTrackMap.fire("resize");
  });
  await expect(page.locator("[data-track-map-panel]")).toBeVisible();
  const mobileWidth = await page.evaluate(
    () => globalThis.document.documentElement.scrollWidth,
  );
  expect(mobileWidth).toBeLessThanOrEqual(390);
  await page.screenshot({
    path: resolve(artifactDirectory, "track-browser-mobile.png"),
    fullPage: true,
  });
});

test("month calendar skips empty months with swapped arrows, jumps to latest day, and closes on backdrop click", async ({
  page,
}) => {
  await prepare(page, {
    tracksByDay: new Map([
      [
        "2026-08-03",
        [
          makeTrack(
            "trp_aug03",
            "2026-08-03T09:00:00.000Z",
            "2026-08-03T09:15:00.000Z",
          ),
        ],
      ],
      [
        localDate,
        [
          makeTrack(
            "trp_nov14",
            `${localDate}T12:00:00.000Z`,
            `${localDate}T12:15:00.000Z`,
          ),
        ],
      ],
    ]),
    calendarDays: ["2026-08-03", localDate],
  });

  await page.locator("[data-track-day]").click();
  await expect(page.locator("[data-track-calendar]")).toBeVisible();
  await expect(page.locator("[data-track-month-next]")).toBeDisabled();
  await expect(page.locator("[data-track-month-previous]")).toBeEnabled();

  await page.locator("[data-track-month-previous]").click();
  await expect(
    page.locator('[data-track-date="2026-08-03"] .track-calendar-dot'),
  ).toBeVisible();
  await expect(
    page.locator("[data-track-calendar-days] .track-calendar-day"),
  ).toHaveCount(31);
  await expect(
    page.locator("[data-track-calendar-days] .track-calendar-spacer"),
  ).toHaveCount(11);
  await expect(page.locator("[data-track-month-next]")).toBeEnabled();
  await expect(page.locator("[data-track-month-previous]")).toBeDisabled();

  await page.locator("[data-track-month-next]").click();
  await expect(page.locator('[data-track-date="2026-11-14"]')).toHaveAttribute(
    "aria-current",
    "date",
  );
  await page.locator("[data-track-month-previous]").click();
  await page.locator('[data-track-date="2026-08-03"]').click();
  await expect(page.locator("[data-track-day]")).toContainText("8/3/2026");

  await page.locator("[data-track-day]").click();
  await expect(page.locator("[data-track-calendar]")).toBeVisible();
  await page.locator("[data-track-calendar-latest]").click();
  await expect(page.locator("[data-track-calendar]")).toBeHidden();
  await expect(page.locator("[data-track-day]")).toContainText("11/14/2026");

  await page.locator("[data-track-day]").click();
  await expect(page.locator("[data-track-calendar]")).toBeVisible();
  await page.mouse.click(5, 5);
  await expect(page.locator("[data-track-calendar]")).toBeHidden();
});

test("split popup stays open across auto-pan map refresh and disables split while map is busy", async ({
  page,
}) => {
  const trackId = "trp_autopan_popup";
  const points = makePoints(trackId, 4);
  const track = {
    ...makeTrack(
      trackId,
      `${localDate}T12:00:00.000Z`,
      `${localDate}T12:10:00.000Z`,
    ),
    first_position_id: points[0].id,
    last_position_id: points[3].id,
  };
  const state = await prepare(page, {
    tracksByDay: new Map([[localDate, [track]]]),
    calendarDays: [localDate],
    pointsByTrack: new Map([[trackId, points]]),
    mapDeleteProtected: [],
  });
  await page.locator(`[data-track-id="${trackId}"]`).click();
  await expect.poll(() => state.mapCalls.length).toBe(1);

  state.mapBlocks.add(2);
  await page.evaluate((coords) => {
    const map = globalThis.__testTrackMap;
    const zoom = map.getZoom();
    const target = map.project([coords.latitude, coords.longitude], zoom);
    const size = map.getSize();
    const center = map.unproject([target.x, target.y + size.y / 2 - 24], zoom);
    map.setView(center, zoom, { animate: false });
  }, points[1]);
  await expect.poll(() => state.mapCalls.length).toBe(2);
  await expect.poll(() => state.mapReleases.has(2)).toBe(true);
  state.mapReleases.get(2)();
  await expect.poll(() => state.mapInFlight).toBe(0);

  state.mapBlocks.add(3);
  const location = await page.evaluate((coords) => {
    const position = globalThis.__testTrackMap.latLngToContainerPoint([
      coords.latitude,
      coords.longitude,
    ]);
    return { x: position.x, y: position.y };
  }, points[1]);
  await page.locator("#track-browser-map").click({ position: location });
  const choice = page.locator("select[data-track-point-choice]");
  const splitButton = page.locator("button[data-track-split]");
  await expect(choice).toBeVisible();
  await expect.poll(() => state.mapCalls.length).toBe(3);
  await expect.poll(() => state.mapReleases.has(3)).toBe(true);
  await expect(splitButton).toBeDisabled();

  state.mapReleases.get(3)();
  await expect.poll(() => state.mapInFlight).toBe(0);
  await expect(choice).toBeVisible();
  await expect(choice).toHaveValue(String(points[1].id));
  await expect(splitButton).toBeEnabled();

  page.once("dialog", (dialog) => dialog.accept());
  await splitButton.click();
  await expect.poll(() => state.editCalls.length).toBe(1);
  expect(state.editCalls[0]).toMatchObject({
    id: trackId,
    body: {
      action: "split",
      expected_revision: 1,
      position_id: points[1].id,
    },
  });
});
