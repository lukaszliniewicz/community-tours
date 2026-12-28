import React, {
    useEffect,
    useMemo,
    useRef,
    useState
} from 'react';

import {
    createCirclePolygon
} from '../../features/map/creatorGeometry';
import {
    ensureMapLayer,
    fitMapToLatLngs,
    removeMapLayersAndSource,
    setGeoJsonSource
} from '../../features/map/mapLibreLayerUtils';
import MapLibreCanvas, { hasValidMapCoordinates } from '../../features/map/MapLibreCanvas';
import { safeStopColorClass } from '../../utils/htmlSafety';
import { getFilePreviewUrl } from './batchUploadModel';
import { getStopTextClass } from '../../utils/stopColor';
import { __ } from '../../i18n';

const RADIUS_SOURCE = 'ct-batch-stop-radii';
const RADIUS_LAYERS = [
    'ct-batch-stop-radii-fill',
    'ct-batch-stop-radii-line'
];

const createCountBadge = (count, compact = false) => {
    if (!(count > 0)) return null;
    const badge = document.createElement('span');
    badge.className = [
        'pointer-events-none absolute flex items-center justify-center rounded-full',
        'border border-indigo-100 bg-white px-1 font-bold text-indigo-700 shadow',
        compact
            ? '-right-2 -top-2 h-5 min-w-5 text-xs'
            : '-right-2 -top-2 h-5 min-w-5 text-xs'
    ].join(' ');
    badge.textContent = String(count);
    return badge;
};

const createStopCell = (stop, count, compact = false) => {
    const cell = document.createElement('button');
    cell.type = 'button';
    cell.className = [
        'ct-batch-stop-marker relative flex items-center justify-center',
        'cursor-copy border-2 border-white font-bold shadow-xl transition-transform',
        compact ? 'h-9 w-9 rounded-md text-xs' : 'h-11 w-11 rounded-full text-sm',
        safeStopColorClass(stop.color),
        getStopTextClass(stop.color)
    ].join(' ');
    cell.title = stop.title || __('Stop');
    cell.setAttribute('aria-label', cell.title);
    const label = document.createElement('span');
    label.className = 'pointer-events-none';
    label.textContent = String(stop.marker_label || stop.sort_order || '').slice(0, 8);
    cell.appendChild(label);
    const badge = createCountBadge(count, compact);
    if (badge) cell.appendChild(badge);
    return cell;
};

const attachAssignmentHandlers = ({
    activeFileIds,
    element,
    getDraggedFileIds,
    onAssignFiles,
    onPlacementComplete,
    stopId
}) => {
    const setHover = (active) => {
        element.classList.toggle('ct-batch-stop-marker-hover', active);
    };
    const handleDragOver = (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
        setHover(true);
    };
    const handleDragLeave = () => setHover(false);
    const handleDrop = (event) => {
        event.preventDefault();
        event.stopPropagation();
        setHover(false);
        const ids = getDraggedFileIds(event);
        if (ids.length) onAssignFiles(ids, stopId);
    };
    const handleClick = (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (!activeFileIds.length) return;
        onAssignFiles(activeFileIds, stopId);
        onPlacementComplete?.();
    };
    element.addEventListener('dragover', handleDragOver);
    element.addEventListener('dragleave', handleDragLeave);
    element.addEventListener('drop', handleDrop);
    element.addEventListener('click', handleClick);
    return () => {
        element.removeEventListener('dragover', handleDragOver);
        element.removeEventListener('dragleave', handleDragLeave);
        element.removeEventListener('drop', handleDrop);
        element.removeEventListener('click', handleClick);
    };
};

const useBatchRadiusLayers = (mapRuntime, stopGroups, radiusMeters) => {
    const radiusData = useMemo(() => ({
        type: 'FeatureCollection',
        features: stopGroups.flatMap((group, index) => {
            const center = [
                Number(group.center?.[1]),
                Number(group.center?.[0])
            ];
            const geometry = createCirclePolygon(center, radiusMeters, 48);
            if (!geometry) return [];
            return [{
                type: 'Feature',
                id: `radius-${group.key || index}`,
                properties: {},
                geometry
            }];
        })
    }), [radiusMeters, stopGroups]);

    useEffect(() => {
        if (!mapRuntime) return undefined;
        const { map } = mapRuntime;
        setGeoJsonSource(map, RADIUS_SOURCE, {
            type: 'FeatureCollection',
            features: []
        });
        ensureMapLayer(map, {
            id: RADIUS_LAYERS[0],
            type: 'fill',
            source: RADIUS_SOURCE,
            paint: {
                'fill-color': '#4f46e5',
                'fill-opacity': 0.1
            }
        });
        ensureMapLayer(map, {
            id: RADIUS_LAYERS[1],
            type: 'line',
            source: RADIUS_SOURCE,
            paint: {
                'line-color': '#4f46e5',
                'line-opacity': 0.8,
                'line-width': 1
            }
        });
        return () => removeMapLayersAndSource(map, RADIUS_LAYERS, RADIUS_SOURCE);
    }, [mapRuntime]);

    useEffect(() => {
        if (!mapRuntime) return;
        setGeoJsonSource(mapRuntime.map, RADIUS_SOURCE, radiusData);
    }, [mapRuntime, radiusData]);
};

