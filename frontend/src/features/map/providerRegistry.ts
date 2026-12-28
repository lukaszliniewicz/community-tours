import type {
  GoogleMapProvider,
  MapAttribution,
  MapLibreMapProvider,
  MapProvider,
  MapProviderCatalog,
  MapProviderDocument,
  MapRuntimeConfig,
} from './mapTypes';

const PROVIDER_ID_PATTERN = /^[a-z][a-z0-9_-]{0,63}$/;
const MAX_PROVIDERS = 24;
const STADIA_CREDENTIAL_ORIGINS = new Set([
  'https://tiles.stadiamaps.com',
]);
const getBaseOrigin = () => (
  typeof window !== 'undefined' && window.location?.origin
    ? window.location.origin
    : 'https://community-tour.invalid'
);

const OSM_ATTRIBUTION: MapAttribution[] = [
  { label: '© OpenStreetMap contributors', url: 'https://www.openstreetmap.org/copyright' },
];
const ESRI_ATTRIBUTION: MapAttribution[] = [
  { label: 'Powered by Esri', url: 'https://www.esri.com/' },
  { label: 'Source: Esri, Vantor, Earthstar Geographics, and the GIS User Community' },
];
const STADIA_ATTRIBUTION: MapAttribution[] = [
  { label: '© Stadia Maps', url: 'https://stadiamaps.com/' },
  { label: '© OpenMapTiles', url: 'https://openmaptiles.org/' },
  ...OSM_ATTRIBUTION,
];
const GOOGLE_ATTRIBUTION: MapAttribution[] = [
  { label: 'Google Maps', url: 'https://maps.google.com/' },
];

const GOOGLE_PRESETS: Record<string, GoogleMapProvider> = Object.freeze({
  google_roadmap: {
    id: 'google_roadmap',
    label: 'Google Roadmap',
    renderer: 'google',
    mapType: 'roadmap',
    renderingType: 'vector',
    attribution: GOOGLE_ATTRIBUTION,
    cachePolicy: 'provider-managed',
  },
  google_satellite: {
    id: 'google_satellite',
    label: 'Google Satellite',
    renderer: 'google',
    mapType: 'satellite',
    renderingType: 'vector',
    attribution: GOOGLE_ATTRIBUTION,
    cachePolicy: 'provider-managed',
  },
  google_hybrid: {
    id: 'google_hybrid',
    label: 'Google Hybrid',
    renderer: 'google',
    mapType: 'hybrid',
    renderingType: 'vector',
    attribution: GOOGLE_ATTRIBUTION,
    cachePolicy: 'provider-managed',
  },
  google_terrain: {
    id: 'google_terrain',
    label: 'Google Terrain',
    renderer: 'google',
    mapType: 'terrain',
    renderingType: 'vector',
    attribution: GOOGLE_ATTRIBUTION,
    cachePolicy: 'provider-managed',
  },
});

const MAPLIBRE_PRESETS: Record<string, MapLibreMapProvider> = Object.freeze({
  osm: {
    id: 'osm',
    label: 'OpenStreetMap',
    renderer: 'maplibre',
    source: {
      kind: 'raster-xyz',
      tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
      tileSize: 256,
    },
    maxZoom: 19,
    attribution: OSM_ATTRIBUTION,
    cachePolicy: 'runtime-current-view',
    allowedOrigins: ['https://tile.openstreetmap.org'],
  },
  esri_satellite: {
    id: 'esri_satellite',
    label: 'Esri Satellite',
    renderer: 'maplibre',
    source: {
      kind: 'raster-xyz',
      tiles: [
        'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
      ],
      tileSize: 256,
    },
    maxZoom: 19,
    attribution: ESRI_ATTRIBUTION,
    cachePolicy: 'http-only',
    allowedOrigins: ['https://server.arcgisonline.com'],
  },
});

const replaceTemplateTokens = (value: string) => value
  .replaceAll('{s}', 'a')
  .replaceAll('{z}', '0')
  .replaceAll('{x}', '0')
  .replaceAll('{y}', '0')
  .replaceAll('{r}', '')
  .replaceAll('{quadkey}', '0');

const safeUrl = (value: unknown): string | null => {
  if (typeof value !== 'string' || !value.trim()) return null;
  const candidate = value.trim();
  try {
    const baseOrigin = getBaseOrigin();
    const parsed = new URL(replaceTemplateTokens(candidate), baseOrigin);
    if (parsed.protocol !== 'https:' && parsed.origin !== baseOrigin) return null;
    return candidate;
  } catch {
    return null;
  }
};

