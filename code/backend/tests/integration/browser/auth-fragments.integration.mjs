import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { createServer } from "node:http";
import { chromium } from "@playwright/test";

const render = `
require 'vendor/autoload.php';
$locale = $argv[1];
$kind = $argv[2];
$routes = match ($kind) {
    'reset' => ['de' => 'de/passwort-zuruecksetzen', 'en' => 'en/reset-password'],
    'email_change' => ['de' => 'de/email-aenderung-bestaetigen', 'en' => 'en/confirm-email-change'],
    default => ['de' => 'de/email-bestaetigen', 'en' => 'en/verify-email'],
};
$view = new TrackingPlatform\\Shared\\View\\View(__DIR__ . '/source/templates', $locale);
echo $view->page('Action', 'auth/action', [
    'csrf' => 'synthetic-csrf', 'fragment' => true, 'action_kind' => $kind,
    'values' => [], 'errors' => [], 'action' => $view->route($routes[$locale]),
], ['public_language_routes' => [
    'de' => $view->route($routes['de'], ['lang' => 'de']),
    'en' => $view->route($routes['en'], ['lang' => 'en']),
]]);
`;
const pages = new Map();
for (const locale of ["de", "en"]) {
  for (const kind of ["verify", "reset", "email_change"]) {
    pages.set(
      `${locale}:${kind}`,
      execFileSync("php", ["-r", render, locale, kind], { encoding: "utf8" }),
    );
  }
}
const urls = [];
const posted = [];
const server = createServer(async (request, response) => {
  const url = new URL(request.url, "http://127.0.0.1");
  urls.push(url.href);
  if (
    [
      "/assets/auth.js",
      "/assets/vendor/jquery/jquery.min.js",
      "/assets/local-time.js",
      "/assets/form-feedback.js",
      "/assets/translations.js",
      "/assets/app.css",
    ].includes(url.pathname)
  ) {
    response.setHeader(
      "Content-Type",
      url.pathname.endsWith(".css") ? "text/css" : "text/javascript",
    );
    response.end(readFileSync(`source${url.pathname}`));
    return;
  }
  if (request.method === "POST") {
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    posted.push(Buffer.concat(chunks).toString());
    response.writeHead(303, { Location: "/done" });
    response.end();
    return;
  }
  if (url.pathname === "/done") {
    response.end("Done");
    return;
  }
  const route = url.searchParams.get("route") || "de/email-bestaetigen";
  const locale = route.startsWith("en/") ? "en" : "de";
  const kind = /reset|zuruecksetzen/.test(route)
    ? "reset"
    : /change|aenderung/.test(route)
      ? "email_change"
      : "verify";
  response.setHeader("Content-Type", "text/html; charset=utf-8");
  response.end(pages.get(`${locale}:${kind}`));
});
await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
const base = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ headless: true });
try {
  for (const kind of ["verify", "reset", "email_change"]) {
    const page = await browser.newPage();
    const token = `${{ reset: "rst", verify: "emv", email_change: "ect" }[kind]}_${"a".repeat(43)}`;
    const route =
      kind === "reset"
        ? "de/passwort-zuruecksetzen"
        : kind === "email_change"
          ? "de/email-aenderung-bestaetigen"
          : "de/email-bestaetigen";
    await page.goto(`${base}/index.php?route=${route}#${token}`);
    assert.equal(
      await page.locator("[data-fragment-token]").inputValue(),
      token,
    );
    assert.equal(new URL(page.url()).hash, "");
    const before = posted.length;
    await page.locator('.public-language a[lang="en"]').click();
    assert.equal(
      await page.locator("[data-fragment-token]").inputValue(),
      token,
    );
    assert.equal(new URL(page.url()).hash, "");
    assert.equal(posted.length, before, "Navigation must not consume the link");
    await page.locator('.public-language a[lang="de"]').click();
    assert.equal(
      await page.locator("[data-fragment-token]").inputValue(),
      token,
    );
    if (kind === "reset") {
      await page.locator('[name="password"]').fill("synthetic new password");
      await page
        .locator('[name="password_confirmation"]')
        .fill("synthetic new password");
    }
    await page.locator('[data-fragment-action] button[type="submit"]').click();
    await page.waitForURL(`${base}/done`);
    assert.equal(posted.length, before + 1);
    assert.ok(posted.at(-1).includes(token));
    assert.ok(
      urls.every((url) => !url.includes(token)),
      "Tokens must stay out of HTTP URLs",
    );
    await page.close();
  }
  console.log(
    "Auth fragment browser checks passed: verification/reset/email change, language switches, explicit POST, no token in HTTP URL.",
  );
} finally {
  await browser.close();
  await new Promise((resolve) => server.close(resolve));
}
