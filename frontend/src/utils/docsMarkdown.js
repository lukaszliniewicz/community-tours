import { __ } from '../i18n';

export const slugify = (value = '') => {
    const slug = value
        .toString()
        .trim()
        .toLowerCase()
        .replace(/[^a-z0-9\s-]/g, '')
        .replace(/\s+/g, '-')
        .replace(/-+/g, '-');
    return slug || 'section';
};

// The same rule as WordPress's sanitize_title for the characters a token allows.
export const normalizeMediaId = (value = '') => value.toLowerCase().replace(/-+/g, '-').replace(/^-|-$/g, '');

const mediaTokenRegex = /\{\{\s*media:([a-z0-9][a-z0-9_-]*)([\s\S]*?)\}\}/gi;

const cleanMetaValue = (value = '') => {
    const trimmed = String(value || '').trim();
    if (!trimmed) return '';

    const quote = trimmed[0];
    const last = trimmed[trimmed.length - 1];
    if ((quote === '"' || quote === "'") && last === quote) {
        return trimmed.slice(1, -1).replace(/\\(["'])/g, '$1').trim();
    }

    return trimmed;
};

export const parseMediaPlaceholderMeta = (rawMeta = '') => {
    const meta = {};
    const body = String(rawMeta || '').trim().replace(/^\|/, '').trim();
    if (!body) return meta;

    // Split on "|", except inside a double-quoted value.
    (body.match(/(?:"(?:\\.|[^"\\])*"|[^|])+/g) || []).map(part => part.trim()).filter(Boolean).forEach(part => {
        const keyed = part.match(/^(caption|alt|alt_text|poster|poster_url)\s*=\s*(.+)$/i);
        if (keyed) {
            const key = keyed[1].toLowerCase();
            const normalizedKey = key === 'alt' ? 'alt_text' : key === 'poster' ? 'poster_url' : key;
            const value = cleanMetaValue(keyed[2]);
            if (value) meta[normalizedKey] = value;
            return;
        }

        if (!meta.caption) {
            meta.caption = cleanMetaValue(part);
        }
    });

    return meta;
};

export const extractMediaPlaceholders = (markdown = '') => {
    const placeholders = [];
    const byId = new Map();
    const regex = new RegExp(mediaTokenRegex.source, 'gi');
    let match;

    while ((match = regex.exec(markdown)) !== null) {
        const id = normalizeMediaId(match[1]);
        if (!id) continue;

        const current = byId.get(id) || { id };
        const meta = parseMediaPlaceholderMeta(match[2] || '');
        const merged = {
            ...current,
            ...(meta.caption ? { caption: meta.caption } : {}),
            ...(meta.alt_text ? { alt_text: meta.alt_text } : {}),
            ...(meta.poster_url ? { poster_url: meta.poster_url } : {})
        };

        if (!byId.has(id)) placeholders.push(merged);
        byId.set(id, merged);
    }

    return placeholders.map(item => byId.get(item.id));
};

export const extractMediaIds = (markdown = '') => extractMediaPlaceholders(markdown).map(item => item.id);

// "Contact the organisers" is for everybody; only "For organisers" is a part of its own.
const TRACK_TITLES = { viewer: __('For travellers'), creator: __('For organisers') };
const classifyTrack = (heading = '') => {
    const text = heading.trim().toLowerCase();
    if (/viewer|participant|^for travellers/.test(text) || text === TRACK_TITLES.viewer.toLowerCase()) return 'viewer';
    if (/creator|admin|^for organisers/.test(text) || text === TRACK_TITLES.creator.toLowerCase()) return 'creator';
    return 'all';
};

export const parseDocsMarkdown = (markdown = '', options = {}) => {
    const lines = markdown.replace(/\r\n/g, '\n').split('\n');
    const blocks = [];
    const toc = [];
    const tracks = [];
    const usedIds = new Map();
    const idPrefix = options.idPrefix ? `${slugify(options.idPrefix)}-` : '';
    let paragraph = [];
    let list = null;
    let code = null;
    let callout = null;
    let currentTrack = 'all';
    let inComment = false;
    let openQuote = null;

    const uniqueId = (text) => {
        const base = slugify(text);
        const count = usedIds.get(base) || 0;
        usedIds.set(base, count + 1);
        return `${idPrefix}${count === 0 ? base : `${base}-${count + 1}`}`;
    };

    const pushParagraph = () => {
        if (paragraph.length) {
            blocks.push({ type: 'paragraph', text: paragraph.join(' '), track: currentTrack });
            paragraph = [];
        }
    };

    const pushList = () => {
        if (list?.items?.length) {
            blocks.push({ ...list, track: currentTrack });
        }
        list = null;
    };

    const pushCallout = () => {
        if (callout) {
            blocks.push({
                type: 'callout',
                variant: callout.variant,
                text: callout.lines.join('\n').trim(),
                track: callout.track
            });
            callout = null;
        }
    };

    lines.forEach((rawLine) => {
        const line = rawLine.trimEnd();

        if (code) {
            if (/^```/.test(line.trim())) {
                blocks.push({ type: 'code', language: code.language, text: code.lines.join('\n'), track: currentTrack });
                code = null;
            } else {
                code.lines.push(rawLine);
            }
            return;
        }

        const previousQuote = openQuote;
        openQuote = null;

        // HTML comments, such as the media list in an export, are not shown.
        if (inComment || line.trim().startsWith('<!--')) {
            inComment = !line.includes('-->');
            return;
        }

        const fence = line.trim().match(/^```([a-z0-9_-]*)/i);
        if (fence) {
            pushParagraph();
            pushList();
            pushCallout();
            code = { language: fence[1] || '', lines: [] };
            return;
        }

        if (!line.trim()) {
            pushParagraph();
            pushList();
            pushCallout();
            return;
        }

        const heading = line.trim().match(/^(#{1,6})\s+(.+)$/);
        if (heading) {
            pushParagraph();
            pushList();
            pushCallout();
            const level = heading[1].length;
            const text = heading[2].replace(/\s+#*$/, '').trim();
            const id = uniqueId(text);
            if (level === 1) {
                currentTrack = classifyTrack(text);
                if (currentTrack !== 'all' && !tracks.some(t => t.id === currentTrack)) {
                    tracks.push({ id: currentTrack, title: TRACK_TITLES[currentTrack] });
                }
            }
            const block = { type: 'heading', level, text, id, track: currentTrack };
            blocks.push(block);
            if (level <= 3) toc.push(block);
            return;
        }

        const media = line.trim().match(/^\{\{\s*media:([a-z0-9][a-z0-9_-]*)([\s\S]*?)\}\}$/i);
        if (media) {
            pushParagraph();
            pushList();
            pushCallout();
            const meta = parseMediaPlaceholderMeta(media[2] || '');
            blocks.push({
                type: 'media',
                id: normalizeMediaId(media[1]),
                track: currentTrack,
                caption: meta.caption || '',
                alt_text: meta.alt_text || '',
                poster_url: meta.poster_url || ''
            });
            return;
        }

        if (/^(-{3,}|\*{3,})$/.test(line.trim())) {
            pushParagraph();
            pushList();
            pushCallout();
            blocks.push({ type: 'rule', track: currentTrack });
            return;
        }

        const unordered = line.trim().match(/^[-*]\s+(.+)$/);
        if (unordered) {
            pushParagraph();
            pushCallout();
            if (!list || list.ordered) {
                pushList();
                list = { type: 'list', ordered: false, items: [] };
            }
            list.items.push(unordered[1]);
            return;
        }

        const ordered = line.trim().match(/^(\d+)\.\s+(.+)$/);
        if (ordered) {
            pushParagraph();
            pushCallout();
            if (!list || !list.ordered) {
                pushList();
                list = { type: 'list', ordered: true, start: Number(ordered[1]), items: [] };
            }
            list.items.push(ordered[2]);
            return;
        }

        const quote = line.trim().match(/^>\s?(.*)$/);
        if (quote) {
            pushParagraph();
            pushList();
            const quoteText = quote[1].trim();
            const calloutStart = quoteText.match(/^\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]\s*(.*)$/i);
            if (calloutStart) {
                pushCallout();
                callout = {
                    variant: calloutStart[1].toLowerCase(),
                    lines: calloutStart[2] ? [calloutStart[2].trim()] : [],
                    track: currentTrack
                };
                return;
            }

            if (callout) {
                callout.lines.push(quoteText);
                return;
            }

            if (previousQuote) {
                previousQuote.text = `${previousQuote.text} ${quoteText}`.trim();
                openQuote = previousQuote;
            } else {
                openQuote = { type: 'quote', text: quoteText, track: currentTrack };
                blocks.push(openQuote);
            }
            return;
        }

        pushCallout();
        pushList();
        paragraph.push(line.trim());
    });

    pushParagraph();
    pushList();
    pushCallout();

    if (!tracks.length) {
        tracks.push(...Object.entries(TRACK_TITLES).map(([id, title]) => ({ id, title })));
    }

    return { blocks, toc, tracks };
};

export const mediaArrayToMap = (media = []) => {
    return media.reduce((acc, item) => {
        if (item?.placeholder_id) acc[item.placeholder_id] = item;
        return acc;
    }, {});
};

/** The readers that the help has text for: travellers (viewer), organisers (creator), or both. */
export function getDocsTracks(parts = []) {
    const blocks = parts.flatMap(part => parseDocsMarkdown(part.markdown || '').blocks);
    return ['viewer', 'creator'].filter(track => blocks.some(block => block.track === track));
}
