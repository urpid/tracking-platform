import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

const messages = execFileSync(
  "php",
  [
    "-r",
    "require 'vendor/autoload.php'; echo TrackingPlatform\\Shared\\I18n\\Translator::browserMessages();",
  ],
  { encoding: "utf8" },
);
export const translationsSource = readFileSync(
  resolve("source/assets/translations.js"),
  "utf8",
);
export const jquerySource = readFileSync(
  resolve("source/assets/vendor/jquery/jquery.min.js"),
  "utf8",
);
export const jqueryMarkup =
  '<script src="/assets/vendor/jquery/jquery.min.js"></script>';
export const translationsMarkup = `${jqueryMarkup}<script type="application/json" id="tracking-translations">${messages}</script><script src="/assets/translations.js" defer></script>`;

export async function installJquery(page) {
  if (!(await page.evaluate(() => typeof globalThis.jQuery === "function"))) {
    await page.addScriptTag({
      path: resolve("source/assets/vendor/jquery/jquery.min.js"),
    });
  }
}

export async function installLocalTime(page) {
  if (!(await page.evaluate(() => globalThis.TrackingTime !== undefined))) {
    await page.addScriptTag({ path: resolve("source/assets/local-time.js") });
  }
}

export async function installTranslations(page) {
  await installJquery(page);
  await page.evaluate((json) => {
    const script = globalThis.document.createElement("script");
    script.type = "application/json";
    script.id = "tracking-translations";
    script.textContent = json;
    globalThis.document.head.append(script);
  }, messages);
  await page.addScriptTag({ path: resolve("source/assets/translations.js") });
}
