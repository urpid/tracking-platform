import { execFileSync } from "node:child_process";
import {
  mkdirSync,
  readFileSync,
  rmSync,
  statSync,
  chmodSync,
  existsSync,
  writeFileSync,
} from "node:fs";
import { resolve } from "node:path";
import { chromium } from "@playwright/test";

const credentialFile = process.env.TRACKING_SETUP_DATABASE_FILE;
if (!credentialFile) {
  throw new Error("TRACKING_SETUP_DATABASE_FILE is required.");
}

const credentialsStat = statSync(credentialFile);
if ((credentialsStat.mode & 0o777) !== 0o600) {
  throw new Error("The setup database credential file must be mode 0600.");
}
const credentials = JSON.parse(readFileSync(credentialFile, "utf8"));
if (
  typeof credentials.database !== "string" ||
  !/^[a-z][a-z0-9_]*_test$/.test(credentials.database)
) {
  throw new Error(
    "Setup recovery requires a dedicated database ending in _test.",
  );
}
for (const field of ["database", "user", "password", "host", "port"]) {
  if (
    (field === "port" &&
      !(
        Number.isInteger(credentials[field]) ||
        (typeof credentials[field] === "string" &&
          /^\d+$/.test(credentials[field]))
      )) ||
    (field !== "port" && typeof credentials[field] !== "string")
  ) {
    throw new Error("The setup database credential file is invalid.");
  }
}

const artifactRoot = resolve(
  process.env.TRACKING_SETUP_ARTIFACT_ROOT || "tests/_artifacts/http",
);
mkdirSync(artifactRoot, { recursive: true });
const suffix = `${Date.now()}${Math.floor(Math.random() * 1000)}`;
const artifactName = `setup-recovery-${suffix}`;
const serverDirectory = resolve(artifactRoot, artifactName);
if (existsSync(serverDirectory)) {
  throw new Error("The setup recovery directory must not already exist.");
}
const origin = process.env.TRACKING_SETUP_HTTP_ORIGIN || "http://127.0.0.1";
const httpBase =
  process.env.TRACKING_SETUP_HTTP_BASE ||
  `${origin.replace(/\/$/, "")}/TrackingPlatform/code/backend/tests/_artifacts/http`;
const baseURL = `${httpBase.replace(/\/$/, "")}/${artifactName}/`;
const prefix = `sr${suffix.slice(-11)}_`;
const operatorEmail = `setup-recovery-${suffix}@example.invalid`;
const operatorPassword = `Setup-Recovery-${suffix}!`;
const databasePassword = credentials.password;
const wrongDatabasePassword = "deliberately-wrong-setup-password";
const mailFrom = "noreply@example.invalid";

const routeOf = (url) => new URL(url).searchParams.get("route");
const isRouteRequest = (request, method, route) =>
  request.method() === method && routeOf(request.url()) === route;

function safeEqual(actual, expected, field) {
  if (actual !== expected) {
    throw new Error(`Setup field was not preserved: ${field}`);
  }
}

function safeIncludes(actual, expected, field) {
  if (!actual.includes(expected)) {
    throw new Error(`Setup response did not contain the expected ${field}.`);
  }
}

function safeAbsent(actual, unexpected, field) {
  if (actual.includes(unexpected)) {
    throw new Error(`Response exposed ${field}.`);
  }
}

function requestReference(response, field) {
  const reference = response.headers()["x-request-id"] || "";
  if (!/^req_[0-9a-f]{16}$/.test(reference)) {
    throw new Error(`Missing or invalid ${field} request reference.`);
  }
  return reference;
}

function brokenRuntimeSource(source) {
  const withHost = source.replace(
    /('database'\s*=>\s*\[\s*'host'\s*=>\s*)'[^']*'/s,
    "$1'127.0.0.1'",
  );
  const withPort = withHost.replace(
    /('database'\s*=>[\s\S]*?'port'\s*=>\s*)[0-9]+/s,
    "$1 1",
  );
  if (withPort === source) {
    throw new Error(
      "Could not prepare the isolated broken runtime configuration.",
    );
  }
  return withPort;
}

function waitForPost(page, route) {
  return page.waitForResponse(
    (response) => isRouteRequest(response.request(), "POST", route),
    { timeout: 60000 },
  );
}

async function fillSetup(page, language, databaseHost, password) {
  await page.goto(`${baseURL}index.php?route=installer&lang=${language}`);
  await page.selectOption("#environment", "development");
  await page.fill("#base_url", baseURL);
  await page.fill("#mail_from", mailFrom);
  await page.fill("#database_host", databaseHost);
  await page.fill("#database_port", String(credentials.port));
  await page.fill("#database_name", credentials.database);
  await page.fill("#database_user", credentials.user);
  await page.fill("#database_password", password);
  await page.fill("#table_prefix", prefix);
  await page.fill("#operator_email", operatorEmail);
  await page.fill("#operator_password", operatorPassword);
  await page.fill("#operator_password_repeat", operatorPassword);
  await page.check('input[name="terms_accepted"]');
  await page.check('input[name="privacy_accepted"]');
}

