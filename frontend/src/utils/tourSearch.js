import { htmlToPlainText } from './htmlSafety.js';
import { getMediaDisplayUrl, getStopPrimaryImageUrl, getStoryMedia } from './mediaUtils.js';
import { __, sprintf } from '../i18n';

// Accents are ignored; Japanese voicing marks are not in this range and stay.
export const foldText = (value = '') => String(value)
    .normalize('NFKD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase();

const plain = (value) => htmlToPlainText(value || '').replace(/\s+/g, ' ').trim();
const searchable = (value) => foldText(plain(value));

// Where in the original text the folded query starts, or -1.
const findFolded = (text, query) => {
    const characters = Array.from(text);
    const folded = characters.map(foldText);
    const at = folded.join('').indexOf(foldText(query));
    if (at < 0) return -1;
    let length = 0;
    let index = 0;
    for (let i = 0; i < characters.length && length < at; i += 1) {
        length += folded[i].length;
        index += characters[i].length;
    }
    return index;
};

const makeSnippet = (value, query) => {
    const text = plain(value);
    if (!text) return '';
    const index = findFolded(text, query.trim());
    const start = index > 40 ? index - 40 : 0;
    const snippet = text.slice(start, start + 180).trim();
    return `${start > 0 ? '...' : ''}${snippet}${text.length > start + 180 ? '...' : ''}`;
};

const locationDetail = (stop) => stop?.location_detail || stop?.custom_data?.location_detail || '';

const storyMedia = (story) => {
    if (typeof story.media !== 'string') return getStoryMedia(story);
    try {
        return getStoryMedia({ ...story, media: JSON.parse(story.media) });
    } catch {
        return getStoryMedia({ ...story, media: [] });
    }
};

const thumbnail = (media) => {
    if (!media) return '';
    const url = getMediaDisplayUrl(media, 'thumb');
    // A video without a poster has nothing an <img> can show.
    return media.type === 'video' && url === media.url ? '' : url;
};

export function searchTour(query, allStops, allTourStories, itinerary) {
    const cleanQuery = foldText(query).trim();
    // Single Latin letters match nearly everything; a digit or a kanji does not.
    const tokens = cleanQuery.split(/\s+/).filter(token => token && !/^[a-z]$/.test(token));
    if (!tokens.length) return { stops: [], stories: [] };

    const matches = (haystack) => tokens.every(token => haystack.includes(token));
    const dayById = new Map(itinerary.map(day => [String(day.id), day]));
    const stopById = new Map(allStops.map(stop => [String(stop.id), stop]));

    const stops = allStops
        .map(stop => {
            const day = dayById.get(String(stop.day_id));
            const sections = (stop.content_sections || []).map(section => `${section.title || ''} ${section.content || ''}`).join(' ');
            const captions = (stop.media || []).map(media => media.caption || '').join(' ');
            const detail = locationDetail(stop);
            const haystack = searchable(`${stop.title || ''} ${detail} ${stop.location || ''} ${stop.desc || ''} ${sections} ${captions} ${day?.title || ''} ${day?.date_string || ''}`);
            if (!matches(haystack)) return null;

            let score = 1;
            if (searchable(stop.title).includes(cleanQuery)) score += 8;
            if (searchable(detail).includes(cleanQuery)) score += 5;
            if (searchable(stop.location).includes(cleanQuery)) score += 5;
            if (searchable(stop.desc).includes(cleanQuery)) score += 2;

            return {
                type: 'stop',
                id: `stop-${stop.id}`,
                score,
                stop,
                title: stop.title,
                subtitle: [detail, stop.location].filter(Boolean).join(' · ') || day?.title || __('Tour stop'),
                snippet: makeSnippet(`${stop.desc || ''} ${sections}`, query),
                image: getStopPrimaryImageUrl(stop, 'thumb')
            };
        })
        .filter(Boolean)
        .sort((a, b) => b.score - a.score || (a.stop.sort_order || 0) - (b.stop.sort_order || 0))
        .slice(0, 20);

    const stories = allTourStories
        .map(story => {
            const stop = stopById.get(String(story.stop_id));
            const media = storyMedia(story);
            const captions = media.map(item => item.caption || '').join(' ');
            const haystack = searchable(`${story.content || ''} ${story.author_name || ''} ${captions} ${stop?.title || ''} ${locationDetail(stop)} ${stop?.location || ''}`);
            if (!matches(haystack)) return null;

            let score = 1;
            if (searchable(story.content).includes(cleanQuery)) score += 6;
            if (searchable(captions).includes(cleanQuery)) score += 4;
            if (searchable(stop?.title).includes(cleanQuery)) score += 3;

            return {
                type: 'story',
                id: `story-${story.id}`,
                score,
                story,
                title: stop?.title || __('Tour Story'),
                subtitle: story.author_name ? sprintf(__('By %s'), story.author_name) : __('By Anonymous'),
                snippet: makeSnippet(`${story.content || ''} ${captions}`, query),
                image: thumbnail(media[0])
            };
        })
        .filter(Boolean)
        .sort((a, b) => b.score - a.score || new Date(b.story.created_at) - new Date(a.story.created_at))
        .slice(0, 20);

    return { stops, stories };
}
