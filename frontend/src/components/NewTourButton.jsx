import React, { useRef, useState } from 'react';

import { createTour } from '../utils/createTour';
import DialogHeader from './ui/DialogHeader';
import Icon from './Icon';
import { useDialog } from './ui/useDialog';
import { __, sprintf } from '../i18n';

function NewTourDialog({ onClose }) {
  const [name, setName] = useState('');
  const [isCreating, setIsCreating] = useState(false);
  const [error, setError] = useState('');
  const panelRef = useRef(null);
  const close = () => !isCreating && onClose();
  useDialog(panelRef, close);

  const create = async (event) => {
    event.preventDefault();
    setIsCreating(true);
    setError('');
    try {
      await createTour(name);
    } catch (failure) {
      setError(sprintf(__('The tour was not created. %s'), failure.message));
      setIsCreating(false);
    }
  };

  return (
    <div className="fixed inset-0 z-[1000000] flex items-center justify-center p-4 text-left">
      <div className="absolute inset-0 bg-slate-900/60" onClick={close} />
      <form ref={panelRef} role="dialog" aria-modal="true" aria-labelledby="ct-new-tour-title" tabIndex={-1} onSubmit={create} className="relative flex max-h-[90dvh] w-full max-w-md flex-col overflow-hidden rounded-2xl bg-white shadow-2xl outline-none">
        <DialogHeader id="ct-new-tour-title" onClose={close}>{__('New tour')}</DialogHeader>
        <div className="flex flex-col gap-4 overflow-y-auto p-5 text-base text-slate-700">
          <label className="font-bold text-slate-800">
            {__('Name of the tour')}
            <input type="text" required maxLength={400} data-autofocus value={name} onChange={(event) => setName(event.target.value)} className="mt-1 block min-h-11 w-full rounded-lg border border-slate-400 bg-white px-3 text-base text-slate-900 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
          <p>{__('It opens in the Creator, where you add the days and stops. Until you choose who may see it, only you and the administrators of this website can.')}</p>
          {error && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-800">{error}</p>}
          <div className="flex gap-2">
            <button type="submit" disabled={isCreating || !name.trim()} className="min-h-11 flex-1 rounded-xl bg-indigo-600 px-4 font-bold text-white transition-colors hover:bg-indigo-700 disabled:opacity-60">{isCreating ? __('Creating…') : __('Create')}</button>
            <button type="button" onClick={close} disabled={isCreating} className="min-h-11 rounded-xl border border-slate-300 bg-white px-4 font-bold text-slate-700 transition-colors hover:bg-slate-100 disabled:opacity-60">{__('Cancel')}</button>
          </div>
        </div>
      </form>
    </div>
  );
}

/** For administrators and the people they chose. Nobody else sees it. */
export default function NewTourButton({ className = '' }) {
  const [isOpen, setIsOpen] = useState(false);
  if (!window.communityTourData?.canCreateTours) return null;

  return (
    <>
      <button type="button" onClick={() => setIsOpen(true)} className={`flex min-h-11 items-center rounded-lg bg-indigo-600 px-4 text-sm font-bold text-white shadow-sm transition-colors hover:bg-indigo-700 ${className}`}>
        <Icon name="plus" className="mr-2" /> {__('New tour')}
      </button>
      {isOpen && <NewTourDialog onClose={() => setIsOpen(false)} />}
    </>
  );
}
