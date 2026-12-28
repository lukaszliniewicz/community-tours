const TYPING_TARGETS = 'input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="textbox"], [role="combobox"], [role="listbox"]';

/**
 * Whether an arrow key may move to another stop. Inside a shadow root
 * event.target is only the host element, so the real target is looked up.
 *
 * @param {KeyboardEvent} event
 */
export const isNavigationKey = (event) => {
    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return false;
    if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return false;

    const target = event.composedPath?.()[0] || event.target;
    return !target?.isContentEditable && !target?.closest?.(TYPING_TARGETS);
};

/** Props that make a tile or card work like a button for keyboard and screen reader. */
export const pressable = (onPress, label) => ({
    role: 'button',
    tabIndex: 0,
    'aria-label': label,
    onClick: onPress,
    onKeyDown: (event) => {
        if (event.target !== event.currentTarget || (event.key !== 'Enter' && event.key !== ' ')) return;
        event.preventDefault();
        onPress(event);
    },
});
