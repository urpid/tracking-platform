import { expect, test } from "@playwright/test";
import { installTranslations } from "./translations-fixture.mjs";

for (const locale of ["de", "en"]) {
  test(`shared browser messages follow locale and replaced response document (${locale})`, async ({
    page,
  }) => {
    const errors = [];
    page.on("pageerror", (error) => errors.push(error.message));
    await page.setContent(
      `<html lang="${locale}"><head></head><body></body></html>`,
    );
    await installTranslations(page);
    expect(
      await page.evaluate(() => globalThis.TrackingI18n.text("common.yes")),
    ).toBe(locale === "de" ? "Ja" : "Yes");
    expect(
      await page.evaluate(() =>
        globalThis.TrackingI18n.text("client.warnings", "en"),
      ),
    ).toBe("Warnings");
    expect(
      await page.evaluate(() =>
        globalThis.TrackingI18n.text("client.no_position_yet", "en"),
      ),
    ).toBe("No valid position yet.");
    const changed = await page.evaluate(() => {
      const original = globalThis.document.getElementById(
        "tracking-translations",
      );
      const messages = JSON.parse(original.textContent);
      const replacement = original.cloneNode();
      messages.en["client.form.unknown"] = "Replaced response text";
      replacement.textContent = JSON.stringify(messages);
      original.replaceWith(replacement);
      globalThis.document.documentElement.lang = "en";
      return globalThis.TrackingI18n.text("client.form.unknown");
    });
    expect(changed).toBe("Replaced response text");
    expect(errors).toEqual([]);
  });
}
