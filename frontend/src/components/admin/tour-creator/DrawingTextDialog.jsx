import React, { useRef, useState } from 'react';
import { useModalBackNavigation } from '../../../hooks/useModalBackNavigation';
import DialogHeader from '../../ui/DialogHeader';
import { useDialog } from '../../ui/useDialog';
import { primaryButton, secondaryButton, TextField } from './fields';
import { __ } from '../../../i18n';

/** Asks for the text of a label on the map. */
export default function DrawingTextDialog({ initialText, onCancel, onSave }) {
    const dialogRef = useRef(null);
    const [text, setText] = useState(initialText);
    useModalBackNavigation(true, onCancel);
    useDialog(dialogRef, onCancel);

    return (
        <div className="fixed inset-0 z-[1000010] flex items-start justify-center bg-slate-900/50 p-4 pt-16" onClick={(event) => { if (event.target === event.currentTarget) onCancel(); }}>
            <div ref={dialogRef} role="dialog" aria-modal="true" aria-labelledby="ct-drawing-text-title" tabIndex={-1} className="w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-2xl outline-none">
                <DialogHeader id="ct-drawing-text-title" onClose={onCancel}>{__('Text on the map')}</DialogHeader>
                <form
                    className="p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (text.trim()) onSave(text.trim());
                    }}
                >
                    <TextField
                        data-autofocus
                        label={__('Text')}
                        placeholder={__('For example, Meeting point')}
                        hint={initialText ? '' : __('It appears in the middle of the map. You can then drag it to its place.')}
                        value={text}
                        onChange={setText}
                    />
                    <div className="mt-4 flex justify-end gap-2">
                        <button type="button" onClick={onCancel} className={secondaryButton}>{__('Cancel')}</button>
                        <button type="submit" disabled={!text.trim()} className={primaryButton}>{initialText ? __('Save') : __('Put it on the map')}</button>
                    </div>
                </form>
            </div>
        </div>
    );
}
