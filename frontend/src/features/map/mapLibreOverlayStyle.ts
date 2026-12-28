import type { LayerSpecification } from 'maplibre-gl';

export const MAPLIBRE_SOURCE_IDS = Object.freeze({
  stops: 'ct-stops',
  routesSolid: 'ct-routes-solid',
  routesWalk: 'ct-routes-walk',
  routesTransit: 'ct-routes-transit',
  annotations: 'ct-annotations',
  locations: 'ct-locations',
});

export const MAPLIBRE_STOP_SOURCE_OPTIONS = {
  cluster: true,
  clusterRadius: 60,
  clusterMaxZoom: 14,
  // Text ids are lost when MapLibre cuts the data into tiles, and with them the highlight.
  promoteId: 'groupId',
};

export const MAPLIBRE_LAYER_IDS = Object.freeze({
  routeSolid: 'ct-route-solid',
  routeWalk: 'ct-route-walk',
  routeTransit: 'ct-route-transit',
  annotationFill: 'ct-annotation-fill',
  annotationLine: 'ct-annotation-line',
  annotationCircle: 'ct-annotation-circle',
  clusterCircle: 'ct-cluster-circle',
  clusterIcon: 'ct-cluster-icon',
  stopHalo: 'ct-stop-halo',
  stopSymbol: 'ct-stop-symbol',
  locationCircle: 'ct-location-circle',
});

const routeLayer = (
  id: string,
  source: string,
  dasharray?: number[],
): LayerSpecification => ({
  id,
  type: 'line',
  source,
  layout: {
    'line-cap': 'round',
    'line-join': 'round',
  },
  paint: {
    'line-color': ['get', 'color'],
    'line-opacity': ['get', 'opacity'],
    'line-width': ['get', 'width'],
    ...(dasharray ? { 'line-dasharray': dasharray } : {}),
  },
});

/**
 * Keep the native tour overlay style pure and independently validatable.
 * MapLibre deliberately does not support feature-state expressions in layout
 * properties, so active-state styling belongs in paint layers such as the
 * halo and icon opacity.
 */
export const createMapLibreOverlayLayers = (): LayerSpecification[] => [
  routeLayer(
    MAPLIBRE_LAYER_IDS.routeSolid,
    MAPLIBRE_SOURCE_IDS.routesSolid,
  ),
  routeLayer(
    MAPLIBRE_LAYER_IDS.routeWalk,
    MAPLIBRE_SOURCE_IDS.routesWalk,
    [0.25, 2.5],
  ),
  routeLayer(
    MAPLIBRE_LAYER_IDS.routeTransit,
    MAPLIBRE_SOURCE_IDS.routesTransit,
    [1.8, 1.8],
  ),
  {
    id: MAPLIBRE_LAYER_IDS.annotationFill,
    type: 'fill',
    source: MAPLIBRE_SOURCE_IDS.annotations,
    filter: ['==', ['geometry-type'], 'Polygon'],
    paint: {
      'fill-color': '#ec4899',
      'fill-opacity': 0.2,
    },
  },
  {
    id: MAPLIBRE_LAYER_IDS.annotationLine,
    type: 'line',
    source: MAPLIBRE_SOURCE_IDS.annotations,
    filter: ['in', ['geometry-type'], ['literal', ['LineString', 'Polygon']]],
    paint: {
      'line-color': '#ec4899',
      'line-width': 3,
      'line-opacity': 0.9,
    },
  },
  {
    id: MAPLIBRE_LAYER_IDS.annotationCircle,
    type: 'circle',
    source: MAPLIBRE_SOURCE_IDS.annotations,
    filter: ['all', ['==', ['geometry-type'], 'Point'], ['!', ['has', 'isText']]],
    paint: {
      'circle-color': '#ec4899',
      'circle-radius': 7,
      'circle-opacity': 0.25,
      'circle-stroke-color': '#ec4899',
      'circle-stroke-width': 2,
    },
  },
  {
    id: MAPLIBRE_LAYER_IDS.clusterCircle,
    type: 'circle',
    source: MAPLIBRE_SOURCE_IDS.stops,
    filter: ['has', 'point_count'],
    paint: {
      'circle-color': '#4f46e5',
      'circle-radius': [
        'step',
        ['get', 'point_count'],
        20,
        10,
        24,
        50,
        30,
      ],
      'circle-stroke-color': '#ffffff',
      'circle-stroke-width': 3,
    },
  },
  {
    id: MAPLIBRE_LAYER_IDS.clusterIcon,
    type: 'symbol',
    source: MAPLIBRE_SOURCE_IDS.stops,
    filter: ['has', 'point_count'],
    layout: {
      'icon-image': 'ct-cluster-plus',
      'icon-size': 1.25,
      'icon-allow-overlap': true,
    },
  },
  {
    id: MAPLIBRE_LAYER_IDS.stopHalo,
    type: 'circle',
    source: MAPLIBRE_SOURCE_IDS.stops,
    filter: ['!', ['has', 'point_count']],
    paint: {
      'circle-radius': 25,
      // Around the pin, which stands above its place.
      'circle-translate': [0, -30],
      'circle-color': '#ffffff',
      'circle-opacity': [
        'case',
        ['boolean', ['feature-state', 'active'], false],
        0.9,
        0,
      ],
      'circle-blur': 0.25,
    },
  },
  {
    id: MAPLIBRE_LAYER_IDS.stopSymbol,
    type: 'symbol',
    source: MAPLIBRE_SOURCE_IDS.stops,
    filter: ['!', ['has', 'point_count']],
    layout: {
      'icon-image': ['get', 'iconKey'],
      'icon-size': 1,
      'icon-anchor': 'bottom',
      'icon-allow-overlap': true,
      'icon-ignore-placement': true,
    },
    paint: {
      'icon-opacity': 1,
    },
  },
  {
    id: MAPLIBRE_LAYER_IDS.locationCircle,
    type: 'circle',
    source: MAPLIBRE_SOURCE_IDS.locations,
    paint: {
      'circle-color': ['get', 'color'],
      'circle-radius': ['case', ['==', ['get', 'kind'], 'photo'], 17, 12],
      'circle-stroke-color': '#ffffff',
      'circle-stroke-width': 3,
    },
  },
];
