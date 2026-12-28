import React, {
  useEffect,
  useMemo,
  useRef,
  useState,
} from 'react';

import { hasValidCoordinates } from '../../components/map/mapModel';
import { escapeHtml } from '../../utils/htmlSafety';
import { idsMatch } from '../../utils/idUtils';
import { buildMapLibreAnnotationFeatureCollection } from './overlayModel';
import {
  getCameraPadding,
  getCardOffset,
  getCameraTransition,
  prefersReducedMapMotion,
} from './cameraPolicy';
import MapEngineStatus from './MapEngineStatus';
import { getProviderRequestUrl, toMapRequest } from './providerRegistry';
import { fitMapToLatLngs } from './mapLibreLayerUtils';
import {
  findNextWarmupStop,
  scheduleRasterTileWarmup,
} from './rasterTileWarmup';
import {
  createMapLibreOverlayLayers,
  MAPLIBRE_LAYER_IDS as LAYER_IDS,
  MAPLIBRE_SOURCE_IDS as SOURCE_IDS,
  MAPLIBRE_STOP_SOURCE_OPTIONS,
} from './mapLibreOverlayStyle';
import {
  hasWebGl2,
  loadMapLibre,
  maplibreCssUrl,
  prewarmMapLibre,
} from './mapLibreRuntime';
import { MAP_TEXTS } from './mapLibreTexts';
import { useStopPopup } from './useStopPopup';
import { startVisibleTimeout } from './visibleTimeout';
import { __, sprintf } from '../../i18n';

let pmtilesProtocolPromise = null;

const getAttributionHtml = (provider) => (
  (provider.attribution || []).map((entry) => {
    const label = escapeHtml(entry.label);
    return entry.url
      ? `<a href="${escapeHtml(entry.url)}" target="_blank" rel="noreferrer">${label}</a>`
      : label;
  }).join(' · ')
);

const expandRasterTemplate = (url) => {
  const normalized = String(url).replaceAll('{r}', '');
  return normalized.includes('{s}')
    ? ['a', 'b', 'c', 'd'].map((subdomain) => normalized.replaceAll('{s}', subdomain))
    : [normalized];
};

const withTourOverlayStyle = (style, overlayData) => ({
  ...style,
  sources: {
    ...style.sources,
    [SOURCE_IDS.routesSolid]: {
      type: 'geojson',
      data: overlayData.routeCollections.solid,
    },
    [SOURCE_IDS.routesWalk]: {
      type: 'geojson',
      data: overlayData.routeCollections.walk,
    },
    [SOURCE_IDS.routesTransit]: {
      type: 'geojson',
      data: overlayData.routeCollections.transit,
    },
    [SOURCE_IDS.annotations]: {
      type: 'geojson',
      data: overlayData.annotationFeatures,
    },
    [SOURCE_IDS.locations]: {
      type: 'geojson',
      data: overlayData.locationFeatures,
    },
    [SOURCE_IDS.stops]: {
      type: 'geojson',
      data: overlayData.stopFeatures,
      ...MAPLIBRE_STOP_SOURCE_OPTIONS,
    },
  },
  layers: [
    ...(style.layers || []),
    ...createMapLibreOverlayLayers(),
  ],
});

const ensurePmtilesProtocol = async (maplibregl) => {
  if (!pmtilesProtocolPromise) {
    pmtilesProtocolPromise = import('pmtiles').then(({ Protocol }) => {
      const protocol = new Protocol();
      maplibregl.addProtocol('pmtiles', protocol.tile);
      return protocol;
    }).catch((error) => {
      pmtilesProtocolPromise = null;
      throw error;
    });
  }
  return pmtilesProtocolPromise;
};

