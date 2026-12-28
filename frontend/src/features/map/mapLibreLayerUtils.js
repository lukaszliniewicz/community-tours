import { hasValidCoordinates } from '../../components/map/mapModel';

export const EMPTY_FEATURE_COLLECTION = Object.freeze({
  type: 'FeatureCollection',
  features: [],
});

export const setGeoJsonSource = (map, sourceId, data, options = {}) => {
  const source = map?.getSource(sourceId);
  if (source?.setData) {
    source.setData(data);
    return source;
  }
  if (!map || !map.getStyle()) return null;
  map.addSource(sourceId, {
    type: 'geojson',
    data,
    ...options,
  });
  return map.getSource(sourceId);
};

export const ensureMapLayer = (map, layer, beforeId) => {
  if (!map || map.getLayer(layer.id)) return;
  map.addLayer(layer, beforeId);
};

export const removeMapLayersAndSource = (map, layerIds, sourceId) => {
  if (!map?.getStyle()) return;
  [...layerIds].reverse().forEach((layerId) => {
    if (map.getLayer(layerId)) map.removeLayer(layerId);
  });
  if (map.getSource(sourceId)) map.removeSource(sourceId);
};

export const fitMapToLatLngs = (
  map,
  maplibregl,
  coordinates,
  options = {},
) => {
  const valid = (coordinates || []).filter(hasValidCoordinates);
  if (!map || !maplibregl || valid.length === 0) return false;
  if (valid.length === 1) {
    map.easeTo({
      center: [Number(valid[0][1]), Number(valid[0][0])],
      zoom: Math.min(Number(options.maxZoom) || 14, map.getMaxZoom()),
      duration: Number(options.duration) || 0,
    });
    return true;
  }
  const bounds = valid.reduce(
    (current, entry) => current.extend([Number(entry[1]), Number(entry[0])]),
    new maplibregl.LngLatBounds(),
  );
  map.fitBounds(bounds, {
    padding: options.padding || 50,
    maxZoom: Number(options.maxZoom) || 14,
    duration: Number(options.duration) || 0,
  });
  return true;
};
