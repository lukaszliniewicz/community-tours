import { useCallback, useEffect, useRef } from 'react';

import { useToast } from '../context/ToastContext';
import { __ } from '../i18n';

// Each form and whether it is being sent.
const unsavedForms = new Map();

export const hasUnsavedChanges = () => unsavedForms.size > 0;

let openQuestion = null;

export function useConfirmDiscard() {
    const { confirmAction } = useToast();

    // Pressing Back twice asks one question, not two.
    return useCallback(() => {
        openQuestion ??= ([...unsavedForms.values()].includes(true)
            ? confirmAction(__('What you have written is still being sent. If you leave now, it may or may not arrive.'), __('Leave now?'), __('Leave'), __('Stay'))
            : confirmAction(__('What you have written has not been saved. Discard it?'), __('Unsaved changes'), __('Discard'), __('Keep writing'))
        ).finally(() => { openQuestion = null; });
        return openQuestion;
    }, [confirmAction]);
}

const warnBeforeUnload = (event) => {
    event.preventDefault();
    event.returnValue = '';
};

/** Marks a form as holding work that would be lost with it. */
export function useUnsavedChanges(isDirty, isSending = false) {
    useEffect(() => {
        if (!isDirty) return undefined;

        const form = {};
        unsavedForms.set(form, isSending);
        window.addEventListener('beforeunload', warnBeforeUnload);
        return () => {
            unsavedForms.delete(form);
            window.removeEventListener('beforeunload', warnBeforeUnload);
        };
    }, [isDirty, isSending]);
}

/** For an answer that arrives after its form was left: by then another form may be open. */
export function useIsOpen() {
    const isOpen = useRef(false);
    useEffect(() => {
        isOpen.current = true;
        return () => { isOpen.current = false; };
    }, []);
    return isOpen;
}

/**
 * For every way out of a view that may hold an unsaved form.
 *
 * @returns {(leave: () => void) => Promise<void>} Runs `leave` at once, or after the visitor agreed.
 */
export function useLeaveForm() {
    const confirmDiscard = useConfirmDiscard();
    const confirmRef = useRef(confirmDiscard);
    useEffect(() => { confirmRef.current = confirmDiscard; });

    return useCallback(async (leave) => {
        if (!hasUnsavedChanges() || await confirmRef.current()) leave();
    }, []);
}
