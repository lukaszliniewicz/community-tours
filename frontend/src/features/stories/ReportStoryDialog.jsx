import React, { useRef, useState } from 'react';

import { apiPost } from '../../api/client';
import DialogHeader from '../../components/ui/DialogHeader';
import { useDialog } from '../../components/ui/useDialog';
import { useToast } from '../../context/ToastContext';
import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import { isReply } from '../../store/storyThreads';
import { useTourStore } from '../../store/tourStore';
import { useConfirmDiscard, useIsOpen, useUnsavedChanges } from '../../utils/unsavedChanges';
import FormError from './FormError';

/** Tells the organisers what is wrong with a story. Whoever can read it may do so. */
export default function ReportStoryDialog({ onClose, story }) {
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const patchStory = useTourStore((state) => state.patchStory);
  const { addToast } = useToast();
  const [reason, setReason] = useState('');
  const [isSending, setIsSending] = useState(false);
  const [error, setError] = useState('');
  const isBlank = reason.trim() === '';
  const name = isReply(story) ? 'reply' : 'story';

  useUnsavedChanges(!isBlank, isSending);
  const isOpen = useIsOpen();
  const confirmDiscard = useConfirmDiscard();
  const close = async () => {
    if (isBlank || await confirmDiscard()) onClose();
  };
  const dialogRef = useRef(null);
  useDialog(dialogRef, close);
  useModalBackNavigation(true, close);

  const send = async (event) => {
    event.preventDefault();
    if (isBlank || isSending) return;
    setIsSending(true);
    setError('');
    try {
      await apiPost(`stories/${story.id}/report`, { reason });
    } catch (requestError) {
      const message = `Your report was not sent. ${requestError.message}`;
      if (!isOpen.current) addToast(message, 'error');
      setError(message);
      setIsSending(false);
      return;
    }
    if (isLoggedIn) patchStory(story.id, { user_has_reported: true });
    addToast('Thank you. The organisers will look at it.', 'success');
    if (isOpen.current) onClose();
  };

  return (
    <div
      className="fixed inset-0 z-[1000010] flex items-end justify-center bg-slate-900/70 sm:items-center sm:p-6"
      onClick={(event) => { event.stopPropagation(); void close(); }}
    >
      <form
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="ct-report-title"
        tabIndex={-1}
        onClick={(event) => event.stopPropagation()}
        onSubmit={send}
        className="flex max-h-[100dvh] w-full max-w-lg flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl outline-none sm:rounded-2xl"
      >
        <DialogHeader id="ct-report-title" onClose={close}>Report this {name}</DialogHeader>
        <div className="space-y-4 overflow-y-auto p-5">
          <p className="text-sm leading-6 text-slate-700">
            {isLoggedIn
              ? 'The organisers of the tour read your report and decide what happens. They see your name, but the author never does.'
              : 'The organisers of the tour read your report and decide what happens. If you would like an answer, say how they can reach you, because you are not logged in.'}
          </p>
          {story.user_has_reported && (
            <p className="text-sm font-bold leading-6 text-slate-800">You have reported this {name} already. A new report replaces it.</p>
          )}
          <label className="block text-sm font-bold text-slate-800">
            What is wrong with it?
            <textarea
              data-autofocus
              value={reason}
              onChange={(event) => setReason(event.target.value)}
              maxLength={1000}
              rows={5}
              className="mt-2 block w-full rounded-lg border border-slate-300 p-3 text-base font-normal text-slate-900 outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500 sm:text-sm"
            />
          </label>
          <FormError>{error}</FormError>
        </div>
        <div className="flex shrink-0 justify-end gap-2 border-t border-slate-200 px-5 py-3">
          <button type="button" onClick={close} className="min-h-11 rounded-lg px-4 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100">
            Cancel
          </button>
          <button
            type="submit"
            disabled={isBlank || isSending}
            className="min-h-11 rounded-lg bg-indigo-600 px-5 text-sm font-bold text-white transition-colors hover:bg-indigo-700 disabled:opacity-50"
          >
            {isSending ? 'Sending...' : 'Send report'}
          </button>
        </div>
      </form>
    </div>
  );
}
