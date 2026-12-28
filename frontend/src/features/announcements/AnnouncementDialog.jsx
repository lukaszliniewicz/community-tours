import React, { useEffect, useRef, useState } from 'react';

import { apiPost } from '../../api/client';
import DialogHeader from '../../components/ui/DialogHeader';
import { useDialog } from '../../components/ui/useDialog';
import { useToast } from '../../context/ToastContext';
import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import { useTourStore } from '../../store/tourStore';
import { useConfirmDiscard, useIsOpen, useUnsavedChanges } from '../../utils/unsavedChanges';
import FormError from '../stories/FormError';
import { getPinChoices, MAX_LENGTH } from './announcements';
import { __, _n, sprintf } from '../../i18n';

const SHOW_LEFT_BELOW = 100;

const describeReach = (recipients) => {
  if (recipients === null) return __('Everybody on the tour gets it by email and on the website, and as an alert on their phone if they have switched that on.');
  if (recipients === 0) return __('At the moment nobody would get a message, because there is no other participant or nobody wants announcements. It is only shown in the tour.');
  return sprintf(_n(
    '%d person will get it by email and on the website, and as an alert on their phone if they have switched that on.',
    '%d people will get it by email and on the website, and as an alert on their phone if they have switched that on.',
    recipients,
  ), recipients);
};

/**
 * Lets an organiser tell everybody on the tour something.
 *
 * @param {object} props
 * @param {string} [props.initialMessage] A text to start with. It can be closed without a question.
 * @param {() => void} [props.onSent] Also called when the dialog was left while it was being sent.
 * @param {string} [props.visibility] Who can open the tour, if the page does not know it yet.
 */
export default function AnnouncementDialog({ initialMessage = '', onClose, onSent, visibility }) {
  const addAnnouncement = useTourStore((state) => state.addAnnouncement);
  const isPublic = useTourStore((state) => ['public', 'public_no_stories'].includes(visibility ?? state.tourDetails?.visibility));
  const loadAnnouncements = useTourStore((state) => state.loadAnnouncements);
  const tourId = useTourStore((state) => state.tourId);
  const { addToast } = useToast();
  const [message, setMessage] = useState(initialMessage);
  const [pin, setPin] = useState('tomorrow');
  const [audience, setAudience] = useState('participants');
  const [recipients, setRecipients] = useState(null);
  const [isSending, setIsSending] = useState(false);
  const [error, setError] = useState('');
  const isBlank = message.trim() === '';
  const charactersLeft = MAX_LENGTH - message.length;

  useEffect(() => {
    let isCurrent = true;
    loadAnnouncements().then((answer) => { if (isCurrent) setRecipients(answer?.recipients ?? null); });
    return () => { isCurrent = false; };
  }, [loadAnnouncements]);

  const hasOwnWords = isSending || (!isBlank && message !== initialMessage);
  useUnsavedChanges(hasOwnWords, isSending);
  const isOpen = useIsOpen();
  const confirmDiscard = useConfirmDiscard();
  const close = async () => {
    if (!hasOwnWords || await confirmDiscard()) onClose();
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
      const { until } = getPinChoices().find(({ id }) => id === pin);
      const { recipients: reached, ...announcement } = await apiPost(`tours/${tourId}/announcements`, {
        message,
        audience,
        ...(until && { pinned_until: until.toISOString() }),
      });
      addAnnouncement(announcement);
      onSent?.();
      addToast(reached > 0 ? sprintf(_n('Your announcement is on its way to %d person.', 'Your announcement is on its way to %d people.', reached), reached) : __('Your announcement is in the tour.'), 'success');
      if (isOpen.current) onClose();
    } catch (requestError) {
      const text = sprintf(__('Your announcement was not sent. %s'), requestError.message);
      if (!isOpen.current) addToast(text, 'error');
      setError(text);
      setIsSending(false);
    }
  };

  const field = 'mt-2 block w-full rounded-lg border border-slate-300 bg-white text-base font-normal text-slate-900 outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500 sm:text-sm';
  const renderReader = (value, label, hint) => (
    <label className="flex min-h-11 cursor-pointer items-start gap-3 py-2.5 text-sm text-slate-800">
      <input type="radio" name="audience" value={value} checked={audience === value} onChange={() => setAudience(value)} className="mt-0.5 h-5 w-5 shrink-0" />
      <span>
        {label}
        {hint && <span className="block text-slate-600">{hint}</span>}
      </span>
    </label>
  );

  return (
    <div
      className="fixed inset-0 z-[1000010] flex items-end justify-center bg-slate-900/70 sm:items-center sm:p-6"
      onClick={(event) => { event.stopPropagation(); void close(); }}
    >
      <form
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="ct-announcement-title"
        tabIndex={-1}
        onClick={(event) => event.stopPropagation()}
        onSubmit={send}
        className="flex max-h-[100dvh] w-full max-w-lg flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl outline-none sm:rounded-2xl"
      >
        <DialogHeader id="ct-announcement-title" onClose={close}>{__('Write an announcement')}</DialogHeader>
        <div className="space-y-4 overflow-y-auto p-5">
          <p className="text-sm leading-6 text-slate-700">{describeReach(recipients)}</p>
          <label className="block text-sm font-bold text-slate-800">
            {__('What does everybody need to know?')}
            <textarea
              data-autofocus
              value={message}
              onChange={(event) => setMessage(event.target.value)}
              maxLength={MAX_LENGTH}
              rows={5}
              placeholder={__('The coach leaves at 08:30, not at 09:00.')}
              className={`${field} p-3 placeholder:text-slate-500`}
            />
            {charactersLeft < SHOW_LEFT_BELOW && <span className="mt-1 block font-normal text-slate-600">{sprintf(_n('%d character left', '%d characters left', charactersLeft), charactersLeft)}</span>}
          </label>
          <label className="block text-sm font-bold text-slate-800">
            {__('Keep it at the top of the tour until')}
            <select value={pin} onChange={(event) => setPin(event.target.value)} className={`${field} min-h-11 px-3`}>
              {getPinChoices().map(({ id, label }) => <option key={id} value={id}>{label}</option>)}
            </select>
          </label>
          <fieldset>
            <legend className="text-sm font-bold text-slate-800">{__('Who can read it in the tour')}</legend>
            {renderReader('participants', __('Participants and organisers'))}
            {renderReader('everyone', __('Everyone who can open the tour'), isPublic ? __('This tour is public, so that is anybody.') : __('Also people without an account who have the link.'))}
          </fieldset>
          <FormError>{error}</FormError>
        </div>
        <div className="flex shrink-0 justify-end gap-2 border-t border-slate-200 px-5 py-3">
          <button type="button" onClick={close} className="min-h-11 rounded-lg px-4 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100">
            {__('Cancel')}
          </button>
          <button
            type="submit"
            disabled={isBlank || isSending}
            className="min-h-11 rounded-lg bg-indigo-600 px-5 text-sm font-bold text-white transition-colors hover:bg-indigo-700 disabled:opacity-50"
          >
            {isSending ? __('Sending...') : (recipients > 0 && sprintf(_n('Send to %d person', 'Send to %d people', recipients), recipients)) || (recipients === 0 && __('Show in the tour')) || __('Send')}
          </button>
        </div>
      </form>
    </div>
  );
}
