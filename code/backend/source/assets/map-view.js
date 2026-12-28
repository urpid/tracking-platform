(function () {
  "use strict";

  const COOKIE_NAME = "tracking_map_heights";
  const COOKIE_MAX_AGE = 31536000;
  const MIN_HEIGHT = 220;
  const MAX_HEIGHT = 1200;
  const KEY_STEP = 40;
  const PAGE_STEP = 120;
  const MAX_NATIVE_ZOOM = 19;
  const MAX_ZOOM = 22;
  const TILE_URL = "https://tile.openstreetmap.org/{z}/{x}/{y}.png";
  const TILE_ATTRIBUTION =
    '&copy; <a href="https://www.openstreetmap.org/copyright" rel="noopener">OpenStreetMap contributors</a>';
  const KEY_PATTERN = /^[a-z0-9_]+$/;
  const ENTRY_PATTERN = /^([a-z0-9_]+):([0-9]+)$/;

  function cookiePath() {
    try {
      const brand = document.querySelector(".brand[href]");
      const href = brand
        ? brand.getAttribute("href") || "index.php"
        : "index.php";
      const pathname = new URL(href, window.location.href).pathname || "/";
      const slash = pathname.lastIndexOf("/");
      return slash >= 0 ? pathname.slice(0, slash + 1) : "/";
    } catch {
      return "/";
    }
  }

  function validHeight(value) {
    return (
      Number.isInteger(value) && value >= MIN_HEIGHT && value <= MAX_HEIGHT
    );
  }

  function readHeights() {
    const rawCookie = document.cookie || "";
    const prefix = COOKIE_NAME + "=";
    let rawValue = null;
    for (const part of rawCookie.split(";")) {
      const trimmed = part.trim();
      if (trimmed.startsWith(prefix)) {
        rawValue = trimmed.slice(prefix.length);
        break;
      }
    }
    if (!rawValue) return {};
    let decoded = rawValue;
    try {
      decoded = decodeURIComponent(rawValue);
    } catch {
      return {};
    }
    const result = {};
    for (const entry of decoded.split("|")) {
      const match = ENTRY_PATTERN.exec(entry);
      if (!match) continue;
      const key = match[1];
      const height = Number(match[2]);
      if (validHeight(height)) result[key] = height;
    }
    return result;
  }

  function writeHeights(heights) {
    const entries = Object.keys(heights)
      .filter((key) => KEY_PATTERN.test(key) && validHeight(heights[key]))
      .sort()
      .map((key) => key + ":" + String(heights[key]));
    const secure = window.location.protocol === "https:" ? "; Secure" : "";
    const base = "; Path=" + cookiePath() + "; SameSite=Lax" + secure;
    if (entries.length === 0) {
      document.cookie =
        COOKIE_NAME +
        "=; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT" +
        base;
      return;
    }
    document.cookie =
      COOKIE_NAME +
      "=" +
      entries.join("|") +
      "; Max-Age=" +
      String(COOKIE_MAX_AGE) +
      base;
  }

  function maxAllowedHeight() {
    const viewportHeight = Number(window.innerHeight);
    if (!Number.isFinite(viewportHeight) || viewportHeight <= 0)
      return MAX_HEIGHT;
    return Math.min(
      MAX_HEIGHT,
      Math.max(MIN_HEIGHT, Math.round(viewportHeight * 0.85)),
    );
  }

  function clampHeight(height) {
    return Math.max(
      MIN_HEIGHT,
      Math.min(maxAllowedHeight(), Math.round(height)),
    );
  }

  const EXPAND_ICON_SVG =
    '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M2 6V2h4M10 2h4v4M14 10v4h-4M6 14H2v-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
  const CLOSE_ICON_SVG =
    '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3.5 3.5l9 9M12.5 3.5l-9 9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>';

  function textFor(key, fallback) {
    const lang = document.documentElement.lang || "de";
    if (window.TrackingI18n && typeof window.TrackingI18n.text === "function") {
      const value = window.TrackingI18n.text(key, lang);
      if (value && value !== key) return value;
    }
    return fallback;
  }

  function create(mapElement, options = {}) {
    if (!mapElement || typeof L === "undefined") return null;

    const key =
      typeof options.key === "string" && KEY_PATTERN.test(options.key)
        ? options.key
        : null;
    const handle =
      options.handle ||
      (mapElement.id
        ? document.querySelector(
            '[data-map-resize-for="' + mapElement.id + '"]',
          )
        : null);

    const fullscreenHost = mapElement.closest(".map-frame") || mapElement;
    const followInput =
      options.followInput && options.followInput.tagName === "INPUT"
        ? options.followInput
        : null;

    let rafId = 0;
    let destroyed = false;
    let map = null;
    let drag = null;
    let isFullscreen = false;
    let fullscreenControl = null;
    let fullscreenButton = null;
    let followMirrorInput = null;

    const currentHeight = () => {
      const measured = Math.round(mapElement.getBoundingClientRect().height);
      return clampHeight(measured > 0 ? measured : MIN_HEIGHT);
    };

    const updateAria = (height) => {
      if (!handle) return;
      handle.setAttribute("aria-valuemin", String(MIN_HEIGHT));
      handle.setAttribute("aria-valuemax", String(maxAllowedHeight()));
      handle.setAttribute("aria-valuenow", String(clampHeight(height)));
    };

    const invalidateNow = () => {
      if (destroyed || !map) return;
      map.invalidateSize({ animate: false });
      if (typeof options.onResize === "function")
        options.onResize(currentHeight());
    };

    const scheduleInvalidate = (immediate = false) => {
      if (destroyed) return;
      if (immediate) {
        if (rafId) {
          window.cancelAnimationFrame(rafId);
          rafId = 0;
        }
        invalidateNow();
        return;
      }
      if (rafId) return;
      rafId = window.requestAnimationFrame(() => {
        rafId = 0;
        invalidateNow();
      });
    };

    const saveHeight = (height) => {
      if (!key) return;
      const heights = readHeights();
      heights[key] = clampHeight(height);
      writeHeights(heights);
    };

    const clearHeight = () => {
      if (!key) return;
      const heights = readHeights();
      if (!(key in heights)) return;
      delete heights[key];
      writeHeights(heights);
    };

    const applyHeight = (
      height,
      { persist = false, immediate = true } = {},
    ) => {
      const clamped = clampHeight(height);
      mapElement.style.height = String(clamped) + "px";
      mapElement.style.aspectRatio = "auto";
      updateAria(clamped);
      if (persist) saveHeight(clamped);
      scheduleInvalidate(immediate);
      return clamped;
    };

    const applyStoredHeight = () => {
      if (!key) {
        updateAria(currentHeight());
        return false;
      }
      const heights = readHeights();
      if (!(key in heights)) {
        updateAria(currentHeight());
        return false;
      }
      applyHeight(heights[key], { persist: false, immediate: true });
      return true;
    };

    const resetHeight = () => {
      mapElement.style.height = "";
      mapElement.style.aspectRatio = "";
      clearHeight();
      const restored = currentHeight();
      updateAria(restored);
      scheduleInvalidate(true);
      return restored;
    };

    applyStoredHeight();

    const mapOptions = Object.assign({}, options.mapOptions || {}, {
      maxZoom: MAX_ZOOM,
    });
    const center = Array.isArray(options.center) ? options.center : [0, 0];
    const zoom = typeof options.zoom === "number" ? options.zoom : 2;
    map = L.map(mapElement, mapOptions).setView(center, zoom);
    const tiles = L.tileLayer(TILE_URL, {
      maxNativeZoom: MAX_NATIVE_ZOOM,
      maxZoom: MAX_ZOOM,
      attribution: TILE_ATTRIBUTION,
    }).addTo(map);
    updateAria(currentHeight());

    const onPointerMove = (event) => {
      if (!drag || event.pointerId !== drag.pointerId) return;
      const delta = event.clientY - drag.startY;
      if (Math.abs(delta) > 0) drag.moved = true;
      applyHeight(drag.startHeight + delta, {
        persist: false,
        immediate: false,
      });
    };

    const finishDrag = (event, commit) => {
      if (!drag || event.pointerId !== drag.pointerId) return;
      const delta = event.clientY - drag.startY;
      const moved = drag.moved || Math.abs(delta) > 0;
      const finalHeight = clampHeight(drag.startHeight + delta);
      drag = null;
      if (handle) {
        handle.classList.remove("is-dragging");
        try {
          if (
            typeof handle.hasPointerCapture === "function" &&
            handle.hasPointerCapture(event.pointerId)
          ) {
            handle.releasePointerCapture(event.pointerId);
          }
        } catch {
          // Ignore unsupported synthetic pointer capture cleanup.
        }
      }
      window.removeEventListener("pointermove", onPointerMove);
      window.removeEventListener("pointerup", onPointerUp);
      window.removeEventListener("pointercancel", onPointerCancel);
      if (commit && moved) {
        applyHeight(finalHeight, { persist: true, immediate: true });
      } else {
        scheduleInvalidate(true);
      }
    };

    const onPointerUp = (event) => finishDrag(event, true);
    const onPointerCancel = (event) => finishDrag(event, false);

    const onPointerDown = (event) => {
      if (destroyed) return;
      if (event.pointerType === "mouse" && event.button !== 0) return;
      event.preventDefault();
      drag = {
        pointerId: event.pointerId,
        startY: event.clientY,
        startHeight: currentHeight(),
        moved: false,
      };
      handle.classList.add("is-dragging");
      try {
        if (typeof handle.setPointerCapture === "function") {
          handle.setPointerCapture(event.pointerId);
        }
      } catch {
        // Synthetic events without active browser pointers still track on window.
      }
      window.addEventListener("pointermove", onPointerMove);
      window.addEventListener("pointerup", onPointerUp);
      window.addEventListener("pointercancel", onPointerCancel);
    };

    const onDoubleClick = (event) => {
      if (destroyed) return;
      event.preventDefault();
      resetHeight();
    };

    const onKeyDown = (event) => {
      if (destroyed) return;
      if (event.key === "ArrowDown") {
        event.preventDefault();
        applyHeight(currentHeight() + KEY_STEP, {
          persist: true,
          immediate: true,
        });
      } else if (event.key === "ArrowUp") {
        event.preventDefault();
        applyHeight(currentHeight() - KEY_STEP, {
          persist: true,
          immediate: true,
        });
      } else if (event.key === "PageDown") {
        event.preventDefault();
        applyHeight(currentHeight() + PAGE_STEP, {
          persist: true,
          immediate: true,
        });
      } else if (event.key === "PageUp") {
        event.preventDefault();
        applyHeight(currentHeight() - PAGE_STEP, {
          persist: true,
          immediate: true,
        });
      } else if (event.key === "Home") {
        event.preventDefault();
        resetHeight();
      }
    };

    const syncFollow = () => {
      if (followMirrorInput && followInput) {
        followMirrorInput.checked = Boolean(followInput.checked);
      }
    };

    const onFollowSourceChange = () => {
      syncFollow();
    };

    const onFollowMirrorChange = () => {
      if (!followInput || !followMirrorInput) return;
      followInput.checked = followMirrorInput.checked;
      followInput.dispatchEvent(new window.Event("change", { bubbles: true }));
    };

    const updateFullscreenButton = () => {
      if (!fullscreenButton) return;
      const label = isFullscreen
        ? textFor("client.map_fullscreen_close", "Vollbild schließen")
        : textFor("client.map_fullscreen_open", "Karte im Vollbild öffnen");
      fullscreenButton.setAttribute(
        "aria-pressed",
        isFullscreen ? "true" : "false",
      );
      fullscreenButton.setAttribute("aria-label", label);
      fullscreenButton.setAttribute("title", label);
      fullscreenButton.innerHTML = isFullscreen
        ? CLOSE_ICON_SVG
        : EXPAND_ICON_SVG;
    };

    const onFullscreenKeyDown = (event) => {
      if (event.key !== "Escape" || !isFullscreen) return;
      event.preventDefault();
      setFullscreen(false);
      if (fullscreenButton) fullscreenButton.focus({ preventScroll: true });
    };

    const setFullscreen = (next) => {
      const target = Boolean(next);
      if (target === isFullscreen) return isFullscreen;
      isFullscreen = target;
      fullscreenHost.classList.toggle("is-map-fullscreen", isFullscreen);
      if (isFullscreen) {
        document.body.classList.add("has-map-fullscreen");
        window.addEventListener("keydown", onFullscreenKeyDown);
      } else {
        window.removeEventListener("keydown", onFullscreenKeyDown);
        if (!document.querySelector(".is-map-fullscreen")) {
          document.body.classList.remove("has-map-fullscreen");
        }
      }
      updateFullscreenButton();
      syncFollow();
      scheduleInvalidate(true);
      return isFullscreen;
    };

    const onFullscreenButtonClick = (event) => {
      event.preventDefault();
      setFullscreen(!isFullscreen);
    };

    if (typeof L.Control === "function") {
      const FullscreenControl = L.Control.extend({
        options: { position: "topright" },
        onAdd() {
          const container = document.createElement("div");
          container.className = "leaflet-control map-fullscreen-toolbar";
          if (followInput) {
            const sourceLabel = followInput.closest("label");
            const followText = sourceLabel
              ? sourceLabel.textContent.trim()
              : textFor("tracking.follow_position", "Folgen");
            const followLabel = document.createElement("label");
            followLabel.className =
              "checkbox-row button danger map-fullscreen-follow";
            followMirrorInput = document.createElement("input");
            followMirrorInput.type = "checkbox";
            followMirrorInput.setAttribute("data-map-fullscreen-follow", "");
            followMirrorInput.checked = Boolean(followInput.checked);
            followMirrorInput.addEventListener("change", onFollowMirrorChange);
            followLabel.appendChild(followMirrorInput);
            followLabel.appendChild(document.createTextNode(" " + followText));
            container.appendChild(followLabel);
            followInput.addEventListener("change", onFollowSourceChange);
          }
          const bar = document.createElement("div");
          bar.className = "leaflet-bar map-fullscreen-bar";
          fullscreenButton = document.createElement("button");
          fullscreenButton.type = "button";
          fullscreenButton.className = "map-fullscreen-button";
          fullscreenButton.setAttribute("data-map-fullscreen-toggle", "");
          fullscreenButton.addEventListener("click", onFullscreenButtonClick);
          updateFullscreenButton();
          bar.appendChild(fullscreenButton);
          container.appendChild(bar);
          if (L.DomEvent) {
            if (typeof L.DomEvent.disableClickPropagation === "function") {
              L.DomEvent.disableClickPropagation(container);
            }
            if (typeof L.DomEvent.disableScrollPropagation === "function") {
              L.DomEvent.disableScrollPropagation(container);
            }
          }
          return container;
        },
        onRemove() {
          if (fullscreenButton) {
            fullscreenButton.removeEventListener(
              "click",
              onFullscreenButtonClick,
            );
          }
          if (followMirrorInput) {
            followMirrorInput.removeEventListener(
              "change",
              onFollowMirrorChange,
            );
          }
          if (followInput) {
            followInput.removeEventListener("change", onFollowSourceChange);
          }
        },
      });
      fullscreenControl = new FullscreenControl();
      fullscreenControl.addTo(map);
    }

    const onWindowResize = () => {
      if (destroyed) return;
      if (isFullscreen) {
        scheduleInvalidate(false);
        return;
      }
      const height = mapElement.style.height
        ? clampHeight(Number.parseFloat(mapElement.style.height))
        : currentHeight();
      if (mapElement.style.height && Number.isFinite(height)) {
        mapElement.style.height = String(height) + "px";
      }
      updateAria(height);
      scheduleInvalidate(false);
    };

    if (handle) {
      handle.addEventListener("pointerdown", onPointerDown);
      handle.addEventListener("dblclick", onDoubleClick);
      handle.addEventListener("keydown", onKeyDown);
    }
    window.addEventListener("resize", onWindowResize);

    const destroy = () => {
      if (destroyed) return;
      destroyed = true;
      drag = null;
      if (isFullscreen) setFullscreen(false);
      if (rafId) {
        window.cancelAnimationFrame(rafId);
        rafId = 0;
      }
      if (handle) {
        handle.classList.remove("is-dragging");
        handle.removeEventListener("pointerdown", onPointerDown);
        handle.removeEventListener("dblclick", onDoubleClick);
        handle.removeEventListener("keydown", onKeyDown);
      }
      if (fullscreenControl && typeof fullscreenControl.remove === "function") {
        fullscreenControl.remove();
      } else {
        if (followInput) {
          followInput.removeEventListener("change", onFollowSourceChange);
        }
        if (followMirrorInput) {
          followMirrorInput.removeEventListener("change", onFollowMirrorChange);
        }
        if (fullscreenButton) {
          fullscreenButton.removeEventListener(
            "click",
            onFullscreenButtonClick,
          );
        }
      }
      window.removeEventListener("keydown", onFullscreenKeyDown);
      window.removeEventListener("pointermove", onPointerMove);
      window.removeEventListener("pointerup", onPointerUp);
      window.removeEventListener("pointercancel", onPointerCancel);
      window.removeEventListener("resize", onWindowResize);
    };

    return {
      map,
      tiles,
      applyStoredHeight,
      resetHeight,
      isFullscreen: () => isFullscreen,
      setFullscreen,
      syncFollow,
      destroy,
    };
  }

  window.TrackingMapView = {
    COOKIE_NAME,
    MIN_HEIGHT,
    MAX_HEIGHT,
    MAX_NATIVE_ZOOM,
    MAX_ZOOM,
    readHeights,
    create,
  };
})();
