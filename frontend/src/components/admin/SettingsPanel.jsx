import React, { useState } from 'react';
import { apiPost } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import Icon from '../Icon';
import { PeopleField } from './tour-creator/CreatorAccessInputs';
import { CheckField, SelectField, TextField, primaryButton, secondaryButton } from './tour-creator/fields';
import { __, sprintf, withElements } from '../../i18n';

const codeClass = 'break-all rounded bg-slate-100 px-1 font-mono text-slate-800 select-all';
const linkClass = 'font-bold text-indigo-700 underline';

function Section({ children, intro, title }) {
    return (
        <section className="border-t border-slate-200 py-6 first:border-t-0 first:pt-0">
            <h3 className="text-lg font-bold text-slate-900">{title}</h3>
            {intro && <p className="mt-1 max-w-prose text-sm leading-6 text-slate-600">{intro}</p>}
            <div className="mt-4 space-y-4">{children}</div>
        </section>
    );
}

function More({ children, title }) {
    return (
        <details className="group rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-700">
            <summary className="flex min-h-9 cursor-pointer list-none items-center justify-between font-bold">{title}<Icon name="chevron-down" className="transition-transform group-open:rotate-180" /></summary>
            <div className="space-y-4 pb-3 pt-2">{children}</div>
        </details>
    );
}

function ListOfTours({ change, draft, isSaving, pages, save, saved }) {
    return (
        <Section title={__('The list of tours')} intro={__('One page of your website shows all tours. Its address becomes the first part of the address of every tour, and stays so when you rename the page.')}>
            <SelectField label={__('Page')} value={draft.directory_page_id} onChange={value => change({ directory_page_id: Number(value) })} hint={draft.directory_page_id > 0 && withElements(sprintf(__('The list appears where <code>%s</code> stands on this page.'), '[community_tour_directory]'), { code: <code className={codeClass} /> })}>
                <option value={0}>{__('None')}</option>
                {pages.map(page => <option key={page.id} value={page.id}>{page.title} (/{page.slug}/)</option>)}
            </SelectField>
            {draft.directory_page_id === 0 && (
                <>
                    {saved.directory_page_id === 0 && (
                        <button type="button" disabled={isSaving} onClick={() => save({ create_directory_page: true })} className={secondaryButton}>{__('Create a page called Tours')}</button>
                    )}
                    <TextField label={__('First part of the address')} value={draft.tour_base_slug} placeholder="tour" onChange={value => change({ tour_base_slug: value })} hint={__('For example, tour makes /tour/lake-lucerne/. Links with the old address stop working when you change it.')} />
                </>
            )}
            <SelectField label={__('Who can see the list')} value={draft.directory_visibility} onChange={value => change({ directory_visibility: value })} hint={__('Each tour has a setting of its own for who can open it.')}>
                <option value="public">{__('Everyone')}</option>
                <option value="logged_in">{__('People who are logged in')}</option>
            </SelectField>
            <More title={__('Tours on other pages')}>
                <p>{withElements(sprintf(__('Put <code>%s</code> on any page or post to show one tour there. You find the number of each tour in the list of tours.'), '[community_tour id="1"]'), { code: <code className={codeClass} /> })}</p>
                <p>{withElements(sprintf(__('<code>%s</code> shows the help.'), '[community_tour_help]'), { code: <code className={codeClass} /> })}</p>
            </More>
        </Section>
    );
}

function OnPhones({ change, draft, isSaving, save, saved }) {
    const hasAlerts = Boolean(saved.vapid_public_key);
    return (
        <Section title={__('On phones')} intro={__('People can put the tours on their home screen like an app, open them without a connection, and get alerts.')}>
            <CheckField label={__('Let people install the tours')} checked={draft.pwa_enable} onChange={isOn => change({ pwa_enable: isOn ? 1 : 0 })} hint={!saved.is_secure && __('This needs a website with https, which yours does not have yet.')} />
            {draft.pwa_enable === 1 && (
                <>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <TextField label={__('Name')} value={draft.pwa_app_name} onChange={value => change({ pwa_app_name: value })} />
                        <TextField label={__('Short name')} value={draft.pwa_short_name} onChange={value => change({ pwa_short_name: value })} hint={__('It stands below the icon. About twelve letters fit.')} />
                        <TextField type="color" label={__('Colour of the top bar')} value={draft.pwa_theme_color} onChange={value => change({ pwa_theme_color: value })} />
                        <TextField type="color" label={__('Background while it opens')} value={draft.pwa_bg_color} onChange={value => change({ pwa_bg_color: value })} />
                    </div>
                    <TextField type="url" label={__('Address of the icon')} value={draft.pwa_icon_url} onChange={value => change({ pwa_icon_url: value })} hint={__('A square PNG picture, 512 by 512 pixels. If you leave this empty, the icon of your website is used.')} />
                    {saved.pwa_enable === 1 && !hasAlerts && (
                        <div className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                            <p>{__('Alerts are not set up yet.')}</p>
                            <button type="button" disabled={isSaving} onClick={() => save({ pwa_enable: 1 })} className={`${secondaryButton} mt-2`}>{__('Set up alerts')}</button>
                        </div>
                    )}
                    {hasAlerts && (
                        <More title={__('Keys for alerts')}>
                            <p>{__('Alerts are ready. These keys tell the phones that an alert comes from your website. If you change them, everybody has to switch alerts on again.')}</p>
                            <TextField label={__('Public key')} value={draft.vapid_public_key} onChange={value => change({ vapid_public_key: value })} />
                            <TextField type="password" autoComplete="new-password" label={__('Private key')} value={draft.vapid_private_key} onChange={value => change({ vapid_private_key: value })} />
                        </More>
                    )}
                </>
            )}
        </Section>
    );
}

