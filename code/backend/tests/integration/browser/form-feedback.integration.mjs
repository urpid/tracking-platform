import assert from "node:assert/strict";
import {
  translationsMarkup,
  translationsSource,
  jqueryMarkup,
  jquerySource,
} from "./translations-fixture.mjs";
import { createServer } from "node:http";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { chromium } from "@playwright/test";

const feedbackSource = readFileSync(
  resolve(process.cwd(), "source/assets/form-feedback.js"),
  "utf8",
);
const liveRefreshSource = readFileSync(
  resolve(process.cwd(), "source/assets/live-refresh.js"),
  "utf8",
);
const localTimeSource = readFileSync(
  resolve(process.cwd(), "source/assets/local-time.js"),
  "utf8",
);
const deviceTypeFormSource = readFileSync(
  resolve(process.cwd(), "source/assets/device-type-form.js"),
  "utf8",
);
const setupFormSource = readFileSync(
  resolve(process.cwd(), "source/assets/setup-form.js"),
  "utf8",
);
const counts = { posts: new Map(), gets: new Map() };
let baseURL = "";

function count(map, pathname) {
  const next = (map.get(pathname) || 0) + 1;
  map.set(pathname, next);
  return next;
}

function formMarkup(mode) {
  const action =
    mode === "same-url"
      ? "/form?mode=same-url"
      : mode === "override"
        ? "/submit-default"
        : `/submit-${mode}`;
  const language = mode === "english" ? "en" : "de";
  const extra =
    mode === "override"
      ? '<button id="override" type="submit" formmethod="post" formaction="/submit-override">Override</button>'
      : "";
  const poll =
    mode === "poll"
      ? `<script>${localTimeSource}</script><div id="poll" data-refresh-endpoint="/poll"><p data-live-error hidden>poll error</p></div>
<script>${liveRefreshSource}</script>
<script>
  window.__scheduled = [];
  const __nativeTimeout = window.setTimeout;
  window.setTimeout = (callback, delay, ...args) => {
    if (delay === 10000) {
      window.__scheduled.push(callback);
      return window.__scheduled.length;
    }
    return __nativeTimeout(callback, delay, ...args);
  };
  window.TrackingLiveRefresh.start(document.querySelector('#poll'), () => {});
</script>`
      : "";
  return `<!doctype html>
<html lang="${language}"><head><meta charset="utf-8"><title>Form test</title>
${translationsMarkup}<script src="/assets/form-feedback.js" defer></script></head>
<body>${poll}
<form id="test-form" method="${mode === "override" ? "get" : "post"}" action="${action}" enctype="multipart/form-data">
  <input type="hidden" name="csrf_token" value="old-csrf">
  <input type="hidden" name="form_issued_at" value="old-issued">
  <input type="hidden" name="workflow_id" value="original-workflow">
  <label>Email <input id="email" name="email" type="email" value="old@example.invalid" required></label>
  <label>Password <input id="password" name="password" type="password" required></label>
  <label><input id="accepted" name="accepted" type="checkbox" value="yes"> accepted</label>
  <label>Choice <select id="choice" name="choice"><option value="one">one</option><option value="two">two</option></select></label>
  <label>File <input id="upload" name="upload" type="file" required></label>
  <button id="submit" type="submit">Submit</button>${extra}
</form>
</body></html>`;
}

function errorMarkup(pathname, message) {
  return `<!doctype html><html lang="de"><body>
<p data-form-error>${message}</p>
<form method="post" action="${pathname}">
  <input type="hidden" name="csrf_token" value="fresh-csrf">
  <input type="hidden" name="form_issued_at" value="fresh-issued">
  <input type="hidden" name="workflow_id" value="server-workflow">
</form></body></html>`;
}

function separateErrorMarkup() {
  return `<!doctype html><html lang="de"><head>
${translationsMarkup}<script src="/assets/form-feedback.js" defer></script></head><body>
<main><p data-form-error>Separater Fehlerseitenfehler</p>
<button type="button" data-history-back>Zurück</button></main>
</body></html>`;
}

function deviceTypeFormMarkup() {
  return `<!doctype html><html lang="de"><head>
<meta charset="utf-8">${jqueryMarkup}<script src="/assets/device-type-form.js" defer></script></head><body>
<form id="device-type-form">
  <label for="owner_email">Owner</label>
  <select id="owner_email" name="owner_email"><option value="owner-a@example.invalid" selected>Owner A</option><option value="owner-b@example.invalid">Owner B</option></select>
  <label for="device_type_public_id">Type</label>
  <select id="device_type_public_id" name="device_type_public_id">
    <option value="">No type</option>
    <option value="type-a" data-owner="owner-a@example.invalid" selected>Type A</option>
    <option value="type-b" data-owner="owner-b@example.invalid">Type B</option>
  </select>
</form></body></html>`;
}

