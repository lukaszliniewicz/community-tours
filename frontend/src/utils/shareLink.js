import { __ } from '../i18n'

/** Phones and tablets have a share sheet that people know. On a computer they expect to copy. */
export const hasShareSheet = () => (
    typeof navigator.share === 'function'
    && Boolean(window.matchMedia?.('(pointer: coarse)').matches)
);

/**
 * Hands a link to the phone's share sheet, or copies it. Accepts a string or a
 * promise of one. Answers 'shared', 'copied', or 'cancelled' when the person
 * closed the share sheet.
 */
export async function shareLink(source, title = '') {
    if (!hasShareSheet()) {
        await copyTextToClipboard(source);
        return 'copied';
    }

    const url = await source;
    try {
        await navigator.share({ title, url });
        return 'shared';
    } catch (error) {
        if (error?.name === 'AbortError') return 'cancelled';
        // The phone refuses when making the link took too long after the tap.
        await copyTextToClipboard(url);
        return 'copied';
    }
}

/**
 * Accepts a string or a promise of one, for links that need a request first.
 * Where the browser refuses, the link is shown so that it can be copied by hand.
 */
export async function copyTextToClipboard(source) {
    try {
        await writeToClipboard(source);
    } catch {
        // A link that could not be made is reported by this line.
        const text = await source;
        if (window.prompt(__('Your browser did not allow copying. Copy this link:'), text) === null) {
            throw new Error(__('The link was not copied.'));
        }
    }
}

async function writeToClipboard(source) {
    // Safari only allows a write that starts while the tap is being handled.
    if (typeof source !== 'string' && window.ClipboardItem && navigator.clipboard?.write && window.isSecureContext) {
        const blob = source.then(value => new Blob([value], { type: 'text/plain' }));
        await navigator.clipboard.write([new window.ClipboardItem({ 'text/plain': blob })]);
        return;
    }

    const text = await source;
    if (navigator.clipboard?.writeText && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
        return;
    }

    const activeElement = document.activeElement;
    const scrollX = window.scrollX || window.pageXOffset || 0;
    const scrollY = window.scrollY || window.pageYOffset || 0;
    const restoreFocus = () => {
        if (activeElement && document.contains(activeElement) && typeof activeElement.focus === 'function') {
            try {
                activeElement.focus({ preventScroll: true });
            } catch {
                try {
                    activeElement.focus();
                } catch {
                    // Some mobile browsers reject focus restoration after clipboard actions.
                }
            }
        }
        window.scrollTo(scrollX, scrollY);
    };

    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.setAttribute('aria-hidden', 'true');
    Object.assign(textarea.style, {
        position: 'fixed',
        top: '-9999px',
        left: '-9999px',
        width: '1px',
        height: '1px',
        opacity: '0',
        pointerEvents: 'none',
        fontSize: '16px'
    });
    document.body.appendChild(textarea);
    try {
        textarea.focus({ preventScroll: true });
    } catch {
        textarea.focus();
    }
    textarea.select();
    textarea.setSelectionRange(0, textarea.value.length);

    try {
        const copied = document.execCommand('copy');
        if (!copied) {
            throw new Error(__('Copy command was not available.'));
        }
    } finally {
        document.body.removeChild(textarea);
        restoreFocus();
    }
}
