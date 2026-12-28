(($) => {
  const baseUrl = $("#base_url").get(0);
  const databaseHost = $("#database_host").get(0);
  if (!baseUrl || !databaseHost) return;

  const hostFromUrl = (raw) => {
    const value = String(raw || "").trim();
    if (value === "") return "";
    try {
      const parsed = new URL(value);
      if (parsed.protocol !== "http:" && parsed.protocol !== "https:") {
        return "";
      }
      return parsed.hostname.replace(/^\[(.*)\]$/, "$1");
    } catch {
      return "";
    }
  };

  let lastAutoHost = hostFromUrl($(baseUrl).val());
  let manuallyEdited =
    $(databaseHost).val() !== "" && $(databaseHost).val() !== lastAutoHost;

  const sync = () => {
    const nextHost = hostFromUrl($(baseUrl).val());
    const currentHost = String($(databaseHost).val() || "");
    if (!manuallyEdited || currentHost === "" || currentHost === lastAutoHost) {
      $(databaseHost).val(nextHost);
      manuallyEdited = false;
    }
    lastAutoHost = nextHost;
  };

  $(baseUrl).on("input change", sync);
  $(databaseHost).on("input change", () => {
    const currentHost = String($(databaseHost).val() || "");
    manuallyEdited = currentHost !== "" && currentHost !== lastAutoHost;
  });

  if (String($(databaseHost).val() || "") === "" && lastAutoHost !== "") {
    sync();
  }
})(jQuery);