function setupFormMarkup() {
  return `<!doctype html><html lang="de"><head>
<meta charset="utf-8">${jqueryMarkup}<script src="/assets/setup-form.js" defer></script></head><body>
<form id="setup-form">
  <label for="base_url">Base URL</label>
  <input id="base_url" name="base_url" type="url" value="">
  <label for="database_host">Database host</label>
  <input id="database_host" name="database_host" value="">
</form></body></html>`;
}

function send(response, status, body, headers = {}) {
  response.writeHead(status, {
    "Content-Type": "text/html; charset=utf-8",
    ...headers,
  });
  response.end(body);
}

const server = createServer((request, response) => {
  const url = new URL(request.url || "/", "http://127.0.0.1");
  const pathname = url.pathname;
  if (request.headers["x-requested-with"] === "XMLHttpRequest") {
    response.setHeader("X-Tracking-Request-Method", request.method);
  }
  if (pathname === "/assets/vendor/jquery/jquery.min.js") {
    response.writeHead(200, { "Content-Type": "text/javascript" });
    response.end(jquerySource);
    return;
  }
  if (pathname === "/assets/replacement.js") {
    response.writeHead(200, { "Content-Type": "text/javascript" });
    response.end(
      'window.replacementInitializations = (window.replacementInitializations || 0) + 1; jQuery("#replacement-button").on("click", function () { window.replacementClicks = (window.replacementClicks || 0) + 1; });',
    );
    return;
  }
  if (request.method === "GET") count(counts.gets, pathname);
  if (request.method === "POST") count(counts.posts, pathname);
  if (pathname === "/assets/translations.js" && request.method === "GET") {
    response.writeHead(200, {
      "Content-Type": "text/javascript; charset=utf-8",
    });
    response.end(translationsSource);
    return;
  }
  if (pathname === "/assets/form-feedback.js" && request.method === "GET") {
    response.writeHead(200, {
      "Content-Type": "text/javascript; charset=utf-8",
    });
    response.end(feedbackSource);
    return;
  }
  if (pathname === "/assets/live-refresh.js" && request.method === "GET") {
    response.writeHead(200, {
      "Content-Type": "text/javascript; charset=utf-8",
    });
    response.end(liveRefreshSource);
    return;
  }
  if (pathname === "/assets/local-time.js" && request.method === "GET") {
    response.writeHead(200, {
      "Content-Type": "text/javascript; charset=utf-8",
    });
    response.end(localTimeSource);
    return;
  }
  if (pathname === "/assets/device-type-form.js" && request.method === "GET") {
    response.writeHead(200, {
      "Content-Type": "text/javascript; charset=utf-8",
    });
    response.end(deviceTypeFormSource);
    return;
  }
  if (pathname === "/device-type-form" && request.method === "GET") {
    send(response, 200, deviceTypeFormMarkup(), {
      "Content-Security-Policy":
        "default-src 'self'; script-src 'self'; style-src 'self'; base-uri 'none'; form-action 'self'",
    });
    return;
  }
  if (pathname === "/assets/setup-form.js" && request.method === "GET") {
    response.writeHead(200, {
      "Content-Type": "text/javascript; charset=utf-8",
    });
    response.end(setupFormSource);
    return;
  }
  if (pathname === "/setup-form" && request.method === "GET") {
    send(response, 200, setupFormMarkup(), {
      "Content-Security-Policy":
        "default-src 'self'; script-src 'self'; style-src 'self'; base-uri 'none'; form-action 'self'",
    });
    return;
  }
  if (pathname === "/form" && request.method === "GET") {
    if (
      url.searchParams.get("mode") === "same-url" &&
      (counts.posts.get("/form") || 0) > 0
    ) {
      send(
        response,
        200,
        '<!doctype html><html><body><h1 id="same-url-success">Saved</h1></body></html>',
      );
      return;
    }
    send(response, 200, formMarkup(url.searchParams.get("mode") || "error422"));
    return;
  }
  if (pathname === "/poll" && request.method === "GET") {
    response.writeHead(200, {
      "Content-Type": "application/json; charset=utf-8",
    });
    response.end(JSON.stringify({ success: true }));
    return;
  }
  if (pathname === "/success" && request.method === "GET") {
    send(
      response,
      200,
      '<!doctype html><html lang="de"><body><h1 id="success">Success</h1></body></html>',
    );
    return;
  }
  if (pathname === "/final-error" && request.method === "GET") {
    send(response, 500, separateErrorMarkup());
    return;
  }
  if (pathname === "/submit-network" && request.method === "POST") {
    request.socket.destroy();
    return;
  }
  if (request.method !== "POST") {
    send(response, 404, "not found");
    return;
  }
  let body = Buffer.alloc(0);
  request.on("data", (chunk) => {
    body = Buffer.concat([body, chunk]);
  });
  request.on("end", () => {
    if (pathname === "/submit-error422") {
      assert.match(
        request.headers["content-type"],
        /^multipart\/form-data; boundary=/,
      );
      const payload = body.toString();
      const repeated = postCount(pathname) > 1;
      assert.ok(
        payload.includes(
          'name="csrf_token"\r\n\r\n' +
            (repeated ? "fresh-csrf" : "old-csrf") +
            "\r\n",
        ),
      );
      assert.ok(
        payload.includes(
          'name="form_issued_at"\r\n\r\n' +
            (repeated ? "fresh-issued" : "old-issued") +
            "\r\n",
        ),
      );
      assert.ok(
        payload.includes(
          'name="upload"; filename="proof.txt"\r\nContent-Type: text/plain\r\n\r\nfile-content\r\n',
        ),
      );
    }
    if (pathname === "/form" && url.searchParams.get("mode") === "same-url") {
      response.writeHead(303, { Location: "/form?mode=same-url" });
      response.end();
      return;
    }
    if (pathname === "/submit-replace-init") {
      send(
        response,
        200,
        `<!doctype html><html><head>${jqueryMarkup}<script src="/assets/replacement.js" defer></script></head><body><button id="replacement-button">Click</button></body></html>`,
      );
      return;
    }
    if (pathname === "/submit-redirect") {
      response.writeHead(303, { Location: "/success" });
      response.end();
      return;
    }
    if (pathname === "/submit-redirect-error") {
      response.writeHead(303, { Location: "/final-error" });
      response.end();
      return;
    }
    if (pathname === "/submit-share" || pathname === "/submit-poll") {
      send(
        response,
        200,
        '<!doctype html><html lang="de"><body><h1>Share link created</h1><a id="share-link" href="/share#one-time-token">/share#one-time-token</a></body></html>',
      );
      return;
    }
    if (pathname === "/submit-pending") {
      setTimeout(
        () => send(response, 422, errorMarkup(pathname, "Pending error")),
        250,
      );
      return;
    }
    if (pathname === "/submit-error200") {
      send(response, 200, errorMarkup(pathname, "Validation error"));
      return;
    }
    if (pathname === "/submit-error503") {
      send(response, 503, errorMarkup(pathname, "Konkreter Speicherfehler"));
      return;
    }
    if (pathname === "/submit-error500") {
      send(
        response,
        500,
        '<!doctype html><html lang="de"><body><h1>Internal failure</h1></body></html>',
      );
      return;
    }
    if (pathname === "/submit-english") {
      send(
        response,
        500,
        '<!doctype html><html lang="en"><body><h1>Internal failure</h1></body></html>',
      );
      return;
    }
    if (pathname === "/submit-override") {
      assert.match(body.toString(), /original-workflow/);
      send(response, 422, errorMarkup(pathname, "Override error"));
      return;
    }
    if (pathname === "/submit-target") {
      send(response, 422, errorMarkup(pathname, "Target error"));
      return;
    }
    send(response, 422, errorMarkup(pathname, "Server validation error"));
  });
});

