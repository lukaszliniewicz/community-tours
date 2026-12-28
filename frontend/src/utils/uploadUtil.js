import { getApiConfig, renewNonce, SIGNED_OUT_MESSAGE } from '../api/client.js';
import { convertHeicToJpeg } from './heicUtils.js';
import { extractMediaMetadata } from './mediaMetadata.js';
import { __, sprintf } from '../i18n';

// The server's limits, checked here so people hear about them at once.
export const MAX_UPLOAD_BYTES = 64 * 1024 * 1024;
const MAX_IMAGE_PIXELS = 100_000_000;
// Wide enough for a phone panorama.
const MAX_IMAGE_SIDE = 16384;
export const MAX_BATCH_FILES = 200;
const UPLOAD_EXTENSIONS = /\.(jpe?g|png|gif|webp|mp4|mov|avi|webm)$/i;

const CHUNK_BYTES = 2 * 1024 * 1024;
const REQUEST_TIMEOUT_MS = 120_000;
const RETRY_DELAYS_SECONDS = [1, 2, 4, 8, 16, 30, 30, 30];
const MAX_WAIT_SECONDS = 15 * 60;

// Some systems give a video no type, so the name counts too.
export const isVideoFile = (file) => (
    String(file.type || '').startsWith('video/') || /\.(mp4|mov|avi|webm)$/i.test(file.name || '')
);

/** Why this file cannot be uploaded, or an empty string. */
export const checkUploadFile = (file) => {
    if (!UPLOAD_EXTENSIONS.test(file.name || '')) return __('This type of file cannot be added. Use a photo or a video.');
    if (!file.size) return __('This file is empty.');
    if (file.size > MAX_UPLOAD_BYTES) return __('Too large. The limit is 64 MB. Try a shorter video or a smaller photo.');
    return '';
};

export const checkPictureSize = ({ width, height }) => (
    width * height > MAX_IMAGE_PIXELS || Math.max(width, height) > MAX_IMAGE_SIDE
        ? __('This picture is too big. Save a smaller copy and add that.')
        : ''
);

export class UploadError extends Error {
    /** `fatal` means the other files would fail in the same way. */
    constructor(message, { status = 0, fatal = false } = {}) {
        super(message);
        this.name = 'UploadError';
        this.status = status;
        this.fatal = fatal;
    }
}

const cancelled = () => new UploadError(__('Upload cancelled.'));

const pause = (seconds, signal) => new Promise((resolve, reject) => {
    if (signal?.aborted) {
        reject(cancelled());
        return;
    }
    const stop = () => {
        clearTimeout(timer);
        reject(cancelled());
    };
    const timer = setTimeout(() => {
        signal?.removeEventListener('abort', stop);
        resolve();
    }, seconds * 1000);
    signal?.addEventListener('abort', stop, { once: true });
});

const newUploadId = () => `${Date.now()}${Math.random().toString(36).substring(2)}`;

// Trying the same file again continues where it stopped.
const uploadIds = new WeakMap();

const postChunk = async (body, signal) => {
    const { apiUrl, nonce, shareToken } = getApiConfig();
    const controller = new AbortController();
    const abort = () => controller.abort();
    const timer = setTimeout(abort, REQUEST_TIMEOUT_MS);
    signal?.addEventListener('abort', abort, { once: true });
    try {
        const response = await fetch(`${apiUrl}upload`, {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: {
                ...(nonce ? { 'X-WP-Nonce': nonce } : {}),
                ...(shareToken ? { 'X-Community-Tour-Token': shareToken } : {})
            },
            signal: controller.signal
        });
        const data = await response.json().catch(() => null);
        return { status: response.status, ok: response.ok, data, retryAfter: response.headers.get('Retry-After') };
    } catch {
        // No answer: the connection dropped or the request timed out.
        return { status: 0, ok: false, data: null, retryAfter: null };
    } finally {
        clearTimeout(timer);
        signal?.removeEventListener('abort', abort);
    }
};

const describeFailure = ({ status, data }) => {
    if (status === 401 || data?.code === 'rest_cookie_invalid_nonce') {
        return SIGNED_OUT_MESSAGE;
    }
    if (status === 0) return __('No connection. Try again when you are back online.');
    return data?.message || sprintf(__('The site could not save this file (error %s). Try again.'), status);
};

