import { useEffect, useRef } from 'react';
import { parseNavigationSearch } from '../../utils/navigationState';

const hasOutsideFiles = (event) => {
    const types = Array.from(event.dataTransfer?.types || []);
    return types.includes('Files') && !types.includes('application/x-ct-file-ids');
};

// The wizard has an address of its own. Dialogs inside it, such as the photo
// annotator, add history entries with that same address.
const isWizardAddress = () => parseNavigationSearch(window.location.search).view === 'batch';

/** Ask before the wizard's work is lost, and catch files dropped anywhere. */
export default function useLeaveGuard({ active, unsaved, onBack, onFiles }) {
    const latest = useRef({});
    latest.current = { unsaved, onBack, onFiles };

    useEffect(() => {
        if (!active) return undefined;
        let returning = false;

        const beforeUnload = (event) => {
            if (!latest.current.unsaved) return;
            event.preventDefault();
            event.returnValue = '';
        };
        // Capture runs before the app's own navigation listener, which would
        // otherwise close the wizard at once.
        const popState = (event) => {
            if (returning) {
                returning = false;
                event.stopImmediatePropagation();
                latest.current.onBack();
            } else if (latest.current.unsaved && !isWizardAddress()) {
                event.stopImmediatePropagation();
                returning = true;
                window.history.forward();
            }
        };
        const dragOver = (event) => {
            if (!hasOutsideFiles(event)) return;
            event.preventDefault();
            event.stopPropagation();
        };
        const drop = (event) => {
            if (!hasOutsideFiles(event)) return;
            event.preventDefault();
            event.stopPropagation();
            latest.current.onFiles(Array.from(event.dataTransfer.files));
        };

        window.addEventListener('beforeunload', beforeUnload);
        window.addEventListener('popstate', popState, true);
        window.addEventListener('dragover', dragOver, true);
        window.addEventListener('drop', drop, true);
        return () => {
            window.removeEventListener('beforeunload', beforeUnload);
            window.removeEventListener('popstate', popState, true);
            window.removeEventListener('dragover', dragOver, true);
            window.removeEventListener('drop', drop, true);
        };
    }, [active]);
}
