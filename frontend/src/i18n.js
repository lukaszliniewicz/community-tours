import { cloneElement } from 'react';
import { createI18n, sprintf as format } from '@wordpress/i18n';

// PHP puts the texts in the language of the website into the page before the app starts, so that
// texts outside of functions are translated as well (class-translation-service.php).
const page = /** @type {any} */ (globalThis);
const { language = 'en-GB', translations } = page.communityTourData || page.communityTourAdminData || {};
const DOMAIN = 'community-tour';
const i18n = createI18n(translations || {}, DOMAIN);

/** The language of the interface, for dates. */
export const LANGUAGE = language;

/**
 * The translation of a text. Without one, the English text itself.
 *
 * @param {string} text
 */
export const __ = (text) => i18n.__(text, DOMAIN);

/**
 * For a word that is translated in different ways, with a hint for translators.
 *
 * @param {string} text
 * @param {string} context
 */
export const _x = (text, context) => i18n._x(text, context, DOMAIN);

/**
 * For texts with a number: _n('%d stop', '%d stops', count), used inside sprintf.
 *
 * @param {string} one
 * @param {string} many
 * @param {number} count
 */
export const _n = (one, many, count) => i18n._n(one, many, count, DOMAIN);

/**
 * Puts values into a text: %s and %d, or %1$s and %2$s when there are several.
 *
 * @type {(text: string, ...values: Array<string | number>) => string}
 */
export const sprintf = format;

/**
 * Puts elements around parts of a sentence, so that translators see it whole:
 * withElements(__('Read <link>the help</link> first.'), { link: <a href={url} /> })
 *
 * @param {string} text
 * @param {Record<string, import('react').ReactElement>} elements
 */
export function withElements(text, elements) {
    // Only these names count, so that a "<b>" in somebody's title stays text.
    const names = Object.keys(elements).join('|');
    // Text, name, inner text, text, name, inner text, ... text
    const parts = text.split(new RegExp(`<(${names})>(.*?)</\\1>`));
    return parts.map((part, index) => {
        if (index % 3 === 0) return part;
        return index % 3 === 1 ? cloneElement(elements[part], { key: index }, parts[index + 1]) : null;
    });
}
