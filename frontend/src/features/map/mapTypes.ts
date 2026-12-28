export type MapRenderer = 'google' | 'maplibre';

export type MapCachePolicy =
  | 'provider-managed'
  | 'http-only'
  | 'runtime-current-view'
  | 'self-hosted-warmable';

export type MapAttribution = {
  label: string;
  url?: string;
};

export type GoogleMapProvider = {
  id: string;
  label: string;
  renderer: 'google';
  mapType: 'roadmap' | 'satellite' | 'hybrid' | 'terrain';
  renderingType?: 'vector' | 'raster';
  mapId?: string;
  minZoom?: number;
  maxZoom?: number;
  attribution: MapAttribution[];
  cachePolicy: 'provider-managed';
};

export type MapLibreStyleSource = {
  kind: 'style';
  styleUrl: string;
};

export type MapLibreRasterSource = {
  kind: 'raster-xyz';
  tiles: string[];
  tileSize: 256 | 512;
  scheme?: 'xyz' | 'tms';
};

export type MapLibrePmtilesSource = {
  kind: 'pmtiles';
  url: string;
  tileType: 'vector' | 'raster';
  styleUrl?: string;
  tileSize?: 256 | 512;
};

export type MapLibreMapProvider = {
  id: string;
  label: string;
  renderer: 'maplibre';
  source: MapLibreStyleSource | MapLibreRasterSource | MapLibrePmtilesSource;
  minZoom?: number;
  maxZoom?: number;
  bounds?: [number, number, number, number];
  attribution: MapAttribution[];
  cachePolicy: Exclude<MapCachePolicy, 'provider-managed'>;
  credential?: 'stadia';
  allowedOrigins?: string[];
};

export type MapProvider = GoogleMapProvider | MapLibreMapProvider;

export type MapProviderDocument = {
  version: 1;
  defaultProviderId?: string;
  providers: MapProvider[];
};

export type MapProviderCatalog = {
  version: 1;
  defaultProviderId: string;
  providers: MapProvider[];
  activeProvider: MapProvider;
};

export type CameraState = {
  lat: number;
  lng: number;
  zoom?: number;
  bearing?: number;
  pitch?: number;
};

export type CameraIntent = CameraState & {
  id: number;
  reason: 'active-stop' | 'explicit-target' | 'gps' | 'initial';
};

export type CameraTransition = {
  mode: 'jump' | 'ease';
  duration: number;
  targetZoom: number;
  distanceKm: number;
};

export type MapPoint = {
  lat: number;
  lng: number;
};

export type MapClickPayload = {
  latlng: MapPoint;
  pixel: {
    x: number;
    y: number;
  };
};

export type MapRuntimeConfig = {
  googleMapsApiKey?: string;
  googleMapId?: string;
  stadiaApiKey?: string;
};
