import React, { useEffect, useMemo, useState } from 'react';
import AnnouncementDialog from '../../../features/announcements/AnnouncementDialog';
import { getProgrammeChanges, writeAnnouncement } from '../../../features/announcements/programmeChanges';
import { useTourStore } from '../../../store/tourStore';
import { getTourNowParts } from '../../../utils/tourUtils';
import Icon from '../../Icon';
import { primaryButton, secondaryButton } from './fields';
import { __, _n, sprintf } from '../../../i18n';

/**
 * Offers a ready-written announcement when the published programme no longer is what people know. It
 * adds up everything since the editor was opened or since they were told last, however often the
 * organiser publishes in between.
 */
export default function ProgrammeNews({ isPublishing, keepFocus, published: { days, settings } }) {
    const loadAnnouncements = useTourStore((state) => state.loadAnnouncements);
    const [knownDays, setKnownDays] = useState(days);
    const [declined, setDeclined] = useState('');
    const [hasReaders, setHasReaders] = useState(false);
    const [isWriting, setIsWriting] = useState(false);
    const changes = useMemo(
        () => getProgrammeChanges(knownDays, days, { today: getTourNowParts(settings.timezone).date, year: settings.year }),
        [days, knownDays, settings.timezone, settings.year]
    );
    const news = changes.join('\n');

    useEffect(() => {
        if (!news || isPublishing) return undefined;
        let isCurrent = true;
        // Without an answer the offer is made, because the announcement says itself whom it reaches.
        loadAnnouncements().then((answer) => { if (isCurrent) setHasReaders(answer?.recipients !== 0); });
        return () => { isCurrent = false; };
    }, [isPublishing, loadAnnouncements, news]);
    useEffect(keepFocus);

    const isOffered = Boolean(news) && news !== declined && hasReaders && !isPublishing;
    return (
        <>
            <div role="status">
                {isOffered && (
                    <div className="border-b border-amber-300 bg-amber-50 px-4 py-3 text-sm text-slate-900">
                        <p className="flex gap-2 font-bold">
                            <Icon name="bullhorn" className="mt-0.5 shrink-0 text-amber-800" />
                            {sprintf(_n('Tell everybody on the tour about this change?', 'Tell everybody on the tour about these %d changes?', changes.length), changes.length)}
                        </p>
                        <p className="mt-1 line-clamp-3 whitespace-pre-line break-words">{news}</p>
                        <div className="mt-2 flex flex-wrap gap-2">
                            <button type="button" onClick={() => setIsWriting(true)} className={primaryButton}>{__('Write an announcement')}</button>
                            <button type="button" onClick={() => setDeclined(news)} className={secondaryButton}>{__('Not now')}</button>
                        </div>
                    </div>
                )}
            </div>
            {isWriting && (
                <AnnouncementDialog
                    initialMessage={writeAnnouncement(changes)}
                    onClose={() => setIsWriting(false)}
                    onSent={() => setKnownDays(days)}
                    visibility={settings.visibility}
                />
            )}
        </>
    );
}
