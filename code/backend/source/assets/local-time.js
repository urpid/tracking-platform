(function ($) {
  "use strict";

  const locale = document.documentElement.lang === "en" ? "en" : "de";
  const formatters = new Map();

  function format(value, precision = "millisecond") {
    if (value === null || value === undefined || value === "") return "";
    const text = String(value);
    const timestamp = text.replace(
      /^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)$/,
      "$1T$2Z",
    );
    const parts =
      /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/.exec(
        timestamp,
      );
    if (!parts) return text;
    // Date.parse otherwise rolls dates such as February 31 into March.
    const calendar = new Date(0);
    calendar.setUTCFullYear(
      Number(parts[1]),
      Number(parts[2]) - 1,
      Number(parts[3]),
    );
    if (
      calendar.getUTCFullYear() !== Number(parts[1]) ||
      calendar.getUTCMonth() !== Number(parts[2]) - 1 ||
      calendar.getUTCDate() !== Number(parts[3]) ||
      Number(parts[4]) > 23 ||
      Number(parts[5]) > 59 ||
      Number(parts[6]) > 59
    )
      return text;
    const date = new Date(timestamp);
    if (Number.isNaN(date.getTime())) return text;
    const detail = ["short-minute", "minute", "second", "millisecond"].includes(
      precision,
    )
      ? precision
      : "millisecond";
    // Omitting timeZone uses the browser zone, with the offset of this instant.
    const zone = new Intl.DateTimeFormat().resolvedOptions().timeZone;
    const key = detail + ":" + zone;
    if (!formatters.has(key)) {
      const options = {
        year: detail === "short-minute" ? undefined : "numeric",
        month: "2-digit",
        day: "2-digit",
        hour: "2-digit",
        minute: "2-digit",
        hourCycle: "h23",
        timeZoneName: detail === "short-minute" ? undefined : "short",
      };
      if (detail === "second" || detail === "millisecond")
        options.second = "2-digit";
      if (detail === "millisecond") options.fractionalSecondDigits = 3;
      formatters.set(key, new Intl.DateTimeFormat(locale, options));
    }
    return formatters.get(key).format(date);
  }

  function render(root = document) {
    $(root)
      .find("[data-local-time]")
      .addBack("[data-local-time]")
      .each(function () {
        const element = $(this);
        element.text(
          format(
            element.attr("data-local-time"),
            element.attr("data-time-precision"),
          ) + (element.attr("data-time-suffix") || ""),
        );
      });
  }

  window.TrackingTime = { format, render };
  render();
})(jQuery);