const buildMapStyle = async (
  maplibregl,
  provider,
  runtimeConfig,
  overlayData,
) => {
  const { source } = provider;
  if (source.kind === 'style') {
    return getProviderRequestUrl(provider, source.styleUrl, runtimeConfig);
  }
  if (source.kind === 'pmtiles') {
    await ensurePmtilesProtocol(maplibregl);
    if (source.tileType === 'vector') {
      return getProviderRequestUrl(provider, source.styleUrl, runtimeConfig);
    }
    return withTourOverlayStyle({
      version: 8,
      sources: {
        basemap: {
          type: 'raster',
          url: `pmtiles://${source.url}`,
          tileSize: source.tileSize || 256,
          attribution: getAttributionHtml(provider),
          ...(Number.isFinite(provider.minZoom) ? { minzoom: provider.minZoom } : {}),
          ...(Number.isFinite(provider.maxZoom) ? { maxzoom: provider.maxZoom } : {}),
        },
      },
      layers: [{
        id: 'basemap',
        type: 'raster',
        source: 'basemap',
        paint: { 'raster-fade-duration': 120 },
      }],
    }, overlayData);
  }
  return withTourOverlayStyle({
    version: 8,
    sources: {
      basemap: {
        type: 'raster',
        tiles: source.tiles.flatMap(expandRasterTemplate),
        tileSize: source.tileSize,
        scheme: source.scheme || 'xyz',
        attribution: getAttributionHtml(provider),
        ...(Number.isFinite(provider.minZoom) ? { minzoom: provider.minZoom } : {}),
        ...(Number.isFinite(provider.maxZoom) ? { maxzoom: provider.maxZoom } : {}),
        ...(provider.bounds ? { bounds: provider.bounds } : {}),
      },
    },
    layers: [{
      id: 'basemap',
      type: 'raster',
      source: 'basemap',
      paint: { 'raster-fade-duration': 120 },
    }],
  }, overlayData);
};

const addOrUpdateGeoJsonSource = (map, id, data, options = {}) => {
  const source = map.getSource(id);
  if (source?.setData) {
    source.setData(data);
    return;
  }
  map.addSource(id, {
    type: 'geojson',
    data,
    ...options,
  });
};

const roundedRect = (context, x, y, width, height, radius) => {
  context.beginPath();
  context.roundRect(x, y, width, height, radius);
  context.closePath();
};

// Drawn half as large again, so that the number can be read and the pin tapped.
const MARKER_SCALE = 1.5;

const drawMarkerImage = ({ shape, color, label, textColor }) => {
  const canvas = document.createElement('canvas');
  canvas.width = 64 * MARKER_SCALE;
  canvas.height = 72 * MARKER_SCALE;
  const context = canvas.getContext('2d');
  if (!context) return null;
  context.scale(MARKER_SCALE, MARKER_SCALE);
  context.shadowColor = 'rgba(15, 23, 42, 0.38)';
  context.shadowBlur = 8;
  context.shadowOffsetY = 4;
  context.fillStyle = /^#[0-9a-f]{6}$/i.test(String(color)) ? color : '#4f46e5';
  context.strokeStyle = '#ffffff';
  context.lineWidth = 5;

  if (shape === 'square') {
    roundedRect(context, 10, 10, 44, 44, 10);
  } else if (shape === 'teardrop') {
    context.beginPath();
    context.moveTo(32, 66);
    context.bezierCurveTo(25, 52, 10, 43, 10, 29);
    context.arc(32, 29, 22, Math.PI, 0, false);
    context.bezierCurveTo(54, 43, 39, 52, 32, 66);
    context.closePath();
  } else {
    context.beginPath();
    context.arc(32, 32, 22, 0, Math.PI * 2);
    context.closePath();
  }
  context.fill();
  context.shadowColor = 'transparent';
  context.stroke();
  context.fillStyle = textColor || '#ffffff';
  context.font = '800 17.5px system-ui, sans-serif';
  context.textAlign = 'center';
  context.textBaseline = 'middle';
  context.fillText(String(label || '').slice(0, 5), 32, shape === 'teardrop' ? 29 : 32, 38);
  return context.getImageData(0, 0, canvas.width, canvas.height);
};

