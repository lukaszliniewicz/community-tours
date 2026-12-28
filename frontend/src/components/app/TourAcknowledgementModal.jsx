import React, { useEffect, useRef, useState } from 'react';

import { useTourStore } from '../../store/tourStore';
import { useDialog } from '../ui/useDialog';
import { __ } from '../../i18n';

const acknowledgementIsEnabled = (tourDetails) => (
  tourDetails?.ack_enable === true || Number(tourDetails?.ack_enable) === 1
);

export default function TourAcknowledgementModal({ showLoading }) {
  const tourDetails = useTourStore((state) => state.tourDetails);
  const [dismissed, setDismissed] = useState(true);

  useEffect(() => {
    if (!acknowledgementIsEnabled(tourDetails)) {
      setDismissed(true);
      return;
    }

    setDismissed(Boolean(
      sessionStorage.getItem(`tour_ack_${tourDetails.id}`),
    ));
  }, [tourDetails]);

  const panelRef = useRef(null);
  const open = !(dismissed || showLoading || !tourDetails);
  const handleDismiss = () => {
    sessionStorage.setItem(`tour_ack_${tourDetails.id}`, 'true');
    setDismissed(true);
  };
  useDialog(panelRef, handleDismiss, { open });

  if (!open) return null;

  return (
    <div className="fixed inset-0 z-[1000000] flex items-center justify-center p-4 sm:p-6">
      <div className="absolute inset-0 bg-slate-900/80 backdrop-blur-md" />
      <div ref={panelRef} role="dialog" aria-modal="true" aria-label={tourDetails.ack_title || __('Please note')} tabIndex={-1} className="outline-none bg-white rounded-2xl shadow-2xl w-full max-w-lg relative z-10 overflow-hidden flex flex-col animate-in zoom-in-95 duration-300">
        <h2 className="px-6 pt-6 text-xl font-bold text-slate-800">{tourDetails.ack_title || __('Please note')}</h2>
        <div className="px-6 py-4 overflow-y-auto max-h-[60dvh] custom-scrollbar bg-white">
          <div
            className="text-slate-700 leading-relaxed rich-text-content"
            dangerouslySetInnerHTML={{ __html: tourDetails.ack_message }}
          />
        </div>
        <div className="border-t border-slate-200 p-4">
          <button
            onClick={handleDismiss}
            className="bg-indigo-600 hover:bg-indigo-700 min-h-12 w-full rounded-xl px-8 font-bold text-white transition-colors"
          >
            {tourDetails.ack_button_text || __('OK')}
          </button>
        </div>
      </div>
    </div>
  );
}

