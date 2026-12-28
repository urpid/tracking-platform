(function ($) {
  "use strict";

  const panel = $(".map-panel").get(0);
  const mapElement = $("#tracking-map").get(0);
  if (!panel || !mapElement || typeof L === "undefined") return;

  const DEFAULT_POSITION_ZOOM = 18;
  const follow = $(panel).find("[data-follow-mode]").get(0);
  const mapView = window.TrackingMapView
    ? window.TrackingMapView.create(mapElement, {
        key: "device",
        followInput: follow,
      })
    : null;
  const setFollowChecked = (checked) => {
    if (follow) $(follow).prop("checked", checked);
    if (mapView && typeof mapView.syncFollow === "function") {
      mapView.syncFollow();
    }
  };
  const map = mapView
    ? mapView.map
    : L.map(mapElement, { maxZoom: 22 }).setView([0, 0], 2);
  const tiles = mapView
    ? mapView.tiles
    : L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
        maxNativeZoom: 19,
        maxZoom: 22,
        attribution:
          '&copy; <a href="https://www.openstreetmap.org/copyright" rel="noopener">OpenStreetMap contributors</a>',
      }).addTo(map);
  let marker = null;
  let historyLine = null;
  let historyBoundaryMarkers = [];
  let running = false;
  let timer = null;
  let manuallyMoved = false;
  let programmaticMove = false;
  let historyController = null;
  let historyGeneration = 0;
  let selectedTrack = null;
  let displayedTrackEnd = null;
  let latestSelection = false;
  let latestPosition = null;
  let historyBusy = false;
  let automaticHistory = false;
  let pendingAutoTrackRefresh = false;
  const isFollowing = () => Boolean(follow && $(follow).prop("checked"));
  const effectiveTrackEnd = (track, livePosition = latestPosition) => {
    if (!track || track.end_at === null) return null;
    if (
      track.status === "provisional" &&
      livePosition &&
      typeof livePosition.measured_at === "string"
    ) {
      const liveMs = Date.parse(livePosition.measured_at);
      const endMs = Date.parse(track.end_at);
      if (Number.isFinite(liveMs) && Number.isFinite(endMs) && liveMs > endMs) {
        return livePosition.measured_at;
      }
    }
    return track.end_at;
  };
  const form = $(panel).find("[data-history-form]").get(0);
  const error = $(panel).find("[data-map-error]").get(0);
  const info = $(panel).find("[data-map-position-info]").get(0);
  const positionEmpty = $(panel).find("[data-map-position-empty]").get(0);
  const statusInfo = $(panel).find("[data-map-status]").get(0);
  const pendingInfo = $(panel).find("[data-map-pending]").get(0);
  const timezoneNotice = $(panel).find("[data-map-timezone-notice]").get(0);
  const tileError = $(panel).find("[data-map-tile-error]").get(0);
  const limitError = $(panel).find("[data-map-limit-error]").get(0);
  const historyEmpty = $(panel).find("[data-map-history-empty]").get(0);
  const trackEmpty = $(panel).find("[data-map-track-empty]").get(0);
  const trackNavigation = $(panel)
    .find("[data-track-navigation-endpoint]")
    .get(0);
  const trackNavigationEmpty = $(panel)
    .find("[data-map-track-navigation-empty]")
    .get(0);
  const trackRangeEmpty = $(panel).find("[data-map-track-range-empty]").get(0);
  const failedTiles = new Set();
  const errors = { position: false, history: false };
  let stopped = false;

  const stop = () => {
    stopped = true;
    if (timer !== null) window.clearTimeout(timer);
    timer = null;
    $(document).off("visibilitychange", visibilityChanged);
    $(window).off("tracking:document-replace", stop);
    if (historyController !== null) historyController.abort();
    if (mapView) mapView.destroy();
  };
  $(window).one("tracking:document-replace", stop);

  const moveProgrammatically = (move) => {
    programmaticMove = true;
    try {
      move();
    } finally {
      programmaticMove = false;
    }
  };

  const setError = (visible, operation = "position") => {
    if (stopped || !panel.isConnected) return;
    errors[operation] = visible;
    const anyError = errors.position || errors.history;
    if (error) $(error).prop("hidden", !anyError);
    $(panel).attr("data-error", anyError ? "true" : "false");
  };

  const setLimitError = (visible) => {
    if (stopped || !panel.isConnected) return;
    if (limitError) $(limitError).prop("hidden", !visible);
  };

  const setTileError = (visible) => {
    if (stopped || !panel.isConnected) return;
    if (tileError) $(tileError).prop("hidden", !visible);
    $(panel).attr("data-tile-error", visible ? "true" : "false");
  };

  const tileFailed = (event) => {
    const tile = event && event.tile ? event.tile : event;
    if (tile) failedTiles.add(tile);
    setTileError(failedTiles.size > 0);
  };

  const tileRecovered = (event) => {
    const tile = event && event.tile ? event.tile : event;
    if (tile) failedTiles.delete(tile);
    setTileError(failedTiles.size > 0);
  };

  const renderPositionInfo = (position) => {
    if (!info) return;
    if (positionEmpty) {
      const empty = !position || !position.measured_at;
      $(positionEmpty).prop("hidden", !empty);
      $(info).prop("hidden", empty);
    }
    if (!position || !position.measured_at) {
      $(info).text(
        $(info).attr("data-empty") ||
          window.TrackingI18n.text("client.no_position_yet", "en"),
      );
      return;
    }
    const measured = new Date(position.measured_at);
    const ageSeconds = Number.isNaN(measured.getTime())
      ? null
      : Math.max(0, Math.round((Date.now() - measured.getTime()) / 1000));
    $(info).text(
      (ageSeconds === null
        ? window.TrackingTime.format(position.measured_at)
        : window.TrackingTime.format(position.measured_at) +
          " · " +
          ageSeconds +
          "s") ?? "",
    );
  };

  const renderStatus = (data) => {
    if (statusInfo) {
      const status = data.status || "offline";
      const contact = data.last_contact_at
        ? " · " + window.TrackingTime.format(data.last_contact_at)
        : "";
      $(statusInfo).text(
        ($(panel).attr(
          "data-" +
            (
              "status" +
              status.charAt(0).toUpperCase() +
              status.slice(1)
            ).replace(/[A-Z]/g, (letter) => "-" + letter.toLowerCase()),
        ) || status) + contact,
      );
    }
    if (pendingInfo) {
      const pending = data.pending;
      const state = pending ? String(pending.state || "pending") : "";
      $(pendingInfo).prop("hidden", !pending);
      $(pendingInfo).text(
        pending
          ? ($(panel).attr("data-pending-label") ||
              window.TrackingI18n.text("client.track_processing", "en")) +
              ": " +
              ($(panel).attr(
                "data-" +
                  (
                    "pendingState" +
                    state.charAt(0).toUpperCase() +
                    state.slice(1)
                  ).replace(/[A-Z]/g, (letter) => "-" + letter.toLowerCase()),
              ) || state)
          : "",
      );
    }
  };

  const renderPosition = (position) => {
    latestPosition = position || null;
    renderPositionInfo(position);
    if (!position) return;
    const point = [position.latitude, position.longitude];
    if (marker === null) {
      marker = L.marker(point).addTo(map);
      if (
        !trackNavigation ||
        selectedTrack === null ||
        (isFollowing() && !manuallyMoved)
      )
        moveProgrammatically(() =>
          map.setView(point, DEFAULT_POSITION_ZOOM, { animate: false }),
        );
    } else {
      marker.setLatLng(point);
      if (isFollowing() && !manuallyMoved) {
        moveProgrammatically(() => map.panTo(point, { animate: false }));
      }
    }
  };

  const renderHistory = (positions, boundaries, fitTrack = false) => {
    if (
      !Array.isArray(positions) ||
      positions.some(
        (point) =>
          !point ||
          !Number.isFinite(point.latitude) ||
          Math.abs(point.latitude) > 90 ||
          !Number.isFinite(point.longitude) ||
          Math.abs(point.longitude) > 180,
      ) ||
      !Array.isArray(boundaries) ||
      boundaries.some(
        (boundary) =>
          !boundary ||
          !["track_start", "track_end"].includes(boundary.role) ||
          (typeof boundary.position_id !== "string" &&
            !Number.isSafeInteger(boundary.position_id)),
      )
    )
      throw new Error("invalid_map_history");
    if (fitTrack) {
      setFollowChecked(false);
      manuallyMoved = false;
    }
    if (historyLine !== null) {
      map.removeLayer(historyLine);
      historyLine = null;
    }
    historyBoundaryMarkers.forEach((boundary) => map.removeLayer(boundary));
    historyBoundaryMarkers = [];
    if (!Array.isArray(positions) || positions.length === 0) {
      $(panel).attr("data-history-empty", "true");
      return;
    }
    $(panel).attr("data-history-empty", "false");
    const points = positions.map((point) => [point.latitude, point.longitude]);
    historyLine = L.polyline(points, { color: "#1d4ed8", weight: 4 }).addTo(
      map,
    );
    const pointById = new Map(
      positions.map((point, index) => [String(point.id), { point, index }]),
    );
    const boundaryList = Array.isArray(boundaries) ? boundaries : [];
    const addBoundary = (position, role, label) => {
      const letter = role === "track_start" ? "S" : "E";
      const marker = L.marker([position.latitude, position.longitude], {
        title: label,
        alt: label,
        icon: L.divIcon({
          className: "map-boundary-icon",
          html: '<span aria-hidden="true">' + letter + "</span>",
          iconSize: [24, 24],
          iconAnchor: [12, 12],
        }),
      }).addTo(map);
      marker.bindTooltip(label, {
        permanent: true,
        direction: "top",
        offset: [0, -10],
      });
      historyBoundaryMarkers.push(marker);
    };
    boundaryList.forEach((boundary) => {
      const selected = pointById.get(String(boundary.position_id));
      if (!selected) return;
      const label =
        (boundary.role === "track_start"
          ? $(panel).attr("data-boundary-start-label")
          : $(panel).attr("data-boundary-end-label")) ||
        (boundary.role === "track_start"
          ? window.TrackingI18n.text("client.track_start", "en")
          : window.TrackingI18n.text("client.track_end", "en"));
      addBoundary(selected.point, boundary.role, label);
    });
    if (historyBoundaryMarkers.length === 0) {
      addBoundary(
        positions[0],
        "track_start",
        $(panel).attr("data-boundary-start-label") ||
          window.TrackingI18n.text("client.start", "en"),
      );
      if (positions.length > 1)
        addBoundary(
          positions[positions.length - 1],
          "track_end",
          $(panel).attr("data-boundary-end-label") ||
            window.TrackingI18n.text("client.end", "en"),
        );
    }
    if (!manuallyMoved && (!follow || !$(follow).prop("checked"))) {
      moveProgrammatically(() =>
        map.fitBounds(historyLine.getBounds(), {
          padding: [24, 24],
          animate: false,
        }),
      );
    }
  };

  const request = async (url, externalSignal = null) => {
    if (stopped || !panel.isConnected) {
      const detached = new Error("panel_detached");
      detached.name = "AbortError";
      throw detached;
    }
    if (externalSignal?.aborted)
      throw new DOMException("Aborted", "AbortError");
    const xhr = $.ajax({
      url,
      headers: { Accept: "application/json" },
      dataType: "json",
      timeout: 10000,
    });
    const abort = () => xhr.abort();
    if (externalSignal) $(externalSignal).one("abort", abort);
    try {
      const data = await xhr;
      if (stopped || !panel.isConnected) {
        const detached = new Error("panel_detached");
        detached.name = "AbortError";
        throw detached;
      }
      if (!data || data.success !== true) throw new Error("map_request_failed");
      return data;
    } catch (error) {
      if (error === xhr) {
        const requestError = new Error("map_request_failed");
        requestError.name = xhr.statusText === "abort" ? "AbortError" : "Error";
        requestError.code = xhr.responseJSON?.error || "map_request_failed";
        throw requestError;
      }
      throw error;
    } finally {
      if (externalSignal) $(externalSignal).off("abort", abort);
    }
  };

  const updateLatest = (data) => {
    if (stopped || !panel.isConnected) return;
    const position = data.position;
    if (
      !["online", "inactive", "offline"].includes(data.status) ||
      (data.last_contact_at !== null &&
        typeof data.last_contact_at !== "string") ||
      (data.pending !== null &&
        (!data.pending || typeof data.pending.state !== "string")) ||
      (position !== null &&
        (!position ||
          !Number.isFinite(position.latitude) ||
          Math.abs(position.latitude) > 90 ||
          !Number.isFinite(position.longitude) ||
          Math.abs(position.longitude) > 180 ||
          typeof position.measured_at !== "string" ||
          Number.isNaN(Date.parse(position.measured_at))))
    )
      throw new Error("invalid_map_position");
    renderPosition(data.position);
    renderStatus(data);
    setError(false);
    return refreshSelectedTrack();
  };

  const refresh = async () => {
    if (
      stopped ||
      !panel.isConnected ||
      running ||
      document.visibilityState !== "visible"
    )
      return;
    running = true;
    try {
      const data = await request($(panel).attr("data-position-endpoint"));
      await updateLatest(data);
    } catch {
      setError(true);
    } finally {
      if (stopped || !panel.isConnected) return;
      running = false;
      if (document.visibilityState === "visible")
        timer = window.setTimeout(refresh, 10000);
    }
  };

  const localInput = (date) => {
    const pad = (value) => String(value).padStart(2, "0");
    return (
      String(date.getFullYear()).padStart(4, "0") +
      "-" +
      pad(date.getMonth() + 1) +
      "-" +
      pad(date.getDate()) +
      "T" +
      pad(date.getHours()) +
      ":" +
      pad(date.getMinutes()) +
      ":" +
      pad(date.getSeconds()) +
      "." +
      String(date.getMilliseconds()).padStart(3, "0")
    );
  };

  const loadHistory = async (
    event,
    todayMode = false,
    track = null,
    preserveView = false,
  ) => {
    if (event) {
      event.preventDefault();
      setFollowChecked(false);
    }
    if (stopped || !panel.isConnected || !form) return;
    if (!preserveView) pendingAutoTrackRefresh = false;
    if (trackNavigationEmpty) $(trackNavigationEmpty).prop("hidden", true);
    const generation = ++historyGeneration;
    historyBusy = true;
    automaticHistory = preserveView;
    if (historyController !== null) historyController.abort();
    historyController = new AbortController();
    const target = Math.max(
      128,
      Math.min(5000, Math.round(map.getSize().x * 2)),
    );
    const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
    const query = new URLSearchParams({ target: String(target) });
    if (todayMode) {
      query.set("today", "1");
      query.set("timezone", timezone);
    } else {
      const from =
        track === null ? $(form.elements.from).val() : track.start_at;
      const to = track === null ? $(form.elements.to).val() : track.end_at;
      if (!from || !to) {
        setError(true, "history");
        historyBusy = automaticHistory = false;
        return;
      }
      const fromDate = new Date(from);
      const toDate = new Date(to);
      if (
        Number.isNaN(fromDate.getTime()) ||
        Number.isNaN(toDate.getTime()) ||
        toDate < fromDate
      ) {
        setError(true, "history");
        historyBusy = automaticHistory = false;
        return;
      }
      query.set("from", fromDate.toISOString());
      query.set("to", toDate.toISOString());
    }
    const historyUrl = new URL(
      $(panel).attr("data-history-endpoint"),
      window.location.href,
    );
    query.forEach((value, key) => historyUrl.searchParams.set(key, value));
    try {
      const data = await request(
        historyUrl.toString(),
        historyController.signal,
      );
      if (generation !== historyGeneration) return;
      if (
        preserveView &&
        selectedTrack !== null &&
        !trackInputsUnchanged(selectedTrack)
      )
        return false;
      renderHistory(
        data.positions,
        data.boundaries,
        !preserveView && trackNavigation !== null && track !== null,
      );
      if (historyEmpty)
        $(historyEmpty).prop(
          "hidden",
          preserveView || data.positions.length !== 0,
        );
      if (trackEmpty) $(trackEmpty).prop("hidden", true);
      if (trackRangeEmpty) $(trackRangeEmpty).prop("hidden", true);
      setLimitError(false);
      if (timezoneNotice) {
        $(timezoneNotice).prop("hidden", data.timezone_valid !== false);
        $(timezoneNotice).text(
          data.timezone_valid === false
            ? $(panel).attr("data-timezone-notice") ||
                window.TrackingI18n.text("client.timezone_fallback", "en")
            : "",
        );
      }
      setError(false, "history");
      if (track === null) {
        selectedTrack = null;
        displayedTrackEnd = null;
        latestSelection = false;
      }
      return true;
    } catch (requestError) {
      if (generation !== historyGeneration) return;
      const tooLarge =
        requestError && requestError.code === "history_range_too_large";
      setLimitError(tooLarge);
      setError(!tooLarge, "history");
      return false;
    } finally {
      if (generation === historyGeneration)
        historyBusy = automaticHistory = false;
    }
  };

  const validTrack = (track) =>
    track &&
    typeof track.id === "string" &&
    track.id !== "" &&
    [track.start_at, track.end_at].every(
      (value) =>
        value === null ||
        (typeof value === "string" && Number.isFinite(Date.parse(value))),
    ) &&
    (track.start_at === null ||
      track.end_at === null ||
      Date.parse(track.end_at) >= Date.parse(track.start_at));

  const trackInputsUnchanged = (track) =>
    ["from", "to"].every((name) => {
      const input = form.elements[name];
      if (document.activeElement === input) return false;
      const expected =
        name === "from" ? track.start_at : (displayedTrackEnd ?? track.end_at);
      return expected === null
        ? $(input).val() === ""
        : Date.parse($(input).val()) === Date.parse(expected);
    });

  const refreshSelectedTrack = () => {
    const following = isFollowing();
    if (
      stopped ||
      !panel.isConnected ||
      !form ||
      document.visibilityState !== "visible" ||
      (!following &&
        !latestSelection &&
        selectedTrack?.status !== "provisional")
    )
      return;
    if (historyBusy) {
      if (automaticHistory) pendingAutoTrackRefresh = true;
      return;
    }
    const selection = selectedTrack;
    if (selection !== null && typeof selection.id !== "string") return;
    if (selection !== null && !following && !trackInputsUnchanged(selection))
      return;
    if (
      following &&
      (document.activeElement === form.elements.from ||
        document.activeElement === form.elements.to)
    )
      return;
    const generation = ++historyGeneration;
    let displayGeneration = generation;
    historyBusy = automaticHistory = true;
    if (historyController !== null) historyController.abort();
    historyController = new AbortController();
    const run = async () => {
      let failed = false;
      try {
        const url = new URL(
          $(panel).attr("data-tracks-endpoint"),
          window.location.href,
        );
        url.searchParams.set("limit", "1");
        url.searchParams.set("offset", "0");
        const data = await request(url.toString(), historyController.signal);
        if (generation !== historyGeneration || selectedTrack !== selection)
          return;
        if (!Array.isArray(data.tracks)) throw new Error("invalid_map_tracks");
        const track = data.tracks[0] || null;
        if (track === null) {
          if (latestSelection && selection !== null) {
            renderHistory([], []);
            selectedTrack = null;
            displayedTrackEnd = null;
            $(form.elements.from).val("");
            $(form.elements.to).val("");
            if (trackEmpty) $(trackEmpty).prop("hidden", false);
            if (historyEmpty) $(historyEmpty).prop("hidden", true);
            if (trackRangeEmpty) $(trackRangeEmpty).prop("hidden", true);
            if (trackNavigationEmpty)
              $(trackNavigationEmpty).prop("hidden", true);
          }
          setError(false, "history");
          return;
        }
        if (!validTrack(track)) throw new Error("invalid_map_tracks");
        if (
          selection !== null &&
          !following &&
          !trackInputsUnchanged(selection)
        )
          return;
        if (
          following &&
          (document.activeElement === form.elements.from ||
            document.activeElement === form.elements.to)
        )
          return;
        if (
          !following &&
          !latestSelection &&
          (selection === null || track.id !== selection.id)
        )
          return;
        const targetEnd = effectiveTrackEnd(track);
        if (
          selection !== null &&
          track.id === selection.id &&
          track.revision === selection.revision &&
          track.start_at === selection.start_at &&
          track.end_at === selection.end_at &&
          track.status === selection.status &&
          displayedTrackEnd === targetEnd
        ) {
          setError(false, "history");
          return;
        }
        if (track.start_at === null || targetEnd === null) return;
        const requestTrack =
          targetEnd === track.end_at
            ? track
            : Object.assign({}, track, { end_at: targetEnd });
        const loading = loadHistory(null, false, requestTrack, true);
        displayGeneration = historyGeneration;
        if ((await loading) && displayGeneration === historyGeneration) {
          selectedTrack = track;
          displayedTrackEnd = targetEnd;
          latestSelection = true;
          $(form.elements.from).val(localInput(new Date(track.start_at)));
          $(form.elements.to).val(localInput(new Date(targetEnd)));
        }
      } catch {
        failed = true;
        if (generation === historyGeneration) setError(true, "history");
      } finally {
        if (generation === historyGeneration)
          historyBusy = automaticHistory = false;
        if (
          !failed &&
          pendingAutoTrackRefresh &&
          !stopped &&
          panel.isConnected &&
          !historyBusy &&
          displayGeneration === historyGeneration
        ) {
          pendingAutoTrackRefresh = false;
          return refreshSelectedTrack();
        }
      }
    };
    return run();
  };

  if (form)
    $(form).on("input", (event) => {
      if (![form.elements.from, form.elements.to].includes(event.target))
        return;
      latestSelection = false;
      pendingAutoTrackRefresh = false;
      if (automaticHistory) {
        ++historyGeneration;
        if (historyController !== null) historyController.abort();
        historyBusy = automaticHistory = false;
      }
    });

  map.on("dragstart zoomstart", () => {
    if (programmaticMove) {
      programmaticMove = false;
      return;
    }
    manuallyMoved = true;
    setFollowChecked(false);
  });
  if (follow)
    $(follow).on("change", () => {
      manuallyMoved = false;
      if (isFollowing()) {
        if (latestPosition) {
          const point = [latestPosition.latitude, latestPosition.longitude];
          moveProgrammatically(() => map.panTo(point, { animate: false }));
        }
        latestSelection = true;
        refreshSelectedTrack();
      }
    });
  if (form) $(form).on("submit", loadHistory);
  const today = $(panel).find("[data-history-today]").get(0);
  if (today)
    $(today).on("click", () => {
      setFollowChecked(false);
      const now = new Date();
      const start = new Date(now.getFullYear(), now.getMonth(), now.getDate());
      $(form.elements.from).val(localInput(start));
      $(form.elements.to).val(localInput(now));
      loadHistory(null, true);
    });
  const lastTrack = $(panel).find("[data-history-last-track]").get(0);
  const loadTrack = async (direction = null) => {
    if (stopped || !panel.isConnected || !form) return;
    pendingAutoTrackRefresh = false;
    const generation = ++historyGeneration;
    historyBusy = true;
    automaticHistory = false;
    if (historyController !== null) historyController.abort();
    historyController = new AbortController();
    if (trackNavigationEmpty) $(trackNavigationEmpty).prop("hidden", true);
    try {
      const adjacent = direction !== null && selectedTrack !== null;
      const tracksUrl = new URL(
        adjacent
          ? $(trackNavigation).attr("data-track-navigation-endpoint")
          : $(panel).attr("data-tracks-endpoint"),
        window.location.href,
      );
      if (adjacent) {
        tracksUrl.searchParams.set("anchor", selectedTrack.id);
        tracksUrl.searchParams.set("direction", direction);
      } else {
        tracksUrl.searchParams.set("limit", "1");
        tracksUrl.searchParams.set("offset", "0");
      }
      const data = await request(
        tracksUrl.toString(),
        historyController.signal,
      );
      if (generation !== historyGeneration) return;
      let track;
      if (adjacent) {
        if (!("track" in data)) throw new Error("invalid_map_tracks");
        track = data.track;
      } else {
        if (!Array.isArray(data.tracks)) throw new Error("invalid_map_tracks");
        track = data.tracks.length === 0 ? null : data.tracks[0];
      }
      if (track === null) {
        if (adjacent && trackNavigationEmpty) {
          $(trackNavigationEmpty).text(
            $(trackNavigationEmpty).attr(
              "data-" +
                direction.replace(
                  /[A-Z]/g,
                  (letter) => "-" + letter.toLowerCase(),
                ),
            ) ?? "",
          );
          $(trackNavigationEmpty).prop("hidden", false);
        } else {
          selectedTrack = null;
          displayedTrackEnd = null;
          latestSelection = true;
          if (trackEmpty) $(trackEmpty).prop("hidden", false);
          if (historyEmpty) $(historyEmpty).prop("hidden", true);
          if (trackRangeEmpty) $(trackRangeEmpty).prop("hidden", true);
        }
        setLimitError(false);
        setError(false, "history");
        return;
      }
      if (!track) throw new Error("last_track_unavailable");
      if (trackNavigation) {
        if (!validTrack(track)) throw new Error("last_track_unavailable");
        if (track.start_at === null || track.end_at === null) {
          renderHistory([], [], true);
          selectedTrack = track;
          displayedTrackEnd = null;
          latestSelection = !adjacent;
          $(form.elements.from).val(
            track.start_at === null ? "" : localInput(new Date(track.start_at)),
          );
          $(form.elements.to).val(
            track.end_at === null ? "" : localInput(new Date(track.end_at)),
          );
          if (trackRangeEmpty) $(trackRangeEmpty).prop("hidden", false);
          if (historyEmpty) $(historyEmpty).prop("hidden", true);
          if (trackEmpty) $(trackEmpty).prop("hidden", true);
          if (timezoneNotice) $(timezoneNotice).prop("hidden", true);
          setLimitError(false);
          setError(false, "history");
          return;
        }
        if (Date.parse(track.end_at) < Date.parse(track.start_at))
          throw new Error("last_track_unavailable");
      } else if (!track.start_at || !track.end_at) {
        throw new Error("last_track_unavailable");
      }
      if (!trackNavigation) {
        $(form.elements.from).val(localInput(new Date(track.start_at)));
        $(form.elements.to).val(localInput(new Date(track.end_at)));
      }
      const loading = loadHistory(null, false, track);
      const displayGeneration = historyGeneration;
      if ((await loading) && displayGeneration === historyGeneration) {
        selectedTrack = track;
        displayedTrackEnd = track.end_at;
        latestSelection = !adjacent;
        if (trackNavigation) {
          $(form.elements.from).val(localInput(new Date(track.start_at)));
          $(form.elements.to).val(localInput(new Date(track.end_at)));
        }
      }
    } catch {
      if (generation === historyGeneration) setError(true, "history");
    } finally {
      if (generation === historyGeneration)
        historyBusy = automaticHistory = false;
    }
  };
  if (lastTrack) $(lastTrack).on("click", () => loadTrack());
  if (trackNavigation) {
    for (const direction of ["newer", "older"]) {
      const button = $(panel)
        .find("[data-history-track-" + direction + "]")
        .get(0);
      if (button) $(button).on("click", () => loadTrack(direction));
    }
  }
  function visibilityChanged() {
    if (
      stopped ||
      !panel.isConnected ||
      $(panel).attr("data-external-refresh") === "true"
    )
      return;
    if (document.visibilityState === "visible") {
      if (timer !== null) window.clearTimeout(timer);
      refresh();
    } else if (timer !== null) {
      window.clearTimeout(timer);
      timer = null;
    }
  }
  $(document).on("visibilitychange", visibilityChanged);
  tiles.on("tileerror", tileFailed);
  tiles.on("tileload", tileRecovered);
  tiles.on("tileunload", tileRecovered);
  if ($(panel).attr("data-external-refresh") === "true") {
    window.TrackingMap = { updateLatest };
  } else {
    refresh();
  }
})(jQuery);
