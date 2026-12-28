import React, { useRef, useState } from 'react';

import { useToast } from '../../context/ToastContext';
import { useTourStore } from '../../store/tourStore';
import { hasShareSheet, shareLink } from '../../utils/shareLink';
import { isEnabled } from '../LinkCopyMenu';
import DialogHeader from '../ui/DialogHeader';
import { useDialog } from '../ui/useDialog';
import { buildProfileLink, stopProfileSharing } from './profileLink';
import { __ } from '../../i18n';

/** What a link to the signed-in traveller's own stories shows, and a way to take it back. */
export default function ProfileShareDialog({ onClose }) {
  const tourDetails = useTourStore((state) => state.tourDetails);
  const isShared = useTourStore((state) => Boolean(state.profileShareToken));
  const { addToast, confirmAction } = useToast();
  const [includePlaces, setIncludePlaces] = useState(
    () => useTourStore.getState().profileSharePlaces,
  );
  const [busy, setBusy] = useState(false);
  const panelRef = useRef(null);
  useDialog(panelRef, onClose);

  const run = async (action, doneMessage) => {
    setBusy(true);
    try {
      const result = await action();
      const message = typeof doneMessage === 'function' ? doneMessage(result) : doneMessage;
      if (message) addToast(message, 'success');
      onClose();
    } catch (error) {
      addToast(error?.message || __('The link could not be changed. Please try again.'), 'error');
      setBusy(false);
    }
  };
  const share = (reset = false) => shareLink(
    buildProfileLink(tourDetails, { includePlaces, reset }),
    tourDetails?.name,
  );
  const replaceLink = async () => {
    if (await confirmAction(__('The link you shared before will stop working.'), __('Make a new link'), __('Make a new link'))) {
      await run(
        () => share(true),
        (result) => (result === 'copied' ? __('New link copied. The old link no longer works.') : __('The old link no longer works.')),
      );
    }
  };
  const stopSharing = async () => {
    if (await confirmAction(__('Nobody will be able to open the link you shared.'), __('Stop sharing'), __('Stop sharing'))) {
      await run(() => stopProfileSharing(tourDetails), __('Your stories are no longer shared.'));
    }
  };

  const secondary = 'min-h-11 flex-1 rounded-xl border border-slate-300 px-3 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-50 disabled:opacity-60';

  return (
    <div className="fixed inset-0 z-[1000010] flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" onClick={onClose} />
      <div
        ref={panelRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="ct-share-profile-title"
        tabIndex={-1}
        className="relative z-10 flex max-h-[90dvh] w-full max-w-sm flex-col overflow-hidden rounded-2xl bg-white shadow-2xl outline-none"
      >
        <DialogHeader id="ct-share-profile-title" onClose={onClose}>{__('Share my stories')}</DialogHeader>
        <div className="overflow-y-auto p-5">
        <p className="text-base leading-relaxed text-slate-700">
          {isEnabled(tourDetails?.token_links_enabled)
            ? __('People with the link see a page with your stories and photos, without the rest of the tour.')
            : __('The link opens a page with your stories and photos. Only people who can see this tour can open it.')}
          {' '}{__('Stories only for participants are not on it.')}
        </p>
        <label className="my-4 flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3">
          <input
            type="checkbox"
            className="mt-0.5 h-5 w-5 shrink-0 accent-indigo-600"
            checked={includePlaces}
            onChange={(event) => setIncludePlaces(event.target.checked)}
          />
          <span className="text-sm text-slate-700">
            <span className="block font-bold">{__('Include places I saved on the map')}</span>
            {__('They can show where you stay or go on your own.')}
          </span>
        </label>
        <button
          type="button"
          data-autofocus
          disabled={busy}
          onClick={() => run(() => share(), (result) => result === 'copied' && __('Link copied.'))}
          className="min-h-11 w-full rounded-xl bg-indigo-600 px-4 font-bold text-white transition-colors hover:bg-indigo-700 disabled:opacity-60"
        >
          {hasShareSheet() ? __('Share link') : __('Copy link')}
        </button>
        {isShared && (
          <div className="mt-3 flex gap-2">
            <button type="button" disabled={busy} onClick={replaceLink} className={secondary}>{__('Make a new link')}</button>
            <button type="button" disabled={busy} onClick={stopSharing} className={secondary}>{__('Stop sharing')}</button>
          </div>
        )}
        </div>
      </div>
    </div>
  );
}