/** Since September 2026 CARTO answers picture tile requests without a key with a notice. */
const isKeylessCartoTile = (template: string) => {
  try {
    const url = new URL(replaceTemplateTokens(template), getBaseOrigin());
    return url.hostname.endsWith('.basemaps.cartocdn.com') && !url.search;
  } catch {
    return false;
  }
};

const originFromUrl = (value: string): string | null => {
  try {
    return new URL(replaceTemplateTokens(value), getBaseOrigin()).origin;
  } catch {
    return null;
  }
};

const normalizeAttribution = (value: unknown): MapAttribution[] => {
  if (!Array.isArray(value)) return [];
  return value.slice(0, 12).flatMap((entry) => {
    if (!entry || typeof entry !== 'object') return [];
    const record = entry as Record<string, unknown>;
    const label = typeof record.label === 'string' ? record.label.trim().slice(0, 240) : '';
    if (!label) return [];
    const url = safeUrl(record.url);
    return [{ label, ...(url ? { url } : {}) }];
  });
};

const clampZoom = (value: unknown): number | undefined => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? Math.max(0, Math.min(24, parsed)) : undefined;
};

const normalizeBounds = (value: unknown): [number, number, number, number] | undefined => {
  if (!Array.isArray(value) || value.length !== 4) return undefined;
  const bounds = value.map(Number);
  if (!bounds.every(Number.isFinite)) return undefined;
  const [west, south, east, north] = bounds;
  if (west < -180 || east > 180 || south < -90 || north > 90 || west >= east || south >= north) {
    return undefined;
  }
  return [west, south, east, north];
};

const normalizeProvider = (value: unknown): MapProvider | null => {
  if (!value || typeof value !== 'object') return null;
  const record = value as Record<string, unknown>;
  const id = typeof record.id === 'string' ? record.id.trim() : '';
  const label = typeof record.label === 'string' ? record.label.trim().slice(0, 120) : '';
  if (!PROVIDER_ID_PATTERN.test(id) || !label) return null;

  if (record.renderer === 'google') {
    const mapType = String(record.mapType || '');
    if (!['roadmap', 'satellite', 'hybrid', 'terrain'].includes(mapType)) return null;
    const renderingType = record.renderingType === 'vector' || record.renderingType === 'raster'
      ? record.renderingType
      : undefined;
    return {
      id,
      label,
      renderer: 'google',
      mapType: mapType as GoogleMapProvider['mapType'],
      ...(renderingType ? { renderingType } : {}),
      ...(typeof record.mapId === 'string' && record.mapId.trim()
        ? { mapId: record.mapId.trim().slice(0, 120) }
        : {}),
      ...(clampZoom(record.minZoom) !== undefined ? { minZoom: clampZoom(record.minZoom) } : {}),
      ...(clampZoom(record.maxZoom) !== undefined ? { maxZoom: clampZoom(record.maxZoom) } : {}),
      attribution: normalizeAttribution(record.attribution).length
        ? normalizeAttribution(record.attribution)
        : GOOGLE_ATTRIBUTION,
      cachePolicy: 'provider-managed',
    };
  }

  if (record.renderer !== 'maplibre' || !record.source || typeof record.source !== 'object') {
    return null;
  }
  const sourceRecord = record.source as Record<string, unknown>;
  let source: MapLibreMapProvider['source'];
  const sourceUrls: string[] = [];

  if (sourceRecord.kind === 'style') {
    const styleUrl = safeUrl(sourceRecord.styleUrl);
    if (!styleUrl) return null;
    source = { kind: 'style', styleUrl };
    sourceUrls.push(styleUrl);
  } else if (sourceRecord.kind === 'raster-xyz') {
    const tiles = Array.isArray(sourceRecord.tiles)
      ? sourceRecord.tiles.slice(0, 8).map(safeUrl)
        .filter((item): item is string => Boolean(item) && !isKeylessCartoTile(String(item)))
      : [];
    if (!tiles.length) return null;
    source = {
      kind: 'raster-xyz',
      tiles,
      tileSize: Number(sourceRecord.tileSize) === 512 ? 512 : 256,
      ...(sourceRecord.scheme === 'tms' ? { scheme: 'tms' as const } : {}),
    };
    sourceUrls.push(...tiles);
  } else if (sourceRecord.kind === 'pmtiles') {
    const url = safeUrl(sourceRecord.url);
    const tileType = sourceRecord.tileType === 'vector' ? 'vector' : 'raster';
    const styleUrl = safeUrl(sourceRecord.styleUrl);
    if (!url || (tileType === 'vector' && !styleUrl)) return null;
    source = {
      kind: 'pmtiles',
      url,
      tileType,
      ...(styleUrl ? { styleUrl } : {}),
      tileSize: Number(sourceRecord.tileSize) === 512 ? 512 : 256,
    };
    sourceUrls.push(url, ...(styleUrl ? [styleUrl] : []));
  } else {
    return null;
  }

  const cachePolicy = (
    record.cachePolicy === 'self-hosted-warmable'
    || record.cachePolicy === 'runtime-current-view'
    || record.cachePolicy === 'http-only'
  ) ? record.cachePolicy : 'http-only';
  const configuredOrigins = Array.isArray(record.allowedOrigins)
    ? record.allowedOrigins.flatMap((origin) => {
      const safe = safeUrl(origin);
      const parsedOrigin = safe ? originFromUrl(safe) : null;
      return parsedOrigin ? [parsedOrigin] : [];
    })
    : [];
  const derivedOrigins = sourceUrls.map(originFromUrl).filter((origin): origin is string => Boolean(origin));

  return {
    id,
    label,
    renderer: 'maplibre',
    source,
    ...(clampZoom(record.minZoom) !== undefined ? { minZoom: clampZoom(record.minZoom) } : {}),
    ...(clampZoom(record.maxZoom) !== undefined ? { maxZoom: clampZoom(record.maxZoom) } : {}),
    ...(normalizeBounds(record.bounds) ? { bounds: normalizeBounds(record.bounds) } : {}),
    attribution: normalizeAttribution(record.attribution),
    cachePolicy,
    ...(record.credential === 'stadia' ? { credential: 'stadia' as const } : {}),
    allowedOrigins: Array.from(new Set([...configuredOrigins, ...derivedOrigins])),
  };
};

