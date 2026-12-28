import { parseCreatorJson } from './tourCreatorModel.js';

/*
 * What an organiser draws over the map: texts, and shapes. The map's drawing tools hold only the
 * shapes, because a text is a label of our own that a finger can drag.
 */

export const isTextDrawing = (feature) => (
    feature?.geometry?.type === 'Point' && Boolean(feature.properties?.isText)
);

export function readDrawings(value) {
    const { features } = parseCreatorJson(value, {}) || {};
    return Array.isArray(features) ? features.filter(feature => feature?.geometry) : [];
}

/** Saved as text, and as nothing at all once everything is deleted. */
export const serializeDrawings = (features) => (
    features.length ? JSON.stringify({ type: 'FeatureCollection', features }) : ''
);

export const getShapes = (value) => readDrawings(value).filter(feature => !isTextDrawing(feature));

/** The shapes as the drawing tools now have them, with the texts there were. */
export const replaceShapes = (value, shapes) => serializeDrawings([
    ...shapes,
    ...readDrawings(value).filter(isTextDrawing)
]);

export const createTextDrawing = (text, [latitude, longitude]) => ({
    type: 'Feature',
    properties: { isText: true, text },
    geometry: { type: 'Point', coordinates: [longitude, latitude] }
});

/**
 * Without the drawing at this index. It is counted among the texts or among the shapes, because a
 * line that is finished in the meantime goes in between the two.
 */
export function getDrawingRemover(drawings, index) {
    const isText = isTextDrawing(drawings[index]);
    const isSameKind = (drawing) => isTextDrawing(drawing) === isText;
    const position = drawings.slice(0, index).filter(isSameKind).length;
    return (current) => {
        const target = current.filter(isSameKind)[position];
        return current.filter(drawing => drawing !== target);
    };
}

const SHAPE_NAMES = {
    LineString: 'Line',
    MultiLineString: 'Line',
    Polygon: 'Area',
    MultiPolygon: 'Area'
};

export function describeDrawing(feature) {
    if (isTextDrawing(feature)) return String(feature.properties.text || 'Text');
    if (feature.geometry.type === 'Point') return Number(feature.properties?.radius) > 0 ? 'Circle' : 'Point';
    return SHAPE_NAMES[feature.geometry.type] || 'Shape';
}

/** Every place a drawing touches, as [latitude, longitude], to show it on the map. */
export function getDrawingPlaces({ geometry }) {
    const collect = (value) => (
        typeof value[0] === 'number' ? [[value[1], value[0]]] : value.flatMap(collect)
    );
    return collect(geometry.coordinates || []);
}