function Assistants({ change, draft }) {
    return (
        <Section title={__('AI assistants')} intro={__('An assistant acts for the person who uses it, and sees and does no more than that person can here. What it reads, stories included, goes to the company that runs the assistant, so your privacy notice should mention it.')}>
            <CheckField label={__('Let people use the tours with an AI assistant (MCP)')} checked={draft.mcp_enable} onChange={isOn => change({ mcp_enable: isOn ? 1 : 0 })} />
            {draft.mcp_enable === 1 && (
                <>
                    <fieldset>
                        <legend className="text-sm font-bold text-slate-700">{__('What assistants may do')}</legend>
                        <CheckField type="radio" name="mcp_access" label={__('Whatever the person may do')} checked={draft.mcp_access === 'full'} onChange={() => change({ mcp_access: 'full' })} hint={__('Before it deletes something, shares a tour or sends messages, it is told to ask.')} />
                        <CheckField type="radio" name="mcp_access" label={__('Only read')} checked={draft.mcp_access === 'read'} onChange={() => change({ mcp_access: 'read' })} hint={__('Through this address, nobody can change or post anything.')} />
                    </fieldset>
                    <p className="text-sm leading-6 text-slate-600">
                        {withElements(
                            sprintf(
                                draft.mcp_has_sign_in_page
                                    ? __('Connect it to <code>%s</code>. Apps that can sign in through a website open the sign-in page of this one, which says what the app may do and asks for a yes. Others need a WordPress user name and an Application Password, which people create under Users > Profile.')
                                    : __('Connect it to <code>%s</code>. Sign in with a WordPress user name and an Application Password, which people create under Users > Profile.'),
                                draft.mcp_url
                            ),
                            { code: <code className={codeClass} /> }
                        )}
                    </p>
                </>
            )}
        </Section>
    );
}

function OtherServices({ change, draft }) {
    const { addToast } = useToast();
    const [email, setEmail] = useState('');
    const [isRegistering, setIsRegistering] = useState(false);
    const key = (name, label, hint, isSecret = false) => (
        <TextField label={label} hint={hint} value={draft[name]} onChange={value => change({ [name]: value })} {...(isSecret ? { type: 'password', autoComplete: 'new-password' } : {})} />
    );

    const register = async () => {
        setIsRegistering(true);
        try {
            const { client_id: id, client_secret: secret } = await apiPost('media/openverse/register', { email });
            change({ openverse_client_id: id, openverse_client_secret: secret });
            addToast(__('Openverse has sent you an e-mail with a link to confirm. Save the settings as well.'), 'success');
        } catch (failure) {
            addToast(sprintf(__('Openverse did not accept this. %s'), failure.message), 'error');
        }
        setIsRegistering(false);
    };

    return (
        <Section title={__('Other maps and pictures')} intro={__('The tours work without any of these. The map comes from OpenStreetMap and needs no key.')}>
            <More title={__('Google Maps')}>
                <p>{__("Adds Google's maps, its search for places, and routes by road, on foot and by public transport. Google asks for a payment card and charges above a monthly allowance.")}</p>
                {key('google_maps_browser_api_key', __('Key for the browser'), __('Everybody who opens a tour can see it. In the Google console, limit it to the address of your website.'))}
                {key('google_maps_server_api_key', __('Key for the server'), __('Nobody sees it. Limit it to Places, Geocoding and Routes, and to the address of your server.'), true)}
                {key('google_maps_map_id', __('Map ID'), __('Only for a map with a style of your own from the Google console.'))}
            </More>
            <More title={__('Stadia Maps')}>
                <p>{__('Adds more styles for the map, and routes by road, by bicycle and on foot.')}</p>
                {key('stadia_browser_api_key', __('Key for the browser'), __('Everybody who opens a tour can see it. Limit it to the address of your website.'))}
                {key('stadia_server_api_key', __('Key for the server'), __('Nobody sees it.'), true)}
            </More>
            <More title={__('Openverse, for pictures anybody may use')}>
                <p>{__('Organisers can search millions of free pictures for their tours. Without a registration, Openverse often refuses the search.')}</p>
                {!(draft.openverse_client_id && draft.openverse_client_secret) && (
                    <div className="flex flex-wrap items-end gap-2">
                        <TextField className="min-w-60 flex-1" type="email" label={__('Your e-mail address')} value={email} onChange={setEmail} />
                        <button type="button" onClick={register} disabled={isRegistering || !email} className={secondaryButton}>{isRegistering ? __('Registering…') : __('Register this website')}</button>
                    </div>
                )}
                {key('openverse_client_id', __('Client ID'))}
                {key('openverse_client_secret', __('Client secret'), '', true)}
                <p>
                    {withElements(__('If the registration fails here, your server may be blocked. You can <link>register on Openverse</link> and copy both values from there.'), {
                        link: <a className={linkClass} href="https://api.openverse.org/v1/#tag/auth/operation/register" target="_blank" rel="noreferrer" />
                    })}
                </p>
            </More>
        </Section>
    );
}

