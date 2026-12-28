import { __, sprintf } from '../i18n'

// @ts-check

/**
 * @typedef {{
 *   apiUrl: string;
 *   nonce: string;
 *   shareToken: string;
 * }} ApiConfig
 *
 * @typedef {Omit<RequestInit, 'body'> & {
 *   body?: BodyInit | Record<string, unknown> | unknown[] | null;
 * }} ApiClientOptions
 *
 * @typedef {{
 *   signal?: AbortSignal;
 * }} ApiGetOptions
 */

/** @type {Map<string, Promise<unknown>>} */
const inFlightGetRequests = new Map();

const getPageData = () => window.communityTourData || window.communityTourAdminData || {};

/**
 * A page rendered for an anonymous visitor may come from a cache with a nonce
 * that has long expired, and WordPress refuses a request with a stale nonce
 * even where none is needed. WordPress prints booleans as '1' and ''.
 *
 * @param {Record<string, unknown>} data
 */
const isAnonymousPage = (data) => 'isLoggedIn' in data && !Number(data.isLoggedIn);

/** @returns {ApiConfig} */
export const getApiConfig = () => {
    const data = getPageData();
    return {
        apiUrl: typeof data.apiUrl === 'string' ? data.apiUrl : '',
        nonce: typeof data.nonce === 'string' && !isAnonymousPage(data) ? data.nonce : '',
        shareToken: typeof data.shareToken === 'string' ? data.shareToken : ''
    };
};

export const SIGNED_OUT_MESSAGE = __('You have been signed out. Sign in again in another tab, then come back here and try once more. What you wrote is still here.');

export class ApiError extends Error {
    /**
     * @param {string} message
     * @param {{ status?: number; code?: string; data?: unknown; requestId?: string }} [details]
     */
    constructor(message, { status = 0, code = '', data = null, requestId = '' } = {}) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.code = code;
        this.data = data;
        this.requestId = requestId;
    }
}

/**
 * Ask WordPress for a new REST nonce with the login cookie alone.
 *
 * @returns {Promise<string>} Empty when the visitor is signed out.
 */
const fetchFreshNonce = async () => {
    const data = getPageData();
    const siteUrl = typeof data.homeUrl === 'string' ? data.homeUrl : '/';
    try {
        const response = await fetch(`${siteUrl}wp-admin/admin-ajax.php?action=rest-nonce`, {
            credentials: 'same-origin',
            cache: 'no-store',
        });
        const nonce = response.ok ? (await response.text()).trim() : '';
        return /^[a-z0-9]{6,}$/i.test(nonce) ? nonce : '';
    } catch {
        return '';
    }
};

/** @type {Promise<string> | null} */
let nonceRenewal = null;

/** One renewal at a time, however many requests ask for it. */
export const renewNonce = async () => {
    nonceRenewal = nonceRenewal || fetchFreshNonce();
    try {
        const nonce = await nonceRenewal;
        if (nonce) getPageData().nonce = nonce;
        return nonce;
    } finally {
        nonceRenewal = null;
    }
};

/**
 * Only plain objects and arrays are serialized as JSON. Fetch-native body
 * types such as Blob, URLSearchParams, ArrayBuffer, and streams pass through.
 *
 * @param {unknown} value
 * @returns {value is Record<string, unknown> | unknown[]}
 */
const isJsonBody = (value) => (
    Array.isArray(value)
    || (
        value !== null
        && typeof value === 'object'
        && Object.getPrototypeOf(value) === Object.prototype
    )
);

/**
 * With plain permalinks the REST root already carries a query string.
 *
 * @param {string} apiUrl
 * @param {string} endpoint
 */
const buildRequestUrl = (apiUrl, endpoint) => {
    const cleanEndpoint = endpoint.startsWith('/') ? endpoint.slice(1) : endpoint;
    return apiUrl + (apiUrl.includes('?') ? cleanEndpoint.replace('?', '&') : cleanEndpoint);
};

/**
 * @param {Response} response
 * @returns {Promise<ApiError>}
 */
const readError = async (response) => {
    /** @type {{ message?: unknown; code?: unknown; data?: unknown }} */
    let body = {};
    try {
        body = (await response.json()) || {};
    } catch {
        // The server answered with something other than JSON.
    }
    return new ApiError(
        typeof body.message === 'string' && body.message
            ? body.message
            : sprintf(__('The server reported an error (%s). Please try again.'), response.status),
        {
            status: response.status,
            code: typeof body.code === 'string' ? body.code : '',
            data: body.data ?? null,
            requestId: response.headers.get('X-IARF-Request-ID') || '',
        },
    );
};

/**
 * The share token travels with every request, in a header so that REST URLs,
 * access logs, referrers and browser history never contain it. The server
 * decides what it allows.
 *
 * @param {string} endpoint
 * @param {ApiClientOptions} [options]
 * @returns {Promise<Response>}
 */
