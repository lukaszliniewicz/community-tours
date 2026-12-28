import maplibreCssUrl from 'maplibre-gl/dist/maplibre-gl.css?url';
import mapLibreWorkerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';

const MAPLIBRE_CSS_PRELOAD_ID = 'community-tour-maplibre-css-preload';
let mapLibreModulePromise = null;

export { maplibreCssUrl };

let webGl2Available = null;

export const hasWebGl2 = () => {
  if (webGl2Available === null) {
    const context = document.createElement('canvas').getContext('webgl2');
    webGl2Available = Boolean(context);
    // Browsers allow only a few contexts per page, so hand this one back.
    context?.getExtension('WEBGL_lose_context')?.loseContext();
  }
  return webGl2Available;
};

export const loadMapLibre = () => {
  if (!mapLibreModulePromise) {
    mapLibreModulePromise = import('maplibre-gl')
      .then((maplibregl) => {
        maplibregl.setWorkerUrl(mapLibreWorkerUrl);
        return maplibregl;
      })
      .catch((error) => {
        mapLibreModulePromise = null;
        throw error;
      });
  }
  return mapLibreModulePromise;
};

export const prewarmMapLibre = async () => {
  const maplibregl = await loadMapLibre();
  maplibregl.prewarm();
  return maplibregl;
};

export const preloadMapLibreCss = () => {
  if (
    typeof document === 'undefined'
    || document.getElementById(MAPLIBRE_CSS_PRELOAD_ID)
  ) return;
  const link = document.createElement('link');
  link.id = MAPLIBRE_CSS_PRELOAD_ID;
  link.rel = 'preload';
  link.as = 'style';
  link.href = maplibreCssUrl;
  document.head.appendChild(link);
};
