import { execFileSync } from "node:child_process";
import { randomBytes } from "node:crypto";
import { existsSync, mkdirSync, readFileSync, rmSync, statSync } from "node:fs";
import { resolve } from "node:path";
import { chromium } from "@playwright/test";

const credentialFile = process.env.TRACKING_SETUP_DATABASE_FILE;
if (!credentialFile) {
  throw new Error("TRACKING_SETUP_DATABASE_FILE is required.");
}

let credentials;
try {
  if ((statSync(credentialFile).mode & 0o777) !== 0o600) {
    throw new Error("invalid mode");
  }
  credentials = JSON.parse(readFileSync(credentialFile, "utf8"));
} catch {
  throw new Error("The setup database credential file is invalid.");
}
if (
  typeof credentials !== "object" ||
  credentials === null ||
  typeof credentials.database !== "string" ||
  !/^[a-z][a-z0-9_]*_test$/.test(credentials.database) ||
  typeof credentials.user !== "string" ||
  typeof credentials.password !== "string" ||
  typeof credentials.host !== "string" ||
  !(
    Number.isInteger(credentials.port) ||
    (typeof credentials.port === "string" && /^\d+$/.test(credentials.port))
  )
) {
  throw new Error("The setup database credential file is invalid.");
}

const artifactRoot = resolve(
  process.env.TRACKING_SETUP_ARTIFACT_ROOT || "tests/_artifacts/http",
);
mkdirSync(artifactRoot, { recursive: true });
const suffix = `${Date.now()}${Math.floor(Math.random() * 1000)}`;
const artifactName = `device-types-reauth-${suffix}`;
const serverDirectory = resolve(artifactRoot, artifactName);
const origin = process.env.TRACKING_SETUP_HTTP_ORIGIN || "http://127.0.0.1";
const httpBase =
  process.env.TRACKING_SETUP_HTTP_BASE ||
  `${origin.replace(/\/$/, "")}/TrackingPlatform/code/backend/tests/_artifacts/http`;
const baseURL = `${httpBase.replace(/\/$/, "")}/${artifactName}/`;
const tablePrefix = `sr${suffix.slice(-11)}_`;
const operatorEmail = `ur${suffix}@example.invalid`;
const initialPassword = `Ui-${suffix}-Current!`;
const changedPassword = `Ui-${suffix}-Changed!`;
const databasePort = String(credentials.port);

function routeOf(url) {
  return new URL(url).searchParams.get("route") || "";
}

function routeURL(route) {
  return `${baseURL}index.php?route=${encodeURIComponent(route)}`;
}

function requireEqual(actual, expected, label) {
  if (actual !== expected) {
    throw new Error(`Unexpected ${label}.`);
  }
}

function requireContains(actual, expected, label) {
  if (!actual.includes(expected)) {
    throw new Error(`Expected ${label}.`);
  }
}

function requireAbsent(actual, unexpected, label) {
  if (actual.includes(unexpected)) {
    throw new Error(`Unexpected ${label}.`);
  }
}

async function waitForRoute(page, expectedRoute, timeout = 15000) {
  const deadline = Date.now() + timeout;
  while (Date.now() < deadline) {
    if (routeOf(page.url()) === expectedRoute) return;
    await page.waitForTimeout(50);
  }
  throw new Error("Expected navigation did not complete.");
}

async function waitForDeviceRoute(page, locale = "de", timeout = 15000) {
  const prefix = locale === "en" ? "en/devices/dev_" : "de/geraete/dev_";
  const deadline = Date.now() + timeout;
  while (Date.now() < deadline) {
    if (routeOf(page.url()).startsWith(prefix)) return routeOf(page.url());
    await page.waitForTimeout(50);
  }
  throw new Error("Expected device navigation did not complete.");
}

