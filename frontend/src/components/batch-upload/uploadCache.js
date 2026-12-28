// Remembers finished uploads in this browser until they are posted, so that a
// reload followed by adding the same photos again does not send them twice.
const KEY = 'ct-batch-uploads';
const KEEP_MS = 24 * 60 * 60 * 1000;

const read = () => {
    try {
        const stored = JSON.parse(window.localStorage.getItem(KEY)) || {};
        return Object.fromEntries(Object.entries(stored).filter(([, entry]) => entry.at > Date.now() - KEEP_MS));
    } catch {
        return {};
    }
};

const write = (entries) => {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(entries));
    } catch {
        // Storage is full or blocked; the upload is still held in the page.
    }
};

// The same file keeps the same id after a reload, so a part-finished upload
// carries on. FNV-1a over the fingerprint, twice with different seeds.
export const getUploadId = (fingerprint) => {
    if (!fingerprint) return undefined;
    const hash = (seed) => {
        let value = seed;
        for (const char of fingerprint) value = Math.imul(value ^ char.codePointAt(0), 16777619);
        return (value >>> 0).toString(36);
    };
    return `b${hash(2166136261)}x${hash(1099511628)}`;
};

// Per person: someone else on this device must not inherit these uploads.
const keyFor = (tourId, fingerprint) => `${window.communityTourData?.userId || 0}|${tourId}|${fingerprint}`;

export const recallUpload = (tourId, fingerprint) => (
    fingerprint ? read()[keyFor(tourId, fingerprint)]?.media || null : null
);

export const rememberUpload = (tourId, fingerprint, media) => {
    if (fingerprint) write({ ...read(), [keyFor(tourId, fingerprint)]: { media, at: Date.now() } });
};

export const forgetUploads = (tourId, fingerprints) => {
    const entries = read();
    fingerprints.forEach(fingerprint => delete entries[keyFor(tourId, fingerprint)]);
    write(entries);
};
