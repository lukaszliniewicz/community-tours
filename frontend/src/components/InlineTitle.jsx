import React from 'react';

import Icon from './Icon';
import InlineEditActions from './InlineEditActions';

/** The large title over a cover picture, editable in place. */
export default function InlineTitle({ canEdit, edit, name, title }) {
    if (edit.field === 'title') {
        return (
            <div className="mb-4 overflow-hidden rounded-xl bg-white shadow-lg">
                <input
                    autoFocus
                    aria-label={name}
                    value={edit.value}
                    onChange={event => edit.change(event.target.value)}
                    className="w-full bg-white px-4 py-3 text-2xl font-extrabold text-slate-800 outline-none lg:text-3xl"
                />
                <InlineEditActions edit={edit} canSave={edit.value.trim() !== ''} />
            </div>
        );
    }

    return (
        <div className="mb-4 flex items-start gap-3">
            <h1 className="min-w-0 break-words text-4xl font-extrabold leading-tight text-white drop-shadow-lg lg:text-5xl">{title}</h1>
            {canEdit && (
                <button
                    type="button"
                    onClick={() => edit.start('title', title)}
                    className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-black/30 text-white/90 transition-colors hover:bg-black/60 hover:text-white"
                    title={`Edit ${name.toLowerCase()}`}
                    aria-label={`Edit ${name.toLowerCase()}`}
                >
                    <Icon name="pen" />
                </button>
            )}
        </div>
    );
}
