(function ($) {
  "use strict";
  $(function () {
    const form = $("form[data-update-continue]").get(0);
    if (form) form.requestSubmit();
  });

  $(document).on("click", "#update-history nav a", async function (event) {
    if (
      event.ctrlKey ||
      event.metaKey ||
      event.shiftKey ||
      event.altKey ||
      event.button !== 0
    )
      return;
    event.preventDefault();
    const current = this.closest("#update-history");
    if (current.getAttribute("aria-busy") === "true") return;
    current.setAttribute("aria-busy", "true");
    try {
      const response = await fetch(this.href, {
        headers: { "X-Update-History": "1" },
        cache: "no-store",
      });
      if (!response.ok || response.redirected) throw new Error("history");
      const html = new window.DOMParser().parseFromString(
        await response.text(),
        "text/html",
      );
      const next = html.body.firstElementChild;
      if (next?.id !== "update-history") throw new Error("history");
      current.replaceWith(next);
      window.TrackingTime.render(next);
      window.history.replaceState(window.history.state, "", this.href);
      next.querySelector("h2").focus({ preventScroll: true });
    } catch {
      window.location.assign(this.href);
    }
  });
})(window.jQuery);
