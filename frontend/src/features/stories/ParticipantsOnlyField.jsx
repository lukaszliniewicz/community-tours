import React from 'react';
import { __ } from '../../i18n';

export default function ParticipantsOnlyField({ onChange, visibility }) {
  return (
    <label className="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm text-slate-800">
      <input
        type="checkbox"
        className="h-5 w-5 shrink-0 accent-indigo-600"
        checked={visibility === 'participants_only'}
        onChange={(event) => onChange(event.target.checked ? 'participants_only' : 'tour')}
      />
      <span>
        <span className="block font-bold">{__('Only for participants')}</span>
        {__('Other visitors to the tour will not see it.')}
      </span>
    </label>
  );
}