async function waitForInputValue(page, locator, expected, timeout = 15000) {
  const deadline = Date.now() + timeout;
  while (Date.now() < deadline) {
    const value = await locator.inputValue();
    if (typeof expected === "function" ? expected(value) : value === expected) {
      return;
    }
    await page.waitForTimeout(50);
  }
  throw new Error("Expected form state did not arrive.");
}

async function postResponse(page, routePredicate, action) {
  const responsePromise = page.waitForResponse((response) => {
    return (
      response.request().method() === "POST" &&
      routePredicate(routeOf(response.url()))
    );
  });
  try {
    await action();
  } catch (error) {
    void responsePromise.catch(() => null);
    throw error;
  }
  return responsePromise;
}

async function postResponseAndFollowRedirect(page, routePredicate, action) {
  const navigationPromise = page.waitForNavigation({
    waitUntil: "domcontentloaded",
  });
  try {
    const response = await postResponse(page, routePredicate, action);
    const location = response.headers().location;
    if (location) {
      await navigationPromise;
      requireEqual(
        page.url(),
        new URL(location, response.url()).href,
        "redirect target",
      );
    } else {
      void navigationPromise.catch(() => null);
    }
    return response;
  } catch (error) {
    void navigationPromise.catch(() => null);
    throw error;
  }
}

async function bodyText(page) {
  return (await page.textContent("body")) || "";
}

async function requireText(page, text, label) {
  requireContains(await bodyText(page), text, label);
}

async function fillSetup(page) {
  const response = await page.goto(
    `${baseURL}index.php?route=installer&lang=de`,
  );
  requireEqual(response?.status(), 200, "setup status");
  await page.selectOption("#environment", "development");
  await page.fill("#base_url", baseURL);
  await page.fill("#mail_from", "noreply@example.invalid");
  await page.fill("#database_host", credentials.host);
  await page.fill("#database_port", databasePort);
  await page.fill("#database_name", credentials.database);
  await page.fill("#database_user", credentials.user);
  await page.fill("#database_password", credentials.password);
  await page.fill("#table_prefix", tablePrefix);
  await page.fill("#operator_email", operatorEmail);
  await page.fill("#operator_password", initialPassword);
  await page.fill("#operator_password_repeat", initialPassword);
  await page.check('input[name="terms_accepted"]');
  await page.check('input[name="privacy_accepted"]');
  await page.getByRole("button", { name: "Plattform einrichten" }).click();
  await waitForRoute(page, "de/anmelden", 60000);
}

async function loginDirectToDevices(page) {
  await page.fill("#email", operatorEmail);
  await page.fill("#password", initialPassword);
  await page.getByRole("button", { name: "Anmelden" }).click();
  await waitForRoute(page, "de/geraete");
  requireEqual(
    await page.locator("[data-reauthentication-dialog]").count(),
    0,
    "removed reauthentication dialog",
  );
}

async function createDeviceType(page, name, description) {
  await page.goto(routeURL("de/geraetetypen"));
  await page.getByRole("link", { name: "Gerätetyp anlegen" }).click();
  await page.fill("#device-type-name", name);
  await page.fill("#device-type-description", description);
  await page.selectOption("#device-type-owner", operatorEmail);
  await page.getByRole("button", { name: "Speichern" }).click();
  await waitForRoute(page, "de/geraetetypen");
  await requireText(page, name, "created device type");
}

async function editDeviceType(page, oldName, newName) {
  const card = page.locator("article").filter({ hasText: oldName });
  await card.getByRole("link", { name: "Bearbeiten" }).click();
  await page.fill("#device-type-name", newName);
  await page.fill("#device-type-description", "geänderte Beschreibung");
  await page.getByRole("button", { name: "Speichern" }).click();
  await waitForRoute(page, "de/geraetetypen");
  await requireText(page, newName, "updated device type");
}