const parseProviderDocument = (value: unknown): MapProviderDocument | null => {
  if (!value) return null;
  let parsed: unknown = value;
  if (typeof value === 'string') {
    try {
      parsed = JSON.parse(value);
    } catch {
      return null;
    }
  }
  if (!parsed || typeof parsed !== 'object') return null;
  const record = parsed as Record<string, unknown>;
  if (Number(record.version) !== 1 || !Array.isArray(record.providers)) return null;
  const providers = record.providers
    .slice(0, MAX_PROVIDERS)
    .map(normalizeProvider)
    .filter((provider): provider is MapProvider => Boolean(provider));
  if (!providers.length) return null;
  const uniqueProviders = Array.from(new Map(providers.map((provider) => [provider.id, provider])).values());
  const requestedDefault = typeof record.defaultProviderId === 'string'
    ? record.defaultProviderId
    : undefined;
  return {
    version: 1,
    providers: uniqueProviders,
    ...(requestedDefault && uniqueProviders.some((provider) => provider.id === requestedDefault)
      ? { defaultProviderId: requestedDefault }
      : {}),
  };
};

const labelFromUrl = (url: string) => {
  try {
    return new URL(replaceTemplateTokens(url), getBaseOrigin()).hostname || 'Custom Map';
  } catch {
    return 'Custom Map';
  }
};

