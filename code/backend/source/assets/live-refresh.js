(function ($) {
  "use strict";

  const refreshInterval = 10000;
  const requestTimeout = 10000;

  function start(root, render, options) {
    if (
      !root ||
      typeof render !== "function" ||
      $(root).attr("data-live-refresh-started") === "true"
    )
      return;
    $(root).attr("data-live-refresh-started", "true");
    const method =
      (options && options.method) ||
      $(root).attr("data-refresh-method") ||
      "GET";
    let running = false;
    let timer = null;
    let xhr = null;
    let abortCause = null;
    let refreshPending = false;
    let stopped = false;

    const stop = () => {
      stopped = true;
      if (timer !== null) window.clearTimeout(timer);
      timer = null;
      $(document).off("visibilitychange", visibilityChanged);
      $(window).off("tracking:document-replace", stop);
      if (xhr !== null) {
        abortCause = "replace";
        xhr.abort();
      }
    };
    $(window).one("tracking:document-replace", stop);

    const error = $(root).find("[data-live-error]").get(0);
    const setError = (visible) => {
      if (stopped || !root.isConnected) return;
      if (error) $(error).prop("hidden", !visible);
      $(root).attr("data-live-error", visible ? "true" : "false");
    };
    const schedule = () => {
      if (
        !stopped &&
        root.isConnected &&
        document.visibilityState === "visible" &&
        timer === null
      ) {
        timer = window.setTimeout(() => {
          timer = null;
          refresh();
        }, refreshInterval);
      }
    };
    const request = async () => {
      if (stopped || !root.isConnected) {
        const detached = new Error("root_detached");
        detached.name = "AbortError";
        throw detached;
      }
      const headers = { Accept: "application/json" };
      const init = {
        url: $(root).attr("data-refresh-endpoint"),
        method,
        headers,
        dataType: "json",
        processData: false,
      };
      if (method !== "GET") {
        headers["Content-Type"] = "application/json";
        const body =
          options && typeof options.body === "function" ? options.body() : {};
        init.data = JSON.stringify(body);
        init.contentType = "application/json";
      }
      abortCause = null;
      const timeout = window.setTimeout(() => {
        abortCause = "timeout";
        if (xhr !== null) xhr.abort();
      }, requestTimeout);
      try {
        xhr = $.ajax(init);
        const data = await xhr;
        if (!data || data.success !== true) throw new Error("refresh_failed");
        if (stopped || !root.isConnected) return;
        await render(data, root);
        window.TrackingTime.render(root);
        setError(false);
      } finally {
        window.clearTimeout(timeout);
        xhr = null;
      }
    };
    const refresh = async () => {
      if (stopped || !root.isConnected) return;
      if (document.visibilityState !== "visible") {
        refreshPending = true;
        return;
      }
      if (running) {
        refreshPending = true;
        return;
      }
      refreshPending = false;
      running = true;
      $(root).attr("data-live-inflight", "true");
      try {
        await request();
      } catch (refreshError) {
        if (
          !refreshError ||
          refreshError.statusText !== "abort" ||
          (abortCause !== "hidden" && abortCause !== "replace")
        ) {
          setError(true);
        }
      } finally {
        if (stopped || !root.isConnected) return;
        running = false;
        $(root).attr("data-live-inflight", "false");
        if (document.visibilityState === "visible" && refreshPending) {
          refreshPending = false;
          refresh();
        } else {
          schedule();
        }
      }
    };
    function visibilityChanged() {
      if (stopped || !root.isConnected) return;
      if (document.visibilityState === "hidden") {
        if (timer !== null) window.clearTimeout(timer);
        timer = null;
        if (xhr !== null) {
          abortCause = "hidden";
          xhr.abort();
        }
      } else {
        if (timer !== null) window.clearTimeout(timer);
        timer = null;
        refreshPending = true;
        refresh();
      }
    }
    $(document).on("visibilitychange", visibilityChanged);
    refresh();
    return stop;
  }

  window.TrackingLiveRefresh = { start };
})(jQuery);