async function createDevice(page, name, description, typeLabel = null) {
  await page.goto(routeURL("de/geraete"));
  await page.getByRole("link", { name: "Gerät anlegen" }).click();
  await page.fill("#name", name);
  await page.fill("#description", description);
  await page.selectOption("#owner_email", operatorEmail);
  await page.selectOption("#device_type_public_id", {
    label: typeLabel || "Kein Gerätetyp",
  });
  await page.getByRole("button", { name: "Speichern" }).click();
  return waitForDeviceRoute(page);
}

function token() {
  return `dvt_${randomBytes(32).toString("base64url")}`;
}

let browser = null;
let page = null;
try {
  if (existsSync(serverDirectory)) {
    throw new Error("The isolated HTTP test directory already exists.");
  }
  execFileSync(
    "php",
    ["tests/integration/browser/prepare-setup-copy.php", serverDirectory],
    {
      stdio: "ignore",
    },
  );

  browser = await chromium.launch({ headless: true });
  page = await browser.newPage();
  const postCounts = new Map();
  page.on("request", (request) => {
    if (request.method() !== "POST") return;
    const route = routeOf(request.url());
    postCounts.set(route, (postCounts.get(route) || 0) + 1);
  });
  const posts = (route) => postCounts.get(route) || 0;

  await fillSetup(page);
  await loginDirectToDevices(page);

  const unicodeName = "🙂".repeat(255);
  const unicodeDescription = "🙂".repeat(65535);
  await page.goto(routeURL("de/geraetetypen/neu"));
  await page.fill("#device-type-name", unicodeName);
  await page.fill("#device-type-description", unicodeDescription);
  requireEqual(
    await page.locator("#device-type-name").inputValue(),
    unicodeName,
    "complete Unicode name before submit",
  );
  requireEqual(
    await page.locator("#device-type-description").inputValue(),
    unicodeDescription,
    "complete Unicode description before submit",
  );
  await page.selectOption("#device-type-owner", operatorEmail);
  await page.getByRole("button", { name: "Speichern" }).click();
  await waitForRoute(page, "de/geraetetypen");
  await page
    .locator("article")
    .filter({ hasText: unicodeName })
    .getByRole("link", { name: "Bearbeiten" })
    .click();
  requireEqual(
    await page.locator("#device-type-name").inputValue(),
    unicodeName,
    "stored Unicode name",
  );
  requireEqual(
    await page.locator("#device-type-description").inputValue(),
    unicodeDescription,
    "stored Unicode description",
  );
  await page.fill("#device-type-name", "a".repeat(256));
  const oversizedNameResponse = await postResponse(
    page,
    (route) => route.endsWith("/bearbeiten"),
    () => page.getByRole("button", { name: "Speichern" }).click(),
  );
  requireEqual(oversizedNameResponse.status(), 422, "oversized name rejection");
  requireEqual(
    await page.locator("#device-type-name").inputValue(),
    "a".repeat(256),
    "oversized name retained after error",
  );

  const typeName = `Browser-Typ-${suffix}`;
  const editedTypeName = `${typeName}-geändert`;
  await createDeviceType(page, typeName, "isolierter Gerätetyp");
  await page.goto(routeURL("de/geraetetypen"));
  await editDeviceType(page, typeName, editedTypeName);

  const typedDeviceName = `Browser-Gerät-${suffix}`;
  const typedDeviceRoute = await createDevice(
    page,
    typedDeviceName,
    "isolierter Gerätetest",
    editedTypeName,
  );
  await requireText(page, typedDeviceName, "created typed device");
  await requireText(page, editedTypeName, "assigned device type");
  await page.getByRole("link", { name: "Einstellungen", exact: true }).click();
  if (!(await page.locator("#device_type_public_id").inputValue())) {
    throw new Error("Expected an assigned device type value.");
  }

  await page.fill("#device-name", `${typedDeviceName}-bearbeitet`);
  await page.fill("#device-description", "bearbeitete Gerätedaten");
  const deviceEditRoute = `${typedDeviceRoute}/bearbeiten`;
  const deviceEditForm = page
    .locator("form")
    .filter({ has: page.locator("#device-name") });
  const editedDeviceResponse = await postResponseAndFollowRedirect(
    page,
    (route) => route === deviceEditRoute,
    () =>
      deviceEditForm
        .getByRole("button", { name: "Änderungen speichern" })
        .click(),
  );
  requireEqual(editedDeviceResponse.status(), 303, "device edit status");
  await requireText(page, `${typedDeviceName}-bearbeitet`, "edited device");

  await page.selectOption("#device_type_public_id", {
    label: "Kein Gerätetyp",
  });
  const removedTypeResponse = await postResponseAndFollowRedirect(
    page,
    (route) => route === deviceEditRoute,
    () =>
      deviceEditForm
        .getByRole("button", { name: "Änderungen speichern" })
        .click(),
  );
  requireEqual(removedTypeResponse.status(), 303, "device type removal status");
  requireEqual(
    await page.locator("#device_type_public_id").inputValue(),
    "",
    "optional empty device type",
  );

  await page.selectOption("#device_type_public_id", { label: editedTypeName });
  const reassignedTypeResponse = await postResponseAndFollowRedirect(
    page,
    (route) => route === deviceEditRoute,
    () =>
      deviceEditForm
        .getByRole("button", { name: "Änderungen speichern" })
        .click(),
  );
  requireEqual(
    reassignedTypeResponse.status(),
    303,
    "device type reassignment status",
  );
  await requireText(page, editedTypeName, "reassigned device type");

  const untypedDeviceName = `Browser-Ohne-Typ-${suffix}`;
  await createDevice(page, untypedDeviceName, "Gerät ohne optionalen Typ");
  await page.getByRole("link", { name: "Einstellungen", exact: true }).click();
  requireEqual(
    await page.locator("#device_type_public_id").inputValue(),
    "",
    "device without type",
  );
  await requireText(page, untypedDeviceName, "device without type");

  await page.goto(routeURL("de/geraetetypen"));
  const editedTypeCard = page
    .locator("article")
    .filter({ hasText: editedTypeName });
  await editedTypeCard.getByRole("link", { name: "Bearbeiten" }).click();
  const typeDeleteResponse = await postResponse(
    page,
    (route) => route.endsWith("/loeschen"),
    () => page.getByRole("button", { name: "Gerätetyp löschen" }).click(),
  );
  requireEqual(typeDeleteResponse.status(), 422, "assigned type delete status");
  await requireText(
    page,
    "Der Gerätetyp wird noch von einem Gerät verwendet.",
    "assigned type delete error",
  );

  await page.goto(routeURL("de/konto"));
  requireEqual(
    await page.locator("[data-reauthentication-dialog]").count(),
    0,
    "account dialog removed",
  );
  const passwordChangeForm = page.locator("form").filter({
    has: page.locator('input[name="action"][value="password_change"]'),
  });
  await passwordChangeForm
    .locator("#account-current-password")
    .fill("wrong-account-password");
  await passwordChangeForm.locator("#password").fill(changedPassword);
  await passwordChangeForm
    .locator("#password_confirmation")
    .fill(changedPassword);
  const accountRoute = "de/konto";
  const wrongAccountResponse = await postResponse(
    page,
    (route) => route === accountRoute,
    () =>
      passwordChangeForm
        .getByRole("button", { name: "Passwort ändern" })
        .click(),
  );
  requireEqual(
    wrongAccountResponse.status(),
    200,
    "wrong account password status",
  );
  const accountFeedback = page.locator("[data-form-feedback]");
  await accountFeedback.waitFor({ state: "visible" });
  requireEqual(
    await page.locator("#password").inputValue(),
    changedPassword,
    "new password retention",
  );
  requireEqual(
    await page.locator("#password_confirmation").inputValue(),
    changedPassword,
    "new password confirmation retention",
  );
  requireAbsent(
    await accountFeedback.textContent(),
    initialPassword,
    "current password in error",
  );
  await passwordChangeForm
    .locator("#account-current-password")
    .fill(initialPassword);
  const successfulAccountResponse = await postResponse(
    page,
    (route) => route === accountRoute,
    () =>
      passwordChangeForm
        .getByRole("button", { name: "Passwort ändern" })
        .click(),
  );
  requireEqual(
    successfulAccountResponse.status(),
    303,
    "successful password change status",
  );
  await page.waitForURL(
    (url) => url.searchParams.get("notice") === "password_change",
  );

  await page.goto(routeURL(`${typedDeviceRoute}/einstellungen`));
  const tokenRoute = `${typedDeviceRoute}/token`;
  const revokeRoute = `${typedDeviceRoute}/token/revoke`;
  const deleteRoute = `${typedDeviceRoute}/loeschen`;
  const tokenForm = page
    .locator("form")
    .filter({ has: page.locator('input[name="device_token"]') });
  requireEqual(
    await tokenForm.getAttribute("data-reauthentication-required"),
    null,
    "initial token overlay marker",
  );
  await tokenForm.locator('input[name="device_token"]').fill(token());
  const initialImportResponse = await postResponseAndFollowRedirect(
    page,
    (route) => route === tokenRoute,
    () =>
      page.locator('button[type="submit"][form="token-assign-form"]').click(),
  );
  requireEqual(
    initialImportResponse.status(),
    303,
    "initial token import status",
  );
  await waitForInputValue(page, page.locator('input[name="device_token"]'), "");
  const tokenFormAfterImport = page
    .locator("form")
    .filter({ has: page.locator('input[name="device_token"]') });
  requireEqual(
    await tokenFormAfterImport.getAttribute("data-reauthentication-required"),
    null,
    "rotation overlay marker absent",
  );

  const rotationForm = page
    .locator("form")
    .filter({ has: page.locator('input[name="device_token"]') });
  await rotationForm.locator('input[name="device_token"]').fill(token());
  const successfulRotationResponse = await postResponseAndFollowRedirect(
    page,
    (route) => route === tokenRoute,
    () =>
      page.locator('button[type="submit"][form="token-assign-form"]').click(),
  );
  requireEqual(
    successfulRotationResponse.status(),
    303,
    "successful rotation status",
  );
  await waitForInputValue(page, page.locator('input[name="device_token"]'), "");

  const revokeForm = page.locator("form").filter({
    has: page.locator("button", { hasText: "Aktives Token widerrufen" }),
  });
  const successfulRevokeResponse = await postResponseAndFollowRedirect(
    page,
    (route) => route === revokeRoute,
    () =>
      revokeForm
        .getByRole("button", { name: "Aktives Token widerrufen" })
        .click(),
  );
  requireEqual(
    successfulRevokeResponse.status(),
    303,
    "successful revoke status",
  );
  requireEqual(posts(revokeRoute), 1, "revoke POST count");

  const deleteForm = page
    .locator("form")
    .filter({ has: page.locator("button", { hasText: "Gerät löschen" }) });
  const successfulDeleteResponse = await postResponse(
    page,
    (route) => route === deleteRoute,
    () => deleteForm.getByRole("button", { name: "Gerät löschen" }).click(),
  );
  requireEqual(
    successfulDeleteResponse.status(),
    303,
    "successful device delete status",
  );
  requireEqual(posts(deleteRoute), 1, "device delete POST count");
  await waitForRoute(page, "de/geraete");
  requireEqual(
    await page.getByText(`${typedDeviceName}-bearbeitet`).count(),
    0,
    "deleted device absence",
  );
  requireContains(
    await bodyText(page),
    untypedDeviceName,
    "remaining untyped device",
  );
} finally {
  if (page && !page.isClosed()) {
    await page.goto("about:blank").catch(() => null);
    await page.waitForTimeout(250).catch(() => null);
  }
  if (browser) await browser.close();
  rmSync(serverDirectory, { recursive: true, force: true });
}

console.log("device-types-reauth integration: ok");
