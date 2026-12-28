import { useState } from 'react';

import { useConfirmDiscard, useUnsavedChanges } from '../utils/unsavedChanges';

/**
 * One text field edited in place. `onSave(field, value)` rejects when the
 * server refuses; the field then stays open with the text.
 */
export function useInlineEdit(onSave) {
    const [edit, setEdit] = useState(null);
    const [isSaving, setIsSaving] = useState(false);
    const [error, setError] = useState('');
    const confirmDiscard = useConfirmDiscard();
    const isDirty = edit !== null && edit.value !== edit.original;
    useUnsavedChanges(isDirty);

    const reset = () => {
        setEdit(null);
        setError('');
    };

    return {
        error,
        field: edit?.field ?? null,
        isSaving,
        value: edit?.value ?? '',
        change: (value) => setEdit((current) => ({ ...current, value })),
        reset,
        start: async (field, value) => {
            if (isDirty && !(await confirmDiscard())) return;
            setError('');
            setEdit({ field, value: value || '', original: value || '' });
        },
        cancel: async () => {
            if (!isDirty || await confirmDiscard()) reset();
        },
        save: async () => {
            const { field, value } = edit;
            setIsSaving(true);
            setError('');
            try {
                await onSave(field, value);
                // Whatever was typed while saving is still to be saved.
                setEdit((current) => (
                    current && current.value !== value ? { ...current, original: value } : null
                ));
            } catch (requestError) {
                setError(requestError.message);
            } finally {
                setIsSaving(false);
            }
        },
    };
}