const ensureStopImages = (map, stopFeatures) => {
  for (const feature of stopFeatures.features) {
    const key = feature.properties?.iconKey;
    if (!key) continue;
    if (map.hasImage(key)) continue;
    const image = drawMarkerImage(feature.properties || {});
    if (image) map.addImage(key, image, { pixelRatio: 2 });
  }
  if (!map.hasImage('ct-cluster-plus')) {
    const canvas = document.createElement('canvas');
    canvas.width = 48;
    canvas.height = 48;
    const context = canvas.getContext('2d');
    if (context) {
      context.clearRect(0, 0, 48, 48);
      context.fillStyle = '#ffffff';
      context.font = '900 24px system-ui, sans-serif';
      context.textAlign = 'center';
      context.textBaseline = 'middle';
      context.fillText('+', 24, 22);
      map.addImage('ct-cluster-plus', context.getImageData(0, 0, 48, 48), {
        pixelRatio: 2,
      });
    }
  }
};

const installOverlayLayers = ({
  map,
  stopFeatures,
  routeCollections,
  annotationFeatures,
  locationFeatures,
}) => {
  // `isStyleLoaded()` also reflects pending source work and can briefly be
  // false while raster tiles are loading. The `style.load` handler already
  // guarantees that a style exists, so gating overlay installation on
  // that transient value creates a race where fast inline raster styles never
  // receive the tour layers.
  if (!map.getStyle()) return false;

  addOrUpdateGeoJsonSource(map, SOURCE_IDS.routesSolid, routeCollections.solid);
  addOrUpdateGeoJsonSource(map, SOURCE_IDS.routesWalk, routeCollections.walk);
  addOrUpdateGeoJsonSource(map, SOURCE_IDS.routesTransit, routeCollections.transit);
  addOrUpdateGeoJsonSource(map, SOURCE_IDS.annotations, annotationFeatures);
  addOrUpdateGeoJsonSource(map, SOURCE_IDS.locations, locationFeatures);
  addOrUpdateGeoJsonSource(map, SOURCE_IDS.stops, stopFeatures, MAPLIBRE_STOP_SOURCE_OPTIONS);

  ensureStopImages(map, stopFeatures);
  for (const layer of createMapLibreOverlayLayers()) {
    if (!map.getLayer(layer.id)) map.addLayer(layer);
  }
  return true;
};

const setActiveFeatureState = (map, stopFeatures, activeStep, previousIdRef) => {
  if (!map.getSource(SOURCE_IDS.stops)) return;
  if (previousIdRef.current) {
    try {
      map.setFeatureState(
        { source: SOURCE_IDS.stops, id: previousIdRef.current },
        { active: false },
      );
    } catch {
      // A style swap can invalidate the previous feature state.
    }
  }

  const nextFeature = activeStep === null || activeStep === undefined
    ? null
    : stopFeatures.features.find((feature) => {
      try {
        const ids = JSON.parse(feature.properties?.stopIds || '[]');
        return ids.some((id) => idsMatch(id, activeStep));
      } catch {
        return false;
      }
    });
  previousIdRef.current = nextFeature?.id || null;
  if (nextFeature?.id) {
    map.setFeatureState(
      { source: SOURCE_IDS.stops, id: nextFeature.id },
      { active: true },
    );
  }

  const inactiveOpacity = nextFeature ? 0.62 : 1;
  if (map.getLayer(LAYER_IDS.stopSymbol)) {
    map.setPaintProperty(LAYER_IDS.stopSymbol, 'icon-opacity', [
      'case',
      ['boolean', ['feature-state', 'active'], false],
      1,
      inactiveOpacity,
    ]);
  }
};

/** The padding for the buttons over the map is set on the map itself; this adds a small margin. */
const fitStops = (map, maplibregl, stops, duration) => fitMapToLatLngs(
  map,
  maplibregl,
  stops.map((stop) => stop.coords),
  { padding: 12, maxZoom: 15, duration },
);

