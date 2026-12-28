import { resolveMapProviderCatalog } from './providerRegistry';
import {
  preloadMapLibreCss,
  prewarmMapLibre,
} from './mapLibreRuntime';

let mapLibrePreload = null;
let googlePreload = null;

/**
 * Start the selected renderer download while itinerary data is still being
 * prepared. Failures remain non-fatal here; the mounted engine owns visible
 * retry and compatibility fallback behavior.
 */
export const preloadMapRuntime = (tourDetails, runtimeConfig) => {
  const provider = resolveMapProviderCatalog(
    tourDetails,
    'default',
    runtimeConfig,
  ).activeProvider;

  if (provider.renderer === 'google') {
    if (!runtimeConfig.googleMapsApiKey) return Promise.resolve();
    if (!googlePreload) {
      googlePreload = Promise.all([
        import('./GoogleTourMap'),
        import('../../hooks/useGoogleMapsScript').then(({ loadGoogleMapsLibrary }) => (
          loadGoogleMapsLibrary(runtimeConfig.googleMapsApiKey || '', 'maps')
        )),
      ]).catch((error) => {
        googlePreload = null;
        throw error;
      });
    }
    return googlePreload;
  }

  if (!mapLibrePreload) {
    mapLibrePreload = Promise.all([
      import('./MapLibreTourMap'),
      Promise.resolve().then(() => preloadMapLibreCss()),
      prewarmMapLibre(),
    ]).catch((error) => {
      mapLibrePreload = null;
      throw error;
    });
  }
  return mapLibrePreload;
};
