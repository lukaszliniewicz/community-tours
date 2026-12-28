import React, {
    useCallback,
    useEffect,
    useMemo,
    useState
} from 'react';

import {
    buildMapLibreAnnotationFeatureCollection,
    buildRouteFeatureCollections
} from '../../../features/map/overlayModel';
import {
    ensureMapLayer,
    fitMapToLatLngs,
    removeMapLayersAndSource,
    setGeoJsonSource
} from '../../../features/map/mapLibreLayerUtils';
import MapLibreCanvas, { hasValidMapCoordinates } from '../../../features/map/MapLibreCanvas';
import { safeStopColorClass } from '../../../utils/htmlSafety';
import { getStopTextClass } from '../../../utils/stopColor';
import Icon from '../../Icon';
import CreatorMapBar from './CreatorMapBar';
import {
    CreatorDrawingController,
    CreatorMapFitter,
    clickMiddleOfMap,
    geomanCssUrl
} from './CreatorMapControls';
import { getShapes, isTextDrawing, replaceShapes } from './drawingModel';
import { needsGeneration } from './tourCreatorModel';
import { __, sprintf } from '../../../i18n';

const ROUTE_SOURCE = 'ct-creator-route-preview';
const ROUTE_LAYER_IDS = [
    'ct-creator-route-solid',
    'ct-creator-route-walk',
    'ct-creator-route-transit'
];
const ANNOTATION_SOURCE = 'ct-creator-annotation-preview';
const ANNOTATION_LAYER_IDS = [
    'ct-creator-annotation-fill',
    'ct-creator-annotation-line'
];

const emptyFeatureCollection = () => ({
    type: 'FeatureCollection',
    features: []
});

const useCreatorRoutePreview = (
    mapRuntime,
    flatStops,
    routeLegs,
    activeDrawingLeg
) => {
    const data = useMemo(() => {
        const visibleLegs = Object.fromEntries(
            // Without a leg, the two stops are joined by a straight line.
            Object.entries(routeLegs).filter(([, leg]) => !needsGeneration(leg))
        );
        const collections = buildRouteFeatureCollections(
            flatStops,
            visibleLegs,
            null,
            true
        );
        return {
            type: 'FeatureCollection',
            features: Object.values(collections)
                .flatMap((collection) => collection.features)
                .filter((feature) => feature.properties?.id !== activeDrawingLeg)
        };
    }, [activeDrawingLeg, flatStops, routeLegs]);

    useEffect(() => {
        if (!mapRuntime) return undefined;
        const { map } = mapRuntime;
        setGeoJsonSource(map, ROUTE_SOURCE, emptyFeatureCollection());
        const common = {
            type: 'line',
            source: ROUTE_SOURCE,
            layout: {
                'line-cap': 'round',
                'line-join': 'round'
            },
            paint: {
                'line-color': ['get', 'color'],
                'line-opacity': ['get', 'opacity'],
                'line-width': ['get', 'width']
            }
        };
        ensureMapLayer(map, {
            ...common,
            id: ROUTE_LAYER_IDS[0],
            filter: ['==', ['get', 'pattern'], 'solid']
        });
        ensureMapLayer(map, {
            ...common,
            id: ROUTE_LAYER_IDS[1],
            filter: ['==', ['get', 'pattern'], 'walk'],
            paint: {
                ...common.paint,
                'line-dasharray': [0.2, 2]
            }
        });
        ensureMapLayer(map, {
            ...common,
            id: ROUTE_LAYER_IDS[2],
            filter: ['==', ['get', 'pattern'], 'transit'],
            paint: {
                ...common.paint,
                'line-dasharray': [2, 2]
            }
        });
        return () => removeMapLayersAndSource(map, ROUTE_LAYER_IDS, ROUTE_SOURCE);
    }, [mapRuntime]);

    useEffect(() => {
        if (!mapRuntime) return;
        setGeoJsonSource(mapRuntime.map, ROUTE_SOURCE, data);
    }, [data, mapRuntime]);
};

