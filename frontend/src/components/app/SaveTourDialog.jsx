import React, { useEffect, useRef } from 'react';

import { forgetTour, describeCopy, saveTour, useSavedCopy } from '../../offline/savedTours';
import { useTourStore } from '../../store/tourStore';
import { formatDateTime } from '../../utils/dayDate';
import Icon from '../Icon';
import DialogHeader from '../ui/DialogHeader';
import { useDialog } from '../ui/useDialog';
import { __, _n, sprintf } from '../../i18n';

const primary = 'flex min-h-12 w-full items-center justify-center rounded-xl bg-indigo-600 px-4 text-base font-bold text-white transition-colors hover:bg-indigo-700';
const secondary = 'flex min-h-12 w-full items-center justify-center rounded-xl border border-slate-300 bg-white px-4 text-base font-bold text-slate-700 transition-colors hover:bg-slate-100';

const formatSize = (bytes) => {
  const megabytes = bytes / 1024 / 1024;
  return megabytes < 1 ? __('less than 1 MB') : sprintf(__('%s MB'), megabytes.toFixed(megabytes < 10 ? 1 : 0));
};

/** Safari clears what a site has stored after a week in which nobody opened it, except for sites on the home screen. */
const mayBeCleared = () => /iPhone|iPad|iPod/.test(navigator.userAgent) && !navigator.standalone;

function Progress({ done, total }) {
  return (
    <div role="status">
      <p className="mb-2 text-base font-bold text-slate-800">
        {total > 0 ? sprintf(__('Saving pictures and documents: %1$s of %2$s'), done, total) : __('Saving the days and stops...')}
      </p>
      <div className="h-2 overflow-hidden rounded-full bg-slate-200">
        <div className="h-full rounded-full bg-indigo-600 transition-[width]" style={{ width: `${total > 0 ? Math.round((done / total) * 100) : 5}%` }} />
      </div>
      <p className="mt-2 text-sm text-slate-600">{__('You can close this window. Keep the tour open until it is done.')}</p>
    </div>
  );
}

export default function SaveTourDialog({ device, onClose }) {
  const tourId = useTourStore((state) => state.tourDetails.id);
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const { copy, done, error, isSaving, total } = useSavedCopy();
  const panelRef = useRef(null);
  useDialog(panelRef, onClose);
  const isPhone = device === 'phone';
  useEffect(() => {
    describeCopy(tourId).catch(() => {});
  }, [tourId]);
  let title = isPhone ? __('Save this tour on this phone') : __('Save this tour on this device');
  if (copy) title = isPhone ? __('Saved on this phone') : __('Saved on this device');

  return (
    <div className="fixed inset-0 z-[1000000] flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" onClick={onClose} />
      <div ref={panelRef} role="dialog" aria-modal="true" aria-labelledby="ct-save-title" tabIndex={-1} className="relative z-10 flex max-h-[90dvh] w-full max-w-md flex-col overflow-hidden rounded-2xl bg-white shadow-2xl outline-none">
        <DialogHeader id="ct-save-title" onClose={onClose}>{title}</DialogHeader>
        <div className="flex flex-col gap-4 overflow-y-auto p-5 text-base leading-relaxed text-slate-700">
          {copy ? (
            <>
              <p>
                <strong className="block text-slate-800">{sprintf(__('As of %1$s, %2$s'), formatDateTime(copy.savedAt), formatSize(copy.bytes))}</strong>
                {copy.missing > 0 && !isSaving && ` ${sprintf(_n('%d picture or document is not saved yet.', '%d pictures or documents are not saved yet.', copy.missing), copy.missing)}`}
              </p>
              <p>{__('Without a connection, open the tour just as you do now, from the same icon or address. The copy is brought up to date whenever you open the tour with a connection.')}</p>
            </>
          ) : (
            <>
              <p>{__('Then you can read it without a connection: days, times, addresses, documents, the newest stories and small pictures.')}</p>
              <p>{__('The map, videos and other websites still need one.')}</p>
            </>
          )}
          {mayBeCleared() && <p>{__('Safari may remove the copy if you do not open the tour for a week, so open it once more shortly before you leave.')}</p>}
          {isLoggedIn && <p className="text-sm text-slate-600">{isPhone
            ? __('Whoever can unlock this phone can read the copy. Logging out removes it.')
            : __('Whoever can unlock this device can read the copy. Logging out removes it.')}</p>}
          {error && !isSaving && (
            <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-800">{error}</p>
          )}
          {isSaving ? <Progress done={done} total={total} /> : (
            <div className="flex flex-col gap-2">
              <button type="button" onClick={() => void saveTour(tourId)} className={copy ? secondary : primary}>
                <Icon name={copy ? 'rotate-right' : 'download'} className="mr-2" /> {copy ? __('Update now') : __('Save')}
              </button>
              {copy && (
                <button type="button" onClick={() => void forgetTour(tourId)} className={secondary}>
                  <Icon name="trash" className="mr-2" /> {isPhone ? __('Remove from this phone') : __('Remove from this device')}
                </button>
              )}
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