const legacyDefaultProvider = (tileUrlValue: unknown): MapProvider => {
  if (typeof tileUrlValue !== 'string' || !tileUrlValue.trim()) {
    return { ...MAPLIBRE_PRESETS.osm, id: 'default' };
  }
  const tileUrl = tileUrlValue.trim();

  if (tileUrl.startsWith('google:')) {
    const mapType = tileUrl.slice('google:'.length);
    const preset = GOOGLE_PRESETS[`google_${mapType}`] || GOOGLE_PRESETS.google_roadmap;
    return { ...preset, id: 'default', label: preset.label };
  }

  const knownRaster = Object.values(MAPLIBRE_PRESETS).find((provider) => (
    provider.source.kind === 'raster-xyz'
    && provider.source.tiles.some((url) => url === tileUrl)
  ));
  if (knownRaster) return { ...knownRaster, id: 'default', label: knownRaster.label };

  if (/\.pmtiles(?:$|[?#])/i.test(tileUrl)) {
    const safePmtilesUrl = safeUrl(tileUrl);
    if (!safePmtilesUrl) return { ...MAPLIBRE_PRESETS.osm, id: 'default' };
    return {
      id: 'default',
      label: `${labelFromUrl(tileUrl)} raster`,
      renderer: 'maplibre',
      source: {
        kind: 'pmtiles',
        url: safePmtilesUrl,
        tileType: 'raster',
        tileSize: 256,
      },
      attribution: [],
      cachePolicy: 'self-hosted-warmable',
      allowedOrigins: [originFromUrl(tileUrl)].filter((origin): origin is string => Boolean(origin)),
    };
  }

  const safe = safeUrl(tileUrl);
  const looksLikeRaster = /\{z\}.*\{x\}.*\{y\}|\{z\}.*\{y\}.*\{x\}/i.test(tileUrl);
  if (looksLikeRaster && isKeylessCartoTile(tileUrl)) return { ...MAPLIBRE_PRESETS.osm, id: 'default' };
  if (safe && looksLikeRaster) {
    return {
      id: 'default',
      label: labelFromUrl(tileUrl),
      renderer: 'maplibre',
      source: { kind: 'raster-xyz', tiles: [safe], tileSize: 256 },
      maxZoom: 19,
      attribution: [],
      cachePolicy: 'http-only',
      allowedOrigins: [originFromUrl(safe)].filter((origin): origin is string => Boolean(origin)),
    };
  }

  if (!safe) return { ...MAPLIBRE_PRESETS.osm, id: 'default' };
  return {
    id: 'default',
    label: labelFromUrl(tileUrl),
    renderer: 'maplibre',
    source: { kind: 'style', styleUrl: safe },
    attribution: tileUrl.includes('stadiamaps.com') ? STADIA_ATTRIBUTION : [],
    cachePolicy: 'http-only',
    ...(tileUrl.includes('stadiamaps.com') ? { credential: 'stadia' as const } : {}),
    allowedOrigins: [originFromUrl(safe)]
      .filter((origin): origin is string => Boolean(origin)),
  };
};

const parseLayerIds = (value: unknown) => (
  typeof value === 'string'
    ? Array.from(new Set(value.split(',').map((item) => item.trim()).filter(Boolean)))
    : []
);

export const resolveMapProviderCatalog = (
  tourDetails: Record<string, unknown> | null | undefined,
  activeLayer = 'default',
  runtimeConfig: MapRuntimeConfig = {},
): MapProviderCatalog => {
  const document = parseProviderDocument(tourDetails?.map_provider_config);
  const providers = document
    ? [...document.providers]
    : [legacyDefaultProvider(tourDetails?.map_tile_url)];

  const defaultProviderId = document?.defaultProviderId || providers[0]?.id || 'default';
  const legacyLayerIds = parseLayerIds(tourDetails?.available_map_layers);
  for (const layerId of legacyLayerIds) {
    const preset = GOOGLE_PRESETS[layerId] || MAPLIBRE_PRESETS[layerId];
    if (preset && !providers.some((provider) => provider.id === preset.id)) {
      providers.push({ ...preset });
    }
  }

  const requestedId = activeLayer === 'default' ? defaultProviderId : activeLayer;
  let activeProvider = providers.find((provider) => provider.id === requestedId)
    || providers.find((provider) => provider.id === defaultProviderId)
    || providers[0];

  if (!activeProvider) {
    activeProvider = { ...MAPLIBRE_PRESETS.osm, id: 'default' };
    providers.push(activeProvider);
  }

  if (activeProvider.renderer === 'google' && !activeProvider.mapId && runtimeConfig.googleMapId) {
    activeProvider = { ...activeProvider, mapId: runtimeConfig.googleMapId };
  }

  return {
    version: 1,
    defaultProviderId,
    providers,
    activeProvider,
  };
};

export const getProviderRequestUrl = (
  provider: MapProvider,
  url: string,
  runtimeConfig: MapRuntimeConfig,
): string => {
  if (provider.renderer !== 'maplibre' || provider.credential !== 'stadia') return url;
  if (!runtimeConfig.stadiaApiKey) return url;
  try {
    const parsed = new URL(url, getBaseOrigin());
    // Never let editable provider metadata choose where a browser credential is
    // sent. `allowedOrigins` is descriptive; secret-bearing origins are fixed
    // by the application.
    if (parsed.protocol !== 'https:' || !STADIA_CREDENTIAL_ORIGINS.has(parsed.origin)) {
      return url;
    }
    if (!parsed.searchParams.has('api_key')) {
      parsed.searchParams.set('api_key', runtimeConfig.stadiaApiKey);
    }
    return parsed.toString();
  } catch {
    return url;
  }
};

/**
 * Tile services such as OpenStreetMap refuse requests that do not say which site
 * they come from. Send the site's origin only: the page address may hold a share token.
 */
export const toMapRequest = (url: string) => ({ url, referrerPolicy: 'strict-origin' as const });
