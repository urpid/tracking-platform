import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { createServer } from "node:http";
import { resolve } from "node:path";
import { chromium } from "@playwright/test";

const backendRoot = process.cwd();
const phpRender = `
require 'vendor/autoload.php';
$locale = $argv[1];
$view = new TrackingPlatform\\Shared\\View\\View(__DIR__ . '/source/templates', $locale);
$content = $view->localTime('2026-01-15 12:34:56.789', 'millisecond')
    . $view->localTime('2026-01-15T12:34:56.789Z', 'minute')
    . $view->localTime('2026-01-15T12:34:56.789+00:00', 'second')
    . $view->localTime(null, 'millisecond', 'No timestamp')
    . $view->localTime('<img src=x onerror="window.__injected = true">');
$content .= '<input id="date-input" type="date" value="2026-01-15">';
$content .= '<select id="time-option"><option value="speed-mode" data-local-time="2026-01-15T12:34:56.789Z" data-time-precision="minute" data-time-suffix=" · API">UTC fallback</option></select>';
echo $view->render('layout', ['title' => 'Local time test', 'content' => $content, 'navigation' => []]);
`;
const fixtures = new Map();
for (const locale of ["de", "en"]) {
  const html = execFileSync("php", ["-r", phpRender, locale], {
    cwd: backendRoot,
    encoding: "utf8",
  });
  assert.match(html, /<html lang=/);
  assert.match(
    html,
    /<time datetime="2026-01-15T12:34:56\.789Z" data-local-time="2026-01-15T12:34:56\.789Z" data-time-precision="millisecond">2026-01-15 12:34:56\.789 UTC<\/time>/,
  );
  assert.match(
    html,
    /<time datetime="2026-01-15T12:34:56\.789Z" data-local-time="2026-01-15T12:34:56\.789Z" data-time-precision="minute">2026-01-15 12:34 UTC<\/time>/,
  );
  assert.match(
    html,
    /<time datetime="2026-01-15T12:34:56\.789Z" data-local-time="2026-01-15T12:34:56\.789Z" data-time-precision="second">2026-01-15 12:34:56 UTC<\/time>/,
  );
  assert.match(html, /No timestamp/);
  assert.doesNotMatch(html, /<img src=x/);
  fixtures.set(locale, html);
}

const assets = new Map([
  [
    "/assets/local-time.js",
    {
      path: "source/assets/local-time.js",
      type: "text/javascript; charset=utf-8",
    },
  ],
  [
    "/assets/translations.js",
    {
      path: "source/assets/translations.js",
      type: "text/javascript; charset=utf-8",
    },
  ],
  [
    "/assets/form-feedback.js",
    {
      path: "source/assets/form-feedback.js",
      type: "text/javascript; charset=utf-8",
    },
  ],
  [
    "/assets/app.css",
    { path: "source/assets/app.css", type: "text/css; charset=utf-8" },
  ],
  [
    "/assets/live-refresh.js",
    {
      path: "source/assets/live-refresh.js",
      type: "text/javascript; charset=utf-8",
    },
  ],
  [
    "/assets/vendor/jquery/jquery.min.js",
    {
      path: "source/assets/vendor/jquery/jquery.min.js",
      type: "text/javascript; charset=utf-8",
    },
  ],
]);
const apiTimestamp = "2026-07-15T12:34:56.789Z";
const pageErrors = [];
const server = createServer((request, response) => {
  const url = new URL(request.url, "http://127.0.0.1");
  const asset = assets.get(url.pathname);
  if (asset) {
    response.setHeader("Content-Type", asset.type);
    response.end(readFileSync(resolve(backendRoot, asset.path)));
    return;
  }
  if (url.pathname === "/api/position") {
    response.setHeader("Content-Type", "application/json; charset=utf-8");
    response.end(JSON.stringify({ success: true, measured_at: apiTimestamp }));
    return;
  }
  response.setHeader("Content-Type", "text/html; charset=utf-8");
  response.end(
    fixtures.get(url.searchParams.get("lang") === "en" ? "en" : "de"),
  );
});

await new Promise((resolveListen) =>
  server.listen(0, "127.0.0.1", resolveListen),
);
const base = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ headless: true });

function matchesLocalTime(text, { date, hour, minute, second, millis, zone }) {
  assert.match(text, date, `formatted date: ${text}`);
  const clock = `${hour}:${minute}${second === undefined ? "" : `:${second}`}`;
  assert.match(
    text,
    new RegExp(`(?:^|\\D)${clock}`),
    `formatted time: ${text}`,
  );
  if (millis !== undefined)
    assert.match(
      text,
      new RegExp(`[.,]${millis}(?:\\D|$)`),
      `milliseconds: ${text}`,
    );
  if (zone) assert.match(text, zone, `time zone: ${text}`);
}

