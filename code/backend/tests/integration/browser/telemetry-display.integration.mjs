import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync, mkdirSync } from "node:fs";
import { resolve } from "node:path";
import { createServer } from "node:http";
import { chromium, expect } from "@playwright/test";

const render = `
require 'vendor/autoload.php';
$locale = $argv[1];
$readings = [];
$fixtureValues = [
    'gnss_fix' => [false, new DateTimeImmutable('2026-10-15T11:55:00Z'), new DateTimeImmutable('2026-10-15T11:56:00Z')],
    'tracker_voltage' => [3.4, new DateTimeImmutable('2026-10-15T12:00:00Z'), new DateTimeImmutable('2026-10-15T12:00:01Z')],
    'signal_dbm' => [-83, null, new DateTimeImmutable('2026-10-15T11:40:00Z')],
];
foreach ($fixtureValues as $key => [$value, $measuredAt, $receivedAt]) {
    $module = (new TrackingPlatform\\Telemetry\\TelemetryModuleRegistry())->find($key);
    $readings[] = new TrackingPlatform\\Telemetry\\TelemetryReading($key, $module->parse($value), $module->displayMetadata($locale), null, $receivedAt, $measuredAt);
}
$view = new TrackingPlatform\\Shared\\View\\View(__DIR__ . '/source/templates', $locale);
$position = ['latitude' => 47.5, 'longitude' => 12.5, 'measured_at' => '2026-10-15T12:00:00.000Z'];
$modules = [];
foreach ((new TrackingPlatform\\Telemetry\\TelemetryModuleRegistry())->all() as $key => $module) {
    $modules[] = ['key' => $key, 'enabled' => $argv[2] !== 'disabled', 'settings' => [], 'manageable' => true, 'metadata' => $module->displayMetadata($locale)];
}
echo json_encode([
    'html' => $view->page('Telemetry', 'tracking/telemetry', [
        'device' => (object) ['name' => 'Test tracker', 'publicId' => 'dev_synthetic'],
        'readings' => $argv[2] === 'values' ? $readings : [],
        'position' => $argv[2] === 'values' ? $position : null,
        'modules' => $modules, 'hardware' => [
            'hardware' => new TrackingPlatform\\Telemetry\\HardwareState(1, [
                'hardware_instance' => 'test-hardware', 'board_target' => 'h707',
                'board_revision' => null, 'mcu' => 'test-mcu', 'mcu_revision' => null,
                'flash_bytes' => 0, 'psram_bytes' => null, 'modem' => null,
                'modem_firmware' => null, 'firmware_version' => '1.0', 'firmware_build' => '0',
            ], new DateTimeImmutable('2026-10-15T12:00:00Z')),
            'firmware' => ['installed_version' => '1.0', 'board_target' => 'h707',
                'board_revision' => null, 'firmware_build' => '0',
                'reported_at' => '2026-10-15T12:00:00.000Z', 'rollback' => 0],
        ],
        'csrf' => 'synthetic', 'settings_action' => '/settings', 'telemetry_endpoint' => '/api',
    ]),
    'telemetry' => array_map(fn($reading) => [
        'key' => $reading->key,
        'status' => $reading->parsed->status,
        'value' => $reading->parsed->value,
        'metadata' => $reading->metadata,
        'measured_at' => $reading->measuredAt?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z'),
        'received_at' => $reading->receivedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z'),
    ], $readings),
    'position' => $position,
], JSON_THROW_ON_ERROR);
`;
const fixtures = new Map();
for (const locale of ["de", "en"]) {
  for (const mode of ["disabled", "empty", "values"]) {
    fixtures.set(
      `${locale}:${mode}`,
      JSON.parse(
        execFileSync("php", ["-r", render, locale, mode], { encoding: "utf8" }),
      ),
    );
  }
}
let payload = { success: true, telemetry: [], position: null };
const server = createServer((request, response) => {
  const url = new URL(request.url, "http://127.0.0.1");
  if (
    [
      "/assets/live-refresh.js",
      "/assets/local-time.js",
      "/assets/vendor/jquery/jquery.min.js",
      "/assets/telemetry.js",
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
  } else if (url.pathname === "/api") {
    response.setHeader("Content-Type", "application/json");
    response.end(JSON.stringify(payload));
  } else {
    response.setHeader("Content-Type", "text/html; charset=utf-8");
    response.end(
      fixtures.get(
        `${url.searchParams.get("lang") || "de"}:${url.searchParams.get("mode") || "empty"}`,
      ).html,
    );
  }
});
await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
const base = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ headless: true });
try {
  for (const locale of ["de", "en"]) {
    const page = await browser.newPage();
    await page.clock.install();
    payload = { success: true, telemetry: [], position: null };
    await page.goto(`${base}/?lang=${locale}`);
    const hardware = page.locator("section.panel").filter({
      has: page.getByRole("heading", { name: "Hardware", exact: true }),
    });
    const firmware = page.locator("section.panel").filter({
      has: page.getByRole("heading", {
        name:
          locale === "de"
            ? "Firmwarestand laut Updateergebnis"
            : "Firmware state reported by update",
        exact: true,
      }),
    });
    await expect(hardware.locator("dt")).toHaveText(
      locale === "de"
        ? [
            "Hardwareinstanz",
            "Boardtyp",
            "Boardrevision",
            "MCU",
            "MCU-Revision",
            "Flashgröße (Bytes)",
            "PSRAM-Größe (Bytes)",
            "Modemmodell",
            "Modemfirmware",
            "Firmwareversion",
            "Buildkennung",
            "Berichtet am",
          ]
        : [
            "Hardware instance",
            "Board type",
            "Board revision",
            "MCU",
            "MCU revision",
            "Flash size (bytes)",
            "PSRAM size (bytes)",
            "Modem model",
            "Modem firmware",
            "Firmware version",
            "Build identifier",
            "Reported at",
          ],
    );
    const unknown = locale === "de" ? "Unbekannt" : "Unknown";
    await expect(hardware.locator("dd")).toHaveText([
      "test-hardware",
      "h707",
      unknown,
      "test-mcu",
      unknown,
      "0",
      unknown,
      unknown,
      unknown,
      "1.0",
      "0",
      await page.evaluate(() =>
        globalThis.TrackingTime.format("2026-10-15T12:00:00.000Z"),
      ),
    ]);
    await expect(firmware.locator("dt")).toHaveText(
      locale === "de"
        ? [
            "Installierte Version",
            "Boardtyp",
            "Boardrevision",
            "Buildkennung",
            "Berichtet am",
            "Rollback",
          ]
        : [
            "Installed version",
            "Board type",
            "Board revision",
            "Build identifier",
            "Reported at",
            "Rollback",
          ],
    );
    await expect(firmware.locator("dd")).toHaveText([
      "1.0",
      "h707",
      unknown,
      "0",
      await page.evaluate(() =>
        globalThis.TrackingTime.format("2026-10-15T12:00:00.000Z"),
      ),
      "0",
    ]);
    const root = page.locator("[data-telemetry-live]");
    const lists = root.locator("[data-telemetry-group-values]");
    await page.evaluate(() => {
      const table = globalThis.document.createElement("table");
      table.dataset.spacingFixture = "true";
      table.innerHTML = "<tbody><tr><td>first</td><td>second</td></tr></tbody>";
      globalThis.document.querySelector("main")?.append(table);
    });
    const tableCellPadding = await page
      .locator("[data-spacing-fixture] td")
      .evaluateAll((cells) =>
        cells.map((cell) => ({
          left: Number.parseFloat(
            globalThis.getComputedStyle(cell).paddingLeft,
          ),
          right: Number.parseFloat(
            globalThis.getComputedStyle(cell).paddingRight,
          ),
        })),
      );
    assert.equal(tableCellPadding[0]?.right, 8);
    assert.equal(tableCellPadding[1]?.left, 8);
    await page
      .locator("[data-spacing-fixture]")
      .evaluate((table) => table.remove());
    await page.evaluate(() => {
      const form = globalThis.document.createElement("form");
      form.dataset.fieldButtonFixture = "true";
      form.innerHTML =
        '<input name="fixture"><button class="button">Save</button>';
      globalThis.document.querySelector("main")?.append(form);
    });
    const fieldButtonSizing = await page
      .locator("[data-field-button-fixture]")
      .evaluate((form) => {
        const fieldElement = form.querySelector("input");
        const buttonElement = form.querySelector("button");
        const field = fieldElement?.getBoundingClientRect();
        const button = buttonElement?.getBoundingClientRect();
        if (!fieldElement || !buttonElement || !field || !button) return null;
        const fieldStyle = globalThis.getComputedStyle(fieldElement);
        const buttonStyle = globalThis.getComputedStyle(buttonElement);
        return {
          gap: button.top - field.bottom,
          fieldPaddingTop: Number.parseFloat(fieldStyle.paddingTop),
          fieldPaddingLeft: Number.parseFloat(fieldStyle.paddingLeft),
          buttonPaddingTop: Number.parseFloat(buttonStyle.paddingTop),
          buttonPaddingLeft: Number.parseFloat(buttonStyle.paddingLeft),
        };
      });
    assert(fieldButtonSizing);
    assert.equal(fieldButtonSizing.gap, 10);
    assert(Math.abs(fieldButtonSizing.fieldPaddingTop - 4) < 0.1);
    assert(Math.abs(fieldButtonSizing.fieldPaddingLeft - 8) < 0.1);
    assert(Math.abs(fieldButtonSizing.buttonPaddingTop - 4) < 0.1);
    assert(Math.abs(fieldButtonSizing.buttonPaddingLeft - 10) < 0.1);
    await page
      .locator("[data-field-button-fixture]")
      .evaluate((form) => form.remove());
    await page.evaluate(() => {
      const form = globalThis.document.createElement("form");
      form.dataset.labelButtonFixture = "true";
      form.innerHTML =
        '<label>Field<input name="fixture"></label><button class="button">Save</button>';
      globalThis.document.querySelector("main")?.append(form);
    });
    const labelButtonGap = await page
      .locator("[data-label-button-fixture]")
      .evaluate((form) => {
        const label = form.querySelector("label")?.getBoundingClientRect();
        const button = form.querySelector("button")?.getBoundingClientRect();
        return label && button ? button.top - label.bottom : null;
      });
    assert(labelButtonGap !== null && Math.abs(labelButtonGap - 10) < 0.1);
    await page
      .locator("[data-label-button-fixture]")
      .evaluate((form) => form.remove());
    await page.evaluate(() => {
      const form = globalThis.document.createElement("form");
      form.dataset.noscriptButtonFixture = "true";
      form.innerHTML =
        '<input name="fixture"><noscript>Fallback</noscript><button class="button">Save</button>';
      globalThis.document.querySelector("main")?.append(form);
    });
    const noscriptButtonGap = await page
      .locator("[data-noscript-button-fixture]")
      .evaluate((form) => {
        const field = form.querySelector("input")?.getBoundingClientRect();
        const button = form.querySelector("button")?.getBoundingClientRect();
        return field && button ? button.top - field.bottom : null;
      });
    assert.equal(noscriptButtonGap, 10);
    await page
      .locator("[data-noscript-button-fixture]")
      .evaluate((form) => form.remove());
    await page.evaluate(() => {
      const form = globalThis.document.createElement("form");
      form.className = "panel";
      form.dataset.headerlessPanelFixture = "true";
      form.innerHTML =
        '<input type="hidden"><label>First visible content</label>';
      globalThis.document.querySelector("main")?.append(form);
    });
    const headerlessPanelOffset = await page
      .locator("[data-headerless-panel-fixture]")
      .evaluate((panel) => {
        const label = panel.querySelector("label")?.getBoundingClientRect();
        const panelBox = panel.getBoundingClientRect();
        const panelStyle = globalThis.getComputedStyle(panel);
        return label
          ? {
              actual: label.top - panelBox.top,
              expected:
                Number.parseFloat(panelStyle.borderTopWidth) +
                Number.parseFloat(panelStyle.paddingTop),
            }
          : null;
      });
    assert(headerlessPanelOffset);
    assert(
      Math.abs(headerlessPanelOffset.actual - headerlessPanelOffset.expected) <
        1,
    );
    await page
      .locator("[data-headerless-panel-fixture]")
      .evaluate((form) => form.remove());
    const panelTopOffsets = await page
      .locator("section.panel")
      .evaluateAll((panels) =>
        panels.map((panel) => {
          const first = panel.firstElementChild;
          if (!first) return null;
          const panelStyle = globalThis.getComputedStyle(panel);
          return {
            expectedOffset:
              Number.parseFloat(panelStyle.borderTopWidth) +
              Number.parseFloat(panelStyle.paddingTop),
            offset:
              first.getBoundingClientRect().top -
              panel.getBoundingClientRect().top,
          };
        }),
      );
    for (const measurement of panelTopOffsets) {
      assert(measurement);
      assert(
        Math.abs(measurement.offset - measurement.expectedOffset) < 1,
        "A panel must not add the first element's top margin to its padding",
      );
    }
    const panelHeadingLineHeights = await page
      .locator("section.panel > h2:first-child")
      .evaluateAll((headings) =>
        headings.map((heading) =>
          Number.parseFloat(globalThis.getComputedStyle(heading).lineHeight),
        ),
      );
    assert(
      panelHeadingLineHeights.every(
        (lineHeight) => Math.abs(lineHeight - 22.5) < 0.1,
      ),
    );
    const panelBottomOffsets = await page
      .locator("section.panel")
      .evaluateAll((panels) =>
        panels.map((panel) => {
          const visibleChildren = Array.from(panel.children).filter((child) => {
            const box = child.getBoundingClientRect();
            return box.width > 0 && box.height > 0;
          });
          const last = visibleChildren.at(-1);
          if (!last) return null;
          const panelStyle = globalThis.getComputedStyle(panel);
          return {
            expectedOffset:
              Number.parseFloat(panelStyle.borderBottomWidth) +
              Number.parseFloat(panelStyle.paddingBottom),
            offset:
              panel.getBoundingClientRect().bottom -
              last.getBoundingClientRect().bottom,
          };
        }),
      );
    for (const measurement of panelBottomOffsets) {
      if (measurement === null) continue;
      assert(
        Math.abs(measurement.offset - measurement.expectedOffset) < 1,
        "A panel must not add the last element's bottom margin to its padding",
      );
    }
    const panelGaps = await page
      .locator("main > section.panel")
      .evaluateAll((panels) =>
        panels
          .slice(1)
          .map(
            (panel, index) =>
              panel.getBoundingClientRect().top -
              panels[index].getBoundingClientRect().bottom,
          ),
      );
    assert(panelGaps.every((gap) => gap === 8));
    await expect(page.locator("form.telemetry-setting")).toHaveCount(1);
    await expect(
      page.locator("form.telemetry-setting").getByRole("button", {
        name: locale === "de" ? "Speichern" : "Save",
      }),
    ).toHaveCount(1);
    await expect(
      page.locator('form.telemetry-setting input[type="checkbox"]'),
    ).toHaveCount(3);
    for (const label of await page
      .locator("form.telemetry-setting > label.checkbox-row")
      .all()) {
      const labelBox = await label.boundingBox();
      const checkboxBox = await label
        .locator('input[type="checkbox"]')
        .boundingBox();
      assert(labelBox && checkboxBox);
      assert(
        checkboxBox.width < labelBox.width / 2 &&
          checkboxBox.y >= labelBox.y &&
          checkboxBox.y < labelBox.y + labelBox.height,
        "Telemetry checkbox must remain beside its label text",
      );
      assert.equal(
        await label
          .locator('input[type="checkbox"]')
          .evaluate((checkbox) =>
            Number.parseFloat(globalThis.getComputedStyle(checkbox).marginTop),
          ),
        4,
      );
    }
    await expect(root).toHaveAttribute("data-live-inflight", "false");
    await expect(
      root.locator("[data-telemetry-group-empty]:visible"),
    ).toHaveCount(3);
    await expect(root.locator("[data-telemetry-group]:visible h3")).toHaveText(
      locale === "de"
        ? ["Energie", "GNSS und Position", "Mobilfunk und Netzwerk"]
        : ["Energy", "GNSS and position", "Mobile and network"],
    );
    payload = {
      success: true,
      telemetry: fixtures.get(`${locale}:values`).telemetry,
      position: fixtures.get(`${locale}:values`).position,
    };
    await page.clock.runFor(10000);
    await expect(lists.locator("dd")).toHaveText(
      locale === "de"
        ? ["3,40 V", "Nein", "-83 dBm"]
        : ["3.40 V", "No", "-83 dBm"],
    );
    await expect(
      lists.locator("[data-telemetry-reading-description]"),
    ).toHaveCount(3);
    const expectedReadingTimes = await page.evaluate(
      (lang) => [
        globalThis.TrackingTime.format("2026-10-15T12:00:00.000Z"),
        globalThis.TrackingTime.format("2026-10-15T11:55:00.000Z"),
        (lang === "de" ? "Empfangen: " : "Received: ") +
          globalThis.TrackingTime.format("2026-10-15T11:40:00.000Z"),
      ],
      locale,
    );
    await expect(lists.locator("[data-telemetry-reading-time]")).toHaveText(
      expectedReadingTimes,
    );
    await expect(
      root.locator("[data-telemetry-group-empty]:visible"),
    ).toHaveCount(0);
    await expect(root.locator("[data-telemetry-group]:visible h3")).toHaveText(
      locale === "de"
        ? ["Energie", "GNSS und Position", "Mobilfunk und Netzwerk"]
        : ["Energy", "GNSS and position", "Mobile and network"],
    );
    await expect(
      root.locator("[data-telemetry-position-coordinates]"),
    ).toHaveText("47.5, 12.5");
    await expect(root.locator("[data-telemetry-position-time]")).toHaveText(
      await page.evaluate(() =>
        globalThis.TrackingTime.format("2026-10-15T12:00:00.000Z"),
      ),
    );
    await expect(root).toHaveAttribute("data-live-inflight", "false");
    const screenshotDirectory = resolve(
      "tests/_artifacts/backend-audit/ui-current",
    );
    mkdirSync(screenshotDirectory, { recursive: true });
    await page.setViewportSize({
      width: locale === "de" ? 390 : 1440,
      height: 900,
    });
    await page.screenshot({
      path: resolve(screenshotDirectory, `telemetry-groups-${locale}.png`),
      fullPage: true,
    });
    const displayed = await root
      .locator("[data-telemetry-group]")
      .allInnerTexts();
    for (const invalid of [
      { success: true, telemetry: {}, position: null },
      { success: true, telemetry: [], position: { latitude: "invalid" } },
      { success: true, telemetry: [] },
      {
        success: true,
        telemetry: [
          {
            key: "tracker_voltage",
            status: "valid",
            value: 3.4,
            metadata: {
              label: "Voltage",
              group: "energy",
              decimals: 2,
              unit: "V",
            },
            measured_at: 123,
            received_at: "2026-10-15T12:00:00.000Z",
          },
        ],
        position: null,
      },
      {
        success: true,
        telemetry: [
          {
            key: "tracker_voltage",
            status: "valid",
            value: 3.4,
            metadata: {
              label: "Voltage",
              group: "energy",
              decimals: 2,
              unit: "V",
            },
            measured_at: null,
            received_at: 456,
          },
        ],
        position: null,
      },
    ]) {
      payload = invalid;
      await page.clock.runFor(10000);
      await expect(root.locator("[data-live-error]")).toBeVisible();
      assert.deepEqual(
        await root.locator("[data-telemetry-group]").allInnerTexts(),
        displayed,
        "Malformed refresh must preserve every group and position",
      );
      await expect(root).toHaveAttribute("data-live-inflight", "false");
    }
    payload = {
      success: true,
      telemetry: [
        {
          key: "custom",
          status: "valid",
          value: 0,
          metadata: {
            label: "Counter",
            description: "Module value",
            unit: null,
            decimals: 0,
            group: "custom",
            priority: 1,
            icon: "test",
          },
          measured_at: "2026-10-15T12:05:00.000Z",
          received_at: "2026-10-15T12:05:01.000Z",
        },
      ],
      position: null,
    };
    await page.clock.runFor(10000);
    await expect(root.locator('[data-telemetry-group="other"] dd')).toHaveText(
      "0",
    );
    await expect(root.locator('[data-telemetry-group="other"]')).toBeVisible();
    payload = { success: true, telemetry: [], position: null };
    await page.clock.runFor(10000);
    await expect(
      root.locator("[data-telemetry-group-values]:visible"),
    ).toHaveCount(0);
    await expect(
      root.locator("[data-telemetry-group-empty]:visible"),
    ).toHaveCount(3);
    await expect(root.locator('[data-telemetry-group="other"]')).toBeHidden();
    await expect(root.locator("[data-telemetry-position]")).toBeHidden();
    await expect(root.locator("[data-live-error]")).toBeHidden();
    await page.close();

    const initial = await browser.newPage({ javaScriptEnabled: false });
    await initial.goto(`${base}/?lang=${locale}&mode=values`);
    await expect(
      initial.locator("[data-telemetry-group-values] dd"),
    ).toHaveText(
      locale === "de"
        ? ["3,40 V", "Nein", "-83 dBm"]
        : ["3.40 V", "No", "-83 dBm"],
    );
    await expect(initial.locator("[data-telemetry-reading-time]")).toHaveText(
      locale === "de"
        ? [
            "2026-10-15 12:00:00.000 UTC",
            "2026-10-15 11:55:00.000 UTC",
            "Empfangen: 2026-10-15 11:40:00.000 UTC",
          ]
        : [
            "2026-10-15 12:00:00.000 UTC",
            "2026-10-15 11:55:00.000 UTC",
            "Received: 2026-10-15 11:40:00.000 UTC",
          ],
    );
    await expect(
      initial
        .locator("section.panel")
        .filter({
          has: initial.getByRole("heading", { name: "Hardware", exact: true }),
        })
        .locator("dd")
        .last(),
    ).toHaveText("2026-10-15 12:00:00.000 UTC");
    await initial.close();

    const emptyInitial = await browser.newPage({ javaScriptEnabled: false });
    await emptyInitial.goto(`${base}/?lang=${locale}&mode=empty`);
    await expect(
      emptyInitial.locator("[data-telemetry-group]:visible h3"),
    ).toHaveCount(3);
    await emptyInitial.close();

    const disabledInitial = await browser.newPage({ javaScriptEnabled: false });
    await disabledInitial.goto(`${base}/?lang=${locale}&mode=disabled`);
    await expect(disabledInitial.locator("[data-telemetry-live]")).toBeHidden();
    await expect(
      disabledInitial.locator("[data-telemetry-group]:visible"),
    ).toHaveCount(0);
    await disabledInitial.close();
  }
  console.log(
    "Telemetry browser checks passed: DE/EN initial rendering, first data, clearing values, formatting and retention after a malformed refresh.",
  );
} finally {
  await browser.close();
  await new Promise((resolve) => server.close(resolve));
}