async function assertSetupValues(page, databaseHost, password) {
  safeEqual(
    await page.inputValue("#environment"),
    "development",
    "environment",
  );
  safeEqual(await page.inputValue("#base_url"), baseURL, "base URL");
  safeEqual(await page.inputValue("#mail_from"), mailFrom, "mail sender");
  safeEqual(
    await page.inputValue("#database_host"),
    databaseHost,
    "database host",
  );
  safeEqual(
    await page.inputValue("#database_port"),
    String(credentials.port),
    "database port",
  );
  safeEqual(
    await page.inputValue("#database_name"),
    credentials.database,
    "database name",
  );
  safeEqual(
    await page.inputValue("#database_user"),
    credentials.user,
    "database user",
  );
  safeEqual(
    await page.inputValue("#database_password"),
    password,
    "database password",
  );
  safeEqual(await page.inputValue("#table_prefix"), prefix, "table prefix");
  safeEqual(
    await page.isChecked("#drop_existing_tables"),
    true,
    "drop existing tables",
  );
  safeEqual(
    await page.inputValue("#operator_email"),
    operatorEmail,
    "operator email",
  );
  safeEqual(
    await page.inputValue("#operator_password"),
    operatorPassword,
    "operator password",
  );
  safeEqual(
    await page.inputValue("#operator_password_repeat"),
    operatorPassword,
    "operator password confirmation",
  );
  safeEqual(
    await page.isChecked('input[name="terms_accepted"]'),
    true,
    "terms accepted",
  );
  safeEqual(
    await page.isChecked('input[name="privacy_accepted"]'),
    true,
    "privacy accepted",
  );
}

async function submitSetup(page) {
  const responsePromise = waitForPost(page, "installer");
  await page.locator("#setup-form button[type='submit']").click();
  return responsePromise;
}

async function assertFormError(page, text) {
  const region = page.locator("[data-form-feedback]");
  await region.waitFor({ state: "visible" });
  safeIncludes(await region.textContent(), text, "form error");
}

async function assertNoInlineBackButton(page) {
  safeEqual(
    await page
      .locator("[data-form-feedback] button, [data-form-feedback] a")
      .count(),
    0,
    "inline back button",
  );
}