export const apiClient = async (endpoint, options = {}) => {
    const { apiUrl, shareToken } = getApiConfig();
    if (!apiUrl) throw new ApiError(__('API URL not configured'));

    const method = (options.method || 'GET').toUpperCase();
    const isRead = method === 'GET' || method === 'HEAD';
    if (!isRead && getPageData().isSavedCopy) {
        throw new ApiError(__('This is a saved copy of the tour, so nothing can be changed here. Open the tour again when you have a connection.'), { code: 'saved_copy' });
    }
    const headers = new Headers(options.headers);
    if (shareToken) headers.set('X-Community-Tour-Token', shareToken);

    let body = options.body;
    if (isJsonBody(body)) {
        headers.set('Content-Type', 'application/json');
        body = JSON.stringify(body);
    }

    /** @param {string} nonce */
    const send = async (nonce) => {
        if (nonce) headers.set('X-WP-Nonce', nonce);
        else headers.delete('X-WP-Nonce');
        try {
            return await fetch(buildRequestUrl(apiUrl, endpoint), { ...options, headers, body });
        } catch (error) {
            if (error instanceof Error && error.name === 'AbortError') throw error;
            throw new ApiError(__('The server could not be reached. Check your connection and try again.'), {
                code: 'network_error',
            });
        }
    };

    let response = await send(getApiConfig().nonce);
    let error = response.ok ? null : await readError(response);

    if (error?.code === 'rest_cookie_invalid_nonce') {
        const nonce = await renewNonce();
        if (!nonce && !isRead) {
            throw new ApiError(
                SIGNED_OUT_MESSAGE,
                { status: 401, code: 'signed_out' },
            );
        }
        response = await send(nonce);
        error = response.ok ? null : await readError(response);
    }
    if (error) throw error;

    // WordPress returns a current nonce with every authenticated answer, which
    // keeps a page that stays open for days signed in.
    const currentNonce = response.headers.get('X-WP-Nonce');
    if (currentNonce && getApiConfig().nonce) getPageData().nonce = currentNonce;

    // A read that started before this change may not include it.
    if (!isRead) inFlightGetRequests.clear();

    return response;
};

/**
 * @template T
 * @param {Response} response
 * @returns {Promise<T | null>}
 */
const readJsonResponse = async (response) => {
    const text = await response.text();
    return text ? /** @type {T} */ (JSON.parse(text)) : null;
};

/**
 * Concurrent identical GETs are coalesced. The entry is removed immediately
 * after settlement, so this is request deduplication rather than data caching.
 *
 * @template T
 * @param {string} endpoint
 * @param {ApiGetOptions} [options]
 * @returns {Promise<T | null>}
 */
export const apiGet = (endpoint, options = {}) => {
    if (options.signal) {
        return /** @type {Promise<T | null>} */ (
            apiClient(endpoint, { signal: options.signal }).then(readJsonResponse)
        );
    }

    const { apiUrl, nonce, shareToken } = getApiConfig();
    const requestKey = JSON.stringify([apiUrl, nonce, shareToken, endpoint]);
    const existingRequest = inFlightGetRequests.get(requestKey);
    if (existingRequest) {
        return /** @type {Promise<T | null>} */ (existingRequest);
    }

    const request = apiClient(endpoint).then(readJsonResponse);
    inFlightGetRequests.set(requestKey, request);
    const clearRequest = () => {
        if (inFlightGetRequests.get(requestKey) === request) {
            inFlightGetRequests.delete(requestKey);
        }
    };
    request.then(clearRequest, clearRequest);
    return /** @type {Promise<T | null>} */ (request);
};

/**
 * One page of a paginated list, with the server's word on whether more follow.
 *
 * @template T
 * @param {string} endpoint
 * @returns {Promise<{ data: T | null; hasMore: boolean }>}
 */
export const apiGetPage = async (endpoint) => {
    const response = await apiClient(endpoint);
    return {
        data: await readJsonResponse(response),
        hasMore: response.headers.get('X-Community-Tour-Has-More') === '1',
    };
};

/**
 * @template T
 * @param {string} endpoint
 * @param {Record<string, unknown> | unknown[] | FormData} data
 * @returns {Promise<T | null>}
 */
export const apiPost = async (endpoint, data) => {
    const res = await apiClient(endpoint, { method: 'POST', body: data });
    return readJsonResponse(res);
};

/**
 * @template T
 * @param {string} endpoint
 * @param {Record<string, unknown> | unknown[] | FormData} data
 * @returns {Promise<T | null>}
 */
export const apiPut = async (endpoint, data) => {
    const res = await apiClient(endpoint, { method: 'PUT', body: data });
    return readJsonResponse(res);
};

/**
 * @template T
 * @param {string} endpoint
 * @returns {Promise<T | null>}
 */
export const apiDelete = async (endpoint) => {
    const res = await apiClient(endpoint, { method: 'DELETE' });
    return readJsonResponse(res);
};

/**
 * Hands a file to the browser as a download, under a name every system accepts.
 *
 * @param {Blob} blob
 * @param {string} [suggestedName]
 * @returns {string}
 */
export const saveBlob = (blob, suggestedName) => {
    const forbiddenFilenameCharacters = '\\/:*?"<>|';
    const filename = Array.from(suggestedName || 'download', (character) => (
        character.charCodeAt(0) < 32 || forbiddenFilenameCharacters.includes(character) ? '_' : character
    )).join('').slice(0, 180) || 'download';
    const objectUrl = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = objectUrl;
    anchor.download = filename;
    anchor.style.display = 'none';
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
    return filename;
};

/**
 * Download an authenticated API response without putting the WordPress nonce
 * or tour share token in the URL.
 *
 * @param {string} endpoint
 * @param {{ fallbackFilename?: string }} [options]
 * @returns {Promise<string>}
 */
export const apiDownload = async (endpoint, options = {}) => {
    const response = await apiClient(endpoint);
    const blob = await response.blob();
    const disposition = response.headers.get('Content-Disposition') || '';
    const match = disposition.match(/filename="?([^";\r\n]+)"?/i);
    return saveBlob(blob, match?.[1] || options.fallbackFilename);
};
