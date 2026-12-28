import React, { useRef, useState } from 'react';

import { apiGet, apiPost, apiPut } from '../../api/client';
import { prepareTourCopy } from '../../utils/copyTour';
import DialogHeader from '../ui/DialogHeader';
import { useDialog } from '../ui/useDialog';
import { __, sprintf } from '../../i18n';

const field = 'mt-1 block min-h-11 w-full rounded-lg border border-slate-400 bg-white px-3 text-base text-slate-900 focus:outline-none focus:ring-2 focus:ring-indigo-500';

/** Makes a new tour from an existing one, for the next group. */
export default function CopyTourDialog({ onClose, onCopied, tour }) {
  const [name, setName] = useState(sprintf(__('%s (copy)'), tour.name));
  const [firstDate, setFirstDate] = useState('');
  const [isCopying, setIsCopying] = useState(false);
  const [error, setError] = useState('');
  const panelRef = useRef(null);
  const close = () => !isCopying && onClose();
  useDialog(panelRef, close);

  const copy = async (event) => {
    event.preventDefault();
    setIsCopying(true);
    setError('');
    try {
      const exported = await apiGet(`tours/${tour.id}/export`);
      const { tour_id: id } = await apiPost('tours/import', prepareTourCopy(exported, { firstDate, name: name.trim() }));
      // An import marks the name and address with its date, which a copy does not need.
      const saved = await apiPut(`tours/${id}`, { name: name.trim(), slug: name.trim() }).catch(() => null);
      onCopied({ name: name.trim(), url: saved?.url });
    } catch (failure) {
      setError(sprintf(__('The tour was not copied. %s'), failure.message));
      setIsCopying(false);
    }
  };

  return (
    <div className="fixed inset-0 z-[1000000] flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/60" onClick={close} />
      <form ref={panelRef} role="dialog" aria-modal="true" aria-labelledby="ct-copy-title" tabIndex={-1} onSubmit={copy} className="relative flex max-h-[90dvh] w-full max-w-md flex-col overflow-hidden rounded-2xl bg-white shadow-2xl outline-none">
        <DialogHeader id="ct-copy-title" onClose={close}>{__('Copy this tour')}</DialogHeader>
        <div className="flex flex-col gap-4 overflow-y-auto p-5 text-base text-slate-700">
          <label className="font-bold text-slate-800">
            {__('Name of the new tour')}
            <input type="text" required maxLength={400} data-autofocus value={name} onChange={(event) => setName(event.target.value)} className={field} />
          </label>
          <label className="font-bold text-slate-800">
            {__('First day')}
            <input type="date" min="2000-01-01" max="2099-12-31" value={firstDate} onChange={(event) => setFirstDate(event.target.value)} className={field} />
            <span className="mt-1 block text-sm font-normal text-slate-600">{__('The other days and the nights in hotels move along. Leave it empty to keep the old dates.')}</span>
          </label>
          <p>{__('The days, stops, photos, documents, route and drawings are copied. Stories, participants, access settings and the help page are not, so at first only administrators can open the new tour.')}</p>
          <p className="text-sm text-slate-600">{__('Both tours use the same photos. You can still delete the old tour later: the new one keeps them.')}</p>
          {error && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-800">{error}</p>}
          <div className="flex gap-2">
            <button type="submit" disabled={isCopying || !name.trim()} className="min-h-11 flex-1 rounded-xl bg-indigo-600 px-4 font-bold text-white transition-colors hover:bg-indigo-700 disabled:opacity-60">{isCopying ? __('Copying...') : __('Copy')}</button>
            <button type="button" onClick={close} disabled={isCopying} className="min-h-11 rounded-xl border border-slate-300 bg-white px-4 font-bold text-slate-700 transition-colors hover:bg-slate-100 disabled:opacity-60">{__('Cancel')}</button>
          </div>
        </div>
      </form>
    </div>
  );
}