export default function MapLibreTourMap({
  provider,
  runtimeConfig,
  stops,
  stopGroups,
  stopFeatures,
  routeCollections,
  annotationFeatures,
  locationFeatures,
  activeStep,
  cameraIntent,
  layout,
  mapOnly,
  onMapClick,
  onStopSelected,
  onLocationSelected,
  popupProps,
  onFatalError,
}) {
  const mapLibreAnnotationFeatures = useMemo(
    () => buildMapLibreAnnotationFeatureCollection(annotationFeatures),
    [annotationFeatures],
  );
  const cameraPadding = useMemo(
    () => getCameraPadding(layout, window.innerWidth),
    [layout],
  );
  const cameraPaddingRef = useRef(cameraPadding);
  cameraPaddingRef.current = cameraPadding;
  const containerRef = useRef(null);
  const maplibreRef = useRef(null);
  const initialProviderRef = useRef(provider);
  const initialRuntimeRef = useRef(runtimeConfig);
  const stopsRef = useRef(stops);
  const activeStepRef = useRef(activeStep);
  const providerRef = useRef(provider);
  const runtimeConfigRef = useRef(runtimeConfig);
  const popup = useStopPopup({ activeStep, mapOnly, popupProps, stopGroups, stops });
  const callbacksRef = useRef({});
  const overlayDataRef = useRef({
    stopFeatures,
    routeCollections,
    annotationFeatures: mapLibreAnnotationFeatures,
    locationFeatures,
  });
  const previousActiveFeatureRef = useRef(null);
  const appliedProviderSignatureRef = useRef('');
  const annotationTextMarkersRef = useRef([]);
  const [mapInstance, setMapInstance] = useState(null);
  const [styleRevision, setStyleRevision] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [retryNonce, setRetryNonce] = useState(0);

  providerRef.current = provider;
  runtimeConfigRef.current = runtimeConfig;
  stopsRef.current = stops;
  activeStepRef.current = activeStep;
  callbacksRef.current = {
    onFatalError,
    onMapClick,
    onStopSelected,
    onLocationSelected,
    openPopup: popup.open,
  };
  overlayDataRef.current = {
    stopFeatures,
    routeCollections,
    annotationFeatures: mapLibreAnnotationFeatures,
    locationFeatures,
  };

  useEffect(() => {
    let cancelled = false;
    let map = null;
    let stopReadyTimeout = () => {};
    let stopRestoreTimeout = () => {};
    let markedReady = false;

    const failInitialization = (caught) => {
      if (cancelled) return;
      const nextError = caught instanceof Error ? caught : new Error(String(caught));
      setLoading(false);
      setError(nextError);
      callbacksRef.current.onFatalError?.(nextError);
    };

    const start = async () => {
      try {
        if (!hasWebGl2()) {
          throw new Error(__('This device does not provide a usable WebGL2 context.'));
        }
        const maplibregl = await loadMapLibre();
        if (cancelled || !containerRef.current) return;
        maplibreRef.current = maplibregl;
        await prewarmMapLibre();
        const initialProvider = initialProviderRef.current;
        const initialRuntime = initialRuntimeRef.current;
        const style = await buildMapStyle(
          maplibregl,
          initialProvider,
          initialRuntime,
          overlayDataRef.current,
        );
        if (cancelled || !containerRef.current) return;

        stopReadyTimeout = startVisibleTimeout(() => {
          failInitialization(new Error(__('The map did not become ready within 20 seconds.')));
        }, 20_000);
        appliedProviderSignatureRef.current = JSON.stringify(initialProvider);
        const initialStops = stopsRef.current;
        const firstStop = initialStops.find((stop) => hasValidCoordinates(stop.coords));
        map = new maplibregl.Map({
          container: containerRef.current,
          style,
          center: firstStop
            ? [Number(firstStop.coords[1]), Number(firstStop.coords[0])]
            : [0, 0],
          zoom: firstStop ? 6 : 2,
          minZoom: initialProvider.minZoom,
          maxZoom: initialProvider.maxZoom,
          maxBounds: initialProvider.bounds,
          attributionControl: false,
          renderWorldCopies: false,
          fadeDuration: 120,
          cancelPendingTileRequestsWhileZooming: true,
          maxTileCacheZoomLevels: 5,
          localIdeographFontFamily: 'system-ui, sans-serif',
          locale: MAP_TEXTS,
          transformRequest: (url) => toMapRequest(getProviderRequestUrl(
            providerRef.current,
            url,
            runtimeConfigRef.current,
          )),
        });
        map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-right');

        const handleStyleLoad = () => {
          if (cancelled) return;
          try {
            if (installOverlayLayers({ map, ...overlayDataRef.current })) {
              setStyleRevision((revision) => revision + 1);
              finishInitialLoad();
            }
          } catch (caught) {
            failInitialization(caught);
          }
        };
        const finishInitialLoad = () => {
          if (cancelled || markedReady) return;
          markedReady = true;
          stopReadyTimeout();
          setLoading(false);
          setError(null);
          setMapInstance(map);
          map.setPadding(cameraPaddingRef.current);
          if (!activeStepRef.current) fitStops(map, maplibregl, initialStops, 0);
        };
        // MapLibre rebuilds the map by itself when the browser gives the graphics back.
        const handleContextLost = () => {
          stopRestoreTimeout = startVisibleTimeout(() => {
            failInitialization(new Error(__('The map graphics context was lost.')));
          }, 10_000);
        };
        const handleContextRestored = () => stopRestoreTimeout();
        const handleMapClick = (event) => {
          if (event.defaultPrevented) return;
          callbacksRef.current.onMapClick?.({
            latlng: { lat: event.lngLat.lat, lng: event.lngLat.lng },
            pixel: {
              x: event.originalEvent?.clientX || 0,
              y: event.originalEvent?.clientY || 0,
            },
          });
        };
        const handleClusterClick = async (event) => {
          event.preventDefault();
          const feature = event.features?.[0];
          const clusterId = Number(feature?.properties?.cluster_id);
          const source = map.getSource(SOURCE_IDS.stops);
          if (!source?.getClusterExpansionZoom || !Number.isFinite(clusterId)) return;
          const zoom = Math.min(await source.getClusterExpansionZoom(clusterId), 18);
          map.stop();
          map.easeTo({
            center: feature.geometry.coordinates,
            zoom,
            duration: prefersReducedMapMotion() ? 0 : 350,
          });
        };
        const handleStopClick = (event) => {
          event.preventDefault();
          const feature = event.features?.[0];
          if (!feature) return;
          let stopIds = [];
          try {
            stopIds = JSON.parse(feature.properties?.stopIds || '[]');
          } catch {
            stopIds = [];
          }
          callbacksRef.current.onStopSelected?.(stopIds);
          callbacksRef.current.openPopup();
        };
        const handleLocationClick = (event) => {
          event.preventDefault();
          const feature = event.features?.[0];
          if (feature?.properties) {
            callbacksRef.current.onLocationSelected?.(feature.properties);
          }
        };
        const setPointer = () => { map.getCanvas().style.cursor = 'pointer'; };
        const clearPointer = () => { map.getCanvas().style.cursor = ''; };

        map.on('style.load', handleStyleLoad);
        map.on('webglcontextlost', handleContextLost);
        map.on('webglcontextrestored', handleContextRestored);
        map.on('click', LAYER_IDS.clusterCircle, handleClusterClick);
        map.on('click', LAYER_IDS.clusterIcon, handleClusterClick);
        map.on('click', LAYER_IDS.stopSymbol, handleStopClick);
        map.on('click', LAYER_IDS.locationCircle, handleLocationClick);
        // Last, so that it can see whether a marker already used the click.
        map.on('click', handleMapClick);
        [
          LAYER_IDS.clusterCircle,
          LAYER_IDS.clusterIcon,
          LAYER_IDS.stopSymbol,
          LAYER_IDS.locationCircle,
        ].forEach((layerId) => {
          map.on('mouseenter', layerId, setPointer);
          map.on('mouseleave', layerId, clearPointer);
        });
      } catch (caught) {
        failInitialization(caught);
      }
    };

    start();
    return () => {
      cancelled = true;
      stopReadyTimeout();
      stopRestoreTimeout();
      if (map) {
        map.remove();
        map = null;
      }
      annotationTextMarkersRef.current = [];
    };
  }, [retryNonce]);

  const providerSignature = useMemo(() => JSON.stringify(provider), [provider]);
  useEffect(() => {
    if (!mapInstance || !maplibreRef.current) return;
    if (providerSignature === appliedProviderSignatureRef.current) return;
    let cancelled = false;
    let stopStyleTimeout = () => {};
    const handleStyleReady = () => {
      stopStyleTimeout();
      setLoading(false);
      setError(null);
    };
    setLoading(true);
    buildMapStyle(
      maplibreRef.current,
      provider,
      runtimeConfig,
      overlayDataRef.current,
    )
      .then((style) => {
        if (cancelled) return;
        mapInstance.stop();
        appliedProviderSignatureRef.current = providerSignature;
        mapInstance.setMinZoom(provider.minZoom ?? 0);
        mapInstance.setMaxZoom(provider.maxZoom ?? 22);
        mapInstance.setMaxBounds(provider.bounds || null);
        mapInstance.once('style.load', handleStyleReady);
        // A full load fires style.load, which puts the tour's own layers back.
        mapInstance.setStyle(style, { diff: false });
        stopStyleTimeout = startVisibleTimeout(() => {
          mapInstance.off('style.load', handleStyleReady);
          const timeoutError = new Error(sprintf(__('%s did not become ready within 15 seconds.'), provider.label));
          setLoading(false);
          setError(timeoutError);
          onFatalError?.(timeoutError);
        }, 15_000);
      })
      .catch((caught) => {
        if (cancelled) return;
        const nextError = caught instanceof Error ? caught : new Error(String(caught));
        setLoading(false);
        setError(nextError);
        onFatalError?.(nextError);
      });
    return () => {
      cancelled = true;
      stopStyleTimeout();
      mapInstance.off('style.load', handleStyleReady);
    };
  }, [
    mapInstance,
    onFatalError,
    provider,
    providerSignature,
    runtimeConfig,
  ]);

  useEffect(() => {
    if (!mapInstance || !mapInstance.getStyle()) return;
    try {
      const installed = installOverlayLayers({
        map: mapInstance,
        stopFeatures,
        routeCollections,
        annotationFeatures: mapLibreAnnotationFeatures,
        locationFeatures,
      });
      if (!installed) return;
    } catch (caught) {
      const nextError = caught instanceof Error ? caught : new Error(String(caught));
      setError(nextError);
      onFatalError?.(nextError);
      return;
    }
    setActiveFeatureState(
      mapInstance,
      stopFeatures,
      activeStep,
      previousActiveFeatureRef,
    );
  }, [
    activeStep,
    mapLibreAnnotationFeatures,
    locationFeatures,
    mapInstance,
    routeCollections,
    stopFeatures,
    styleRevision,
    onFatalError,
    provider,
  ]);

  useEffect(() => {
    if (!mapInstance || !maplibreRef.current) return;
    annotationTextMarkersRef.current.forEach((marker) => marker.remove());
    annotationTextMarkersRef.current = mapLibreAnnotationFeatures.features.flatMap((feature) => {
      if (
        feature.geometry?.type !== 'Point'
        || !feature.properties?.isText
        || !Array.isArray(feature.geometry.coordinates)
      ) return [];
      const element = document.createElement('div');
      element.className = 'ct-map-annotation-text';
      element.textContent = String(feature.properties.text || '').slice(0, 500);
      const marker = new maplibreRef.current.Marker({
        element,
        anchor: 'center',
      })
        .setLngLat(feature.geometry.coordinates)
        .addTo(mapInstance);
      return [marker];
    });
    return () => {
      annotationTextMarkersRef.current.forEach((marker) => marker.remove());
      annotationTextMarkersRef.current = [];
    };
  }, [mapInstance, mapLibreAnnotationFeatures]);

  useEffect(() => {
    mapInstance?.setPadding(cameraPadding);
  }, [cameraPadding, mapInstance]);

  useEffect(() => {
    if (!mapInstance || !cameraIntent) return;
    const currentCenter = mapInstance.getCenter();
    const transition = getCameraTransition({
      current: {
        lat: currentCenter.lat,
        lng: currentCenter.lng,
        zoom: mapInstance.getZoom(),
      },
      target: cameraIntent,
      reducedMotion: prefersReducedMapMotion(),
    });
    const camera = {
      center: [cameraIntent.lng, cameraIntent.lat],
      zoom: transition.targetZoom,
    };
    const { clientHeight } = mapInstance.getContainer();
    mapInstance.stop();
    mapInstance.easeTo({
      ...camera,
      offset: [0, mapOnly ? getCardOffset(cameraPaddingRef.current, clientHeight) : 0],
      duration: transition.duration,
      easing: (value) => 1 - ((1 - value) ** 3),
    });
  }, [cameraIntent, mapInstance, mapOnly]);

  useEffect(() => {
    if (
      !mapInstance
      || !maplibreRef.current
      || (activeStep !== null && activeStep !== undefined)
    ) return;
    mapInstance.stop();
    fitStops(mapInstance, maplibreRef.current, stops, prefersReducedMapMotion() ? 0 : 420);
  }, [activeStep, cameraPadding, mapInstance, stops]);

  useEffect(() => {
    if (
      !mapInstance
      || provider.renderer !== 'maplibre'
      || provider.cachePolicy !== 'self-hosted-warmable'
    ) return undefined;
    const nextStop = findNextWarmupStop(stops, activeStep);
    let cancelWarmup = () => {};
    const beginWarmup = () => {
      cancelWarmup = scheduleRasterTileWarmup({ provider, stop: nextStop });
    };
    mapInstance.once('idle', beginWarmup);
    return () => {
      mapInstance.off('idle', beginWarmup);
      cancelWarmup();
    };
  }, [activeStep, mapInstance, provider, stops]);

  useEffect(() => {
    if (!mapInstance || !popup.content) return undefined;
    const nativePopup = new maplibreRef.current.Popup({
      closeButton: true,
      closeOnClick: false,
      focusAfterOpen: false,
      maxWidth: 'none',
      offset: 50,
      className: 'ct-native-map-popup',
    })
      .setLngLat([popup.lng, popup.lat])
      .setDOMContent(popup.content)
      .addTo(mapInstance);
    nativePopup.on('close', popup.close);

    return () => {
      nativePopup.off('close', popup.close);
      nativePopup.remove();
    };
  }, [mapInstance, popup.close, popup.content, popup.lat, popup.lng]);

  return (
    <div
      className="absolute inset-0"
      data-map-engine="maplibre"
      data-map-provider={provider.id}
    >
      <link rel="stylesheet" href={maplibreCssUrl} />
      <div ref={containerRef} className="absolute inset-0" />
      <MapEngineStatus
        loading={loading}
        error={error}
        onRetry={() => {
          setError(null);
          setLoading(true);
          initialProviderRef.current = provider;
          initialRuntimeRef.current = runtimeConfig;
          setMapInstance(null);
          setRetryNonce((nonce) => nonce + 1);
        }}
      />
      {popup.card}
    </div>
  );
}
