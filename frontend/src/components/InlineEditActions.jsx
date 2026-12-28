import React from 'react';

import FormError from '../features/stories/FormError';
import { __, sprintf } from '../i18n';

/** Save and Cancel for a field edited in place, with the reason when saving failed. */
export default function InlineEditActions({ canSave = true, edit }) {
    return (
        <div className="space-y-2 rounded-b-xl border-t border-slate-100 bg-slate-50 p-3">
            <FormError>{edit.error && sprintf(__('Your changes were not saved. %s'), edit.error)}</FormError>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={edit.cancel} className="min-h-11 rounded-lg bg-slate-200 px-4 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-300">{__('Cancel')}</button>
                <button type="button" onClick={edit.save} disabled={edit.isSaving || !canSave} className="min-h-11 rounded-lg bg-indigo-600 px-6 text-sm font-bold text-white shadow-md transition-colors hover:bg-indigo-700 disabled:opacity-50">
                    {edit.isSaving ? __('Saving...') : __('Save changes')}
                </button>
            </div>
        </div>
    );
}
