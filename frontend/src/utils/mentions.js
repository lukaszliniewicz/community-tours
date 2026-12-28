// Accented Latin letters belong to a name; Japanese text may follow one directly.
// A trailing full stop or hyphen is punctuation, as on the server.
export const MENTION_REGEX = /(^|[^\p{Script=Latin}0-9_.-])@([\p{Script=Latin}0-9_](?:[\p{Script=Latin}0-9_.-]*[\p{Script=Latin}0-9_])?)/gu;

// "member.12" stands in for names that cannot be typed; it is not worth showing.
export const isNumberedHandle = (handle = '') => /^member\.\d+$/.test(handle);

export function escapeHtml(value = '') {
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function normalizeMentionKey(value = '') {
    return String(value).replace(/^@+/, '').trim().toLowerCase();
}

function safeHttpUrl(value = '') {
    const raw = String(value || '').trim();
    if (!raw) return '';

    try {
        const base = typeof window !== 'undefined' ? window.location.origin : 'https://example.invalid';
        const url = new URL(raw, base);
        return ['http:', 'https:'].includes(url.protocol) ? url.href : '';
    } catch (e) {
        return '';
    }
}

export function normalizeMentionMap(mentions = {}) {
    const normalized = {};
    const entries = Array.isArray(mentions)
        ? mentions.map(item => [item?.username || item?.login || item?.user_login || item?.user_nicename || item?.name || item?.display_name, item])
        : Object.entries(mentions || {});

    entries.forEach(([key, value]) => {
        if (!value || typeof value !== 'object') return;

        const aliases = [
            key,
            value.username,
            value.user_login,
            value.user_nicename,
            ...(Array.isArray(value.aliases) ? value.aliases : []),
        ];

        aliases.forEach(alias => {
            const normalizedKey = normalizeMentionKey(alias);
            if (normalizedKey) normalized[normalizedKey] = value;
        });
    });

    return normalized;
}

function renderMention(prefix, token, mentionMap) {
    const entry = mentionMap[normalizeMentionKey(token)];
    const username = entry?.username || entry?.login || entry?.user_login || entry?.user_nicename || token;
    const displayName = entry?.name || entry?.display_name || entry?.user_display_name || entry?.full_name || username;
    const displayToken = escapeHtml(username);
    const label = escapeHtml(displayName);
    const href = safeHttpUrl(entry?.profile_url || '');
    const avatarUrl = safeHttpUrl(entry?.avatar || entry?.avatar_url || '');
    const classes = 'ct-mention ct-mention-badge';
    const avatar = avatarUrl ? `<img src="${escapeHtml(avatarUrl)}" class="ct-mention-avatar" alt="" loading="lazy" decoding="async" />` : '';
    let title = entry && displayName !== username ? `${displayName} (@${username})` : `@${username}`;
    if (entry && isNumberedHandle(username)) title = displayName;
    const content = `${avatar}<span class="ct-mention-badge-label">${label}</span>`;

    if (href) {
        return `${prefix}<a href="${escapeHtml(href)}" class="${classes}" data-ct-mention-user-id="${escapeHtml(entry?.id || '')}" title="${escapeHtml(title)}" aria-label="${escapeHtml(title)}">${content}</a>`;
    }

    if (entry) {
        return `${prefix}<span class="${classes}" data-ct-mention-user-id="${escapeHtml(entry.id || '')}" title="${escapeHtml(title)}">${content}</span>`;
    }

    return `${prefix}<span class="ct-mention text-indigo-500 font-bold">@${displayToken}</span>`;
}

export function formatMentionsInHtml(html = '', mentions = {}) {
    if (!html) return '';

    const mentionMap = normalizeMentionMap(mentions);
    let insideAnchor = false;

    return String(html)
        .split(/(<[^>]+>)/g)
        .map(part => {
            if (part.startsWith('<') && part.endsWith('>')) {
                if (/^<a\b/i.test(part)) insideAnchor = true;
                if (/^<\/a>/i.test(part)) insideAnchor = false;
                return part;
            }
            if (insideAnchor) return part;
            return part.replace(MENTION_REGEX, (match, prefix, token) => renderMention(prefix, token, mentionMap));
        })
        .join('');
}

export function formatPlainTextMentions(text = '', mentions = {}) {
    return formatMentionsInHtml(escapeHtml(text), mentions);
}

export function findMentionQuery(textBeforeCursor = '') {
    const match = textBeforeCursor.match(/(^|[\s([{])@([\p{Script=Latin}0-9_.-]*)$/u);
    if (!match) return null;

    return {
        query: match[2],
        fromOffset: match[2].length + 1,
    };
}
