const toPoints = (points) => points.map(([longitude, latitude]) => [longitude, latitude]);

const getDrawer = (geoman) => (
    geoman.actionInstances.draw__line || geoman.actionInstances.draw__polygon
)?.lineDrawer;

/**
 * The line or area being drawn, which Geoman drops when drawing ends in any way other than a click
 * on its last point.
 *
 * @param {any} geoman
 */
export function readUnfinishedShapes(geoman) {
    const points = toPoints(getDrawer(geoman)?.shapeLngLats || []);
    if (geoman.actionInstances.draw__polygon) {
        return points.length > 2 ? [{
            type: 'Feature',
            properties: { shape: 'polygon' },
            geometry: { type: 'Polygon', coordinates: [[...points, points[0]]] }
        }] : [];
    }
    return points.length > 1 ? [{
        type: 'Feature',
        properties: { shape: 'line' },
        geometry: { type: 'LineString', coordinates: points }
    }] : [];
}

/**
 * @param {any} geoman
 */
export async function undoLastPoint(geoman) {
    const drawer = getDrawer(geoman);
    if (!drawer?.shapeLngLats.length) return;
    if (drawer.shapeLngLats.length === 1) {
        await drawer.endShape();
        return;
    }
    drawer.shapeLngLats.pop();
    const { markers } = drawer.featureData;
    const lastKey = [...markers.keys()].at(-1);
    markers.get(lastKey).instance.remove();
    markers.delete(lastKey);
    await drawer.updateFeatureSource();
}
