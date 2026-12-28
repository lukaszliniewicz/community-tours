import { STOP_ARCHETYPES } from '../../utils/tourUtils.js';
import { __, sprintf } from '../../i18n';

const DEFAULT_ENABLED_VIEWS = Object.freeze(['timeline', 'stories', 'map-only']);

export const MAP_LAYER_LABELS = Object.freeze({
  osm: 'OpenStreetMap',
  esri_satellite: __('Esri Satellite'),
  google_roadmap: __('Google Roadmap'),
  google_satellite: __('Google Satellite'),
  google_hybrid: __('Google Hybrid'),
  google_terrain: __('Google Terrain'),
});

export const normalizeViewName = (view = '') => (
  view === 'sidebar' ? 'timeline' : view
);

const uniqueNonEmpty = (values) => Array.from(new Set(values.filter(Boolean)));

export const getEnabledViews = (tourDetails) => {
  if (!tourDetails?.enabled_views) return [...DEFAULT_ENABLED_VIEWS];

  return uniqueNonEmpty(
    String(tourDetails.enabled_views)
      .split(',')
      .map((view) => normalizeViewName(view.trim())),
  );
};

export const chooseInitialView = ({
  tourDetails,
  isMobile,
  savedPreference = '',
}) => {
  const enabledViews = getEnabledViews(tourDetails);
  const firstEnabled = enabledViews[0] || 'timeline';
  const normalizedPreference = normalizeViewName(savedPreference);

  if (normalizedPreference && enabledViews.includes(normalizedPreference)) {
    return normalizedPreference;
  }

  const candidates = [
    isMobile ? (tourDetails?.mobile_default_view || 'map-only') : '',
    tourDetails?.default_view,
    'timeline',
    'map-only',
  ];

  return candidates
    .map((view) => normalizeViewName(view || ''))
    .find((view) => view && enabledViews.includes(view)) || firstEnabled;
};

export const getMapLayerOptions = (tourDetails) => {
  let providerDocument = null;
  try {
    providerDocument = typeof tourDetails?.map_provider_config === 'string'
      ? JSON.parse(tourDetails.map_provider_config)
      : tourDetails?.map_provider_config;
  } catch {
    providerDocument = null;
  }
  if (
    providerDocument?.version === 1
    && Array.isArray(providerDocument.providers)
    && providerDocument.providers.length > 0
  ) {
    const providers = providerDocument.providers
      .filter((provider) => (
        provider
        && typeof provider.id === 'string'
        && typeof provider.label === 'string'
      ));
    const defaultProviderId = providers.some(
      (provider) => provider.id === providerDocument.defaultProviderId,
    )
      ? providerDocument.defaultProviderId
      : providers[0]?.id;
    const availableProviders = providers.filter(
      (provider) => provider.id !== defaultProviderId,
    );
    return {
      availableLayers: availableProviders.map((provider) => provider.id),
      options: [
        {
          id: 'default',
          label: providers.find((provider) => provider.id === defaultProviderId)?.label
            ? sprintf(__('Default · %s'), providers.find((provider) => provider.id === defaultProviderId).label)
            : __('Default Map'),
        },
        ...availableProviders.map((provider) => ({
          id: provider.id,
          label: provider.label,
        })),
      ],
    };
  }

  const availableLayers = tourDetails?.available_map_layers
    ? uniqueNonEmpty(
      String(tourDetails.available_map_layers)
        .split(',')
        .map((layer) => layer.trim())
        .filter((layer) => layer !== 'default'),
    )
    : [];

  return {
    availableLayers,
    options: [
      { id: 'default', label: __('Default Map') },
      ...availableLayers.map((layer) => ({
        id: layer,
        label: MAP_LAYER_LABELS[layer] || layer,
      })),
    ],
  };
};

export const getMapLayerLabel = (activeMapLayer, options) => (
  options.find((layer) => layer.id === activeMapLayer)?.label
  || MAP_LAYER_LABELS[activeMapLayer]
  || __('Default Map')
);

/** The kinds of stop a reader can narrow the tour to, in the organiser's own words where there are any. */
export const getStopFilterOptions = (tourDetails) => [
  { id: 'all', label: __('All stops'), icon: 'route' },
  { id: 'highlights', label: __('Highlights'), icon: 'star' },
  ...Object.entries(STOP_ARCHETYPES).map(([id, { defaultLabel, icon }]) => ({
    id,
    icon,
    label: tourDetails?.stop_type_labels?.[id] || defaultLabel,
  })),
];

export const buildTourDocsUrl = ({
  tourDetails,
  accessLinkToken = '',
  helpPageUrl,
  currentUrl,
}) => {
  const url = new URL(tourDetails?.docs_url || helpPageUrl, currentUrl);

  if (!tourDetails?.docs_url) {
    url.searchParams.set('tour', String(tourDetails?.id || ''));
  }
  if (accessLinkToken && url.origin === new URL(currentUrl).origin) {
    url.searchParams.set('token', accessLinkToken);
  }

  return url.toString();
};

/** Matches the server: a document without a visibility is public. */
export const getVisibleDocuments = (tourDetails, isLoggedIn) => (
  (tourDetails?.documents || []).filter((document) => (
    document?.url && (isLoggedIn || (document.visibility || 'public') === 'public')
  ))
);
