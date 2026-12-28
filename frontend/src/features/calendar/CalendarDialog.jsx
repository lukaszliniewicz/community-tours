import React, { useCallback, useEffect, useRef, useState } from 'react';

import { apiPost } from '../../api/client';
import Icon from '../../components/Icon';
import DialogHeader from '../../components/ui/DialogHeader';
import { useDialog } from '../../components/ui/useDialog';
import { useToast } from '../../context/ToastContext';
import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import { useTourStore } from '../../store/tourStore';
import { copyTextToClipboard } from '../../utils/shareLink';
import { getAppleLink, getCalendarAddress, getCalendarOffer, getGoogleLink, readDevice } from './calendar';
import { __, sprintf } from '../../i18n';

const button = 'flex min-h-12 w-full items-center justify-center rounded-xl px-4 text-base font-bold transition-colors';
const primary = `${button} bg-indigo-600 text-white hover:bg-indigo-700`;
const secondary = `${button} border border-slate-300 bg-white text-slate-700 hover:bg-slate-100`;

function MissingTimeZone({ onClose, onOpenCreator }) {
  return (
    <>
      <p>{__('The stops have times, but this tour has no time zone yet, so a calendar abroad would show the wrong ones.')}</p>
      <p>{__('Edit the tour, choose “Time zone of the tour” in its settings and publish. Then everybody on the tour can add it to their calendar.')}</p>
      <button
        type="button"
        onClick={() => {
          onClose();
          onOpenCreator();
        }}
        className={primary}
      >
        <Icon name="pen-to-square" className="mr-2" /> {__('Edit this tour')}
      </button>
    </>
  );
}

function Choices({ address }) {
  const { addToast } = useToast();
  const { hasAppleCalendar, isAndroid, isPhone } = readDevice(navigator.userAgent);
  const copy = () => copyTextToClipboard(address)
    .then(() => addToast(__('Address copied.'), 'success'))
    .catch((error) => addToast(error.message, 'error'));

  return (
    <>
      {hasAppleCalendar && (
        <a href={getAppleLink(address)} className={primary}><Icon name="calendar-plus" className="mr-2" /> {__('Apple Calendar')}</a>
      )}
      {isPhone ? (
        <div className="rounded-xl bg-slate-100 p-4 text-sm">
          <strong className="block text-base text-slate-800">{__('Google Calendar')}</strong>
          {__('Google adds a calendar like this only on a computer. Open this tour there and choose “Add to my calendar”. After that your phone shows it too.')}
          {isAndroid && <span className="mt-2 block">{__('No computer? The calendar file in the itinerary, under Download, has the programme as it is today.')}</span>}
        </div>
      ) : (
        <a href={getGoogleLink(address)} target="_blank" rel="noreferrer" className={hasAppleCalendar ? secondary : primary}>
          <Icon name="calendar-plus" className="mr-2" /> {__('Google Calendar')}
        </a>
      )}
      <div>
        <button type="button" onClick={copy} className={secondary}><Icon name="copy" className="mr-2" /> {__('Copy the address')}</button>
        <p className="mt-1.5 text-sm text-slate-600">{__('For Outlook and other calendars. Look there for “Subscribe from web” or “From URL”.')}</p>
      </div>
    </>
  );
}

/** Puts the tour into somebody's own calendar, which then fetches every change. */
export default function CalendarDialog({ onClose, onOpenCreator }) {
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const isPublic = useTourStore((state) => ['public', 'public_no_stories'].includes(state.tourDetails.visibility));
  const offer = useTourStore(getCalendarOffer);
  const tourId = useTourStore((state) => state.tourDetails.id);
  const { homeUrl = '/', shareToken = '' } = window.communityTourData || {};
  const { addToast, confirmAction } = useToast();
  // Whoever is logged in gets a key of their own, which has to be fetched first.
  const [key, setKey] = useState(() => (isLoggedIn ? null : isPublic ? '' : shareToken));
  const [error, setError] = useState('');
  const panelRef = useRef(null);
  useDialog(panelRef, onClose);
  useModalBackNavigation(true, onClose);

  const fetchKey = useCallback(() => {
    setError('');
    return apiPost(`tours/${tourId}/profile/token`, { kind: 'calendar' })
      .then((answer) => setKey(answer.calendar_token))
      .catch((problem) => setError(sprintf(__('Your address could not be made. %s'), problem.message)));
  }, [tourId]);
  useEffect(() => {
    if (key === null && offer === 'ready') void fetchKey();
  }, [fetchKey, key, offer]);

  const switchOff = async () => {
    const isSure = await confirmAction(__('Calendars that use this address get no more changes. You get a new address when you open this window again.'), __('Switch off this address?'), __('Switch off'));
    if (!isSure) return;
    try {
      await apiPost(`tours/${tourId}/profile/token`, { action: 'revoke', kind: 'calendar' });
      addToast(__('The address is switched off. Remove the tour in your calendar app as well.'), 'success');
      onClose();
    } catch (problem) {
      addToast(sprintf(__('The address could not be switched off. %s'), problem.message), 'error');
    }
  };

  return (
    <div className="fixed inset-0 z-[1000000] flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" onClick={onClose} />
      <div ref={panelRef} role="dialog" aria-modal="true" aria-labelledby="ct-calendar-title" tabIndex={-1} className="relative z-10 flex max-h-[90dvh] w-full max-w-md flex-col overflow-hidden rounded-2xl bg-white shadow-2xl outline-none">
        <DialogHeader id="ct-calendar-title" onClose={onClose}>{__('Add to my calendar')}</DialogHeader>
        <div className="flex flex-col gap-4 overflow-y-auto p-5 text-base leading-relaxed text-slate-700">
          {offer === 'needs-time-zone' ? <MissingTimeZone onClose={onClose} onOpenCreator={onOpenCreator} /> : (
            <>
              <p>{__('Your calendar then shows the days and stops of this tour, and fetches changes by itself. That can take a day or longer, so on the day itself look here in the tour.')}</p>
              {error && (
                <div role="alert" className="rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-800">
                  {error}
                  <button type="button" onClick={fetchKey} className={`${secondary} mt-3`}>{__('Try again')}</button>
                </div>
              )}
              {key === null && !error && <p role="status" className="font-bold text-slate-800">{__('Making your address...')}</p>}
              {key !== null && <Choices address={getCalendarAddress(homeUrl, tourId, key)} />}
              {key && (
                <div className="border-t border-slate-200 pt-4 text-sm text-slate-600">
                  {key === shareToken ? <p>{__('The address contains the link you were given, which opens the whole tour, so keep it to yourself.')}</p> : (
                    <>
                      <p>{__('Whoever has this address can read the programme, so keep it to yourself.')}</p>
                      <button type="button" onClick={switchOff} className="mt-1 min-h-11 font-bold text-indigo-700 underline underline-offset-2 hover:text-indigo-900">
                        {__('Switch off this address')}
                      </button>
                    </>
                  )}
                </div>
              )}
            </>
          )}
        </div>
      </div>
    </div>
  );
}
