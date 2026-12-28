export const stripHtml = (value = '') => {
    const text = String(value || '')
        .replace(/<style[\s\S]*?<\/style>/gi, ' ')
        .replace(/<script[\s\S]*?<\/script>/gi, ' ')
        // No space where only the style changes: "<b>Women</b>, too".
        .replace(/<\/?(?:a|b|code|em|i|mark|s|small|span|strong|sub|sup|u)(?:\s[^>]*)?>/gi, '')
        .replace(/<[^>]+>/g, ' ')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&amp;/gi, '&')
        .replace(/&quot;/gi, '"')
        .replace(/&#39;/gi, "'")
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>');

    return text.replace(/\s+/g, ' ').trim();
};

const getUrlPath = (url) => {
    const clean = String(url || '').trim();
    if (!clean) return '';

    try {
        const parsed = new URL(clean, window.location.href);
        parsed.hash = '';
        parsed.search = '';
        return `${parsed.host}${parsed.pathname}`;
    } catch (e) {
        return clean.split('#')[0].split('?')[0];
    }
};

// The plugin's own addresses are signed and differ by size, and without pretty
// permalinks the photo is named in the query, so there the id is the key.
const PROTECTED_MEDIA_ROUTE = /community-tour\/v1\/media\/(\d+)(?:\/|$|[?&#])/;

export const canonicalMediaKey = (url) => {
    const mediaId = String(url || '').replace(/%2F/gi, '/').match(PROTECTED_MEDIA_ROUTE)?.[1];
    if (mediaId) return `media:${mediaId}`;

    const path = getUrlPath(url).replace(/\\/g, '/').replace(/\/+/g, '/').replace(/\/$/, '').toLowerCase();
    return path.replace(/-(thumb|large|card|hero)(\.[a-z0-9]+)$/i, '$2');
};

export const isVideoUrl = (url = '') => /\.(mp4|webm|mov|m4v|avi|ogg)(\?|#|$)/i.test(String(url));

export const getMediaType = (media = {}) => {
    if (media.type) return media.type;
    if (media.mime_type) return media.mime_type.startsWith('video/') ? 'video' : 'image';
    return isVideoUrl(media.url || media.file_url || '') ? 'video' : 'image';
};

export const normalizeMediaItem = (media) => {
    if (!media) return null;
    const item = typeof media === 'string' ? { url: media } : media;
    const url = String(item.url || item.file_url || '').trim();
    if (!url) return null;

    return {
        ...item,
        url,
        thumb_url: item.thumb_url || '',
        large_url: item.large_url || '',
        card_url: item.card_url || '',
        hero_url: item.hero_url || '',
        derivative_status: item.derivative_status || '',
        type: getMediaType({ ...item, url }),
        caption: item.caption || ''
    };
};

const mediaRichness = (item = {}) => [
    item.url,
    item.large_url,
    item.thumb_url,
    item.card_url,
    item.hero_url,
    item.poster_url,
    item.attribution || item.caption,
    item.annotations
].filter(Boolean).length;

const mergeMediaItems = (base, incoming) => ({
    ...(mediaRichness(incoming) >= mediaRichness(base) ? base : incoming),
    ...(mediaRichness(incoming) >= mediaRichness(base) ? incoming : base),
    url: (mediaRichness(incoming) >= mediaRichness(base) ? incoming.url : base.url) || base.url || incoming.url,
    thumb_url: (mediaRichness(incoming) >= mediaRichness(base) ? incoming.thumb_url : base.thumb_url) || base.thumb_url || incoming.thumb_url || '',
    large_url: (mediaRichness(incoming) >= mediaRichness(base) ? incoming.large_url : base.large_url) || base.large_url || incoming.large_url || '',
    card_url: (mediaRichness(incoming) >= mediaRichness(base) ? incoming.card_url : base.card_url) || base.card_url || incoming.card_url || '',
    hero_url: (mediaRichness(incoming) >= mediaRichness(base) ? incoming.hero_url : base.hero_url) || base.hero_url || incoming.hero_url || '',
    derivative_status: incoming.derivative_status || base.derivative_status || '',
    caption: incoming.caption || base.caption || '',
    annotations: incoming.annotations || base.annotations || null,
    type: incoming.type || base.type || 'image',
    __gallerySource: [base.__gallerySource, incoming.__gallerySource].includes('cover') && [base.__gallerySource, incoming.__gallerySource].includes('media')
        ? 'both'
        : (incoming.__gallerySource || base.__gallerySource),
    __coverUrl: base.__coverUrl || incoming.__coverUrl || '',
});

export const uniqueMediaItems = (items = []) => {
    const seen = new Map();

    items.forEach(raw => {
        const item = normalizeMediaItem(raw);
        if (!item) return;
        const key = canonicalMediaKey(item.large_url || item.url);
        if (!key) return;
        seen.set(key, seen.has(key) ? mergeMediaItems(seen.get(key), item) : item);
    });

    return Array.from(seen.values());
};

export const isSameMedia = (first, second) => {
    if (first?.media_id && second?.media_id) return String(first.media_id) === String(second.media_id);
    const key = canonicalMediaKey(first?.url);
    return key !== '' && key === canonicalMediaKey(second?.url);
};

export const splitImageUrls = (value = '') => String(value || '')
    .split(',')
    .map(url => url.trim())
    .filter(Boolean);

export const stopCoverMedia = (stop = {}) => {
    const coverItems = Array.isArray(stop.cover_media) && stop.cover_media.length > 0
        ? stop.cover_media
        : splitImageUrls(stop.image || stop.image_url).map(url => ({
            url,
            large_url: url,
            card_url: url,
            hero_url: url,
            type: isVideoUrl(url) ? 'video' : 'image',
            caption: stop.title || '',
        }));

    return coverItems.map(item => ({
        ...item,
        __gallerySource: 'cover',
        __coverUrl: item.url || item.large_url || item.hero_url || ''
    }));
};

export const getStopGalleryMedia = (stop = {}) => uniqueMediaItems([
    ...stopCoverMedia(stop),
    ...((Array.isArray(stop.media) ? stop.media : []) || []).map(item => ({
        ...item,
        __gallerySource: 'media'
    }))
]);

export const getStoryMedia = (story = {}) => uniqueMediaItems(
    story.media && story.media.length
        ? story.media
        : (story.photo_url ? [{ url: story.photo_url, type: 'image' }] : [])
);

export const getMediaDisplayUrl = (media = {}, profile = 'large') => {
    const item = normalizeMediaItem(media);
    if (!item) return '';

    if (item.type === 'video') {
        return item.poster_url || item.thumb_url || item.card_url || item.large_url || item.hero_url || item.url;
    }

    if (profile === 'thumb') {
        return item.thumb_url || item.card_url || item.large_url || item.hero_url || item.url;
    }
    if (profile === 'card') {
        return item.card_url || item.large_url || item.thumb_url || item.hero_url || item.url;
    }
    if (profile === 'hero') {
        return item.hero_url || item.large_url || item.card_url || item.thumb_url || item.url;
    }
    if (profile === 'original') {
        return item.url || item.large_url || item.hero_url || item.card_url || item.thumb_url;
    }

    return item.large_url || item.hero_url || item.card_url || item.thumb_url || item.url;
};

export const getThumbUrl = (media = {}) => {
    const item = normalizeMediaItem(media);
    if (!item) return '';
    return getMediaDisplayUrl(item, 'thumb');
};

export const getLargeUrl = (media = {}) => {
    const item = normalizeMediaItem(media);
    if (!item) return '';
    return getMediaDisplayUrl(item, 'large');
};

export const getOriginalUrl = (media = {}) => {
    const item = normalizeMediaItem(media);
    if (!item) return '';
    return getMediaDisplayUrl(item, 'original');
};

/** The image credit: it comes with the photo, or is filed under its address. */
export const findAttribution = (attributions, media) => (
    media?.attribution || attributions?.[canonicalMediaKey(media?.url)] || ''
);

export const getStopPrimaryImageUrl = (stop = {}, profile = 'large') => {
    const firstImage = stopCoverMedia(stop).find(item => getMediaType(item) !== 'video');
    return firstImage ? getMediaDisplayUrl(firstImage, profile) : '';
};

/** The cover pictures of the stops, large, with their credits. */
export const getHeroImages = (stops, attributions, limit) => (
    uniqueMediaItems(stops.flatMap(stop => stopCoverMedia(stop)))
        .filter(item => item.type !== 'video')
        .slice(0, limit)
        .map(item => ({
            url: getMediaDisplayUrl(item, 'hero'),
            attribution: findAttribution(attributions, item),
        }))
);

export const getUniqueStopImageUrls = (stops = [], limit = null) => {
    const urls = uniqueMediaItems(stops.flatMap(stop => stopCoverMedia(stop)))
        .filter(item => item.type !== 'video')
        .map(item => getLargeUrl(item));

    return typeof limit === 'number' ? urls.slice(0, limit) : urls;
};
