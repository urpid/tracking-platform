(function ($) {
  "use strict";
  const root = document.querySelector("[data-track-browser]");
  if (!root || typeof L === "undefined") return;
  const find = (name) => root.querySelector(`[data-track-${name}]`);
  const t = (key, values = {}) => {
    const translationKey = "client.track_" + key;
    let text = window.TrackingI18n.text(
      translationKey,
      document.documentElement.lang,
    );
    for (const [name, value] of Object.entries(values))
      text = text.replaceAll("{" + name + "}", String(value));
    return text;
  };
  const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
  const dateKey = (instant) => {
    const parts = new Intl.DateTimeFormat("en-CA", {
      timeZone: timezone,
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
    }).formatToParts(new Date(instant));
    return ["year", "month", "day"]
      .map((key) => parts.find((part) => part.type === key).value)
      .join("-");
  };
  const displayDate = (date) =>
    new Date(date + "T12:00:00").toLocaleDateString();
  const displayTime = (at) =>
    new Date(at).toLocaleString(undefined, {
      fractionalSecondDigits: 3,
      second: "2-digit",
      minute: "2-digit",
      hour: "2-digit",
      day: "2-digit",
      month: "2-digit",
      year: "numeric",
    });
  const range = (track) =>
    `${displayTime(track.start_at)} – ${displayTime(track.end_at)}`;
  const validTrack = (track) =>
    track &&
    typeof track.id === "string" &&
    Number.isInteger(track.revision) &&
    track.revision > 0 &&
    Number.isFinite(Date.parse(track.start_at)) &&
    Number.isFinite(Date.parse(track.end_at)) &&
    Date.parse(track.start_at) <= Date.parse(track.end_at);
  const initial = JSON.parse(root.dataset.initialTrack || "null");
  let canManage = root.dataset.canManage === "true";
  const list = find("list");
  const panel = find("map-panel");
  const calendar = find("calendar");
  let stopped = false;
  let day = null;
  let dayPage = null;
  let dayGeneration = 0;
  let dayBusy = false;
  let wantedDay = null;
  let queuedPage = null;
  let calendarGeneration = 0;
  let calendarBusy = false;
  let wantedMonth = null;
  let current = null;
  let previous = null;
  let protectedTrack = true;
  let stale = false;
  let selectedId = null;
  let activePopup = null;
  let activePopupSplit = null;
  let activePopupIds = [];
  let points = new Map();
  let map = null;
  let mapView = null;
  let geometry = null;
  let mapBusy = false;
  let activeViewKey = null;
  let wantedView = null;
  let mapGeneration = 0;
  let lastViewKey = null;
  let fitting = false;
  let editing = false;
  let requests = new Set();

  const showError = (code = null) => {
    find("error").hidden = code === null;
    if (code !== null)
      find("error").textContent = t(
        code === "revision_conflict"
          ? "revision_conflict"
          : code === "track_incomplete"
            ? "incomplete"
            : code === "track_view_too_complex"
              ? "view_too_complex"
              : "request_failed",
      );
    find("reload").hidden = code === null;
  };
  const request = async (url, body) => {
    const xhr = $.ajax({
      url,
      method: body === undefined ? "GET" : "POST",
      dataType: "json",
      contentType: body === undefined ? undefined : "application/json",
      data: body === undefined ? undefined : JSON.stringify(body),
      processData: false,
      timeout: 30000,
      headers: {
        Accept: "application/json",
        "X-CSRF-Token": root.dataset.csrf,
      },
    });
    requests.add(xhr);
    try {
      const result = await xhr;
      if (stopped) throw new Error("stopped");
      if (!result || result.success !== true)
        throw new Error(result?.error || "request_failed");
      return result;
    } catch (error) {
      throw new Error(
        error?.responseJSON?.error || error?.message || "request_failed",
      );
    } finally {
      requests.delete(xhr);
    }
  };
  const api = (trackId, action = "") => {
    const url = new URL("index.php", window.location.href);
    url.searchParams.set(
      "route",
      root.dataset.trackApiBase + "/" + trackId + (action ? "/" + action : ""),
    );
    return url.toString();
  };
  const canSplit = (id) =>
    Boolean(
      current &&
      canManage &&
      !stale &&
      !editing &&
      !mapBusy &&
      id !== null &&
      points.has(id) &&
      id !== current.first_position_id &&
      id !== current.last_position_id,
    );
  const samePoints = (point) =>
    Array.from(points.values())
      .filter(
        (item) =>
          item.latitude === point.latitude &&
          item.longitude === point.longitude,
      )
      .sort(
        (a, b) =>
          Date.parse(a.measured_at) - Date.parse(b.measured_at) || a.id - b.id,
      );
  const updateActions = () => {
    find("merge").disabled =
      !canManage || !current || !previous || stale || editing || mapBusy;
    find("delete").disabled =
      !canManage || !current || protectedTrack || stale || editing || mapBusy;
    if (activePopupSplit) activePopupSplit.disabled = !canSplit(selectedId);
    find("protected").hidden = !current || !protectedTrack;
  };
  const clearSelection = () => {
    ++mapGeneration;
    current = previous = null;
    selectedId = null;
    activePopup = null;
    activePopupSplit = null;
    activePopupIds = [];
    protectedTrack = true;
    stale = false;
    wantedView = null;
    lastViewKey = null;
    points.clear();
    if (geometry) geometry.clearLayers();
    if (map) map.closePopup();
    panel.hidden = true;
    for (const button of list.querySelectorAll("[data-track-id]"))
      button.removeAttribute("aria-current");
    updateActions();
  };
  const rowHeight = () => {
    const rem = parseFloat(
      window.getComputedStyle(list).getPropertyValue("--track-row-height"),
    );
    return (
      (Number.isFinite(rem) && rem > 0 ? rem : 3.25) *
      parseFloat(window.getComputedStyle(document.documentElement).fontSize)
    );
  };
  const renderList = (data, keepScroll) => {
    const scroll = keepScroll ? list.scrollTop : 0;
    list.replaceChildren();
    list.style.height = `${Math.min(15, data.total) * rowHeight()}px`;
    const spacer = (count) => {
      const space = document.createElement("div");
      space.style.height = `${count * rowHeight()}px`;
      space.setAttribute("aria-hidden", "true");
      list.append(space);
    };
    spacer(data.offset);
    for (const track of data.tracks) {
      const button = document.createElement("button");
      button.type = "button";
      button.className = "track-list-row";
      button.dataset.trackId = track.id;
      button.setAttribute("role", "listitem");
      if (current?.id === track.id) button.setAttribute("aria-current", "true");
      const title = document.createElement("strong");
      const timeOptions = {
        hour: "2-digit",
        minute: "2-digit",
        second: "2-digit",
      };
      const start = new Date(track.start_at).toLocaleTimeString(
        undefined,
        timeOptions,
      );
      const end =
        dateKey(track.end_at) === data.date
          ? new Date(track.end_at).toLocaleTimeString(undefined, timeOptions)
          : new Date(track.end_at).toLocaleString();
      title.textContent = `${start} – ${end}`;
      const seconds = Math.floor(
        (Date.parse(track.end_at) - Date.parse(track.start_at)) / 1000,
      );
      const duration = `${Math.floor(seconds / 3600)}:${String(Math.floor(seconds / 60) % 60).padStart(2, "0")}:${String(seconds % 60).padStart(2, "0")}`;
      const detail = document.createElement("small");
      detail.textContent = t("duration", { duration });
      button.append(title, detail);
      button.title = range(track);
      button.addEventListener("click", () => selectTrack(track));
      list.append(button);
    }
    spacer(Math.max(0, data.total - data.offset - data.tracks.length));
    list.scrollTop = scroll;
  };
  const loadDay = async (date = null, offset = 0, keepScroll = false) => {
    if (stopped) return;
    const generation = ++dayGeneration;
    if (dayBusy) {
      wantedDay = { date, offset, keepScroll };
      return;
    }
    dayBusy = true;
    find("pending").hidden = false;
    const url = new URL(root.dataset.dayEndpoint, window.location.href);
    url.searchParams.set("timezone", timezone);
    url.searchParams.set("offset", String(offset));
    if (date) url.searchParams.set("date", date);
    try {
      const data = await request(url.toString());
      if (generation !== dayGeneration || stopped) return;
      if (
        !Array.isArray(data.tracks) ||
        data.tracks.length > 100 ||
        !data.tracks.every(validTrack) ||
        !Number.isInteger(data.total) ||
        data.total < 0 ||
        !Number.isInteger(data.offset)
      )
        throw new Error("track_incomplete");
      if (data.date !== null && !/^\d{4}-\d{2}-\d{2}$/.test(data.date))
        throw new Error("track_incomplete");
      day = data.date;
      dayPage = data;
      find("day").textContent = day ? displayDate(day) : t("select_day");
      find("day").disabled = day === null;
      find("calendar-latest").disabled = day === null;
      for (const [button, value] of [
        ["day-previous", data.previous_day],
        ["day-next", data.next_day],
      ]) {
        find(button).disabled = !value;
        find(button).dataset.date = value || "";
      }
      find("empty").hidden = data.total !== 0;
      find("invalid").hidden = data.invalid_tracks === 0;
      renderList(data, keepScroll && data.date === date);
      showError();
    } catch (error) {
      if (generation === dayGeneration && !stopped) showError(error.message);
    } finally {
      dayBusy = false;
      if (stopped) return;
      if (wantedDay !== null) {
        const next = wantedDay;
        wantedDay = null;
        queuedPage = null;
        loadDay(next.date, next.offset, next.keepScroll);
        return;
      }
      if (generation === dayGeneration) find("pending").hidden = true;
      if (queuedPage !== null) {
        const page = queuedPage;
        queuedPage = null;
        if (page !== dayPage?.offset) loadDay(day, page, true);
      }
    }
  };
  const loadCalendar = async (month) => {
    if (stopped) return;
    const generation = ++calendarGeneration;
    if (calendarBusy) {
      wantedMonth = { month };
      return;
    }
    calendarBusy = true;
    const url = new URL(root.dataset.calendarEndpoint, window.location.href);
    url.searchParams.set("timezone", timezone);
    if (month) url.searchParams.set("month", month);
    try {
      const data = await request(url.toString());
      if (generation !== calendarGeneration || stopped) return;
      if (
        !Array.isArray(data.days) ||
        data.days.length > 31 ||
        data.days.some(
          (value) =>
            typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(value),
        ) ||
        (data.month !== null &&
          (typeof data.month !== "string" || !/^\d{4}-\d{2}$/.test(data.month)))
      )
        throw new Error("track_incomplete");
      for (const [button, value] of [
        ["month-previous", data.previous_month],
        ["month-next", data.next_month],
      ]) {
        find(button).disabled = !value;
        find(button).dataset.month = value || "";
      }
      find("calendar-latest").disabled = day === null;
      const daysContainer = find("calendar-days");
      daysContainer.replaceChildren();
      if (!data.month) {
        find("month").textContent = "";
        return;
      }
      const [year, monthIndex] = data.month.split("-").map(Number);
      find("month").textContent = new Date(
        Date.UTC(year, monthIndex - 1, 15),
      ).toLocaleDateString(undefined, {
        month: "long",
        year: "numeric",
        timeZone: "UTC",
      });
      const daysInMonth = new Date(Date.UTC(year, monthIndex, 0)).getUTCDate();
      const leadingEmpty =
        (new Date(Date.UTC(year, monthIndex - 1, 1)).getUTCDay() + 6) % 7;
      const trailingEmpty = (7 - ((leadingEmpty + daysInMonth) % 7)) % 7;
      const occupied = new Set(data.days);
      const todayKey = dateKey(Date.now());
      const appendSpacer = () => {
        const spacer = document.createElement("span");
        spacer.className = "track-calendar-spacer";
        spacer.setAttribute("aria-hidden", "true");
        daysContainer.append(spacer);
      };
      for (let i = 0; i < leadingEmpty; ++i) appendSpacer();
      for (let dayNum = 1; dayNum <= daysInMonth; ++dayNum) {
        const value = `${data.month}-${String(dayNum).padStart(2, "0")}`;
        if (occupied.has(value)) {
          const button = document.createElement("button");
          button.type = "button";
          button.className = "track-calendar-day has-tracks";
          button.dataset.trackDate = value;
          if (value === todayKey) button.classList.add("is-today");
          if (value === day) button.setAttribute("aria-current", "date");
          button.setAttribute(
            "aria-label",
            t("calendar_has_tracks", { date: displayDate(value) }),
          );
          const number = document.createElement("span");
          number.className = "track-calendar-day-number";
          number.textContent = String(dayNum);
          const dot = document.createElement("span");
          dot.className = "track-calendar-dot";
          dot.setAttribute("aria-hidden", "true");
          button.append(number, dot);
          button.addEventListener("click", () => {
            calendar.close();
            clearSelection();
            if (value !== day || dayBusy) loadDay(value);
          });
          daysContainer.append(button);
        } else {
          const cell = document.createElement("span");
          cell.className = "track-calendar-day is-empty";
          cell.dataset.trackCalendarEmpty = value;
          if (value === todayKey) cell.classList.add("is-today");
          cell.textContent = String(dayNum);
          daysContainer.append(cell);
        }
      }
      for (let i = 0; i < trailingEmpty; ++i) appendSpacer();
    } catch (error) {
      if (generation === calendarGeneration && !stopped)
        showError(error.message);
    } finally {
      calendarBusy = false;
      if (wantedMonth !== null && !stopped) {
        const next = wantedMonth;
        wantedMonth = null;
        loadCalendar(next.month);
      }
    }
  };

  const view = (initialLoad = false) => {
    const target = Math.max(
      128,
      Math.min(5000, Math.round(map.getSize().x * 2)),
    );
    let bounds = null;
    if (!initialLoad) {
      const box = map.getBounds();
      const width = box.getEast() - box.getWest();
      const west =
        width >= 360
          ? -180
          : ((((box.getWest() + 180) % 360) + 360) % 360) - 180;
      bounds = {
        south: Math.max(-90, box.getSouth()),
        west,
        north: Math.min(90, box.getNorth()),
        east: width >= 360 ? 180 : west + width,
      };
    }
    return {
      track: current.id,
      revision: current.revision,
      target,
      bounds,
      selected_id: selectedId,
      generation: mapGeneration,
      initial: initialLoad,
    };
  };
  const key = (desired) =>
    JSON.stringify([
      desired.track,
      desired.revision,
      desired.target,
      desired.bounds,
      desired.selected_id,
    ]);
  const queueMap = (initialLoad = false) => {
    if (!current || fitting || stopped || stale || editing) return;
    const desired = view(initialLoad);
    if (key(desired) === lastViewKey && !mapBusy) return;
    if (mapBusy && key(desired) === activeViewKey) {
      wantedView = null;
      return;
    }
    wantedView = desired;
    pumpMap();
  };
  const popup = (point, options = {}) => {
    const same = samePoints(point);
    const sameIds = same.map((item) => item.id);
    const box = document.createElement("div");
    box.className = "track-point-popup";
    const choice = document.createElement("select");
    choice.dataset.trackPointChoice = "";
    const timeCounts = new Map();
    for (const item of same)
      timeCounts.set(
        item.measured_at,
        (timeCounts.get(item.measured_at) || 0) + 1,
      );
    for (const item of same) {
      const option = document.createElement("option");
      option.value = String(item.id);
      option.textContent =
        displayTime(item.measured_at) +
        (timeCounts.get(item.measured_at) > 1 ? ` · #${item.id}` : "");
      choice.append(option);
    }
    choice.value = String(point.id);
    selectedId = point.id;
    const split = document.createElement("button");
    split.type = "button";
    split.className = "button";
    split.dataset.trackSplit = "";
    split.textContent = t("split_here");
    const change = () => {
      selectedId = Number(choice.value);
      if (mapBusy) queueMap();
      split.disabled = !canSplit(selectedId);
    };
    choice.addEventListener("change", change);
    change();
    split.addEventListener("click", () => edit("split"));
    box.append(choice);
    if (canManage) box.append(split);
    const layer = L.popup(options)
      .setLatLng([point.latitude, point.longitude])
      .setContent(box);
    layer.on("remove", () => {
      if (activePopup === layer) {
        activePopup = null;
        activePopupSplit = null;
        activePopupIds = [];
      }
    });
    activePopup = layer;
    activePopupSplit = canManage ? split : null;
    activePopupIds = sameIds;
    layer.openOn(map);
  };
  async function pumpMap() {
    if (mapBusy || !wantedView || stopped) return;
    const desired = wantedView;
    wantedView = null;
    mapBusy = true;
    activeViewKey = key(desired);
    updateActions();
    try {
      const data = await request(api(desired.track, "map"), {
        revision: desired.revision,
        target: desired.target,
        bounds: desired.bounds,
        known_ids: Array.from(points.keys()),
        selected_id: desired.selected_id,
      });
      if (
        desired.generation !== mapGeneration ||
        !current ||
        current.id !== desired.track ||
        (wantedView && key(wantedView) !== key(desired))
      )
        return;
      if (
        !validTrack(data.track) ||
        data.track.id !== current.id ||
        data.revision !== desired.revision ||
        !Array.isArray(data.order) ||
        data.order.length > desired.target ||
        new Set(data.order).size !== data.order.length ||
        !Array.isArray(data.points) ||
        !Array.isArray(data.segments)
      )
        throw new Error("track_incomplete");
      if (
        typeof data.delete_protected !== "boolean" ||
        typeof data.can_manage !== "boolean" ||
        (data.previous !== null && !validTrack(data.previous)) ||
        !Number.isInteger(data.source_count) ||
        data.source_count < data.order.length ||
        data.points.length > desired.target ||
        data.segments.some(
          (segment) => !Array.isArray(segment) || segment.length === 0,
        )
      )
        throw new Error("track_incomplete");
      const next = new Map();
      for (const point of data.points) {
        if (
          !Number.isSafeInteger(point.id) ||
          !Number.isFinite(point.latitude) ||
          Math.abs(point.latitude) > 90 ||
          !Number.isFinite(point.longitude) ||
          Math.abs(point.longitude) > 180 ||
          !Number.isFinite(Date.parse(point.measured_at))
        )
          throw new Error("track_incomplete");
        if (next.has(point.id)) throw new Error("track_incomplete");
        next.set(point.id, point);
      }
      for (const id of data.order) {
        if (!Number.isSafeInteger(id) || id < 1)
          throw new Error("track_incomplete");
        if (!next.has(id) && points.has(id)) next.set(id, points.get(id));
        if (!next.has(id)) throw new Error("track_incomplete");
      }
      if (
        next.size !== data.order.length ||
        data.segments.flat().length !== data.order.length ||
        data.segments.flat().some((id, index) => id !== data.order[index])
      )
        throw new Error("track_incomplete");
      points = new Map(data.order.map((id) => [id, next.get(id)]));
      canManage = canManage && data.can_manage;
      root.querySelector(".track-edit-actions").hidden = !canManage;
      current = data.track;
      previous = data.previous;
      protectedTrack = data.delete_protected;
      const keepPopup =
        activePopup !== null && selectedId !== null && points.has(selectedId);
      if (!keepPopup) {
        map.closePopup();
      } else {
        const selectedPoint = points.get(selectedId);
        const nextSameIds = samePoints(selectedPoint).map((item) => item.id);
        const sameChanged =
          nextSameIds.length !== activePopupIds.length ||
          nextSameIds.some((id, index) => id !== activePopupIds[index]);
        if ((!canManage && activePopupSplit !== null) || sameChanged) {
          popup(selectedPoint, { autoPan: false });
        }
      }
      if (desired.initial && data.bounds) {
        const box = data.bounds;
        fitting = true;
        try {
          map.fitBounds(
            [
              [box.south, box.west],
              [box.north, box.east],
            ],
            { padding: [16, 16], maxZoom: 18, animate: false },
          );
        } finally {
          fitting = false;
        }
      }
      geometry.clearLayers();
      for (const segment of data.segments) {
        const coordinates = segment.map((id) => {
          const point = points.get(id);
          const center = map.getCenter().lng;
          return [
            point.latitude,
            point.longitude +
              360 * Math.round((center - point.longitude) / 360),
          ];
        });
        if (coordinates.length > 1)
          L.polyline(coordinates, {
            color: "#1766b3",
            weight: 3,
            interactive: false,
          }).addTo(geometry);
      }
      for (const point of points.values()) {
        const center = map.getCenter().lng;
        const marker = L.circleMarker(
          [
            point.latitude,
            point.longitude +
              360 * Math.round((center - point.longitude) / 360),
          ],
          {
            radius: point.id === selectedId ? 6 : 3,
            color: point.id === selectedId ? "#bc4e00" : "#174a7e",
            weight: 1,
            fillOpacity: 0.85,
          },
        );
        marker.on("click", () => popup(point));
        marker.addTo(geometry);
      }
      find("map-info").textContent = data.order.length
        ? t("points_shown", {
            shown: data.order.length,
            total: data.source_count,
          })
        : t("no_points");
      lastViewKey = key(desired.initial ? view() : desired);
      showError();
    } catch (error) {
      if (desired.generation === mapGeneration && !stopped) {
        if (error.message === "revision_conflict") {
          stale = true;
          wantedView = null;
        }
        showError(error.message);
      }
    } finally {
      mapBusy = false;
      activeViewKey = null;
      updateActions();
      if (wantedView) pumpMap();
    }
  }
  function selectTrack(track) {
    if (editing || !validTrack(track)) return;
    clearSelection();
    current = track;
    panel.hidden = false;
    find("title").textContent = range(track);
    for (const button of list.querySelectorAll("[data-track-id]"))
      if (button.dataset.trackId === track.id)
        button.setAttribute("aria-current", "true");
    if (!map) {
      const mapElement = document.getElementById("track-browser-map");
      mapView = window.TrackingMapView
        ? window.TrackingMapView.create(mapElement, {
            key: "tracks",
            mapOptions: { preferCanvas: true },
          })
        : null;
      map = mapView
        ? mapView.map
        : L.map(mapElement || "track-browser-map", {
            preferCanvas: true,
            maxZoom: 22,
          }).setView([0, 0], 2);
      if (!mapView) {
        L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
          maxNativeZoom: 19,
          maxZoom: 22,
          attribution:
            '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>',
        }).addTo(map);
      }
      geometry = L.layerGroup().addTo(map);
      map.on("moveend resize", () => queueMap());
    }
    fitting = true;
    map.invalidateSize({ animate: false });
    fitting = false;
    queueMap(true);
  }
  async function edit(action) {
    if (!current || !canManage || stale || editing || mapBusy) return;
    if (action === "invalidate" && protectedTrack) return;
    if (action === "merge" && !previous) return;
    if (action === "split" && !canSplit(selectedId)) return;
    const message =
      action === "merge"
        ? t("confirm_merge") + "\n" + range(previous) + "\n" + range(current)
        : action === "split"
          ? t("confirm_split") +
            "\n" +
            displayTime(points.get(selectedId).measured_at)
          : t("confirm_delete");
    if (!window.confirm(message)) return;
    const track = current;
    const generation = mapGeneration;
    const body = { action, expected_revision: track.revision };
    if (action === "split") body.position_id = selectedId;
    if (action === "merge") {
      body.previous_id = previous.id;
      body.previous_revision = previous.revision;
    }
    editing = true;
    updateActions();
    try {
      await request(api(track.id, "edit"), body);
      if (generation !== mapGeneration || stopped) return;
      clearSelection();
      await loadDay(day);
    } catch (error) {
      if (error.message === "revision_conflict") stale = true;
      showError(error.message);
    } finally {
      editing = false;
      updateActions();
    }
  }

  for (const button of ["day-previous", "day-next"])
    find(button).addEventListener("click", () => {
      if (!editing) {
        clearSelection();
        loadDay(find(button).dataset.date);
      }
    });
  find("day").addEventListener("click", () => {
    if (!editing) {
      calendar.showModal();
      loadCalendar(day?.slice(0, 7));
    }
  });
  find("calendar-close").addEventListener("click", () => calendar.close());
  find("calendar-latest").addEventListener("click", () => {
    calendar.close();
    if (!editing && day !== null && (dayPage?.next_day || dayBusy)) {
      clearSelection();
      loadDay(null);
    }
  });
  calendar.addEventListener("click", (event) => {
    if (event.target !== calendar) return;
    if (event.clientX === 0 && event.clientY === 0) return;
    const rect = calendar.getBoundingClientRect();
    const inside =
      event.clientX >= rect.left &&
      event.clientX <= rect.right &&
      event.clientY >= rect.top &&
      event.clientY <= rect.bottom;
    if (!inside) calendar.close();
  });
  for (const button of ["month-previous", "month-next"])
    find(button).addEventListener("click", () =>
      loadCalendar(find(button).dataset.month),
    );
  list.addEventListener("scroll", () => {
    if (!dayPage || editing) return;
    const firstVisible = Math.floor(list.scrollTop / rowHeight());
    const lastVisible = Math.min(dayPage.total, firstVisible + 15);
    if (
      firstVisible >= dayPage.offset &&
      lastVisible <= dayPage.offset + dayPage.tracks.length
    )
      return;
    const offset = Math.max(0, firstVisible - 15);
    if (offset >= dayPage.total) return;
    if (dayBusy) queuedPage = offset;
    else loadDay(day, offset, true);
  });
  find("merge").addEventListener("click", () => edit("merge"));
  find("delete").addEventListener("click", () => edit("invalidate"));
  find("reload").addEventListener("click", async () => {
    if (editing) return;
    if (!current) {
      loadDay(day);
      return;
    }
    try {
      const data = await request(api(current.id));
      if (!validTrack(data.track)) throw new Error("track_incomplete");
      selectTrack(data.track);
    } catch (error) {
      showError(error.message);
    }
  });
  $(window).one("tracking:document-replace", () => {
    stopped = true;
    ++dayGeneration;
    ++mapGeneration;
    ++calendarGeneration;
    for (const xhr of requests) xhr.abort();
    requests.clear();
    if (mapView) mapView.destroy();
    if (map) map.remove();
    points.clear();
  });
  loadDay(validTrack(initial) ? dateKey(initial.start_at) : null).then(() => {
    if (validTrack(initial) && !stopped) selectTrack(initial);
  });
})(jQuery);
