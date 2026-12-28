import React, {
  useCallback,
  useEffect,
  useMemo,
  useRef,
  useState,
} from 'react';

import {
  buildLocationFeatureCollection,
  buildRouteFeatureCollections,
  buildStopFeatureCollection,
  parseAnnotationFeatureCollection,
} from '../features/map/overlayModel';
import {
  resolveMapProviderCatalog,
} from '../features/map/providerRegistry';
import NativeGpsPositionControl from '../features/map/NativeGpsPositionControl';
import MapUnavailableFallback from '../features/map/MapUnavailableFallback';
import { useTimelineHeight } from '../features/map/useTimelineHeight';
import { useTourStore } from '../store/tourStore';
import { idsMatch } from '../utils/idUtils';
import { groupProximateStops, hasValidCoordinates } from './map/mapModel';
import { __ } from '../i18n';

const MapLibreTourMap = React.lazy(
  () => import('../features/map/MapLibreTourMap'),
);
const GoogleTourMap = React.lazy(
  () => import('../features/map/GoogleTourMap'),
);

const isEnabled = (value, defaultValue = true) => (
  value === undefined
    ? defaultValue
    : value === true || value === 1 || value === '1'
);

const getRuntimeConfig = () => ({
  googleMapsApiKey: window.communityTourData?.googleMapsApiKey || '',
  googleMapId: window.communityTourData?.googleMapId || '',
  stadiaApiKey: window.communityTourData?.stadiaApiKey || '',
});

