import React from 'react';

import { formatDateTime } from '../../utils/dayDate';
import Icon from '../Icon';
import { __, _n, sprintf } from '../../i18n';

export default function BatchUploadSourceStep({
    availableDrafts,
    fileInputRef,
    handleDeleteDraft,
    loadDraft,
    loadingDrafts,
    openingDraft,
    processingFiles
}) {
    if (processingFiles || openingDraft) {
        return (
            <div role="status" className="flex flex-1 flex-col items-center justify-center gap-4 bg-slate-50 p-8 text-center">
                <Icon name="circle-notch" className="animate-spin text-4xl text-indigo-600" />
                <p className="text-xl font-bold text-slate-800">{openingDraft ? __('Opening your draft...') : __('Reading your photos...')}</p>
                {!openingDraft && <p className="text-base text-slate-600">{__('Looking for where and when each one was taken.')}</p>}
            </div>
        );
    }

    return (
        <div className="custom-scrollbar flex-1 overflow-y-auto bg-slate-50 p-4 sm:p-10">
            <div className="mx-auto w-full max-w-2xl space-y-8">
                <div className="space-y-4">
                    <button
                        type="button"
                        onClick={() => fileInputRef.current?.click()}
                        className="flex w-full flex-col items-center justify-center rounded-2xl border-2 border-dashed border-indigo-400 bg-white px-4 py-10 text-center transition-colors hover:bg-indigo-50 sm:py-16"
                    >
                        <Icon name="images" className="mb-3 text-4xl text-indigo-700" />
                        <span className="text-xl font-bold text-slate-800">{__('Choose photos')}</span>
                        <span className="mt-1 text-base text-slate-600">{__('Pick as many as you like.')}</span>
                    </button>
                    <p className="text-base leading-relaxed text-slate-700">
                        {__('Each photo goes to the stop where it was taken. If it has no location, the time decides, and you choose the rest yourself. Nothing is uploaded until you post the stories or save a draft.')}
                    </p>
                </div>

                {(availableDrafts.length > 0 || loadingDrafts) && (
                    <section>
                        <h3 className="mb-3 flex items-center text-lg font-bold text-slate-800">
                            {__('Your drafts')}
                            {loadingDrafts && <Icon name="circle-notch" className="ml-3 animate-spin text-indigo-600" />}
                        </h3>
                        <ul className="space-y-3">
                            {availableDrafts.map(draft => (
                                <li key={draft.id} className="rounded-xl border border-slate-200 bg-white p-4">
                                    <p className="font-bold leading-snug text-slate-800">{draft.title || __('Photos without a title')}</p>
                                    <p className="mb-3 mt-1 text-sm text-slate-600">
                                        {draft.updated_at
                                            ? sprintf(
                                                _n('%1$d photo, last changed %2$s', '%1$d photos, last changed %2$s', Number(draft.summary?.photo_count || 0)),
                                                draft.summary?.photo_count || 0,
                                                formatDateTime(draft.updated_at)
                                            )
                                            : sprintf(_n('%d photo', '%d photos', Number(draft.summary?.photo_count || 0)), draft.summary?.photo_count || 0)}
                                    </p>
                                    <div className="flex gap-2">
                                        <button type="button" onClick={() => loadDraft(draft.id)} className="min-h-12 flex-1 rounded-lg bg-indigo-600 px-4 text-sm font-bold text-white transition-colors hover:bg-indigo-700">{__('Continue')}</button>
                                        <button type="button" onClick={() => handleDeleteDraft(draft.id)} className="min-h-12 rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-red-700 transition-colors hover:bg-red-50">{__('Delete')}</button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </div>
    );
}
