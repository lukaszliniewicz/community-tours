import { useCallback, useEffect, useRef } from 'react';

const isUsable = (element) => (
    element.isConnected
    && element.getClientRects().length > 0
    && getComputedStyle(element).visibility !== 'hidden'
    && !element.disabled
);

/**
 * Pressing a button often replaces it: a tool of the map, the Map button of a phone, Delete. The
 * keyboard would then start again at the top of the page, so the focus goes to what took its place.
 *
 * @returns {() => void} Looks after the focus once the current changes are on the screen.
 */
export const useKeptFocus = (rootRef, isReady) => {
    const lastRef = useRef(null);

    useEffect(() => {
        const root = rootRef.current;
        if (!root) return undefined;
        const remember = ({ target }) => {
            lastRef.current = { element: target, isOnMap: Boolean(target.closest('[data-creator-map-editor]')) };
        };
        // A blur of something that is still there a moment later was meant.
        const forget = ({ target }) => setTimeout(() => {
            if (lastRef.current?.element === target && isUsable(target)) lastRef.current = null;
        }, 0);
        root.addEventListener('focusin', remember);
        root.addEventListener('focusout', forget);
        return () => {
            root.removeEventListener('focusin', remember);
            root.removeEventListener('focusout', forget);
        };
    }, [isReady, rootRef]);

    return useCallback(() => {
        setTimeout(() => {
            const last = lastRef.current;
            const root = rootRef.current;
            if (!last || !root || isUsable(last.element)) return;
            const inMap = [...root.querySelectorAll('[data-map-bar] button, [data-map-back]')];
            const headings = [...root.querySelectorAll('[data-view-heading]')];
            (last.isOnMap ? [...inMap, ...headings] : [...headings, ...inMap])
                .find(isUsable)
                ?.focus({ preventScroll: true });
        }, 0);
    }, [rootRef]);
};
