// @ts-check

const HTML_ENTITY_MAP = Object.freeze({
    amp: '&',
    apos: "'",
    gt: '>',
    lt: '<',
    nbsp: ' ',
    quot: '"',
});

/**
 * Escape untrusted text before inserting it into an HTML template.
 *
 * @param {unknown} value
 * @returns {string}
 */
export const escapeHtml = (value = '') => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');

/**
 * Stop colors are stored as Tailwind class tokens. Keep that convenience
 * without allowing a persisted value to break out of a class attribute.
 *
 * @param {unknown} value
 * @returns {string}
 */
export const safeStopColorClass = (value) => {
    const candidate = String(value || '');
    return /^bg-(?:slate|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-(?:50|[1-9]00)$/.test(candidate)
        ? candidate
        : 'bg-indigo-600';
};

/**
 * Convert attribution markup from remote providers into display-only text.
 * React escapes the returned string, so no provider HTML reaches the DOM.
 *
 * @param {unknown} value
 * @returns {string}
 */
export const htmlToPlainText = (value = '') => String(value)
    .replace(/<[^>]*>/g, ' ')
    .replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (entity, code) => {
        const normalized = String(code).toLowerCase();
        if (normalized.startsWith('#x')) {
            const point = Number.parseInt(normalized.slice(2), 16);
            return Number.isSafeInteger(point) && point > 0 && point <= 0x10ffff
                ? String.fromCodePoint(point)
                : '';
        }
        if (normalized.startsWith('#')) {
            const point = Number.parseInt(normalized.slice(1), 10);
            return Number.isSafeInteger(point) && point > 0 && point <= 0x10ffff
                ? String.fromCodePoint(point)
                : '';
        }
        return HTML_ENTITY_MAP[normalized] || '';
    })
    .replace(/\s+/g, ' ')
    .trim();

/** Text for a plain field: one line for each paragraph or line break. */
export const htmlToPlainLines = (value = '') => String(value || '')
    .split(/<br\s*\/?>|<\/(?:p|div|li|h[1-6]|blockquote)>/i)
    .map((line) => htmlToPlainText(line))
    .join('\n')
    .trimEnd();

export const plainLinesToHtml = (text = '') => (text.trim()
    ? text.split('\n').map((line) => `<p>${escapeHtml(line)}</p>`).join('')
    : '');
