(function ($) {
  "use strict";
  const root = $("[data-device-updates]").get(0);
  if (!root || !window.TrackingLiveRefresh) return;
  const content = $(root).find("[data-updates-content]").get(0);
  if (!content) return;
  let previous = $(content).html();
  window.TrackingLiveRefresh.start(root, function (data) {
    if (typeof data.updates_html !== "string") {
      throw new Error("invalid_device_updates");
    }
    if (previous !== data.updates_html) {
      $(content)
        .empty()
        .append($.parseHTML(data.updates_html, document, false));
      previous = data.updates_html;
    }
  });
})(jQuery);