async function openPage(timezoneId, locale) {
  const context = await browser.newContext({ timezoneId, locale });
  const page = await context.newPage();
  page.on("pageerror", (error) =>
    pageErrors.push(`${timezoneId}: ${error.message}`),
  );
  await page.goto(`${base}/?lang=${locale.startsWith("en") ? "en" : "de"}`);
  await page.waitForFunction(() => globalThis.TrackingTime?.format);
  await page.addScriptTag({
    path: resolve(backendRoot, "source/assets/live-refresh.js"),
  });
  return { context, page };
}

try {
  const berlin = await openPage("Europe/Berlin", "de-DE");
  const { page: berlinPage } = berlin;
  assert.deepEqual(
    await berlinPage.evaluate(() =>
      ["2026-11-18T13:32:00Z", "2026-11-17T08:15:00Z"].map((at) =>
        globalThis.TrackingTime.format(at, "short-minute"),
      ),
    ),
    ["18.11., 14:32", "17.11., 09:15"],
  );
  const times = berlinPage.locator("main time[data-local-time]");
  assert.equal(await times.count(), 3);
  matchesLocalTime(await times.nth(0).textContent(), {
    date: /15\.01\.2026/,
    hour: "13",
    minute: "34",
    second: "56",
    millis: "789",
    zone: /MEZ|GMT\+1/,
  });
  matchesLocalTime(await times.nth(1).textContent(), {
    date: /15\.01\.2026/,
    hour: "13",
    minute: "34",
    second: undefined,
    zone: /MEZ|GMT\+1/,
  });
  const minuteText = await times.nth(1).textContent();
  assert.match(minuteText, /15\.01\.2026/);
  assert.match(minuteText, /13:34/);
  assert.doesNotMatch(minuteText, /:56|789/);
  matchesLocalTime(await times.nth(2).textContent(), {
    date: /15\.01\.2026/,
    hour: "13",
    minute: "34",
    second: "56",
    zone: /MEZ|GMT\+1/,
  });

  const rawDatetime = await times.nth(0).getAttribute("datetime");
  assert.equal(rawDatetime, "2026-01-15T12:34:56.789Z");
  assert.equal(await times.nth(0).getAttribute("data-local-time"), rawDatetime);
  assert.equal(
    await times.nth(1).getAttribute("data-time-precision"),
    "minute",
  );
  assert.equal(
    await berlinPage.locator("#date-input").inputValue(),
    "2026-01-15",
  );
  const option = berlinPage.locator("#time-option option");
  assert.equal(await option.getAttribute("value"), "speed-mode");
  assert.match(await option.textContent(), /15\.01\.2026/);
  assert.match(await option.textContent(), /13:34/);
  assert.ok((await option.textContent()).endsWith(" · API"));
  assert.equal(
    await berlinPage.locator("main img").count(),
    0,
    "invalid input stays text",
  );
  assert.equal(
    await berlinPage.evaluate(() => globalThis.__injected === true),
    false,
  );
  assert.equal(
    await berlinPage.evaluate(() => globalThis.TrackingTime.format(null)),
    "",
  );
  assert.equal(
    await berlinPage.evaluate(() => globalThis.TrackingTime.format("")),
    "",
  );
  const invalid = '<img src=x onerror="window.__injected = true">';
  assert.equal(
    await berlinPage.evaluate(
      (value) => globalThis.TrackingTime.format(value),
      invalid,
    ),
    invalid,
  );
  const invalidCalendarDate = "2026-02-31T12:00:00.000Z";
  assert.equal(
    await berlinPage.evaluate(
      (value) => globalThis.TrackingTime.format(value),
      invalidCalendarDate,
    ),
    invalidCalendarDate,
  );
  const sqlLocal = await berlinPage.evaluate(() =>
    globalThis.TrackingTime.format("2026-01-15 12:34:56.789"),
  );
  matchesLocalTime(sqlLocal, {
    date: /15\.01\.2026/,
    hour: "13",
    minute: "34",
    second: "56",
    millis: "789",
    zone: /MEZ|GMT\+1/,
  });

  const apiValue = await berlinPage.evaluate(async () => {
    const payload = await (await globalThis.fetch("/api/position")).json();
    const before = payload.measured_at;
    const formatted = globalThis.TrackingTime.format(payload.measured_at);
    return { before, after: payload.measured_at, formatted };
  });
  assert.equal(apiValue.before, apiTimestamp);
  assert.equal(
    apiValue.after,
    apiTimestamp,
    "formatting must not mutate the UTC API value",
  );
  matchesLocalTime(apiValue.formatted, {
    date: /15\.07\.2026/,
    hour: "14",
    minute: "34",
    second: "56",
    millis: "789",
    zone: /MESZ|GMT\+2/,
  });

  await berlinPage.evaluate(() => {
    const suffix = globalThis.document.createElement("time");
    suffix.id = "suffix";
    suffix.dataset.localTime = "2026-01-15T12:34:56.789Z";
    suffix.dataset.timePrecision = "minute";
    suffix.dataset.timeSuffix = ' <b id="must-stay-text">API</b>';
    suffix.textContent = "UTC fallback";
    globalThis.document.querySelector("main").append(suffix);
    globalThis.TrackingTime.render(suffix);
    const snippet = globalThis.document.createElement("section");
    snippet.id = "late-snippet";
    snippet.dataset.refreshEndpoint = "/api/position";
    snippet.innerHTML =
      '<time data-local-time="2026-07-15T12:34:56.000Z" data-time-precision="second">UTC fallback</time>';
    globalThis.document.querySelector("main").append(snippet);
    globalThis.TrackingLiveRefresh.start(snippet, async (payload, root) => {
      root.innerHTML = `<time datetime="${payload.measured_at}" data-local-time="${payload.measured_at}" data-time-precision="second">UTC fallback</time>`;
    });
  });
  matchesLocalTime(await berlinPage.locator("#suffix").textContent(), {
    date: /15\.01\.2026/,
    hour: "13",
    minute: "34",
    zone: /MEZ|GMT\+1/,
  });
  assert.equal(
    await berlinPage.locator("#suffix #must-stay-text").count(),
    0,
    "suffix is inserted as text, not markup",
  );
  await berlinPage.waitForFunction(() =>
    globalThis.document
      .querySelector("#late-snippet time")
      ?.textContent.includes("14:34:56"),
  );
  matchesLocalTime(
    await berlinPage.locator("#late-snippet time").textContent(),
    {
      date: /15\.07\.2026/,
      hour: "14",
      minute: "34",
      second: "56",
      zone: /MESZ|GMT\+2/,
    },
  );
  await berlin.context.close();

  const newYork = await openPage("America/New_York", "en-US");
  const previousDay = await newYork.page.evaluate(() =>
    globalThis.TrackingTime.format("2026-07-01T02:30:00.000Z"),
  );
  matchesLocalTime(previousDay, {
    date: /06\/30\/2026/,
    hour: "22",
    minute: "30",
    second: "00",
    millis: "000",
    zone: /EDT|GMT-4/,
  });
  const beforeDst = await newYork.page.evaluate(() =>
    globalThis.TrackingTime.format("2026-03-08T06:59:59.000Z", "second"),
  );
  const afterDst = await newYork.page.evaluate(() =>
    globalThis.TrackingTime.format("2026-03-08T07:00:00.000Z", "second"),
  );
  matchesLocalTime(beforeDst, {
    date: /03\/08\/2026/,
    hour: "01",
    minute: "59",
    second: "59",
    zone: /EST|GMT-5/,
  });
  matchesLocalTime(afterDst, {
    date: /03\/08\/2026/,
    hour: "03",
    minute: "00",
    second: "00",
    zone: /EDT|GMT-4/,
  });
  await newYork.context.close();

  const kolkata = await openPage("Asia/Kolkata", "en-US");
  const halfHour = await kolkata.page.evaluate(() =>
    globalThis.TrackingTime.format("2026-02-01T12:00:00.000Z"),
  );
  matchesLocalTime(halfHour, {
    date: /02\/01\/2026/,
    hour: "17",
    minute: "30",
    second: "00",
    millis: "000",
    zone: /GMT\+5:30|IST/,
  });
  await kolkata.context.close();

  assert.deepEqual(
    pageErrors,
    [],
    "all scripts loaded by the real layout must run without browser exceptions",
  );

  console.log(
    "Local-time browser integration passed: View SSR/UTC fallback, browser zones, DST, half-hour offset, SQL/ISO values, safe text rendering, precision, live-refresh fragments, and unchanged API/DOM values.",
  );
} finally {
  await browser.close();
  await new Promise((resolveClose) => server.close(resolveClose));
}