function postCount(pathname) {
  return counts.posts.get(pathname) || 0;
}

function getCount(pathname) {
  return counts.gets.get(pathname) || 0;
}

async function fillForm(page, mode) {
  await page.goto(`${baseURL}/form?mode=${mode}`);
  await page.fill("#email", "filled@example.invalid");
  await page.fill("#password", "keep-this-password");
  await page.check("#accepted");
  await page.selectOption("#choice", "two");
  await page.setInputFiles("#upload", {
    name: "proof.txt",
    mimeType: "text/plain",
    buffer: Buffer.from("file-content"),
  });
}

async function feedback(page) {
  const region = page.locator("[data-form-feedback]");
  await region.waitFor({ state: "visible" });
  return region;
}

const browser = await chromium.launch({ headless: true });
const page = await browser.newPage();
await new Promise((resolveListen) =>
  server.listen(0, "127.0.0.1", resolveListen),
);
const address = server.address();
assert.ok(address && typeof address === "object");
baseURL = `http://127.0.0.1:${address.port}`;
await page.setExtraHTTPHeaders({ "X-Integration-Test": "form-feedback" });

try {
  await fillForm(page, "error422");
  await page.click("#submit");
  const errorRegion = await feedback(page);
  assert.match(await errorRegion.textContent(), /Server validation error/);
  assert.equal(await page.inputValue("#email"), "filled@example.invalid");
  assert.equal(await page.inputValue("#password"), "keep-this-password");
  assert.equal(await page.isChecked("#accepted"), true);
  assert.equal(await page.inputValue("#choice"), "two");
  assert.equal(
    await page.locator("#upload").evaluate((input) => input.files.length),
    1,
  );
  assert.equal(await page.inputValue('input[name="csrf_token"]'), "fresh-csrf");
  assert.equal(
    await page.inputValue('input[name="form_issued_at"]'),
    "fresh-issued",
  );
  assert.equal(
    await page.inputValue('input[name="workflow_id"]'),
    "original-workflow",
  );
  assert.equal(postCount("/submit-error422"), 1);
  assert.equal(
    await page.evaluate(() =>
      globalThis.document.activeElement?.matches("[data-form-feedback]"),
    ),
    true,
  );
  assert.equal(
    await page
      .locator("[data-form-feedback] button, [data-form-feedback] a")
      .count(),
    0,
  );
  await page.fill("#email", "corrected@example.invalid");
  assert.equal(await page.inputValue("#email"), "corrected@example.invalid");
  assert.equal(postCount("/submit-error422"), 1);
  await page.click("#submit");
  await page.waitForFunction(
    () =>
      globalThis.document
        .querySelector("#test-form")
        .getAttribute("aria-busy") === "false",
  );
  assert.equal(postCount("/submit-error422"), 2);

  await fillForm(page, "error200");
  await page.click("#submit");
  assert.match(await (await feedback(page)).textContent(), /Validation error/);

  await fillForm(page, "error503");
  await page.click("#submit");
  const unavailable = await (await feedback(page)).textContent();
  assert.match(unavailable, /Konkreter Speicherfehler/);
  assert.doesNotMatch(unavailable, /Angaben/);

  await fillForm(page, "error500");
  await page.click("#submit");
  const serverFailure = await (await feedback(page)).textContent();
  assert.match(serverFailure, /Server konnte die Anfrage nicht abschließen/);
  assert.doesNotMatch(serverFailure, /prüfe deine Angaben/);

  await fillForm(page, "english");
  await page.click("#submit");
  const englishFailure = await (await feedback(page)).textContent();
  assert.match(englishFailure, /server could not complete the request/);
  assert.doesNotMatch(englishFailure, /Check your input/);

  await fillForm(page, "network");
  await page.click("#submit");
  const ambiguous = await (await feedback(page)).textContent();
  assert.match(ambiguous, /bereits übernommen/);
  assert.doesNotMatch(ambiguous, /konnte nicht gesendet/);

  await fillForm(page, "pending");
  await page.click("#submit");
  await page.evaluate(() =>
    globalThis.document.querySelector("#test-form").requestSubmit(),
  );
  await feedback(page);
  assert.equal(postCount("/submit-pending"), 1);

  await fillForm(page, "redirect");
  await page.click("#submit");
  await page.waitForURL(/\/success$/);
  assert.equal(postCount("/submit-redirect"), 1);
  assert.equal(postCount("/success"), 0);
  assert.ok(getCount("/success") >= 1);

  const previousGets = getCount("/form");
  await fillForm(page, "same-url");
  await page.click("#submit");
  await page.locator("#same-url-success").waitFor();
  assert.equal(postCount("/form"), 1);
  assert.equal(
    getCount("/form") - previousGets,
    3,
    "same-URL redirect must navigate with GET after the XHR redirect",
  );

  await fillForm(page, "replace-init");
  await page.click("#submit");
  await page.locator("#replacement-button").click();
  assert.equal(
    await page.evaluate(() => globalThis.replacementInitializations),
    1,
  );
  assert.equal(await page.evaluate(() => globalThis.replacementClicks), 1);
  assert.equal(await page.locator('script[src*="jquery.min.js"]').count(), 1);
  assert.equal(postCount("/submit-replace-init"), 1);

  await fillForm(page, "redirect-error");
  await page.click("#submit");
  const redirectedFailure = await (await feedback(page)).textContent();
  assert.match(redirectedFailure, /Separater Fehlerseitenfehler/);
  assert.equal(postCount("/submit-redirect-error"), 1);
  assert.match(page.url(), /\/form\?mode=redirect-error$/);
  assert.equal(await page.inputValue("#password"), "keep-this-password");

  const separateError = await page.goto(`${baseURL}/final-error`);
  assert.equal(separateError.status(), 500);
  assert.equal(await page.locator("[data-history-back]").count(), 1);

  await fillForm(page, "share");
  await page.click("#submit");
  await page.locator("#share-link").waitFor({ state: "visible" });
  assert.equal(
    await page.locator("#share-link").textContent(),
    "/share#one-time-token",
  );

  await fillForm(page, "override");
  await page.click("#override");
  assert.match(await (await feedback(page)).textContent(), /Override error/);
  assert.equal(postCount("/submit-override"), 1);
  assert.equal(postCount("/submit-default"), 0);

  await fillForm(page, "target");
  await page
    .locator("#test-form")
    .evaluate((form) => form.setAttribute("target", "form-target-window"));
  const popupPromise = page.waitForEvent("popup");
  await page.click("#submit");
  const popup = await popupPromise;
  await popup.waitForLoadState();
  assert.equal(postCount("/submit-target"), 1);
  assert.equal(await page.locator("[data-form-feedback]").count(), 0);
  await popup.close();

  await fillForm(page, "target");
  await page
    .locator("#submit")
    .evaluate((button) =>
      button.setAttribute("formtarget", "submitter-target-window"),
    );
  const overridePopupPromise = page.waitForEvent("popup");
  await page.click("#submit");
  const overridePopup = await overridePopupPromise;
  await overridePopup.waitForLoadState();
  assert.equal(postCount("/submit-target"), 2);
  assert.equal(await page.locator("[data-form-feedback]").count(), 0);
  await overridePopup.close();

  await fillForm(page, "poll");
  await page.waitForFunction(
    () => (globalThis.window.__scheduled || []).length > 0,
  );
  const beforeReplacePolls = getCount("/poll");
  await page.click("#submit");
  await page.locator("#share-link").waitFor({ state: "visible" });
  await page.evaluate(() =>
    (globalThis.window.__scheduled || []).forEach((callback) => callback()),
  );
  await page.waitForTimeout(100);
  assert.equal(getCount("/poll"), beforeReplacePolls);

  const deviceTypePage = await page.goto(`${baseURL}/device-type-form`);
  assert.match(
    deviceTypePage.headers()["content-security-policy"] || "",
    /script-src 'self'/,
  );
  assert.doesNotMatch(
    deviceTypePage.headers()["content-security-policy"] || "",
    /unsafe-inline/,
  );
  assert.equal(
    await page.locator("#device_type_public_id").inputValue(),
    "type-a",
  );
  assert.equal(
    await page
      .locator('#device_type_public_id option[value="type-a"]')
      .evaluate((option) => option.hidden),
    false,
  );
  assert.equal(
    await page
      .locator('#device_type_public_id option[value="type-b"]')
      .evaluate((option) => option.hidden),
    true,
  );
  await page.selectOption("#owner_email", "owner-b@example.invalid");
  assert.equal(await page.locator("#device_type_public_id").inputValue(), "");
  assert.equal(
    await page
      .locator('#device_type_public_id option[value="type-a"]')
      .evaluate((option) => option.hidden),
    true,
  );
  assert.equal(
    await page
      .locator('#device_type_public_id option[value="type-b"]')
      .evaluate((option) => option.hidden),
    false,
  );
  await page.selectOption("#device_type_public_id", "type-b");
  await page.selectOption("#owner_email", "owner-a@example.invalid");
  assert.equal(await page.locator("#device_type_public_id").inputValue(), "");
  assert.equal(
    await page
      .locator('#device_type_public_id option[value="type-b"]')
      .evaluate((option) => option.hidden),
    true,
  );

  const setupPage = await page.goto(`${baseURL}/setup-form`);
  assert.match(
    setupPage.headers()["content-security-policy"] || "",
    /script-src 'self'/,
  );
  assert.doesNotMatch(
    setupPage.headers()["content-security-policy"] || "",
    /unsafe-inline/,
  );
  await page.fill("#base_url", "https://tp.justweird.one:8443/tracker/");
  assert.equal(await page.inputValue("#database_host"), "tp.justweird.one");
  await page.fill("#base_url", "http://[::1]:8080/tracker/");
  assert.equal(await page.inputValue("#database_host"), "::1");
  await page.fill("#database_host", "localhost");
  await page.fill("#base_url", "https://other.example.invalid/");
  assert.equal(await page.inputValue("#database_host"), "localhost");
  await page.fill("#database_host", "");
  await page.fill("#base_url", "https://restored.example.invalid/");
  assert.equal(
    await page.inputValue("#database_host"),
    "restored.example.invalid",
  );
} finally {
  await browser.close();
  await new Promise((resolveClose) => server.close(resolveClose));
}

console.log("form-feedback integration: ok");
