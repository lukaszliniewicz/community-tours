import { useCallback, useEffect, useRef } from 'react';

import {
    closeDialog,
    createDialog,
    isTopDialog,
    openDialog,
} from '../utils/historyLayers';

/**
 * Lets the browser's Back button close a dialog. `onClose` may ask first: a
 * dialog that stays open keeps its place in the history.
 *
 * @returns {() => boolean} Whether this dialog is the one on top.
 */
export function useModalBackNavigation(isOpen, onClose) {
    const dialogRef = useRef(null);
    if (dialogRef.current === null) dialogRef.current = createDialog();

    useEffect(() => {
        dialogRef.current.onClose = onClose;
    });

    useEffect(() => {
        if (!isOpen) return undefined;

        const dialog = dialogRef.current;
        openDialog(dialog);
        return () => closeDialog(dialog);
    }, [isOpen]);

    return useCallback(() => isTopDialog(dialogRef.current), []);
}
