(($) => {
  const owner = $("#owner_email").get(0);
  const device_type = $("#device_type_public_id").get(0);
  if (!owner || !device_type) return;
  const filter = () => {
    let selectedVisible = false;
    for (const option of device_type.options) {
      const visible =
        $(option).val() === "" ||
        $(option).attr("data-owner") === $(owner).val();
      $(option).prop("hidden", !visible);
      if (visible && option.selected) selectedVisible = true;
    }
    if (!selectedVisible) $(device_type).val("");
  };
  $(owner).on("change", filter);
  filter();
})(jQuery);
