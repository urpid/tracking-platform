(function ($) {
  "use strict";

  let source = null;
  let messages = null;
  window.TrackingI18n = {
    text(key, language = document.documentElement.lang) {
      const current = $("#tracking-translations").get(0);
      if (!current) throw new Error("translations_unavailable");
      if (current !== source) {
        messages = JSON.parse($(current).text());
        source = current;
      }
      const locale = language === "en" ? "en" : "de";
      if (typeof messages[locale]?.[key] !== "string")
        throw new Error("translation_unavailable");
      return messages[locale][key];
    },
  };
})(jQuery);
