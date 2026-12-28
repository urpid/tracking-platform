(function ($) {
  "use strict";
  const root = $("[data-track-adjustment]").get(0);
  if (!root || !window.TrackingLiveRefresh) return;
  const message = $(root).find("[data-adjustment-message]").get(0);
  const result = $(root).find("[data-adjustment-result]").get(0);
  const resultContainer = $(root)
    .find("[data-adjustment-result-container]")
    .get(0);
  const secondaryContainer = $(root)
    .find("[data-adjustment-secondary-container]")
    .get(0);
  const secondary = $(root).find("[data-adjustment-secondary]").get(0);
  if (
    !message ||
    !result ||
    !resultContainer ||
    !secondaryContainer ||
    !secondary
  )
    return;
  let stop;
  stop = window.TrackingLiveRefresh.start(root, (data) => {
    const job = data.job;
    if (
      !job ||
      !["pending", "running", "failed", "published"].includes(job.state) ||
      typeof job.message !== "string" ||
      typeof job.complete !== "boolean" ||
      typeof job.processing_pending !== "boolean" ||
      job.complete !== (job.state === "published") ||
      (job.result_url !== null && typeof job.result_url !== "string") ||
      !Array.isArray(job.result_urls) ||
      job.result_urls.length > 2 ||
      job.result_urls.some((url) => typeof url !== "string") ||
      (job.result_urls[0] || null) !== job.result_url
    )
      throw new Error("invalid_adjustment_status");
    const urls = job.result_urls.map(
      (url) => new URL(url, window.location.href),
    );
    if (
      urls.some((url) => !job.complete || url.origin !== window.location.origin)
    )
      throw new Error("invalid_adjustment_result");
    $(message).text(job.message ?? "");
    $(resultContainer).prop("hidden", urls.length === 0);
    $(result).text(
      (urls.length > 1
        ? $(root).attr("data-first-result-label")
        : $(root).attr("data-single-result-label")) ?? "",
    );
    if (urls.length > 0) $(result).prop("href", urls[0].href);
    $(secondaryContainer).prop("hidden", urls.length < 2);
    if (urls.length > 1) $(secondary).prop("href", urls[1].href);
    if (job.complete && !job.processing_pending && typeof stop === "function") {
      const error = $(root).find("[data-live-error]").get(0);
      if (error) $(error).prop("hidden", true);
      $(root).attr("data-live-error", "false");
      stop();
    }
  });
})(jQuery);