/** Stays on the map while the drawing tools load, and when they cannot be loaded. */
const useCreatorAnnotationPreview = (
    mapRuntime,
    drawings,
    isEditable
) => {
    const data = useMemo(() => (
        isEditable
            ? emptyFeatureCollection()
            : buildMapLibreAnnotationFeatureCollection({ type: 'FeatureCollection', features: drawings })
    ), [drawings, isEditable]);

    useEffect(() => {
        if (!mapRuntime) return undefined;
        const { map } = mapRuntime;
        setGeoJsonSource(map, ANNOTATION_SOURCE, emptyFeatureCollection());
        ensureMapLayer(map, {
            id: ANNOTATION_LAYER_IDS[0],
            type: 'fill',
            source: ANNOTATION_SOURCE,
            filter: ['in', ['geometry-type'], ['literal', ['Polygon', 'MultiPolygon']]],
            paint: {
                'fill-color': '#ec4899',
                'fill-opacity': 0.16
            }
        });
        ensureMapLayer(map, {
            id: ANNOTATION_LAYER_IDS[1],
            type: 'line',
            source: ANNOTATION_SOURCE,
            filter: [
                'in',
                ['geometry-type'],
                ['literal', ['LineString', 'MultiLineString', 'Polygon', 'MultiPolygon']]
            ],
            layout: {
                'line-cap': 'round',
                'line-join': 'round'
            },
            paint: {
                'line-color': '#ec4899',
                'line-opacity': 0.9,
                'line-width': 3
            }
        });
        return () => removeMapLayersAndSource(
            map,
            ANNOTATION_LAYER_IDS,
            ANNOTATION_SOURCE
        );
    }, [mapRuntime]);

    useEffect(() => {
        if (!mapRuntime) return;
        setGeoJsonSource(mapRuntime.map, ANNOTATION_SOURCE, data);
    }, [data, mapRuntime]);
};

/**
 * MapLibre positions the outer element with a transform, so only the inner one may have its own.
 */
const createMarkerButton = (label, innerClassName, onClick) => {
    const element = document.createElement('button');
    element.type = 'button';
    element.className = 'block rounded-full';
    element.setAttribute('aria-label', label);
    element.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        onClick();
    });
    const inner = document.createElement('span');
    inner.className = innerClassName;
    element.appendChild(inner);
    return { element, inner };
};

const useStopMarkers = ({
    activeTab,
    flatStops,
    isMapTapped,
    mapRuntime,
    moveStopOnMap,
    openEditor,
    selectedStopId
}) => {
    useEffect(() => {
        if (!mapRuntime) return undefined;
        const { map, maplibregl } = mapRuntime;
        const markers = flatStops.flatMap((stop, index) => {
            if (!hasValidMapCoordinates(stop.coords)) return [];
            const [latitude, longitude] = stop.coords.map(Number);

            const { element, inner } = createMarkerButton(
                stop.title
                    ? sprintf(__('Edit stop %1$s, %2$s'), stop.marker_label, stop.title)
                    : sprintf(__('Edit stop %s, without a name'), stop.marker_label),
                [
                    safeStopColorClass(stop.color),
                    getStopTextClass(stop.color),
                    'flex h-9 min-w-9 items-center justify-center rounded-full border-2 px-1',
                    'text-xs font-bold leading-none tracking-tight shadow-lg',
                    'transition-transform',
                    selectedStopId === stop.id
                        ? 'scale-125 border-amber-400'
                        : 'border-white'
                ].join(' '),
                () => openEditor({ type: 'stop', dayId: stop.dayId, stopId: stop.id })
            );
            inner.textContent = String(stop.marker_label || index + 1).slice(0, 8);
            // A tap near a stop has to reach the map while something is drawn or placed there.
            element.style.pointerEvents = isMapTapped ? 'none' : '';

            const marker = new maplibregl.Marker({
                element,
                anchor: 'center',
                draggable: activeTab === 'stops' && !isMapTapped
            })
                .setLngLat([longitude, latitude])
                .addTo(map);
            marker.on('dragend', () => {
                const point = marker.getLngLat();
                moveStopOnMap(stop.id, [point.lat, point.lng]);
            });
            return [marker];
        });
        return () => markers.forEach((marker) => marker.remove());
    }, [
        activeTab,
        flatStops,
        isMapTapped,
        mapRuntime,
        moveStopOnMap,
        openEditor,
        selectedStopId
    ]);
};

