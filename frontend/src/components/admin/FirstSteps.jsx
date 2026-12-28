import React, { useState } from 'react';
import { useToast } from '../../context/ToastContext';
import Icon from '../Icon';
import { secondaryButton } from './tour-creator/fields';
import { saveSettings } from './useSiteSettings';
import { __, sprintf, withElements } from '../../i18n';

function Step({ action, children, isDone, title }) {
    return (
        <li className="flex gap-4 border-t border-slate-200 py-4 first:border-t-0 first:pt-0 last:pb-0">
            <span aria-hidden="true" className={`mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full ${isDone ? 'bg-emerald-600 text-white' : 'border-2 border-slate-300'}`}>
                {isDone && <Icon name="check" className="text-xs" />}
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0 max-w-prose">
                    <h3 className="font-bold text-slate-900">{title}{isDone && <span className="sr-only"> {__('(done)')}</span>}</h3>
                    <p className="text-sm leading-6 text-slate-600">{children}</p>
                </div>
                {!isDone && action}
            </div>
        </li>
    );
}

/** What a new website still needs. It goes away once there is a page with the list, and a tour. */
export default function FirstSteps({ hasTours, isBusy, onAddExample, onSettingsSaved }) {
    const { addToast } = useToast();
    const [steps, setSteps] = useState(() => window.communityTourAdminData?.firstSteps || {});
    const [isSaving, setIsSaving] = useState(false);
    const [isNeeded] = useState(!steps.directory_page_url || !hasTours);
    if (!isNeeded) return null;

    const save = async (values) => {
        setIsSaving(true);
        try {
            const answer = await saveSettings(values);
            setSteps(answer);
            onSettingsSaved({ ...values, ...answer });
        } catch (error) {
            addToast(sprintf(__('That did not work. %s'), error.message), 'error');
        }
        setIsSaving(false);
    };

    return (
        <section className="mb-8 rounded-lg border border-slate-200 bg-white p-6 shadow">
            <h2 className="mb-4 text-lg font-bold text-slate-900">{__('Getting started')}</h2>
            <ol>
                <Step
                    title={__('A page with the list of tours')}
                    isDone={Boolean(steps.directory_page_url)}
                    action={<button type="button" disabled={isSaving} onClick={() => save({ create_directory_page: true })} className={secondaryButton}>{__('Create the page')}</button>}
                >
                    {steps.directory_page_url
                        ? withElements(sprintf(__('Here it is: <link>%s</link>. Add it to the menu of your website when you are ready.'), steps.directory_page_url), {
                            link: <a href={steps.directory_page_url} target="_blank" rel="noreferrer" className="font-bold text-indigo-700 underline" />
                        })
                        : __('This makes a page called Tours, from which the tours get their addresses. If you have one already, choose it under Settings.')}
                </Step>
                <Step
                    title={__("Tours on people's phones")}
                    isDone={Boolean(steps.can_be_installed)}
                    action={<button type="button" disabled={isSaving || !steps.is_secure} onClick={() => save({ pwa_enable: 1 })} className={secondaryButton}>{__('Switch it on')}</button>}
                >
                    {steps.is_secure || steps.can_be_installed
                        ? __('People can put the tours on their home screen like an app, open them without a connection, and get alerts. Name and icon are under Settings.')
                        : __('People could install the tours like an app and get alerts, but that needs a website with https, which yours does not have yet.')}
                </Step>
                <Step
                    title={__('A first tour')}
                    isDone={hasTours}
                    action={<button type="button" disabled={isBusy} onClick={onAddExample} className={secondaryButton}>{isBusy ? __('Adding…') : __('Add the example tour')}</button>}
                >
                    {hasTours
                        ? __('Until you choose who may see a tour, only administrators can.')
                        : __('Create your own below, or look around in the example first: three days on Lake Lucerne, with a map, pictures and stories. Only administrators see it, and you can delete it at any time.')}
                </Step>
            </ol>
        </section>
    );
}
