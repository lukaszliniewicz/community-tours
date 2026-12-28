import React, {
  useEffect,
  useMemo,
  useRef,
  useState,
} from 'react';
import Supercluster from 'supercluster';

import { hasValidCoordinates } from '../../components/map/mapModel';
import { loadGoogleMapsLibrary } from '../../hooks/useGoogleMapsScript';
import { idsMatch } from '../../utils/idUtils';
import {
  getCameraPadding,
  getCardOffset,
  getCameraTransition,
  prefersReducedMapMotion,
} from './cameraPolicy';
import MapEngineStatus from './MapEngineStatus';
import { useStopPopup } from './useStopPopup';
import { startVisibleTimeout } from './visibleTimeout';
import { __, _n, sprintf } from '../../i18n';

const createHtmlOverlayClass = (googleMaps) => class HtmlOverlay extends googleMaps.OverlayView {
  constructor({ position, element, zIndex = 1, anchor = 'bottom' }) {
    super();
    this.position = new googleMaps.LatLng(position.lat, position.lng);
    this.element = element;
    this.zIndex = zIndex;
    this.anchor = anchor;
  }

  onAdd() {
    const panes = this.getPanes();
    this.element.style.position = 'absolute';
    this.element.style.zIndex = String(this.zIndex);
    // Google installs gesture handlers on the map panes. Explicitly isolate
    // interactive custom overlays so their click/touch events reach the
    // marker control instead of being consumed as a map gesture.
    googleMaps.OverlayView.preventMapHitsAndGesturesFrom(this.element);
    panes?.overlayMouseTarget?.appendChild(this.element);
  }

  draw() {
    const projection = this.getProjection();
    const point = projection?.fromLatLngToDivPixel(this.position);
    if (!point) return;
    this.element.style.left = `${point.x}px`;
    this.element.style.top = `${point.y}px`;
    this.element.style.transform = this.anchor === 'center'
      ? 'translate(-50%, -50%)'
      : 'translate(-50%, -100%)';
  }

  onRemove() {
    this.element.remove();
  }
};

const clearMapObjects = (items) => {
  items.forEach((item) => {
    if (typeof item.setMap === 'function') item.setMap(null);
  });
  items.length = 0;
};

const parseStopIds = (value) => {
  try {
    const parsed = JSON.parse(value || '[]');
    return Array.isArray(parsed) ? parsed.map(String) : [];
  } catch {
    return [];
  }
};

const bindOverlayActivation = (element, action, onActivate) => {
  element.dataset.ctMapAction = action;
  element.__communityTourActivate = onActivate;
};

const createStopElement = (properties, activeStep, onSelect) => {
  const stopIds = parseStopIds(properties.stopIds);
  const active = stopIds.some((id) => idsMatch(id, activeStep));
  const element = document.createElement('button');
  element.type = 'button';
  element.className = [
    'ct-google-stop-marker',
    `ct-google-stop-marker--${properties.shape || 'circle'}`,
    active ? 'is-active' : '',
    activeStep !== null && activeStep !== undefined && !active ? 'is-dimmed' : '',
  ].filter(Boolean).join(' ');
  element.style.setProperty('--ct-marker-color', properties.color || '#4f46e5');
  element.style.setProperty('--ct-marker-text', properties.textColor || '#fff');
  element.textContent = String(properties.label || '').slice(0, 5);
  element.title = properties.title || __('Tour stop');
  element.setAttribute('aria-label', properties.title ? sprintf(__('Open %s'), properties.title) : __('Open tour stop'));
  element.dataset.ctStopIds = stopIds.join(',');
  bindOverlayActivation(element, 'stop', () => onSelect(stopIds));
  return element;
};

const createClusterElement = (count, active, onExpand) => {
  const element = document.createElement('button');
  element.type = 'button';
  element.className = `ct-google-cluster-marker${active ? ' is-active' : ''}`;
  element.textContent = String(count);
  element.title = sprintf(_n('Zoom to %d tour stop', 'Zoom to %d tour stops', count), count);
  element.setAttribute('aria-label', sprintf(_n('Zoom to cluster containing %d tour stop', 'Zoom to cluster containing %d tour stops', count), count));
  bindOverlayActivation(element, 'cluster', onExpand);
  return element;
};

