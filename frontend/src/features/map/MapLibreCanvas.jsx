import React, {
  useEffect,
  useRef,
  useState,
} from 'react';

import { hasValidCoordinates } from '../../components/map/mapModel';
import MapEngineStatus from './MapEngineStatus';
import {
  hasWebGl2,
  loadMapLibre,
  maplibreCssUrl,
  prewarmMapLibre,
} from './mapLibreRuntime';
import { MAP_TEXTS } from './mapLibreTexts';
import { toMapRequest } from './providerRegistry';
import { startVisibleTimeout } from './visibleTimeout';
import { __ } from '../../i18n';

// The whole world, for maps that have no place to show yet.
export const DEFAULT_MAP_CENTER = [20, 0];
const WORLD_ZOOM = 1.5;

export const createOsmRasterStyle = () => ({
  version: 8,
  sources: {
    basemap: {
      type: 'raster',
      tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
      tileSize: 256,
      attribution: '<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer">© OpenStreetMap contributors</a>',
      maxzoom: 19,
    },
  },
  layers: [{
    id: 'basemap',
    type: 'raster',
    source: 'basemap',
    paint: {
      'raster-fade-duration': 120,
    },
  }],
});

export { hasValidCoordinates as hasValidMapCoordinates };

export const toMapLibreCoordinates = (coordinates) => (
  hasValidCoordinates(coordinates)
    ? [Number(coordinates[1]), Number(coordinates[0])]
    : [DEFAULT_MAP_CENTER[1], DEFAULT_MAP_CENTER[0]]
);

/**
 * Small imperative MapLibre host shared by authoring and utility surfaces.
 * React owns application state; the map owns only its renderer lifecycle.
 */
export default function MapLibreCanvas({
  attributionControl = true,
  center = DEFAULT_MAP_CENTER,
  className = 'absolute inset-0',
  dataMapSurface = 'utility',
  interactive = true,
  mapOptions = {},
  mapStyle,
  onMapClick,
  onReady,
  zoom = 8,
  zoomControl = interactive,
}) {
  const containerRef = useRef(null);
  const mapRef = useRef(null);
  const callbacksRef = useRef({ onMapClick, onReady });
  const initialOptionsRef = useRef({
    attributionControl,
    center,
    interactive,
    mapOptions,
    mapStyle,
    zoom,
    zoomControl,
  });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [retryNonce, setRetryNonce] = useState(0);

  callbacksRef.current = { onMapClick, onReady };

  useEffect(() => {
    let cancelled = false;
    let map = null;
    let stopReadyTimeout = () => {};

    const start = async () => {
      try {
        if (!hasWebGl2()) {
          throw new Error(__('This device does not provide a usable WebGL2 context.'));
        }
        const maplibregl = await loadMapLibre();
        if (cancelled || !containerRef.current) return;
        await prewarmMapLibre();

        const initial = initialOptionsRef.current;
        map = new maplibregl.Map({
          container: containerRef.current,
          style: initial.mapStyle || createOsmRasterStyle(),
          center: toMapLibreCoordinates(initial.center),
          zoom: hasValidCoordinates(initial.center) && initial.center !== DEFAULT_MAP_CENTER ? Number(initial.zoom) || 8 : WORLD_ZOOM,
          attributionControl: false,
          interactive: initial.interactive,
          renderWorldCopies: false,
          fadeDuration: 120,
          cancelPendingTileRequestsWhileZooming: true,
          maxTileCacheZoomLevels: 5,
          localIdeographFontFamily: 'system-ui, sans-serif',
          locale: MAP_TEXTS,
          transformRequest: toMapRequest,
          ...initial.mapOptions,
        });
        mapRef.current = map;
        if (initial.attributionControl) {
          map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-right');
        }
        if (initial.zoomControl) {
          map.addControl(new maplibregl.NavigationControl({
            showCompass: false,
            visualizePitch: false,
          }), 'top-right');
        }

        const handleClick = (event) => {
          callbacksRef.current.onMapClick?.({
            latlng: {
              lat: event.lngLat.lat,
              lng: event.lngLat.lng,
            },
            originalEvent: event.originalEvent,
          });
        };
        const handleLoad = () => {
          if (cancelled) return;
          stopReadyTimeout();
          setLoading(false);
          setError(null);
          callbacksRef.current.onReady?.({ map, maplibregl });
        };
        map.on('click', handleClick);
        map.once('load', handleLoad);

        stopReadyTimeout = startVisibleTimeout(() => {
          if (cancelled || map?.loaded()) return;
          setLoading(false);
          setError(new Error(__('The map did not become ready within 20 seconds.')));
        }, 20_000);
      } catch (caught) {
        if (cancelled) return;
        setLoading(false);
        setError(caught instanceof Error ? caught : new Error(String(caught)));
      }
    };

    void start();
    return () => {
      cancelled = true;
      stopReadyTimeout();
      callbacksRef.current.onReady?.(null);
      if (map) map.remove();
      mapRef.current = null;
    };
  }, [retryNonce]);

  useEffect(() => {
    const map = mapRef.current;
    if (!map || !hasValidCoordinates(center)) return;
    const target = toMapLibreCoordinates(center);
    const current = map.getCenter();
    if (
      Math.abs(current.lat - Number(center[0])) < 0.000001
      && Math.abs(current.lng - Number(center[1])) < 0.000001
    ) return;
    map.easeTo({
      center: target,
      duration: 350,
    });
  }, [center]);

  return (
    <div
      className={className}
      data-map-engine="maplibre"
      data-map-surface={dataMapSurface}
    >
      <link rel="stylesheet" href={maplibreCssUrl} />
      <div ref={containerRef} className="absolute inset-0" />
      <MapEngineStatus
        loading={loading}
        error={error}
        onRetry={() => {
          setError(null);
          setLoading(true);
          initialOptionsRef.current = {
            attributionControl,
            center,
            interactive,
            mapOptions,
            mapStyle,
            zoom,
            zoomControl,
          };
          setRetryNonce((nonce) => nonce + 1);
        }}
      />
    </div>
  );
}
