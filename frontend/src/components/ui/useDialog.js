import { useEffect, useRef } from 'react';

const stack = [];
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), video[controls], [tabindex]:not([tabindex="-1"])';

const focusedElement = () => {
    let element = document.activeElement;
    while (element?.shadowRoot?.activeElement) element = element.shadowRoot.activeElement;
    return element;
};

const keepFocusInside = (container, event) => {
    const items = Array.from(container.querySelectorAll(FOCUSABLE)).filter(item => item.getClientRects().length);
    if (!items.length) {
        event.preventDefault();
        return;
    }
    const current = focusedElement();
    const edge = event.shiftKey ? items[0] : items[items.length - 1];
    if (current === edge || !container.contains(current) || current === container) {
        event.preventDefault();
        (event.shiftKey ? items[items.length - 1] : items[0]).focus();
    }
};

// Only the dialog opened last reacts. Controls inside it that use Escape for
// themselves call preventDefault(), which leaves the dialog open.
const handleKeyDown = (event) => {
    const top = stack[stack.length - 1];
    if (!top || event.defaultPrevented || event.isComposing) return;

    // Outside the app's shadow root event.target is only the host element.
    top.onKeyDown?.(event, event.composedPath()[0]);
    if (event.defaultPrevented) return;

    if (event.key === 'Escape') {
        event.preventDefault();
        top.onClose();
    } else if (event.key === 'Tab' && top.ref.current) {
        keepFocusInside(top.ref.current, event);
    }
};

/**
 * Escape to close, focus into the dialog and back again, and a Tab loop.
 * Give the element behind `ref` tabIndex={-1}, role="dialog" and a name.
 */
export function useDialog(ref, onClose, { open = true, onKeyDown } = {}) {
    const entry = useRef(null);

    useEffect(() => {
        if (entry.current) Object.assign(entry.current, { onClose, onKeyDown });
    });

    useEffect(() => {
        if (!open) return undefined;

        const opener = focusedElement();
        entry.current = { ref, onClose, onKeyDown };
        const own = entry.current;
        if (!stack.length) window.addEventListener('keydown', handleKeyDown);
        stack.push(own);

        const container = ref.current;
        if (container && !container.contains(focusedElement())) {
            (container.querySelector('[data-autofocus]') || container).focus({ preventScroll: true });
        }

        return () => {
            stack.splice(stack.indexOf(own), 1);
            if (!stack.length) window.removeEventListener('keydown', handleKeyDown);
            const current = focusedElement();
            const focusWasInside = !current || current === document.body || !current.isConnected || container?.contains(current);
            if (focusWasInside && opener?.isConnected) opener.focus?.({ preventScroll: true });
        };
        // The callbacks are kept current by the effect above.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, ref]);
}