const createLocationElement = (properties, onSelect) => {
  const element = document.createElement('button');
  element.type = 'button';
  element.className = `ct-google-location-marker ct-google-location-marker--${properties.kind}`;
  element.style.setProperty('--ct-location-color', properties.color || '#4f46e5');
  element.textContent = properties.kind === 'bookmark'
    ? '★'
    : (properties.kind === 'story' ? 'S' : (properties.kind === 'photo' ? '●' : '•'));
  element.title = properties.title || __('Map location');
  element.setAttribute('aria-label', properties.title || __('Map location'));
  bindOverlayActivation(element, 'location', () => onSelect(properties));
  return element;
};

const getLinePaths = (geometry) => {
  if (geometry?.type === 'LineString') {
    return [geometry.coordinates.map(([lng, lat]) => ({ lat, lng }))];
  }
  if (geometry?.type === 'MultiLineString') {
    return geometry.coordinates.map((line) => (
      line.map(([lng, lat]) => ({ lat, lng }))
    ));
  }
  return [];
};

const getGoogleStyles = (hideLabels) => (
  hideLabels
    ? [
      { featureType: 'all', elementType: 'labels', stylers: [{ visibility: 'off' }] },
      { featureType: 'poi', elementType: 'all', stylers: [{ visibility: 'off' }] },
      { featureType: 'transit', elementType: 'all', stylers: [{ visibility: 'off' }] },
    ]
    : null
);

const getStopBounds = (googleMaps, stops) => {
  const located = stops.filter((stop) => hasValidCoordinates(stop.coords));
  if (!located.length) return null;
  return located.reduce(
    (bounds, stop) => bounds.extend({ lat: Number(stop.coords[0]), lng: Number(stop.coords[1]) }),
    new googleMaps.LatLngBounds(),
  );
};

