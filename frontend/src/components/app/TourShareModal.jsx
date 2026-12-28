import React, { useRef, useState } from 'react';

import { hasShareSheet } from '../../utils/shareLink';
import LinkCopyMenu from '../LinkCopyMenu';
import DialogHeader from '../ui/DialogHeader';
import { useDialog } from '../ui/useDialog';
import { shareBaseUrl } from '../../utils/shareUrl';
import ProfileShareDialog from './ProfileShareDialog';
import { useTourSharing } from './useTourSharing';
import { __ } from '../../i18n';

const choice = 'w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-left transition-colors hover:bg-slate-100';

export default function TourShareModal({ open, onClose }) {
  const { canShareStories, canShareTour: canShare, isOpenToAll } = useTourSharing();

  const panelRef = useRef(null);
  const [sharingProfile, setSharingProfile] = useState(false);
  useDialog(panelRef, onClose, { open: open && canShare && !sharingProfile });
  const close = () => {
    setSharingProfile(false);
    onClose();
  };

  if (!open || !canShare) return null;

  if (sharingProfile) return <ProfileShareDialog onClose={close} />;

  return (
    <div className="fixed inset-0 z-[1000000] flex items-center justify-center p-4">
      <div
        className="absolute inset-0 bg-slate-900/60 backdrop-blur-sm"
        onClick={onClose}
      />
      <div ref={panelRef} role="dialog" aria-modal="true" aria-labelledby="ct-share-title" tabIndex={-1} className="relative z-10 flex max-h-[90dvh] w-full max-w-sm flex-col overflow-hidden rounded-2xl bg-white shadow-2xl outline-none">
        <DialogHeader id="ct-share-title" onClose={onClose}>{__('Share')}</DialogHeader>
        <div className="flex flex-col gap-3 overflow-y-auto p-4">
          <LinkCopyMenu
            className="w-full"
            buttonClassName={choice}
            buildUrl={() => shareBaseUrl()}
            accessOnly
            iconClassName="hidden"
            buttonLabel={(
              <span>
                <span className="block text-base font-bold text-slate-800">{hasShareSheet() ? __('Share the whole tour') : __('Copy a link to the whole tour')}</span>
                <span className="block text-sm text-slate-600">{isOpenToAll ? __('Everybody may open this tour.') : __('Anyone who has this link can see the tour without logging in.')}</span>
              </span>
            )}
          />

          {canShareStories && (
            <button type="button" onClick={() => setSharingProfile(true)} className={choice}>
              <span className="block text-base font-bold text-slate-800">{__('Share my stories')}</span>
              <span className="block text-sm text-slate-600">{__('A link to a page with only your stories and photos.')}</span>
            </button>
          )}
        </div>
      </div>
    </div>
  );
}

