import { __ } from '../i18n'

const SCRIPT_ID = 'google-maps-script';
const CALLBACK_NAME = '__communityTourGoogleMapsInit';
const LOAD_TIMEOUT_MS = 15000;

let googleMapsPromise = null;
let requestedApiKey = '';

const isGoogleMapsReady = () => Boolean(
    window.google?.maps?.importLibrary
);

const waitForExistingScript = (script) => new Promise((resolve, reject) => {
    if (isGoogleMapsReady()) {
        resolve(true);
        return;
    }

    const startedAt = Date.now();
    const checkReady = () => {
        if (isGoogleMapsReady()) {
            cleanup();
            resolve(true);
        } else if (Date.now() - startedAt >= LOAD_TIMEOUT_MS) {
            cleanup();
            reject(new Error(__('Google Maps did not become ready before the timeout.')));
        }
    };
    const interval = window.setInterval(checkReady, 100);
    const handleError = () => {
        cleanup();
        reject(new Error(__('Google Maps failed to load.')));
    };
    const cleanup = () => {
        window.clearInterval(interval);
        script.removeEventListener('error', handleError);
    };

    script.addEventListener('error', handleError, { once: true });
    checkReady();
});

const loadGoogleMaps = (apiKey) => {
    if (isGoogleMapsReady()) return Promise.resolve(true);
    if (googleMapsPromise && requestedApiKey === apiKey) return googleMapsPromise;

    requestedApiKey = apiKey;
    const existingScript = document.getElementById(SCRIPT_ID);
    if (existingScript) {
        googleMapsPromise = waitForExistingScript(existingScript).catch((error) => {
            googleMapsPromise = null;
            throw error;
        });
        return googleMapsPromise;
    }

    googleMapsPromise = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        let timeoutId = null;

        const cleanup = () => {
            if (timeoutId !== null) window.clearTimeout(timeoutId);
            script.onerror = null;
            try {
                delete window[CALLBACK_NAME];
            } catch {
                window[CALLBACK_NAME] = undefined;
            }
        };
        const fail = (message) => {
            cleanup();
            googleMapsPromise = null;
            reject(new Error(message));
        };

        window[CALLBACK_NAME] = () => {
            cleanup();
            resolve(true);
        };

        const query = new URLSearchParams({
            key: apiKey,
            v: 'quarterly',
            loading: 'async',
            callback: CALLBACK_NAME,
        });
        script.id = SCRIPT_ID;
        script.src = `https://maps.googleapis.com/maps/api/js?${query.toString()}`;
        script.async = true;
        script.defer = true;
        script.referrerPolicy = 'strict-origin-when-cross-origin';
        script.onerror = () => {
            // A failed script never runs again, so the next attempt needs a new one.
            script.remove();
            fail(__('Google Maps failed to load.'));
        };
        timeoutId = window.setTimeout(
            () => fail(__('Google Maps did not become ready before the timeout.')),
            LOAD_TIMEOUT_MS,
        );
        document.head.appendChild(script);
    });

    return googleMapsPromise;
};

export async function loadGoogleMapsLibrary(apiKey, library = 'maps') {
    if (!apiKey) throw new Error(__('A Google Maps browser API key is required.'));
    await loadGoogleMaps(apiKey);
    return window.google.maps.importLibrary(library);
}
