import React, {
    useEffect,
    useRef
} from 'react';
import geomanCssUrl from '@geoman-io/maplibre-geoman-free/dist/maplibre-geoman.css?url';
import { length } from '@turf/length';

import {
    fromCreatorEditorGeoJson,
    toCreatorEditorGeoJson
} from '../../../features/map/creatorGeometry';
import { fitMapToLatLngs } from '../../../features/map/mapLibreLayerUtils';
import { getShapes } from './drawingModel';
import { readUnfinishedShapes, undoLastPoint } from './unfinishedShapes';

export { geomanCssUrl };

// Its own toolbar has small, unnamed buttons, so the map has one of ours: CreatorMapBar.
const EDITOR_OPTIONS = {
    settings: {
        awaitDataUpdatesOnEvents: true,
        useControlsUi: false,
        snapDistance: 16
    },
    controls: {
        edit: { change: { settings: { bodyDragEnabled: false } } },
        helper: { snapping: { active: true } }
    }
};

// What the buttons are called for the library.
const TOOL_MODES = {
    line: ['draw', 'line'],
    area: ['draw', 'polygon'],
    rectangle: ['draw', 'rectangle'],
    circle: ['draw', 'circle'],
    move: ['edit', 'drag'],
    reshape: ['edit', 'change'],
    delete: ['edit', 'delete']
};

const tintEditorLayers = (map, isRoute) => {
    const color = isRoute ? '#4f46e5' : '#ec4899';
    for (const layer of map.getStyle()?.layers || []) {
        if (!String(layer.id).startsWith('gm_main-')) continue;
        try {
            if (layer.type === 'line') map.setPaintProperty(layer.id, 'line-color', color);
            if (layer.type === 'fill') {
                map.setPaintProperty(layer.id, 'fill-color', color);
                map.setPaintProperty(layer.id, 'fill-opacity', 0.2);
            }
        } catch {
            // A style refresh can remove a layer between enumeration and tint.
        }
    }
};

/**
 * Does on the map what a click in its middle would do, for people who move it with the arrow keys.
 */
export const clickMiddleOfMap = (map) => {
    const canvas = map.getCanvas();
    const { height, left, top, width } = canvas.getBoundingClientRect();
    for (const type of ['mousemove', 'mousedown', 'mouseup', 'click']) {
        canvas.dispatchEvent(new MouseEvent(type, {
            bubbles: true,
            cancelable: true,
            clientX: left + width / 2,
            clientY: top + height / 2,
            composed: true,
            detail: 1,
            view: window
        }));
    }
};

/**
 * Shows the whole tour when it is opened. Later the map stays where the person has moved it, unless
 * certain places are to be shown.
 */
export function CreatorMapFitter({ mapRuntime, places, stops }) {
    const initializedRef = useRef(false);

    useEffect(() => {
        if (initializedRef.current || !mapRuntime) return;
        initializedRef.current = true;
        fitMapToLatLngs(
            mapRuntime.map,
            mapRuntime.maplibregl,
            stops.map((stop) => stop.coords),
            { padding: 50, maxZoom: 14 }
        );
    }, [mapRuntime, stops]);

    useEffect(() => {
        if (!mapRuntime || !places) return;
        fitMapToLatLngs(mapRuntime.map, mapRuntime.maplibregl, places, { padding: 80, maxZoom: 15, duration: 400 });
    }, [mapRuntime, places]);

    return null;
}

/**
 * Isolates MapLibre-Geoman from Community Tours state and wire formats.
 * Geoman is replaceable; only stable GeoJSON crosses this component boundary.
 *
 * It is loaded only while there is something to draw: the line of one leg, or the shapes over the map.
 * `drawingRef` offers what the buttons need, and `onStatus` says 'loading', 'ready' or 'failed'.
 */
