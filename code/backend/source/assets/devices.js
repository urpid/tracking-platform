(function ($) {
  "use strict";
  const root = $("[data-device-overview]").get(0);
  if (!root || !window.TrackingLiveRefresh) return;

  const cardsContainer = $(root).find("[data-device-cards]").get(0);
  if (!cardsContainer) return;

  const createCard = function (device) {
    const card = $("<article>").get(0);
    $(card).attr("class", "panel device-card");
    $(card).attr("data-device-id", device.id);
    const status = $("<p>").get(0);
    $(status).attr("class", "eyebrow");
    $(status).attr("data-device-status", "true");
    $(card).append(status);
    const name = $("<h2>").get(0);
    $(name).attr("data-device-name", "true");
    $(card).append(name);
    const contact = $("<p>").get(0);
    $(contact).attr("data-device-last-contact", "true");
    $(contact).attr("data-no-contact", $(root).attr("data-no-contact") || "");
    $(card).append(contact);
    const position = $("<p>").get(0);
    $(position).attr("data-device-position", "true");
    $(card).append(position);
    const warning = $("<a>").get(0);
    $(warning).attr("data-device-warning", "true");
    $(warning).attr(
      "aria-label",
      $(root).attr("data-warnings-label") ||
        window.TrackingI18n.text("client.warnings", "en"),
    );
    $(warning).prop(
      "title",
      $(root).attr("data-warnings-label") ||
        window.TrackingI18n.text("client.warnings", "en"),
    );
    const icon = $("<span>").get(0);
    $(icon).attr("aria-hidden", "true");
    $(icon).text("⚠");
    $(warning).append(icon);
    $(card).append(warning);
    const link = $("<a>").get(0);
    $(link).attr("class", "button secondary");
    $(link).attr("data-device-details", "true");
    $(link).text(
      $(root).attr("data-details-label") ||
        window.TrackingI18n.text("client.details", "en"),
    );
    $(card).append(link);
    return card;
  };

  const updateCard = function (card, device) {
    const status = $(card).find("[data-device-status]").get(0);
    const name = $(card).find("[data-device-name]").get(0);
    const contact = $(card).find("[data-device-last-contact]").get(0);
    if (status) {
      const value = device.status || "offline";
      $(status).text(
        ($(root).attr(
          "data-" +
            ("status" + value.charAt(0).toUpperCase() + value.slice(1)).replace(
              /[A-Z]/g,
              (letter) => "-" + letter.toLowerCase(),
            ),
        ) ||
          value) ??
          "",
      );
    }
    if (name) $(name).text(device.name || "");
    for (const [value, attribute, label] of [
      [
        device.owner_email,
        "data-device-owner",
        $(root).attr("data-owner-label") ||
          window.TrackingI18n.text("client.owner", "en"),
      ],
      [
        device.device_type_name,
        "data-device-type",
        $(root).attr("data-device-type-label") ||
          window.TrackingI18n.text("client.device_type", "en"),
      ],
    ]) {
      let line = $(card)
        .find("[" + attribute + "]")
        .get(0);
      if (value === null) {
        if (line) $(line).remove();
      } else {
        if (!line) {
          line = $("<p>").get(0);
          $(line).attr(attribute, "");
          if (contact) $(line).insertBefore(contact);
          else $(card).append(line);
        }
        $(line).text(label + value);
      }
    }
    if (contact)
      $(contact).text(
        device.last_contact_at
          ? window.TrackingTime.format(device.last_contact_at)
          : $(contact).attr("data-no-contact") || "",
      );
    const overview = device.overview || {};
    let voltage = $(card).find("[data-device-voltage]").get(0);
    if (overview.voltage_display === null) {
      if (voltage) $(voltage).remove();
    } else {
      if (!voltage) {
        voltage = $("<p>").get(0);
        $(voltage).attr("data-device-voltage", "true");
        const position = $(card).find("[data-device-position]").get(0);
        const next = position || $(card).find("[data-device-warning]").get(0);
        if (next) $(voltage).insertBefore(next);
        else $(card).append(voltage);
      }
      $(voltage).text(overview.voltage_display ?? "");
    }
    const position = $(card).find("[data-device-position]").get(0);
    if (position) {
      $(position).text(
        overview.position
          ? ($(root).attr("data-position-label") ||
              window.TrackingI18n.text("client.last_position", "en")) +
              String(overview.position.latitude) +
              ", " +
              String(overview.position.longitude) +
              " · " +
              window.TrackingTime.format(overview.position.measured_at)
          : $(root).attr("data-no-position") ||
              window.TrackingI18n.text("client.no_position", "en"),
      );
    }
    const href =
      "index.php?route=" +
      encodeURIComponent(
        ($(root).attr("data-device-detail-prefix") || "de/geraete/") +
          device.id,
      );
    const warning = $(card).find("[data-device-warning]").get(0);
    if (warning) {
      $(warning).prop("hidden", overview.warnings.length === 0);
      $(warning).prop("href", href + "#device-warnings");
    }
    const details = $(card).find("[data-device-details]").get(0);
    if (details) $(details).prop("href", href);
    const obsoleteMapLink = $(card).find("[data-device-map]").get(0);
    if (obsoleteMapLink) $(obsoleteMapLink).remove();
  };

  const render = function (data) {
    if (!Array.isArray(data.devices)) throw new Error("invalid_device_refresh");
    const devices = data.devices;
    const identifiers = new Set();
    for (const device of devices) {
      const overview = device && device.overview;
      if (
        !device ||
        typeof device.id !== "string" ||
        identifiers.has(device.id) ||
        typeof device.name !== "string" ||
        typeof device.status !== "string" ||
        (device.owner_email !== null &&
          typeof device.owner_email !== "string") ||
        (device.device_type_name !== null &&
          typeof device.device_type_name !== "string") ||
        (device.last_contact_at !== null &&
          typeof device.last_contact_at !== "string") ||
        !overview ||
        (overview.voltage !== null && !Number.isFinite(overview.voltage)) ||
        (overview.voltage === null
          ? overview.voltage_display !== null
          : typeof overview.voltage_display !== "string") ||
        (overview.position !== null &&
          (!overview.position ||
            !Number.isFinite(overview.position.latitude) ||
            !Number.isFinite(overview.position.longitude) ||
            typeof overview.position.measured_at !== "string")) ||
        !Array.isArray(overview.warnings) ||
        overview.warnings.some(
          (warning) =>
            !warning ||
            typeof warning.level !== "string" ||
            typeof warning.label !== "string",
        )
      )
        throw new Error("invalid_device_refresh");
      identifiers.add(device.id);
    }
    const cards = new Map();
    $(cardsContainer)
      .find("[data-device-id]")
      .get()
      .forEach(function (card) {
        cards.set($(card).attr("data-device-id"), card);
      });
    const ordered = [];
    devices.forEach(function (device) {
      if (!device || typeof device.id !== "string") return;
      let card = cards.get(device.id);
      if (!card) card = createCard(device);
      updateCard(card, device);
      ordered.push(card);
      cards.delete(device.id);
    });
    cards.forEach(function (card) {
      $(card).remove();
    });
    const focused = document.activeElement;
    ordered.forEach(function (card, index) {
      const current = $(cardsContainer).children().get(index);
      if (current !== card) {
        if (current) $(card).insertBefore(current);
        else $(cardsContainer).append(card);
      }
    });
    if (
      focused instanceof window.HTMLElement &&
      (cardsContainer === focused || $.contains(cardsContainer, focused)) &&
      document.activeElement !== focused
    ) {
      focused.focus({ preventScroll: true });
    }
    const empty = $(root).find("[data-device-empty]").get(0);
    if (empty) $(empty).prop("hidden", devices.length !== 0);
  };

  window.TrackingLiveRefresh.start(root, render);
})(jQuery);
