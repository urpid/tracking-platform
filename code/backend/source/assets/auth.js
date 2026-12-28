(function ($) {
  "use strict";

  function readFragmentToken() {
    var hash = window.location.hash;
    if (hash.length <= 1) {
      return "";
    }
    try {
      return decodeURIComponent(hash.slice(1));
    } catch {
      return "";
    }
  }

  $("[data-fragment-action]")
    .get()
    .forEach(function (form) {
      var field = $(form).find("[data-fragment-token]").get(0);
      var error = $(form).find("[data-fragment-error]").get(0);
      if (!field) {
        return;
      }
      var token = readFragmentToken();
      if (token !== "") {
        $(field).val(token);
        $(".public-language a")
          .get()
          .forEach(function (link) {
            var target = new URL($(link).prop("href"), window.location.href);
            if (target.origin === window.location.origin) {
              target.hash = encodeURIComponent(token);
              $(link).prop("href", target.href);
            }
          });
        window.history.replaceState(
          null,
          $(document).prop("title"),
          window.location.pathname + window.location.search,
        );
      }
      $(form).on("submit", function (event) {
        if ($(field).val() !== "") {
          return;
        }
        event.preventDefault();
        if (error) {
          $(error).prop("hidden", false);
        }
      });
    });
})(jQuery);