let browser;
try {
  execFileSync(
    "php",
    ["tests/integration/browser/prepare-setup-copy.php", serverDirectory],
    {
      stdio: "ignore",
    },
  );
  browser = await chromium.launch({ headless: true });
  const page = await browser.newPage();
  let setupPosts = 0;
  let loginPosts = 0;
  page.on("request", (request) => {
    if (isRouteRequest(request, "POST", "installer")) setupPosts += 1;
    if (isRouteRequest(request, "POST", "en/login")) loginPosts += 1;
  });

  const wrongHost = "setup-recovery-invalid-host.invalid";
  await fillSetup(page, "de", wrongHost, databasePassword);
  const wrongHostResponse = await submitSetup(page);
  safeEqual(wrongHostResponse.status(), 422, "wrong-host HTTP status");
  await assertFormError(page, "Die Datenbank ist nicht erreichbar");
  await assertSetupValues(page, wrongHost, databasePassword);
  await assertNoInlineBackButton(page);
  await page.fill("#database_host", credentials.host);
  safeEqual(
    await page.inputValue("#database_host"),
    credentials.host,
    "editable database host",
  );

  const logsDirectory = resolve(serverDirectory, "logs");
  chmodSync(logsDirectory, 0o555);
  try {
    await fillSetup(page, "de", credentials.host, databasePassword);
    const storageResponse = await submitSetup(page);
    safeEqual(storageResponse.status(), 500, "storage HTTP status");
    await assertFormError(
      page,
      "Die benötigten Serverordner sind nicht beschreibbar",
    );
    await assertSetupValues(page, credentials.host, databasePassword);
    await assertNoInlineBackButton(page);
  } finally {
    chmodSync(logsDirectory, 0o770);
  }

  await fillSetup(page, "en", credentials.host, wrongDatabasePassword);
  const wrongPasswordResponse = await submitSetup(page);
  safeEqual(wrongPasswordResponse.status(), 422, "wrong-password HTTP status");
  await assertFormError(page, "Database access was denied");
  await assertSetupValues(page, credentials.host, wrongDatabasePassword);
  await assertNoInlineBackButton(page);

  await page.fill("#database_password", databasePassword);
  const installResponse = await submitSetup(page);
  safeEqual(installResponse.status(), 303, "successful setup HTTP status");
  await page.waitForURL(/route=en(?:%2F|\/)login/);
  safeEqual(setupPosts, 4, "setup POST count");

  const locked = await page.goto(`${baseURL}index.php?route=installer&lang=de`);
  safeEqual(locked.status(), 403, "German setup lock status");
  safeIncludes(
    await page.textContent("body"),
    "Einrichtung ist bereits abgeschlossen",
    "German lock message",
  );
  const lockedEnglish = await page.goto(
    `${baseURL}index.php?route=installer&lang=en`,
  );
  safeEqual(lockedEnglish.status(), 403, "English setup lock status");
  safeIncludes(
    await page.textContent("body"),
    "Installation is already complete",
    "English lock message",
  );

  await page.goto(`${baseURL}index.php?route=en/login`);
  const loginForm = page
    .locator("form")
    .filter({ has: page.locator('input[name="email"]') });
  await loginForm.locator('input[name="email"]').fill(operatorEmail);
  await loginForm
    .locator('input[name="password"]')
    .fill("deliberately-wrong-login-password");
  const wrongLoginResponsePromise = page.waitForResponse((response) =>
    isRouteRequest(response.request(), "POST", "en/login"),
  );
  await loginForm.locator("button[type='submit']").click();
  const wrongLoginResponse = await wrongLoginResponsePromise;
  safeEqual(wrongLoginResponse.status(), 200, "wrong-login HTTP status");
  await assertFormError(page, "The email address or password is not correct");
  safeEqual(
    await loginForm.locator('input[name="email"]').inputValue(),
    operatorEmail,
    "login email",
  );
  safeEqual(
    await loginForm.locator('input[name="password"]').inputValue(),
    "deliberately-wrong-login-password",
    "login password",
  );
  await assertNoInlineBackButton(page);
  await loginForm.locator('input[name="password"]').fill(operatorPassword);
  const correctLoginResponsePromise = page.waitForResponse((response) =>
    isRouteRequest(response.request(), "POST", "en/login"),
  );
  await loginForm.locator("button[type='submit']").click();
  const correctLoginResponse = await correctLoginResponsePromise;
  safeEqual(correctLoginResponse.status(), 303, "correct-login HTTP status");
  await page.waitForURL(/route=en(?:%2F|\/)account/);
  safeEqual(loginPosts, 2, "login POST count");
  safeIncludes(
    await page.textContent("body"),
    "Account",
    "logged-in account page",
  );

  const runtimePath = resolve(serverDirectory, "config/runtime.php");
  const runtimeOriginal = readFileSync(runtimePath);
  const runtimeBroken = brokenRuntimeSource(runtimeOriginal.toString("utf8"));
  writeFileSync(runtimePath, runtimeBroken);
  try {
    const germanFailure = await page.goto(
      `${baseURL}index.php?route=de/geraete`,
    );
    safeEqual(germanFailure.status(), 500, "German database failure status");
    const germanBody = await page.textContent("body");
    const germanReference = requestReference(germanFailure, "German");
    safeIncludes(
      germanBody,
      "Die Datenbank konnte nicht erreicht werden",
      "German database failure",
    );
    safeIncludes(germanBody, `Referenz: ${germanReference}`, "German");
    safeAbsent(germanBody, "SQLSTATE", "SQLSTATE");
    safeAbsent(germanBody, databasePassword, "database credentials");

    const englishFailure = await page.goto(
      `${baseURL}index.php?route=en/devices`,
    );
    safeEqual(englishFailure.status(), 500, "English database failure status");
    const englishBody = await page.textContent("body");
    const englishReference = requestReference(englishFailure, "English");
    safeIncludes(
      englishBody,
      "The database could not be reached",
      "English database failure",
    );
    safeIncludes(englishBody, `Reference: ${englishReference}`, "English");
    safeAbsent(englishBody, "SQLSTATE", "SQLSTATE");
    safeAbsent(englishBody, databasePassword, "database credentials");

    const apiUrl = new URL("index.php", baseURL);
    apiUrl.searchParams.set("route", "api/v1/web/devices");
    const apiFailure = await page.evaluate(async (url) => {
      const response = await globalThis.fetch(url, {
        credentials: "same-origin",
        headers: { Accept: "application/json" },
      });
      return {
        status: response.status,
        body: await response.text(),
        requestId: response.headers.get("X-Request-ID") || "",
      };
    }, apiUrl.toString());
    safeEqual(apiFailure.status, 500, "API database failure status");
    safeEqual(
      apiFailure.body,
      '{"success":false,"error":"internal_error"}',
      "API error body",
    );
    if (!/^req_[0-9a-f]{16}$/.test(apiFailure.requestId)) {
      throw new Error("Missing or invalid API request reference.");
    }
    safeAbsent(apiFailure.body, "SQLSTATE", "SQLSTATE");
    safeAbsent(apiFailure.body, databasePassword, "database credentials");
  } finally {
    writeFileSync(runtimePath, runtimeOriginal);
    if (!readFileSync(runtimePath).equals(runtimeOriginal)) {
      throw new Error("The protected runtime configuration was not restored.");
    }
  }
} finally {
  if (browser) await browser.close();
  rmSync(serverDirectory, { recursive: true, force: true });
}

console.log("setup-recovery integration: ok");