const failure = (response) => new UploadError(describeFailure(response), {
    status: response.status,
    fatal: [401, 403, 507].includes(response.status)
});

/**
 * Upload one file in chunks. Temporary problems are waited out, and a chunk the
 * server already has is skipped. `onProgress` receives 0 to 100.
 */
export const uploadFileChunked = async (sourceFile, tourId, onProgress, options = {}) => {
    const { signal } = options;
    const metadata = options.metadata || await extractMediaMetadata(sourceFile, options.tourTimeZone || 'UTC');
    const file = await convertHeicToJpeg(sourceFile);
    const totalChunks = Math.ceil(file.size / CHUNK_BYTES);
    let uploadId = options.uploadId || uploadIds.get(sourceFile) || newUploadId();
    uploadIds.set(sourceFile, uploadId);

    let index = 0;
    let furthest = 0;
    let attempt = 0;
    let waits = 0;
    let repositions = 0;
    let restarted = false;
    let renewed = false;

    for (;;) {
        if (signal?.aborted) throw cancelled();

        const body = new FormData();
        body.append('file', file.slice(index * CHUNK_BYTES, (index + 1) * CHUNK_BYTES), file.name);
        body.append('file_name', file.name);
        body.append('chunk_index', String(index));
        body.append('total_chunks', String(totalChunks));
        body.append('upload_id', uploadId);
        body.append('tour_id', String(tourId || ''));
        body.append('file_size', String(file.size));
        body.append('metadata', JSON.stringify(metadata));

        const response = await postChunk(body, signal);
        if (signal?.aborted) throw cancelled();
        const { status, ok, data } = response;

        if (ok && data) {
            // Older servers answer the last chunk with the item and no `complete`.
            if (data.complete ?? Boolean(data.url)) {
                onProgress?.(100);
                const mimeType = data.mime_type || file.type;
                return {
                    ...metadata,
                    id: data.id || data.media_id,
                    media_id: data.media_id || data.id,
                    url: data.url,
                    thumb_url: data.thumb_url || data.url,
                    large_url: data.large_url || data.url,
                    mime_type: mimeType,
                    type: mimeType.startsWith('video/') ? 'video' : 'image',
                    caption: ''
                };
            }
            index = Math.min(data.next_index ?? index + 1, totalChunks - 1);
            if (index > furthest) {
                renewed = false;
                furthest = index;
                attempt = 0;
                waits = 0;
                onProgress?.(Math.round((index / totalChunks) * 100));
                continue;
            }
            // Sent again from an earlier point; do not go round for ever.
            if (++repositions > totalChunks + 5) throw failure(response);
            continue;
        }

        // A page that stays open overnight holds a token WordPress no longer takes.
        if (data?.code === 'rest_cookie_invalid_nonce' && !renewed && await renewNonce()) {
            renewed = true;
            continue;
        }

        const next = data?.data?.next_index;
        if (status === 409 && next !== undefined) {
            if (++repositions > totalChunks + 5) throw failure(response);
            index = Math.min(next, totalChunks - 1);
            furthest = Math.min(furthest, index);
            continue;
        }
        if (status === 409 && data?.code === 'upload_reservation_mismatch' && !restarted) {
            restarted = true;
            uploadId = newUploadId();
            uploadIds.set(sourceFile, uploadId);
            index = 0;
            furthest = 0;
            continue;
        }

        const busy = status === 429 || (status === 409 && data?.code === 'upload_busy');
        const temporary = busy || [0, 502, 503, 504].includes(status) || (status === 500 && attempt === 0);
        if (!temporary) throw failure(response);

        const asked = Number(response.retryAfter || data?.data?.retry_after) || 0;
        if (asked > MAX_WAIT_SECONDS) throw failure(response);
        // Being told to wait is not a failed attempt.
        if (!busy && attempt >= RETRY_DELAYS_SECONDS.length) throw failure(response);
        const step = busy ? waits++ : attempt++;
        const delay = asked || RETRY_DELAYS_SECONDS[Math.min(step, RETRY_DELAYS_SECONDS.length - 1)];
        await pause(delay, signal);
    }
};
