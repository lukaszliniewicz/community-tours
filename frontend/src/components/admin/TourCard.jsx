import React, { useId, useState } from 'react';
import { useToast } from '../../context/ToastContext';
import { getEditUrl } from '../../utils/createTour';
import { copyTextToClipboard } from '../../utils/shareLink';
import { isEnabled } from '../LinkCopyMenu';
import Icon from '../Icon';
import { dangerButton, secondaryButton } from './tour-creator/fields';

const button = `${secondaryButton} gap-2`;

/** One tour in the list of the admin screen, with what can be done with it. */
export default function TourCard({ onDelete, onEditHelp, onExport, onMakeCopy, tour }) {
    const { addToast } = useToast();
    const [isOpen, setIsOpen] = useState(false);
    const moreId = useId();
    const openLink = isEnabled(tour.token_links_enabled) && tour.share_token;

    const copyLink = async (token = '') => {
        const url = new URL(tour.url);
        if (token) url.searchParams.set('token', token);
        try {
            await copyTextToClipboard(url.toString());
            addToast(token ? 'Link copied. It opens without logging in.' : 'Link copied.', 'success');
        } catch (error) {
            addToast(error.message, 'error');
        }
    };

    return (
        <li className="rounded-xl border border-slate-200 p-4 sm:p-5">
            <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
                <h3 className="min-w-0 text-lg font-bold text-slate-900">
                    <a href={tour.url} className="hover:text-indigo-700 hover:underline">{tour.name}</a>
                    {tour.year && <span className="ml-2 whitespace-nowrap text-sm font-medium text-slate-600">{tour.year}</span>}
                </h3>
                <div className="flex shrink-0 flex-wrap gap-2">
                    <a href={tour.url} className={button}><Icon name="map" /> Open</a>
                    <a href={getEditUrl(tour.url)} className={button}><Icon name="pen-to-square" /> Edit</a>
                    <button type="button" className={button} aria-expanded={isOpen} aria-controls={moreId} onClick={() => setIsOpen(!isOpen)}>
                        More <Icon name="chevron-down" className={isOpen ? 'rotate-180' : ''} />
                    </button>
                </div>
            </div>
            <div id={moreId} hidden={!isOpen} className="mt-4 border-t border-slate-200 pt-4">
                <div className="flex flex-wrap gap-2">
                    <button type="button" className={button} onClick={() => copyLink()}><Icon name="link" /> Copy the link</button>
                    {openLink && <button type="button" className={button} onClick={() => copyLink(tour.share_token)}><Icon name="key" /> Copy the link that opens without logging in</button>}
                    <button type="button" className={button} onClick={onMakeCopy}><Icon name="copy" /> Make a new tour from this one</button>
                    <button type="button" className={button} onClick={onEditHelp}><Icon name="book-open" /> Write help for this tour</button>
                    <button type="button" className={button} onClick={onExport}><Icon name="download" /> Save as a file</button>
                    <button type="button" className={`${dangerButton} gap-2`} onClick={onDelete}><Icon name="trash" /> Delete</button>
                </div>
                <p className="mt-4 text-sm text-slate-600">To show this tour within a page of your website, put <code className="break-all rounded bg-slate-100 px-1.5 py-0.5 text-slate-800">[community_tour id=&quot;{tour.id}&quot;]</code> there.</p>
            </div>
        </li>
    );
}