const useGhostMediaMarkers = ({
    activeGhostId,
    ghostMedia,
    mapRuntime,
    openPhoto
}) => {
    useEffect(() => {
        if (!mapRuntime) return undefined;
        const { map, maplibregl } = mapRuntime;
        const markers = ghostMedia.flatMap((ghost) => {
            const latitude = Number(ghost.lat);
            const longitude = Number(ghost.lng);
            if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return [];
            const { element, inner } = createMarkerButton(
                sprintf(__('Photo %s'), ghost.file.name),
                [
                    'block h-11 w-11 overflow-hidden rounded-full',
                    'border-2 bg-slate-200 opacity-80 shadow-xl transition-all hover:opacity-100',
                    activeGhostId === ghost.id
                        ? 'scale-125 border-amber-400 ring-4 ring-amber-400/30'
                        : 'border-white'
                ].join(' '),
                () => openPhoto(ghost.id)
            );
            const image = document.createElement('img');
            image.src = String(ghost.url || '');
            image.alt = '';
            image.decoding = 'async';
            image.className = 'h-full w-full object-cover';
            inner.appendChild(image);
            return [new maplibregl.Marker({ element, anchor: 'center' })
                .setLngLat([longitude, latitude])
                .addTo(map)];
        });
        return () => markers.forEach((marker) => marker.remove());
    }, [
        activeGhostId,
        ghostMedia,
        mapRuntime,
        openPhoto
    ]);
};

/** While the drawings are open, a text can be dragged, and pressing it changes it. */
const useTextMarkers = ({ drawings, isEditable, mapRuntime, moveText, setEditedText }) => {
    useEffect(() => {
        if (!mapRuntime) return undefined;
        const { map, maplibregl } = mapRuntime;
        const markers = drawings.flatMap((feature, index) => {
            if (!isTextDrawing(feature)) return [];
            const [longitude, latitude] = (feature.geometry.coordinates || []).map(Number);
            if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return [];
            const text = String(feature.properties.text || '');
            const element = document.createElement(isEditable ? 'button' : 'div');
            element.className = [
                'flex items-center whitespace-nowrap rounded-md border-2 border-pink-600',
                'bg-white/95 px-2 text-sm font-bold text-pink-700 shadow-md',
                isEditable ? 'min-h-11 cursor-grab' : 'pointer-events-none py-1'
            ].join(' ');
            element.textContent = text;
            if (isEditable) {
                element.type = 'button';
                element.setAttribute('aria-label', sprintf(__('Change the text “%s”'), text));
                element.addEventListener('click', (event) => {
                    event.stopPropagation();
                    setEditedText({ index });
                });
            }
            const marker = new maplibregl.Marker({ element, anchor: 'center', draggable: isEditable })
                .setLngLat([longitude, latitude])
                .addTo(map);
            marker.on('dragend', () => {
                const point = marker.getLngLat();
                moveText(index, [point.lat, point.lng]);
            });
            return [marker];
        });
        return () => markers.forEach((marker) => marker.remove());
    }, [drawings, isEditable, mapRuntime, moveText, setEditedText]);
};

/**
 * What the map shows of the stops. It stays the same object while other details are edited, so that
 * typing does not redraw every pin and line.
 */
const useMapStops = (flatStops) => {
    const shown = JSON.stringify(flatStops.map(({ color, coords, dayId, id, marker_label, title }) => (
        { color, coords, dayId, id, marker_label, title }
    )));
    return useMemo(() => JSON.parse(shown), [shown]);
};

