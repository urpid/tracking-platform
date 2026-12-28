(function ($) {
  "use strict";
  const root = $("[data-device-live]").get(0);
  if (!root || !window.TrackingLiveRefresh || !window.TrackingMap) return;
  const previous = new Map();
  window.TrackingLiveRefresh.start(root, async function (data) {
    if (
      typeof data.status_html !== "string" ||
      typeof data.content_html !== "string"
    ) {
      throw new Error("invalid_device_detail");
    }
    const mapRefresh = window.TrackingMap.updateLatest(data);
    for (const [selector, html] of [
      ["[data-device-status]", data.status_html],
      ["[data-device-content]", data.content_html],
    ]) {
      const container = $(root).find(selector).get(0);
      if (!container || previous.get(selector) === html) continue;
      const active = document.activeElement;
      const focusedHref =
        active instanceof window.HTMLAnchorElement &&
        (container === active || $.contains(container, active))
          ? ($(active).attr("href") ?? null)
          : null;
      $(container)
        .empty()
        .append($.parseHTML(html, document, false));
      previous.set(selector, html);
      if (focusedHref !== null) {
        const replacement = $(container)
          .find("a[href]")
          .get()
          .find((link) => ($(link).attr("href") ?? null) === focusedHref);
        if (replacement) replacement.focus({ preventScroll: true });
      }
    }
    await mapRefresh;
  });
})(jQuery);
