import React, { useRef } from 'react';

import { useTourStore } from '../../store/tourStore';
import Icon from '../Icon';
import DialogHeader from '../ui/DialogHeader';
import { useDialog } from '../ui/useDialog';
import { getVisibleDocuments } from './appViewModel';
import { __ } from '../../i18n';

export default function TourDocumentsModal() {
  const showTourDocs = useTourStore((state) => state.showTourDocs);
  const setShowTourDocs = useTourStore((state) => state.setShowTourDocs);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);

  const panelRef = useRef(null);
  useDialog(panelRef, () => setShowTourDocs(false), { open: Boolean(showTourDocs) });

  if (!showTourDocs) return null;

  const visibleDocuments = getVisibleDocuments(tourDetails, isLoggedIn);

  return (
    <div className="fixed inset-0 z-[100000] flex items-center justify-center p-4 sm:p-6">
      <div
        className="absolute inset-0 bg-slate-900/80 backdrop-blur-md"
        onClick={() => setShowTourDocs(false)}
      />
      <div ref={panelRef} role="dialog" aria-modal="true" aria-label={__('Documents')} tabIndex={-1} className="outline-none bg-white rounded-2xl shadow-2xl w-full max-w-md relative z-10 overflow-hidden flex flex-col">
        <DialogHeader onClose={() => setShowTourDocs(false)}>{__('Documents')}</DialogHeader>
        <div className="p-5 overflow-y-auto max-h-[60dvh] custom-scrollbar bg-slate-50">
          <div className="space-y-3">
            {visibleDocuments.map((document, index) => (
              <a
                key={document.id || `${document.url}-${index}`}
                href={document.url}
                target="_blank"
                rel="noreferrer"
                className="flex items-center p-4 bg-white rounded-xl border border-slate-200 transition-colors hover:border-indigo-300"
              >
                <Icon name="file-pdf" className="mr-4 shrink-0 text-2xl text-slate-600" />
                <span className="min-w-0 flex-1 text-base font-bold leading-snug text-slate-800">{document.title}</span>
                <Icon name="arrow-up-right-from-square" className="ml-3 shrink-0 text-slate-600" />
              </a>
            ))}
          </div>
        </div>
      </div>
    </div>
  );
}