export default function CreatorMap({
    activeDrawingLeg,
    activeGhostId,
    activeTab,
    addStop,
    draftSettings,
    drawingRef,
    drawings,
    flatStops,
    ghostMedia,
    handleMapDrop,
    isPlacingStop,
    isShown,
    isWide,
    keepFocus,
    mapRef,
    moveStopOnMap,
    moveText,
    openEditor,
    openPhoto,
    routeLegs,
    selection,
    setDraftSettings,
    setEditedText,
    setIsPlacingStop,
    showList,
    shownPlaces,
    tabLabel,
    updateRouteLeg
}) {
    const [mapRuntime, setMapRuntime] = useState(null);
    const [drawingStatus, setDrawingStatus] = useState('off');
    const [drawingAttempt, setDrawingAttempt] = useState(0);
    const [tool, setTool] = useState(null);
    const stops = useMapStops(flatStops);
    const isDrawingShapes = activeTab === 'annotations' && !activeDrawingLeg;
    // What the next tap on the map is for, if anything.
    const isDrawingPoints = ['line', 'area', 'rectangle', 'circle'].includes(tool);
    const isMapTapped = Boolean(activeDrawingLeg || tool || isPlacingStop);

    const handleMapReady = useCallback((runtime) => {
        mapRef.current = runtime?.map || null;
        setMapRuntime(runtime);
    }, [mapRef]);

    useCreatorRoutePreview(
        mapRuntime,
        stops,
        routeLegs,
        drawingStatus === 'ready' ? activeDrawingLeg : null
    );
    useCreatorAnnotationPreview(
        mapRuntime,
        drawings,
        isDrawingShapes && drawingStatus === 'ready'
    );
    useStopMarkers({
        activeTab,
        flatStops: stops,
        isMapTapped,
        mapRuntime,
        moveStopOnMap,
        openEditor,
        selectedStopId: selection?.stopId
    });
    useGhostMediaMarkers({ activeGhostId, ghostMedia, mapRuntime, openPhoto });
    useTextMarkers({
        drawings,
        isEditable: isDrawingShapes && !isMapTapped,
        mapRuntime,
        moveText,
        setEditedText
    });

    useEffect(keepFocus, [drawingStatus, keepFocus, tool]);

    const pressMiddle = useCallback(() => {
        if (mapRuntime) clickMiddleOfMap(mapRuntime.map);
    }, [mapRuntime]);

    // The arrow keys move the map, and Enter then does what a tap in its middle would.
    const isMiddleUsed = isDrawingPoints || isPlacingStop;
    useEffect(() => {
        if (!mapRuntime || !isMiddleUsed) return undefined;
        const canvas = mapRuntime.map.getCanvas();
        const handleKeyDown = (event) => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            pressMiddle();
        };
        canvas.addEventListener('keydown', handleKeyDown);
        return () => canvas.removeEventListener('keydown', handleKeyDown);
    }, [isMiddleUsed, mapRuntime, pressMiddle]);

    // The map follows changes of its centre, so it is given only the first one.
    const [initialView] = useState(() => {
        const firstCoords = stops.find((stop) => hasValidMapCoordinates(stop.coords))?.coords;
        return firstCoords ? { center: firstCoords, zoom: 5 } : { center: [20, 0], zoom: 1.5 };
    });

    return (
        <section
            aria-label={__('Map of the tour')}
            className={`relative z-0 col-start-1 row-start-2 min-h-0 min-w-0 md:row-span-2 md:row-start-1 ${isShown ? '' : 'invisible'}`}
            data-creator-map-editor={drawingStatus}
            onDragOver={(event) => event.preventDefault()}
            onDrop={handleMapDrop}
        >
            <link rel="stylesheet" href={geomanCssUrl} />
            <MapLibreCanvas
                center={initialView.center}
                className="absolute inset-0 bg-slate-200"
                dataMapSurface="creator"
                onMapClick={({ latlng }) => {
                    if (isPlacingStop) addStop({ coords: [latlng.lat, latlng.lng] });
                }}
                onReady={handleMapReady}
                zoom={initialView.zoom}
            />
            <CreatorMapFitter mapRuntime={mapRuntime} places={shownPlaces} stops={stops} />
            <CreatorDrawingController
                activeDrawingLeg={activeDrawingLeg}
                attempt={drawingAttempt}
                drawingRef={drawingRef}
                isDrawingShapes={isDrawingShapes}
                mapAnnotations={draftSettings.map_annotations}
                mapRuntime={mapRuntime}
                onStatus={setDrawingStatus}
                onTool={setTool}
                routeLegs={routeLegs}
                setShapes={(shapes) => setDraftSettings((previous) => ({
                    ...previous,
                    map_annotations: replaceShapes(previous.map_annotations, shapes)
                }))}
                stops={stops}
                updateRouteLeg={updateRouteLeg}
            />

            {isMiddleUsed && (
                <Icon name="plus" className="pointer-events-none absolute left-1/2 top-1/2 z-10 -ml-3 -mt-3 h-6 w-6 text-slate-900" />
            )}

            {!isWide && (
                <button type="button" data-map-back onClick={showList} className="absolute left-3 top-3 z-20 flex min-h-11 items-center rounded-full bg-slate-900 px-4 text-sm font-bold text-white shadow-lg">
                    <Icon name="arrow-left" className="mr-2" /> {selection && activeTab === 'stops' ? __('Back') : tabLabel}
                </button>
            )}

            {mapRuntime && (
                <CreatorMapBar
                    activeDrawingLeg={activeDrawingLeg}
                    activeTab={activeTab}
                    drawingRef={drawingRef}
                    drawingStatus={drawingStatus}
                    hasShapes={getShapes(draftSettings.map_annotations).length > 0}
                    isPlacingStop={isPlacingStop}
                    isWide={isWide}
                    onAddText={() => setEditedText({})}
                    onPressMiddle={pressMiddle}
                    onRetry={() => setDrawingAttempt((attempt) => attempt + 1)}
                    selection={selection}
                    setIsPlacingStop={setIsPlacingStop}
                    showList={showList}
                    tool={tool}
                />
            )}
        </section>
    );
}