export function CreatorDrawingController({
    activeDrawingLeg,
    attempt,
    drawingRef,
    isDrawingShapes,
    mapAnnotations,
    mapRuntime,
    onStatus,
    onTool,
    routeLegs,
    setShapes,
    stops,
    updateRouteLeg
}) {
    const teardownPromiseRef = useRef(Promise.resolve());
    const syncShapesRef = useRef(null);
    const valuesRef = useRef(null);
    valuesRef.current = {
        mapAnnotations,
        onStatus,
        onTool,
        routeLegs,
        setShapes,
        stops,
        updateRouteLeg
    };

    useEffect(() => {
        if (!mapRuntime || !activeDrawingLeg) return;
        const ends = activeDrawingLeg.split('_').map((id) => (
            valuesRef.current.stops.find((stop) => String(stop.id) === id)
        ));
        fitMapToLatLngs(
            mapRuntime.map,
            mapRuntime.maplibregl,
            ends.map((stop) => stop?.coords).filter(Boolean),
            { padding: 100, maxZoom: 16, duration: 500 }
        );
    }, [activeDrawingLeg, mapRuntime]);

    useEffect(() => {
        if (!mapRuntime || (!activeDrawingLeg && !isDrawingShapes)) return undefined;
        const { map } = mapRuntime;
        const isRoute = Boolean(activeDrawingLeg);
        const geometryMode = isRoute ? 'route' : 'annotations';
        let cancelled = false;
        let ready = false;
        let geoman = null;
        // The shapes in Geoman, and the shapes of the draft they stand for.
        let exportedKey = '';
        let draftKey = '';
        const listeners = [];

        const addListener = (eventName, callback) => {
            map.on(eventName, callback);
            listeners.push([eventName, callback]);
        };

        const readShapes = (unfinished = []) => {
            const drawn = geoman.features.exportGeoJson();
            return fromCreatorEditorGeoJson(
                { ...drawn, features: [...drawn.features, ...unfinished] },
                geometryMode
            );
        };

        const commit = () => {
            if (cancelled || !ready) return;
            const stable = readShapes(readUnfinishedShapes(geoman));
            const key = JSON.stringify(stable.features);
            // Looking at a drawing without changing it is not an unsaved change.
            if (key === exportedKey) return;
            exportedKey = key;
            draftKey = key;

            if (isRoute) {
                valuesRef.current.updateRouteLeg(activeDrawingLeg, {
                    mode: 'custom_draw',
                    geometry: stable.features.length ? stable : '',
                    distance: length(stable, { units: 'kilometers' })
                });
            } else {
                valuesRef.current.setShapes(stable.features);
            }
        };

        const load = async (value) => {
            const editable = toCreatorEditorGeoJson(value, geometryMode);
            if (editable.features.length) await geoman.features.importGeoJson(editable);
            exportedKey = JSON.stringify(readShapes().features);
        };

        const getDraftShapes = () => getShapes(valuesRef.current.mapAnnotations);

        const replaceAll = async (shapes) => {
            ready = false;
            await geoman.features.deleteAll();
            await load({ type: 'FeatureCollection', features: shapes });
            draftKey = JSON.stringify(shapes);
            ready = !cancelled;
        };

        /** Takes over what was deleted in the list beside the map, also while that was going on. */
        const syncShapes = async () => {
            while (ready && JSON.stringify(getDraftShapes()) !== draftKey) await replaceAll(getDraftShapes());
        };

        const stopTools = async () => {
            const unfinished = isRoute ? [] : readUnfinishedShapes(geoman);
            const shapes = unfinished.length ? readShapes(unfinished).features : null;
            commit();
            await geoman.disableDraw();
            for (const mode of geoman.getActiveEditModes()) await geoman.disableMode('edit', mode);
            // Geoman drops an unfinished shape when its tool is put away, but the draft has it.
            if (shapes) await replaceAll(shapes);
        };

        const startTool = async (tool) => {
            if (!ready) return;
            await stopTools();
            if (cancelled) return;
            if (tool) await geoman.enableMode(...TOOL_MODES[tool]);
            valuesRef.current.onTool(tool);
        };

        const start = async () => {
            valuesRef.current.onStatus('loading');
            try {
                await teardownPromiseRef.current;
                if (cancelled) return;
                const { Geoman } = await import('@geoman-io/maplibre-geoman-free');
                if (cancelled) return;
                geoman = new Geoman(map, EDITOR_OPTIONS);
                await geoman.waitForGeomanLoaded();
                if (cancelled || geoman.destroyed) return;

                const shapes = getDraftShapes();
                draftKey = JSON.stringify(shapes);
                await load(isRoute
                    ? valuesRef.current.routeLegs[activeDrawingLeg]?.geometry
                    : { type: 'FeatureCollection', features: shapes });
                if (cancelled) return;

                tintEditorLayers(map, isRoute);
                addListener('gm:create', () => {
                    commit();
                    // One shape at a time. A finished line can be corrected at once.
                    setTimeout(() => {
                        if (!cancelled) void startTool(isRoute ? 'reshape' : null);
                    }, 0);
                });
                addListener('gm:remove', commit);
                addListener('gm:changeend', commit);
                addListener('gm:dragend', commit);
                ready = true;
                syncShapesRef.current = isRoute ? null : syncShapes;
                drawingRef.current = {
                    commit,
                    startTool,
                    undoLastPoint: () => undoLastPoint(geoman),
                    startAgain: async () => {
                        await geoman.features.deleteAll();
                        await startTool('line');
                    }
                };
                valuesRef.current.onStatus('ready');
                if (isRoute) await startTool(exportedKey === '[]' ? 'line' : 'reshape');
            } catch (error) {
                if (!cancelled) {
                    console.error('Community Tour map editor failed', error);
                    valuesRef.current.onStatus('failed');
                }
            }
        };

        void start();
        return () => {
            commit();
            cancelled = true;
            drawingRef.current = null;
            syncShapesRef.current = null;
            listeners.forEach(([eventName, callback]) => map.off(eventName, callback));
            valuesRef.current.onStatus('off');
            valuesRef.current.onTool(null);
            if (geoman) {
                teardownPromiseRef.current = geoman
                    .destroy({ removeSources: true })
                    .catch(() => {});
            }
        };
    }, [activeDrawingLeg, attempt, drawingRef, isDrawingShapes, mapRuntime]);

    useEffect(() => {
        void syncShapesRef.current?.();
    }, [mapAnnotations]);

    return null;
}
