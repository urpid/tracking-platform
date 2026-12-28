import { expect, test } from "@playwright/test";
import { resolve } from "node:path";
import { installJquery, installLocalTime } from "./translations-fixture.mjs";

const liveRefreshSource = resolve(
  process.cwd(),
  "source/assets/live-refresh.js",
);
const sharingSource = resolve(process.cwd(), "source/assets/sharing.js");

test.beforeEach(async ({ page }) => {
  await page.route("http://tracking.test/", (route) =>
    route.fulfill({
      contentType: "text/html",
      body: "<!doctype html><html><body></body></html>",
    }),
  );
  await page.goto("http://tracking.test/");
});

test("public share clears its loading placeholder and keeps tile errors independent", async ({
  page,
}) => {
  await page.setContent(`
    <section data-public-share data-refresh-endpoint="/share">
      <p data-share-status></p>
      <p data-live-error hidden></p>
      <p data-share-tile-error hidden>tiles unavailable</p>
      <dl data-share-position hidden><dd data-share-latitude></dd><dd data-share-longitude></dd><dd data-share-measured-at></dd></dl>
      <div id="public-share-map"><p>Loading position …</p></div>
    </section>
  `);
  await page.evaluate(() => {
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
    const map = {
      setView() {
        return this;
      },
    };
    globalThis.__tiles = tileLayer;
    globalThis.L = {
      map: () => map,
      tileLayer: () => tileLayer,
      marker: () => ({ addTo: () => ({ setLatLng() {} }) }),
    };
  });
  await page.route("http://tracking.test/share", (route) =>
    route.fulfill({
      contentType: "application/json",
      body: JSON.stringify({
        success: true,
        position: {
          latitude: 47.8561,
          longitude: 12.3468,
          measured_at: "2026-10-15T12:00:00.000Z",
        },
      }),
    }),
  );
  await installJquery(page);
  await installLocalTime(page);
  await page.addScriptTag({ path: liveRefreshSource });
  await page.addScriptTag({ path: sharingSource });
  await expect(page.locator("[data-share-latitude]")).toHaveText("47.8561");
  await expect(page.locator("#public-share-map > p")).toHaveCount(0);

  await page.evaluate(() => {
    globalThis.__tile = {};
    globalThis.__tiles.emit("tileerror", { tile: globalThis.__tile });
  });
  await expect(page.locator("[data-share-tile-error]")).toBeVisible();
  await expect(page.locator("p[data-live-error]")).toBeHidden();
  await page.evaluate(() => {
    globalThis.__tiles.emit("tileload", { tile: globalThis.__tile });
  });
  await expect(page.locator("[data-share-tile-error]")).toBeHidden();
  await page.evaluate(() => {
    globalThis.__tiles.emit("tileerror", { tile: globalThis.__tile });
    globalThis.__tiles.emit("tileunload", { tile: globalThis.__tile });
  });
  await expect(page.locator("[data-share-tile-error]")).toBeHidden();
});

test("public share replaces initial loading text with an unavailable message", async ({
  page,
}) => {
  await page.setContent(`
    <section data-public-share data-refresh-endpoint="/share">
      <p data-share-status>Loading position …</p>
      <p data-live-error hidden>Position unavailable</p>
    </section>
  `);
  await page.addStyleTag({
    path: resolve(process.cwd(), "source/assets/app.css"),
  });
  await page.route("http://tracking.test/share", (route) =>
    route.fulfill({
      status: 404,
      contentType: "application/json",
      body: '{"success":false}',
    }),
  );
  await installJquery(page);
  await installLocalTime(page);
  await page.addScriptTag({ path: liveRefreshSource });
  await page.addScriptTag({ path: sharingSource });
  await expect(page.locator("p[data-live-error]")).toBeVisible();
  await expect(page.locator("[data-share-status]")).toBeHidden();
});