export default function TourMap({ layout }) {
  const tourDetails = useTourStore((state) => state.tourDetails);
  const itinerary = useTourStore((state) => state.itinerary);
  const filteredStops = useTourStore((state) => state.filteredStops);
  const activeStep = useTourStore((state) => state.activeStep);
  const setActiveStep = useTourStore((state) => state.setActiveStep);
  const canInteract = useTourStore((state) => state.canInteract);
  const canPostStory = useTourStore((state) => state.canPostStory);
  const canComment = useTourStore((state) => state.canComment);
  const stories = useTourStore((state) => state.stories);
  const loadingStories = useTourStore((state) => state.loadingStories);
  const setStoryModalItem = useTourStore((state) => state.setStoryModalItem);
  const allTourStories = useTourStore((state) => state.allTourStories);
  const activeMapLayer = useTourStore((state) => state.activeMapLayer);
  const setFullscreenStop = useTourStore((state) => state.setFullscreenStop);
  const mapClickLocation = useTourStore((state) => state.mapClickLocation);
  const setMapClickLocation = useTourStore((state) => state.setMapClickLocation);
  const mapPanTarget = useTourStore((state) => state.mapPanTarget);
  const setMapPanTarget = useTourStore((state) => state.setMapPanTarget);
  const photoLocationTarget = useTourStore((state) => state.photoLocationTarget);
  const setPhotoLocationTarget = useTourStore((state) => state.setPhotoLocationTarget);
  const bookmarks = useTourStore((state) => state.bookmarks);
  const formatTextWithMentions = useTourStore((state) => state.formatTextWithMentions);
  const [gpsPosition, setGpsPosition] = useState(null);
  const [cameraIntent, setCameraIntent] = useState(null);
  const [engineFailure, setEngineFailure] = useState(null);
  const cameraSequenceRef = useRef(0);
  const containerRef = useRef(null);
  const timelineHeight = useTimelineHeight(containerRef, layout);
  const lastActiveStepRef = useRef(Symbol('uninitialized'));

  const runtimeConfig = useMemo(getRuntimeConfig, []);
  const catalog = useMemo(
    () => resolveMapProviderCatalog(tourDetails, activeMapLayer, runtimeConfig),
    [activeMapLayer, runtimeConfig, tourDetails],
  );
  const provider = catalog.activeProvider;
  const providerSignature = useMemo(() => JSON.stringify(provider), [provider]);
  const dayById = useMemo(
    () => new Map(
      (itinerary || []).map((day) => [parseInt(day.id, 10), day]),
    ),
    [itinerary],
  );
  const groupNearbyStops = isEnabled(tourDetails?.group_proximate_stops, true);
  const stopGroups = useMemo(
    () => groupProximateStops(filteredStops, { enabled: groupNearbyStops }),
    [filteredStops, groupNearbyStops],
  );
  const stopFeatures = useMemo(
    () => buildStopFeatureCollection(
      stopGroups,
      null,
      tourDetails?.pin_style || 'circle',
    ),
    [stopGroups, tourDetails?.pin_style],
  );
  const routeCollections = useMemo(
    () => buildRouteFeatureCollections(
      filteredStops,
      tourDetails?.parsed_route_legs || {},
      activeStep,
      isEnabled(tourDetails?.show_connecting_lines, true),
    ),
    [
      activeStep,
      filteredStops,
      tourDetails?.parsed_route_legs,
      tourDetails?.show_connecting_lines,
    ],
  );
  const annotationFeatures = useMemo(
    () => parseAnnotationFeatureCollection(tourDetails?.map_annotations),
    [tourDetails?.map_annotations],
  );
  const locationFeatures = useMemo(
    () => buildLocationFeatureCollection({
      bookmarks,
      stories: allTourStories,
      photoLocationTarget,
      gpsPosition,
    }),
    [allTourStories, bookmarks, gpsPosition, photoLocationTarget],
  );

  useEffect(() => {
    setEngineFailure(null);
  }, [providerSignature]);

  useEffect(() => {
    if (
      mapPanTarget
      && Number.isFinite(Number(mapPanTarget.lat))
      && Number.isFinite(Number(mapPanTarget.lng))
    ) {
      lastActiveStepRef.current = activeStep;
      cameraSequenceRef.current += 1;
      setCameraIntent({
        id: cameraSequenceRef.current,
        lat: Number(mapPanTarget.lat),
        lng: Number(mapPanTarget.lng),
        ...(Number.isFinite(Number(mapPanTarget.zoom))
          ? { zoom: Number(mapPanTarget.zoom) }
          : {}),
        reason: mapPanTarget.reason === 'gps' ? 'gps' : 'explicit-target',
      });
      setMapPanTarget(null);
      return;
    }

    if (String(lastActiveStepRef.current) === String(activeStep)) return;
    lastActiveStepRef.current = activeStep;
    if (activeStep === null || activeStep === undefined) return;
    const stop = filteredStops.find((item) => idsMatch(item.id, activeStep));
    if (!hasValidCoordinates(stop?.coords)) return;
    cameraSequenceRef.current += 1;
    setCameraIntent({
      id: cameraSequenceRef.current,
      lat: Number(stop.coords[0]),
      lng: Number(stop.coords[1]),
      reason: 'active-stop',
    });
  }, [
    activeStep,
    filteredStops,
    mapPanTarget,
    setMapPanTarget,
  ]);

  const handleMapClick = useCallback((payload) => {
    if (!canInteract) return;
    if (mapClickLocation) {
      setMapClickLocation(null);
      return;
    }
    setMapClickLocation(payload);
  }, [canInteract, mapClickLocation, setMapClickLocation]);

  const handleStopSelected = useCallback((stopIds) => {
    const nextId = (stopIds || []).find((id) => (
      filteredStops.some((stop) => idsMatch(stop.id, id))
    ));
    if (nextId === undefined) return;
    setMapClickLocation(null);
    setActiveStep(nextId);
  }, [filteredStops, setActiveStep, setMapClickLocation]);

  const handleLocationSelected = useCallback((properties) => {
    setMapClickLocation(null);
    if (properties.kind === 'story') {
      const story = allTourStories.find((item) => idsMatch(item.id, properties.id));
      if (!story) return;
      setStoryModalItem({
        isCustomLocation: true,
        latlng: { lat: Number(story.lat), lng: Number(story.lng) },
        title: __('A place on the map'),
      });
      return;
    }
    if (properties.kind === 'bookmark') {
      const bookmark = bookmarks.find((item) => idsMatch(item.id, properties.id));
      if (!bookmark) return;
      setStoryModalItem({
        isCustomLocation: true,
        latlng: { lat: Number(bookmark.lat), lng: Number(bookmark.lng) },
        title: bookmark.title || __('Bookmarked Location'),
        openAddStory: true,
      });
    }
  }, [
    allTourStories,
    bookmarks,
    setMapClickLocation,
    setStoryModalItem,
  ]);

  const activeItem = activeStep === null || activeStep === undefined
    ? null
    : filteredStops.find((item) => idsMatch(item.id, activeStep));
  const popupProps = useMemo(() => ({
    setActiveStep,
    setStoryModalItem,
    canOpenStories: canPostStory || canComment,
    storyCount: activeItem ? (stories[activeItem.id]?.length || 0) : 0,
    loadingStories,
    setFullscreenStop,
    formatTextWithMentions,
    dayById,
  }), [
    activeItem,
    canComment,
    canPostStory,
    dayById,
    formatTextWithMentions,
    loadingStories,
    setActiveStep,
    setFullscreenStop,
    setStoryModalItem,
    stories,
  ]);
  const sharedEngineProps = {
    provider,
    runtimeConfig,
    stops: filteredStops,
    stopGroups,
    stopFeatures,
    routeCollections,
    annotationFeatures,
    locationFeatures,
    activeStep,
    cameraIntent,
    layout,
    mapOnly: layout === 'map-only',
    onMapClick: handleMapClick,
    onStopSelected: handleStopSelected,
    onLocationSelected: handleLocationSelected,
    popupProps,
    onFatalError: setEngineFailure,
  };

  return (
    <>
      {/* The map ends where the timeline begins, so that its credits stay in view. */}
      <div
        ref={containerRef}
        className="absolute inset-x-0 top-0"
        data-ct-tour-map={layout}
        style={{ bottom: timelineHeight }}
      >
        <React.Suspense
          fallback={(
            <div className="absolute inset-0 bg-slate-200" role="status" aria-label={__('Loading map')} />
          )}
        >
          {engineFailure ? (
            <MapUnavailableFallback
              error={engineFailure}
              onRetry={() => setEngineFailure(null)}
              provider={provider}
              setActiveStep={setActiveStep}
              stops={filteredStops}
            />
          ) : provider.renderer === 'google' ? (
            <GoogleTourMap
              {...sharedEngineProps}
              hideLabels={Number(tourDetails?.map_hide_labels) === 1}
            />
          ) : (
            <MapLibreTourMap {...sharedEngineProps} />
          )}
        </React.Suspense>
      </div>
      <NativeGpsPositionControl
        itinerary={itinerary}
        tourDetails={tourDetails}
        layout={layout}
        onPosition={setGpsPosition}
      />
    </>
  );
}
