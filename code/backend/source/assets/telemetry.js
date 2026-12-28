(function ($) {
  "use strict";
  const root = $("[data-telemetry-live]").get(0);
  if (!root || !window.TrackingLiveRefresh) return;
  const locale = document.documentElement.lang === "en" ? "en" : "de";
  window.TrackingLiveRefresh.start(root, function (data) {
    if (!Array.isArray(data.telemetry)) throw new Error("invalid_telemetry");
    if (
      data.position !== null &&
      (!data.position ||
        !Number.isFinite(data.position.latitude) ||
        !Number.isFinite(data.position.longitude) ||
        typeof data.position.measured_at !== "string")
    )
      throw new Error("invalid_telemetry_position");
    const values = data.telemetry.filter(function (reading) {
      return reading.status === "valid";
    });
    const fragments = new Map(
      ["energy", "gnss", "network", "other"].map((key) => [
        key,
        document.createDocumentFragment(),
      ]),
    );
    values.forEach(function (reading) {
      if (
        (reading.measured_at !== undefined &&
          reading.measured_at !== null &&
          typeof reading.measured_at !== "string") ||
        (reading.received_at !== undefined &&
          reading.received_at !== null &&
          typeof reading.received_at !== "string")
      )
        throw new Error("invalid_telemetry");
      const row = $("<div>").get(0);
      const label = $("<dt>").get(0);
      const value = $("<dd>").get(0);
      $(label).text(
        (reading.metadata && reading.metadata.label
          ? reading.metadata.label
          : reading.key) ?? "",
      );
      let formatted = String(reading.value);
      if (typeof reading.value === "boolean") {
        formatted = window.TrackingI18n.text(
          reading.value ? "common.yes" : "common.no",
          locale,
        );
      } else if (
        typeof reading.value === "number" &&
        reading.metadata &&
        Number.isInteger(reading.metadata.decimals)
      ) {
        formatted = new Intl.NumberFormat(locale, {
          minimumFractionDigits: reading.metadata.decimals,
          maximumFractionDigits: reading.metadata.decimals,
          useGrouping: false,
        }).format(reading.value);
      }
      $(value).text(
        formatted +
          (reading.metadata && reading.metadata.unit
            ? " " + reading.metadata.unit
            : ""),
      );
      $(row).append(label, value);
      if (reading.metadata && reading.metadata.description) {
        const description = $("<small>").get(0);
        $(description)
          .attr("data-telemetry-reading-description", "")
          .text(reading.metadata.description ?? "");
        $(row).append(description);
      }
      const timestampText =
        typeof reading.measured_at === "string" && reading.measured_at !== ""
          ? window.TrackingTime.format(reading.measured_at)
          : typeof reading.received_at === "string" &&
              reading.received_at !== ""
            ? window.TrackingI18n.text("client.received_at", locale) +
              window.TrackingTime.format(reading.received_at)
            : "";
      if (timestampText !== "") {
        const timestamp = $("<small>").get(0);
        $(timestamp)
          .addClass("telemetry-time")
          .attr("data-telemetry-reading-time", "")
          .text(timestampText);
        $(row).append(timestamp);
      }
      const group = reading.metadata && reading.metadata.group;
      $(fragments.get(fragments.has(group) ? group : "other")).append(row);
    });
    const position = $(root).find("[data-telemetry-position]").get(0);
    if (position) {
      const coordinates = $(position)
        .find("[data-telemetry-position-coordinates]")
        .first();
      const measuredAt = $(position)
        .find("[data-telemetry-position-time]")
        .first();
      if (!coordinates.length || !measuredAt.length)
        throw new Error("invalid_telemetry_position_markup");
      coordinates.text(
        data.position === null
          ? ""
          : String(data.position.latitude) +
              ", " +
              String(data.position.longitude),
      );
      measuredAt.text(
        data.position === null
          ? ""
          : window.TrackingTime.format(data.position.measured_at),
      );
      $(position).prop("hidden", data.position === null);
    }
    $(root)
      .find("[data-telemetry-group]")
      .get()
      .forEach(function (group) {
        const key = $(group).attr("data-telemetry-group");
        const fragment = fragments.get(key);
        if (!fragment) return;
        const hasValues = fragment.childElementCount !== 0;
        const list = $(group).find("[data-telemetry-group-values]").first();
        const empty = $(group).find("[data-telemetry-group-empty]").first();
        if (!list.length || !empty.length)
          throw new Error("invalid_telemetry_group_markup");
        list.empty().append(fragment).prop("hidden", !hasValues);
        empty.prop(
          "hidden",
          hasValues || (key === "gnss" && data.position !== null),
        );
        $(group).prop(
          "hidden",
          $(group).attr("data-telemetry-enabled") !== "true" && !hasValues,
        );
      });
    $(root).prop(
      "hidden",
      !$(root).find("[data-telemetry-group]:not([hidden])").get(0),
    );
  });
})(jQuery);
