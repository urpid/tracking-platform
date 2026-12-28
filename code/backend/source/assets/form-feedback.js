(function ($) {
  "use strict";

  const pendingForms = new WeakSet();

  function locale() {
    return document.documentElement.lang.toLowerCase().startsWith("en")
      ? "en"
      : "de";
  }

  function sameOrigin(url) {
    try {
      return (
        new URL(url, window.location.href).origin === window.location.origin
      );
    } catch {
      return false;
    }
  }

  function formAction(form) {
    return new URL(
      ($(form).attr("action") ?? null) || window.location.href,
      window.location.href,
    );
  }

  function isFormEligible(form) {
    if (!(form instanceof window.HTMLFormElement)) return false;
    return !$(form).is("[data-form-feedback='off']");
  }

  function submission(form, submitter) {
    const method = (
      (submitter && ($(submitter).attr("formmethod") ?? null)) ||
      ($(form).attr("method") ?? null) ||
      "get"
    ).toUpperCase();
    const action = new URL(
      (submitter && ($(submitter).attr("formaction") ?? null)) ||
        ($(form).attr("action") ?? null) ||
        window.location.href,
      window.location.href,
    );
    const target = (
      (submitter && ($(submitter).attr("formtarget") ?? null)) ||
      ($(form).attr("target") ?? null) ||
      "_self"
    ).toLowerCase();
    return { action, method, target };
  }

  function hiddenFields(form) {
    return $(form).find("input[type='hidden'][name]").get();
  }

  function formMatches(original, candidate) {
    let originalAction;
    let candidateAction;
    try {
      originalAction = formAction(original);
      candidateAction = formAction(candidate);
    } catch {
      return false;
    }
    if (
      originalAction.pathname !== candidateAction.pathname ||
      originalAction.search !== candidateAction.search
    ) {
      return false;
    }

    const originalHidden = hiddenFields(original);
    const candidateHidden = hiddenFields(candidate);
    let score = 0;
    for (const input of originalHidden) {
      const match = candidateHidden.find(
        (other) =>
          other.name === input.name && $(other).val() === $(input).val(),
      );
      if (match) score += input.name === "csrf_token" ? 1 : 3;
    }
    return { score, candidate };
  }

  function synchronizeHiddenFields(form, documentFragment) {
    const candidates = $(documentFragment)
      .find("form")
      .get()
      .map((candidate) => formMatches(form, candidate))
      .filter(Boolean);
    if (candidates.length === 0) return;
    candidates.sort((left, right) => right.score - left.score);
    const responseForm = candidates[0].candidate;
    for (const responseInput of hiddenFields(responseForm)) {
      if (
        responseInput.name !== "csrf_token" &&
        responseInput.name !== "form_issued_at"
      ) {
        continue;
      }
      const originals = hiddenFields(form).filter(
        (input) => input.name === responseInput.name,
      );
      if (originals.length === 0) {
        $(form).append($(responseInput).clone().get(0));
        continue;
      }
      originals.forEach((original) => {
        $(original).val($(responseInput).val());
      });
    }
  }

  function feedbackRegion(form) {
    let region = $(form).prev().get(0);
    if (
      !(region instanceof window.HTMLElement) ||
      !$(region).is("[data-form-feedback]")
    ) {
      region = $("<section>").get(0);
      $(region).attr("class", "panel form-feedback");
      $(region).attr("data-form-feedback", "");
      $(region).attr("role", "alert");
      $(region).attr("aria-live", "assertive");
      $(region).prop("tabIndex", -1);
      const message = $("<p>").get(0);
      $(message).attr("data-form-feedback-message", "");
      $(region).append(message);
      $(form).before(region);
    }
    return region;
  }

  function showFeedback(form, text) {
    const region = feedbackRegion(form);
    const message = $(region).find("[data-form-feedback-message]").get(0);
    if (!(message instanceof window.HTMLElement)) {
      return;
    }
    $(message).text(
      text || window.TrackingI18n.text("client.form.unknown", locale()),
    );
    $(region).prop("hidden", false);
    region.scrollIntoView({ block: "nearest" });
    region.focus();
  }

  function responseMessage(response, parsed) {
    const marker = parsed ? $(parsed).find("[data-form-error]").get(0) : null;
    if (marker) {
      const text = $(marker).text().replace(/\s+/g, " ").trim();
      if (text !== "") return text;
    }
    if (response && response.status === 503)
      return window.TrackingI18n.text("client.form.unavailable", locale());
    if (response && response.status >= 500)
      return window.TrackingI18n.text("client.form.server", locale());
    return window.TrackingI18n.text("client.form.unknown", locale());
  }

  function parseHtml(html) {
    if (typeof DOMParser === "undefined") return null;
    return new window.DOMParser().parseFromString(html, "text/html");
  }

  function replaceDocument(html) {
    window.dispatchEvent(new window.Event("tracking:document-replace"));
    document.open();
    document.write(html);
    document.close();
  }

  function submitterFormData(form, submitter) {
    try {
      return new FormData(form, submitter || undefined);
    } catch {
      const data = new FormData(form);
      if (
        submitter &&
        submitter.name &&
        !data.has(submitter.name) &&
        !$(submitter).prop("disabled")
      ) {
        data.append(submitter.name, $(submitter).val());
      }
      return data;
    }
  }

  function setPending(form, pending) {
    $(form).attr("aria-busy", pending ? "true" : "false");
    const submitButtons = new Set(
      $(form).find("button[type='submit'], input[type='submit']").get(),
    );
    $("button[type='submit'][form], input[type='submit'][form]")
      .get()
      .forEach((button) => {
        if (button.form === form) submitButtons.add(button);
      });
    submitButtons.forEach((button) => {
      if (
        !(button instanceof window.HTMLButtonElement) &&
        !(button instanceof window.HTMLInputElement)
      )
        return;
      if (pending) {
        $(button).attr(
          "data-form-feedback-disabled",
          $(button).prop("disabled") ? "already" : "true",
        );
        $(button).prop("disabled", true);
      } else if ($(button).attr("data-form-feedback-disabled") === "true") {
        $(button).prop("disabled", false);
        $(button).removeAttr("data-form-feedback-disabled");
      }
    });
  }

  async function send(form, request, data) {
    try {
      let xhr;
      const { response } = await new Promise((resolve, reject) => {
        $.ajax({
          url: request.action.href,
          method: "POST",
          data,
          processData: false,
          contentType: false,
          dataType: "text",
          headers: { Accept: "text/html" },
          xhr() {
            xhr = $.ajaxSettings.xhr();
            return xhr;
          },
        })
          .done((_body, _status, result) => resolve({ response: result }))
          .fail((result) => {
            if (result.status !== 0) resolve({ response: result });
            else reject(new Error("form_network_failed"));
          });
      });
      const contentType = response.getResponseHeader("Content-Type") || "";
      const html = contentType.includes("text/html")
        ? response.responseText || ""
        : "";
      const parsed = html === "" ? null : parseHtml(html);
      if (
        response.status < 200 ||
        response.status >= 300 ||
        (parsed && $(parsed).find("[data-form-error]").get(0))
      ) {
        if (parsed) synchronizeHiddenFields(form, parsed);
        showFeedback(form, responseMessage(response, parsed));
        return;
      }
      const finalUrl = xhr.responseURL;
      const requestedUrl = new URL(request.action.href);
      requestedUrl.hash = "";
      if (
        finalUrl &&
        (finalUrl !== requestedUrl.href ||
          response.getResponseHeader("X-Tracking-Request-Method") === "GET")
      ) {
        window.location.assign(finalUrl);
        return;
      }
      if (html !== "") {
        replaceDocument(html);
      } else if (response.status !== 204) {
        window.location.reload();
      }
    } catch {
      showFeedback(
        form,
        window.TrackingI18n.text("client.form.network", locale()),
      );
    } finally {
      setPending(form, false);
      pendingForms.delete(form);
    }
  }

  async function submit(form, event) {
    if (event.isDefaultPrevented()) return;
    const submitter = event.originalEvent?.submitter;
    if (pendingForms.has(form)) {
      event.preventDefault();
      return;
    }
    if (!form.checkValidity()) return;
    let request;
    try {
      request = submission(form, submitter);
    } catch {
      return;
    }
    if (
      request.method !== "POST" ||
      (request.target !== "" && request.target !== "_self") ||
      !sameOrigin(request.action.href)
    )
      return;

    const data = submitterFormData(form, submitter);
    event.preventDefault();
    pendingForms.add(form);
    setPending(form, true);
    await send(form, request, data);
  }

  function init() {
    $("form")
      .get()
      .forEach((form) => {
        if (!isFormEligible(form)) return;
        $(form).on("submit", (event) => {
          void submit(form, event);
        });
      });
    $("[data-history-back]")
      .get()
      .forEach((button) => {
        $(button).on("click", (event) => {
          if (window.history.length > 1) {
            event.preventDefault();
            window.history.back();
          }
        });
      });
  }

  $(init);
})(jQuery);