export default function GoogleTourMap({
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
  hideLabels,
  onMapClick,
  onStopSelected,
  onLocationSelected,
  popupProps,
  onFatalError,
}) {
  const containerRef = useRef(null);
  const mapRef = useRef(null);
  const googleMapsRef = useRef(null);
  const HtmlOverlayRef = useRef(null);
  const markerOverlaysRef = useRef([]);
  const routeObjectsRef = useRef([]);
  const annotationObjectsRef = useRef([]);
  const locationCirclesRef = useRef([]);
  const popup = useStopPopup({ activeStep, hasCloseButton: true, mapOnly, popupProps, stopGroups, stops });
  const callbacksRef = useRef({});
  const initialProviderRef = useRef(provider);
  const initialRuntimeRef = useRef(runtimeConfig);
  const initialHideLabelsRef = useRef(hideLabels);
  const stopsRef = useRef(stops);
  const activeStepRef = useRef(activeStep);
  const layoutRef = useRef(layout);
  const immutableSignatureRef = useRef('');
  const renderMarkersRef = useRef(() => {});
  const [mapInstance, setMapInstance] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [retryNonce, setRetryNonce] = useState(0);

  callbacksRef.current = {
    onFatalError,
    onMapClick,
    onStopSelected,
    onLocationSelected,
    openPopup: popup.open,
  };
  stopsRef.current = stops;
  activeStepRef.current = activeStep;
  layoutRef.current = layout;

  const clusterIndex = useMemo(() => {
    const index = new Supercluster({ radius: 60, maxZoom: 14 });
    index.load(stopFeatures.features);
    return index;
  }, [stopFeatures]);

  useEffect(() => {
    let cancelled = false;
    let map = null;
    let clickListener = null;
    let idleListener = null;
    let tilesListener = null;
    let resizeObserver = null;
    let stopReadyTimeout = () => {};
    let markedReady = false;
    let overlayClickContainer = null;
    let overlayClickHandler = null;
    const markerOverlays = markerOverlaysRef.current;
    const routeObjects = routeObjectsRef.current;
    const annotationObjects = annotationObjectsRef.current;
    const locationCircles = locationCirclesRef.current;

    const failInitialization = (caught) => {
      if (cancelled) return;
      const nextError = caught instanceof Error ? caught : new Error(String(caught));
      setLoading(false);
      setError(nextError);
      callbacksRef.current.onFatalError?.(nextError);
    };

    const start = async () => {
      try {
        const initialProvider = initialProviderRef.current;
        const initialRuntime = initialRuntimeRef.current;
        const library = await loadGoogleMapsLibrary(
          initialRuntime.googleMapsApiKey,
          'maps',
        );
        if (cancelled || !containerRef.current) return;
        const {
          Map,
          RenderingType,
        } = library;
        googleMapsRef.current = window.google.maps;
        HtmlOverlayRef.current = createHtmlOverlayClass(window.google.maps);
        const initialStops = stopsRef.current;
        const firstStop = initialStops.find((stop) => hasValidCoordinates(stop.coords));
        const center = firstStop
          ? { lat: Number(firstStop.coords[0]), lng: Number(firstStop.coords[1]) }
          : { lat: 0, lng: 0 };
        const renderingType = initialProvider.renderingType === 'raster'
          ? RenderingType.RASTER
          : RenderingType.VECTOR;
        const mapId = initialProvider.mapId || initialRuntime.googleMapId || undefined;
        immutableSignatureRef.current = JSON.stringify({
          mapId: mapId || '',
          renderingType: initialProvider.renderingType || 'vector',
        });

        stopReadyTimeout = startVisibleTimeout(() => {
          failInitialization(new Error(__('The map did not become ready within 20 seconds.')));
        }, 20_000);
        overlayClickContainer = containerRef.current;
        overlayClickHandler = (event) => {
          const actionTarget = event.composedPath().find(
            (node) => node?.dataset?.ctMapAction,
          );
          if (
            !actionTarget
            || !overlayClickContainer?.contains(actionTarget)
            || typeof actionTarget.__communityTourActivate !== 'function'
          ) return;
          event.preventDefault();
          event.stopImmediatePropagation();
          actionTarget.__communityTourActivate();
        };
        // Install before Google initializes its gesture listeners. Custom
        // overlay controls then win the capture phase deterministically,
        // including when Google retargets an event through an internal pane.
        overlayClickContainer.addEventListener('click', overlayClickHandler, true);

        map = new Map(overlayClickContainer, {
          center,
          zoom: firstStop ? 6 : 2,
          mapId,
          renderingType,
          mapTypeId: initialProvider.mapType,
          minZoom: initialProvider.minZoom,
          maxZoom: initialProvider.maxZoom,
          disableDefaultUI: true,
          clickableIcons: false,
          keyboardShortcuts: true,
          gestureHandling: 'greedy',
          backgroundColor: '#e2e8f0',
          headingInteractionEnabled: false,
          tiltInteractionEnabled: false,
          ...(mapId ? {} : { styles: getGoogleStyles(initialHideLabelsRef.current) }),
        });
        mapRef.current = map;
        setMapInstance(map);

        const markReady = () => {
          if (cancelled || markedReady) return;
          markedReady = true;
          stopReadyTimeout();
          setLoading(false);
          setError(null);
        };

        clickListener = map.addListener('click', (event) => {
          if (!event.latLng) return;
          callbacksRef.current.onMapClick?.({
            latlng: {
              lat: event.latLng.lat(),
              lng: event.latLng.lng(),
            },
            pixel: {
              x: event.domEvent?.clientX || 0,
              y: event.domEvent?.clientY || 0,
            },
          });
        });
        idleListener = map.addListener('idle', () => {
          renderMarkersRef.current();
          markReady();
        });
        tilesListener = window.google.maps.event.addListenerOnce(map, 'tilesloaded', markReady);
        if ('ResizeObserver' in window) {
          resizeObserver = new ResizeObserver(() => {
            window.requestAnimationFrame(() => {
              if (!cancelled && map) window.google.maps.event.trigger(map, 'resize');
            });
          });
          resizeObserver.observe(containerRef.current);
        }

        if (!activeStepRef.current) {
          const bounds = getStopBounds(window.google.maps, initialStops);
          if (bounds) map.fitBounds(bounds, getCameraPadding(layoutRef.current, window.innerWidth));
        }
      } catch (caught) {
        failInitialization(caught);
      }
    };

    start();
    return () => {
      cancelled = true;
      stopReadyTimeout();
      resizeObserver?.disconnect();
      if (overlayClickContainer && overlayClickHandler) {
        overlayClickContainer.removeEventListener('click', overlayClickHandler, true);
      }
      clearMapObjects(markerOverlays);
      clearMapObjects(routeObjects);
      clearMapObjects(annotationObjects);
      clearMapObjects(locationCircles);
      clickListener?.remove();
      idleListener?.remove();
      tilesListener?.remove();
      if (map && window.google?.maps?.event) {
        window.google.maps.event.clearInstanceListeners(map);
      }
      mapRef.current = null;
    };
  }, [retryNonce]);

  useEffect(() => {
    if (!mapInstance || !googleMapsRef.current || !HtmlOverlayRef.current) return;
    let disposed = false;

    const renderMarkers = () => {
      if (disposed || !mapInstance.getBounds()) return;
      clearMapObjects(markerOverlaysRef.current);
      const bounds = mapInstance.getBounds();
      const northEast = bounds.getNorthEast();
      const southWest = bounds.getSouthWest();
      const zoom = Math.max(0, Math.min(20, Math.round(mapInstance.getZoom() || 0)));
      const clusters = clusterIndex.getClusters([
        southWest.lng(),
        southWest.lat(),
        northEast.lng(),
        northEast.lat(),
      ], zoom);

      for (const feature of clusters) {
        const [lng, lat] = feature.geometry.coordinates;
        if (feature.properties.cluster) {
          const leaves = activeStep === null || activeStep === undefined
            ? []
            : clusterIndex.getLeaves(feature.properties.cluster_id, 1000);
          const clusterIsActive = leaves.some((leaf) => (
            parseStopIds(leaf.properties.stopIds)
              .some((id) => idsMatch(id, activeStep))
          ));
          const element = createClusterElement(
            feature.properties.point_count,
            clusterIsActive,
            () => {
              const expansionZoom = Math.min(
                clusterIndex.getClusterExpansionZoom(feature.properties.cluster_id),
                18,
              );
              mapInstance.moveCamera({ center: { lat, lng }, zoom: expansionZoom });
            },
          );
          const overlay = new HtmlOverlayRef.current({
            position: { lat, lng },
            element,
            zIndex: clusterIsActive ? 1600 : 1000,
            anchor: 'center',
          });
          overlay.setMap(mapInstance);
          markerOverlaysRef.current.push(overlay);
          continue;
        }

        const element = createStopElement(
          feature.properties,
          activeStep,
          (stopIds) => {
            callbacksRef.current.onStopSelected?.(stopIds);
            callbacksRef.current.openPopup();
          },
        );
        const active = parseStopIds(feature.properties.stopIds)
          .some((id) => idsMatch(id, activeStep));
        const overlay = new HtmlOverlayRef.current({
          position: { lat, lng },
          element,
          zIndex: active ? 1800 : 1200,
          anchor: 'bottom',
        });
        overlay.setMap(mapInstance);
        markerOverlaysRef.current.push(overlay);
      }

      for (const feature of locationFeatures.features) {
        if (feature.geometry?.type !== 'Point') continue;
        const [lng, lat] = feature.geometry.coordinates;
        const element = createLocationElement(
          feature.properties,
          (properties) => callbacksRef.current.onLocationSelected?.(properties),
        );
        const overlay = new HtmlOverlayRef.current({
          position: { lat, lng },
          element,
          zIndex: feature.properties.kind === 'photo' ? 2100 : 1400,
          anchor: 'center',
        });
        overlay.setMap(mapInstance);
        markerOverlaysRef.current.push(overlay);
      }

      for (const feature of annotationFeatures.features) {
        if (
          feature.geometry?.type !== 'Point'
          || !feature.properties?.isText
          || !Array.isArray(feature.geometry.coordinates)
        ) continue;
        const [lng, lat] = feature.geometry.coordinates;
        const element = document.createElement('div');
        element.className = 'ct-map-annotation-text';
        element.textContent = String(feature.properties.text || '').slice(0, 500);
        const overlay = new HtmlOverlayRef.current({
          position: { lat, lng },
          element,
          zIndex: 900,
          anchor: 'center',
        });
        overlay.setMap(mapInstance);
        markerOverlaysRef.current.push(overlay);
      }
    };

    renderMarkersRef.current = renderMarkers;
    renderMarkers();
    const markerOverlays = markerOverlaysRef.current;
    return () => {
      disposed = true;
      renderMarkersRef.current = () => {};
      clearMapObjects(markerOverlays);
    };
  }, [
    activeStep,
    annotationFeatures,
    clusterIndex,
    locationFeatures,
    mapInstance,
  ]);

  useEffect(() => {
    if (!mapInstance || !googleMapsRef.current) return;
    const routeObjects = routeObjectsRef.current;
    clearMapObjects(routeObjects);
    for (const collection of Object.values(routeCollections)) {
      for (const feature of collection.features) {
        for (const path of getLinePaths(feature.geometry)) {
          const line = new googleMapsRef.current.Polyline({
            map: mapInstance,
            path,
            clickable: false,
            geodesic: false,
            strokeColor: feature.properties.color,
            strokeOpacity: feature.properties.opacity,
            strokeWeight: feature.properties.width,
            ...(feature.properties.pattern === 'walk'
              ? {
                strokeOpacity: 0,
                icons: [{
                  icon: {
                    path: googleMapsRef.current.SymbolPath.CIRCLE,
                    scale: 2,
                    fillColor: feature.properties.color,
                    fillOpacity: feature.properties.opacity,
                    strokeOpacity: 0,
                  },
                  offset: '0',
                  repeat: '12px',
                }],
              }
              : {}),
            ...(feature.properties.pattern === 'transit'
              ? {
                strokeOpacity: 0,
                icons: [{
                  icon: {
                    path: 'M 0,-1 0,1',
                    scale: 4,
                    strokeColor: feature.properties.color,
                    strokeOpacity: feature.properties.opacity,
                    strokeWeight: feature.properties.width,
                  },
                  offset: '0',
                  repeat: '18px',
                }],
              }
              : {}),
          });
          routeObjects.push(line);
        }
      }
    }
    return () => clearMapObjects(routeObjects);
  }, [mapInstance, routeCollections]);

  useEffect(() => {
    if (!mapInstance || !googleMapsRef.current) return;
    const annotationObjects = annotationObjectsRef.current;
    clearMapObjects(annotationObjects);
    const data = new googleMapsRef.current.Data({ map: mapInstance });
    data.addGeoJson(annotationFeatures);
    data.setStyle((feature) => {
      const isText = Boolean(feature.getProperty('isText'));
      const geometryType = feature.getGeometry()?.getType();
      if (isText) return { visible: false };
      if (geometryType === 'Point') {
        return {
          icon: {
            path: googleMapsRef.current.SymbolPath.CIRCLE,
            scale: 7,
            fillColor: '#ec4899',
            fillOpacity: 0.24,
            strokeColor: '#ec4899',
            strokeOpacity: 0.9,
            strokeWeight: 2,
          },
        };
      }
      return {
        clickable: false,
        fillColor: '#ec4899',
        fillOpacity: 0.2,
        strokeColor: '#ec4899',
        strokeOpacity: 0.9,
        strokeWeight: 3,
      };
    });
    annotationObjects.push(data);

    for (const feature of annotationFeatures.features) {
      if (
        feature.geometry?.type !== 'Point'
        || !Number.isFinite(Number(feature.properties?.radius))
      ) continue;
      const [lng, lat] = feature.geometry.coordinates;
      const circle = new googleMapsRef.current.Circle({
        map: mapInstance,
        center: { lat, lng },
        radius: Number(feature.properties.radius),
        clickable: false,
        fillColor: '#ec4899',
        fillOpacity: 0.12,
        strokeColor: '#ec4899',
        strokeOpacity: 0.9,
        strokeWeight: 2,
      });
      annotationObjects.push(circle);
    }
    return () => clearMapObjects(annotationObjects);
  }, [annotationFeatures, mapInstance]);

  useEffect(() => {
    if (!mapInstance || !googleMapsRef.current) return;
    const locationCircles = locationCirclesRef.current;
    clearMapObjects(locationCircles);
    for (const feature of locationFeatures.features) {
      if (feature.properties.kind !== 'gps' && feature.properties.kind !== 'photo') continue;
      const [lng, lat] = feature.geometry.coordinates;
      const circle = new googleMapsRef.current.Circle({
        map: mapInstance,
        center: { lat, lng },
        radius: feature.properties.kind === 'gps'
          ? Math.max(12, Number(feature.properties.accuracy) || 20)
          : 24,
        clickable: false,
        fillColor: feature.properties.color,
        fillOpacity: 0.14,
        strokeColor: feature.properties.color,
        strokeOpacity: 0.75,
        strokeWeight: 2,
      });
      locationCircles.push(circle);
    }
    return () => clearMapObjects(locationCircles);
  }, [locationFeatures, mapInstance]);

  useEffect(() => {
    if (!mapInstance || !googleMapsRef.current) return;
    const desiredImmutableSignature = JSON.stringify({
      mapId: provider.mapId || runtimeConfig.googleMapId || '',
      renderingType: provider.renderingType || 'vector',
    });
    if (desiredImmutableSignature !== immutableSignatureRef.current) {
      initialProviderRef.current = provider;
      initialRuntimeRef.current = runtimeConfig;
      initialHideLabelsRef.current = hideLabels;
      setLoading(true);
      setMapInstance(null);
      setRetryNonce((nonce) => nonce + 1);
      return;
    }
    mapInstance.setMapTypeId(provider.mapType);
    mapInstance.setOptions({
      minZoom: provider.minZoom ?? null,
      maxZoom: provider.maxZoom ?? null,
    });
    if (!provider.mapId && !runtimeConfig.googleMapId) {
      mapInstance.setOptions({ styles: getGoogleStyles(hideLabels) });
    }
  }, [hideLabels, mapInstance, provider, runtimeConfig]);

  useEffect(() => {
    if (!mapInstance || !cameraIntent) return;
    const center = mapInstance.getCenter();
    const transition = getCameraTransition({
      current: {
        lat: center?.lat() || 0,
        lng: center?.lng() || 0,
        zoom: mapInstance.getZoom() || 2,
      },
      target: cameraIntent,
      reducedMotion: prefersReducedMapMotion(),
    });
    const target = { lat: cameraIntent.lat, lng: cameraIntent.lng };
    if (transition.mode === 'jump') {
      mapInstance.moveCamera({ center: target, zoom: transition.targetZoom });
    } else {
      if (Math.abs((mapInstance.getZoom() || 0) - transition.targetZoom) > 0.1) {
        mapInstance.setZoom(transition.targetZoom);
      }
      mapInstance.panTo(target);
    }
    // Google has no camera padding. Moving the camera one way moves the stop the other way.
    const padding = getCameraPadding(layoutRef.current, window.innerWidth);
    window.setTimeout(() => {
      if (mapRef.current !== mapInstance) return;
      const horizontal = Math.round((padding.right - padding.left) / 2);
      const cardOffset = mapOnly ? getCardOffset(padding, window.innerHeight) : 0;
      const vertical = Math.round((padding.bottom - padding.top) / 2 - cardOffset);
      if (horizontal || vertical) mapInstance.panBy(horizontal, vertical);
    }, 0);
  }, [cameraIntent, mapInstance, mapOnly]);

  useEffect(() => {
    if (
      !mapInstance
      || !googleMapsRef.current
      || (activeStep !== null && activeStep !== undefined)
    ) return undefined;
    const bounds = getStopBounds(googleMapsRef.current, stops);
    if (!bounds) return undefined;
    const idleListener = googleMapsRef.current.event.addListenerOnce(
      mapInstance,
      'idle',
      () => {
        if ((mapInstance.getZoom() || 0) > 15) mapInstance.setZoom(15);
      },
    );
    mapInstance.fitBounds(bounds, getCameraPadding(layout, window.innerWidth));
    return () => idleListener.remove();
  }, [activeStep, layout, mapInstance, stops]);

  useEffect(() => {
    if (!mapInstance || !popup.content) return undefined;
    const infoWindow = new googleMapsRef.current.InfoWindow({
      content: popup.content,
      position: { lat: popup.lat, lng: popup.lng },
      disableAutoPan: false,
      ariaLabel: popup.title,
      // Google makes the window much narrower than a phone, which cut the card off, unless
      // it is told how much the card needs. Its header row would only hold a close button.
      headerDisabled: true,
      minWidth: Math.min(window.innerWidth < 640 ? 300 : 450, window.innerWidth - 48),
      maxWidth: 480,
    });
    infoWindow.addListener('closeclick', popup.close);
    infoWindow.open({ map: mapInstance, shouldFocus: false });
    return () => infoWindow.close();
  }, [mapInstance, popup.close, popup.content, popup.lat, popup.lng, popup.title]);

  return (
    <div className="absolute inset-0" data-map-engine="google" data-map-provider={provider.id}>
      <div ref={containerRef} className="absolute inset-0" />
      <MapEngineStatus
        loading={loading}
        error={error}
        onRetry={() => {
          setError(null);
          setLoading(true);
          initialProviderRef.current = provider;
          initialRuntimeRef.current = runtimeConfig;
          initialHideLabelsRef.current = hideLabels;
          setMapInstance(null);
          setRetryNonce((nonce) => nonce + 1);
        }}
      />
      {popup.card}
    </div>
  );
}