export default function SettingsPanel({ settings }) {
    const { change, draft, error, isSaving, load, save } = settings;

    if (!draft) {
        return (
            <div role={error ? 'alert' : 'status'} className="max-w-2xl rounded-lg bg-white p-6 shadow">
                {error ? (
                    <>
                        <p className="font-bold text-rose-800">{__('The settings could not be loaded, so nothing can be saved.')}</p>
                        <p className="mt-2 text-sm text-slate-600">{error}</p>
                        <button type="button" onClick={load} className={`${primaryButton} mt-4`}>{__('Try again')}</button>
                    </>
                ) : <p className="text-slate-600">{__('Loading settings…')}</p>}
            </div>
        );
    }

    return (
        <form onSubmit={event => { event.preventDefault(); save(); }} className="max-w-2xl rounded-lg bg-white p-6 shadow">
            <ListOfTours {...settings} />
            <Section title={__('Who can create tours')}>
                <PeopleField
                    label={__('Besides administrators')}
                    hint={__('They get a "New tour" button on the page with the list of tours, and organise the tours they create.')}
                    people={draft.tour_creators || []}
                    onChange={people => change({ tour_creators: people })}
                />
            </Section>
            <OnPhones {...settings} />
            <Section title={__('E-mails about new stories')} intro={__('New stories of a tour are collected and sent together. Replies and mentions go out at once.')}>
                <TextField type="number" min="0" max="10080" step="5" className="max-w-48" label={__('Collect for how many minutes')} value={draft.new_story_email_digest_delay_minutes} onChange={value => change({ new_story_email_digest_delay_minutes: parseInt(value, 10) || 0 })} />
            </Section>
            <Section title={__('Help for travellers')} intro={__('These stand above the help. You write its text under Help.')}>
                <TextField label={__('Heading')} value={draft.docs_heading} onChange={value => change({ docs_heading: value })} />
                <TextField rows={3} label={__('Introduction')} value={draft.docs_intro} onChange={value => change({ docs_intro: value })} />
                {draft.docs_page_url && <a href={draft.docs_page_url} target="_blank" rel="noreferrer" className={`inline-flex items-center text-sm ${linkClass}`}><Icon name="book-open" className="mr-1.5" /> {__('Open the help')}</a>}
            </Section>
            <Assistants {...settings} />
            <OtherServices {...settings} />
            <Section title={__('If you delete the plugin')} intro={__('Normally the tours stay on this website, and are there again when you install the plugin once more.')}>
                <CheckField
                    label={__('Delete the tours as well')}
                    checked={draft.delete_data}
                    onChange={isOn => change({ delete_data: isOn ? 1 : 0 })}
                    hint={__('All tours, stories, photos and settings then go together with the plugin, and cannot be brought back. Turning the plugin off never deletes anything.')}
                />
            </Section>
            <div className="sticky bottom-0 -mx-6 -mb-6 rounded-b-lg border-t border-slate-200 bg-white px-6 py-4">
                <button type="submit" disabled={isSaving} className={primaryButton}>{isSaving ? __('Saving…') : __('Save settings')}</button>
            </div>
        </form>
    );
}
