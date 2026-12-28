(function ($) {
  "use strict";
  const root = $("[data-public-share]").get(0);
  if (!root || !window.TrackingLiveRefresh) return;
  const mapElement = $(root).find("#public-share-map").get(0);
  const tileError = $(root).find("[data-share-tile-error]").get(0);
  const failedTiles = new Set();
  let marker = null;
  let map = null;
  if (mapElement && typeof L !== "undefined") {
    $(mapElement).empty();
    const mapView = window.TrackingMapView
      ? window.TrackingMapView.create(mapElement, { key: "share" })
      : null;
    map = mapView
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
    const setTileError = () => {
      if (tileError) $(tileError).prop("hidden", failedTiles.size === 0);
    };
    const tileFailed = (event) => {
      const tile = event && event.tile ? event.tile : event;
      if (tile) failedTiles.add(tile);
      setTileError();
    };
    const tileRecovered = (event) => {
      const tile = event && event.tile ? event.tile : event;
      if (tile) failedTiles.delete(tile);
      setTileError();
    };
    tiles.on("tileerror", tileFailed);
    tiles.on("tileload", tileRecovered);
    tiles.on("tileunload", tileRecovered);
  }
  window.TrackingLiveRefresh.start(
    root,
    function (data) {
      const position = $(root).find("[data-share-position]").get(0);
      if (!position || !data.position) throw new Error("share_unavailable");
      const latitude = $(root).find("[data-share-latitude]").first();
      const longitude = $(root).find("[data-share-longitude]").first();
      const measuredAt = $(root).find("[data-share-measured-at]").first();
      if (!latitude.length || !longitude.length || !measuredAt.length)
        throw new Error("share_unavailable");
      latitude.text(data.position.latitude ?? "");
      longitude.text(data.position.longitude ?? "");
      measuredAt.text(window.TrackingTime.format(data.position.measured_at));
      if (map !== null) {
        const point = [data.position.latitude, data.position.longitude];
        if (marker === null) {
          marker = L.marker(point).addTo(map);
          map.setView(point, 13);
        } else {
          marker.setLatLng(point);
        }
      }
      $(position).prop("hidden", false);
      const status = $(root).find("[data-share-status]").get(0);
      if (status) $(status).prop("hidden", true);
    },
    {
      method: "POST",
      body: function () {
        return { token: window.location.hash.slice(1) };
      },
    },
  );
})(jQuery);