const useBatchMarkers = ({
    activeFileIds,
    customFiles,
    fileCounts,
    getDraggedFileIds,
    mapRuntime,
    onAssignFiles,
    onPlacementComplete,
    stopGroups
}) => {
    useEffect(() => {
        if (!mapRuntime) return undefined;
        const { map, maplibregl } = mapRuntime;
        const cleanups = [];
        const markers = [];

        stopGroups.forEach((group) => {
            const longitude = Number(group.center?.[1]);
            const latitude = Number(group.center?.[0]);
            if (!Number.isFinite(longitude) || !Number.isFinite(latitude)) return;

            let element;
            if (group.stops.length > 1) {
                element = document.createElement('div');
                element.className = [
                    'ct-batch-stop-cluster flex max-w-[132px] flex-wrap',
                    'items-center justify-center gap-1 rounded-xl bg-white/90',
                    'p-1.5 shadow-2xl ring-1 ring-slate-200 backdrop-blur-sm'
                ].join(' ');
                group.stops.forEach((stop) => {
                    const cell = createStopCell(stop, fileCounts[stop.id] || 0, true);
                    cleanups.push(attachAssignmentHandlers({
                        activeFileIds,
                        element: cell,
                        getDraggedFileIds,
                        onAssignFiles,
                        onPlacementComplete,
                        stopId: stop.id
                    }));
                    element.appendChild(cell);
                });
            } else {
                const stop = group.stops[0];
                if (!stop) return;
                element = createStopCell(stop, fileCounts[stop.id] || 0);
                cleanups.push(attachAssignmentHandlers({
                    activeFileIds,
                    element,
                    getDraggedFileIds,
                    onAssignFiles,
                    onPlacementComplete,
                    stopId: stop.id
                }));
            }
            markers.push(new maplibregl.Marker({ element, anchor: 'center' })
                .setLngLat([longitude, latitude])
                .addTo(map));
        });

        customFiles
            .filter((file) => Number.isFinite(Number(file.lat)) && Number.isFinite(Number(file.lng)))
            .forEach((file) => {
                const element = document.createElement('div');
                element.className = [
                    'h-10 w-10 overflow-hidden rounded-full border-2 border-white',
                    'bg-slate-200 shadow-xl transition-transform hover:scale-125'
                ].join(' ');
                const image = document.createElement('img');
                image.src = String(getFilePreviewUrl(file) || '');
                image.alt = '';
                image.loading = 'lazy';
                image.decoding = 'async';
                image.className = 'h-full w-full object-cover';
                element.appendChild(image);
                markers.push(new maplibregl.Marker({ element, anchor: 'center' })
                    .setLngLat([Number(file.lng), Number(file.lat)])
                    .addTo(map));
            });

        return () => {
            cleanups.forEach((cleanup) => cleanup());
            markers.forEach((marker) => marker.remove());
        };
    }, [
        activeFileIds,
        customFiles,
        fileCounts,
        getDraggedFileIds,
        mapRuntime,
        onAssignFiles,
        onPlacementComplete,
        stopGroups
    ]);
};

export default function BatchUploadMap({
    activeFileIds,
    allStops,
    customFiles,
    fileCounts,
    getDraggedFileIds,
    onAssignFiles,
    onPlaceFiles,
    onPlacementComplete,
    radiusMeters,
    stopGroups
}) {
    const [mapRuntime, setMapRuntime] = useState(null);
    const fittedRef = useRef(false);

    useBatchRadiusLayers(mapRuntime, stopGroups, radiusMeters);
    useBatchMarkers({
        activeFileIds,
        customFiles,
        fileCounts,
        getDraggedFileIds,
        mapRuntime,
        onAssignFiles,
        onPlacementComplete,
        stopGroups
    });

    useEffect(() => {
        if (!mapRuntime || fittedRef.current) return;
        if (fitMapToLatLngs(
            mapRuntime.map,
            mapRuntime.maplibregl,
            allStops.map((stop) => stop.coords),
            { padding: 60, maxZoom: 14 }
        )) fittedRef.current = true;
    }, [allStops, mapRuntime]);

    return (
        <MapLibreCanvas
            center={allStops.find((stop) => hasValidMapCoordinates(stop.coords))?.coords}
            className="absolute inset-0"
            dataMapSurface="batch-upload"
            onMapClick={({ latlng }) => {
                if (!activeFileIds.length) return;
                onPlaceFiles(activeFileIds, latlng);
                onPlacementComplete();
            }}
            onReady={setMapRuntime}
            zoom={8}
        />
    );
}
