import React, { useState, useEffect, useCallback, useRef } from 'react';
import TourManager from './TourManager';
import DocsEditor from './DocsEditor';
import { PeopleField } from './tour-creator/CreatorAccessInputs';
import { apiGet, apiPost } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import Icon from '../Icon';

export default function AdminDashboard() {
    const { addToast, confirmAction } = useToast();
    const [view, setView] = useState('tours');
    const [globalSettings, setGlobalSettings] = useState({
        stadia_browser_api_key: '',
        stadia_server_api_key: '',
        google_maps_browser_api_key: '',
        google_maps_server_api_key: '',
        google_maps_map_id: '',
        openverse_client_id: '',
        openverse_client_secret: '',
        directory_page_id: 0,
        directory_visibility: 'public',
        tour_base_slug: 'tour',
        docs_page_id: 0,
        docs_page_url: '',
        docs_heading: 'How to use the tours',
        docs_intro: 'Clear guidance for people joining a tour and for people creating one, with screenshots and clips placed exactly where they help.',
        new_story_email_digest_delay_minutes: 60,
        pwa_enable: 0,
        pwa_app_name: 'Community Tour',
        pwa_short_name: 'Tour',
        pwa_theme_color: '#000000',
        pwa_bg_color: '#ffffff',
        pwa_icon_url: '',
        mcp_enable: 0,
        mcp_access: 'full',
        mcp_url: '',
        vapid_public_key: '',
        vapid_private_key: ''
    });
    const [saving, setSaving] = useState(false);
    // The settings as the server has them; null until they have been read.
    const [savedSettings, setSavedSettings] = useState(null);
    const [loadError, setLoadError] = useState('');
    const docsDirtyRef = useRef(false);
    const [wpPages, setWpPages] = useState([]);
    
    const [openverseEmail, setOpenverseEmail] = useState('');
    const [registeringOpenverse, setRegisteringOpenverse] = useState(false);
    const [showManualOpenverse, setShowManualOpenverse] = useState(false);

    const loadSettings = useCallback(async () => {
        setLoadError('');
        try {
            const [data, pages] = await Promise.all([apiGet('settings'), apiGet('wp-pages')]);
            if (!data) throw new Error('The server sent no settings.');
            const loaded = {
                ...data,
                directory_page_id: parseInt(data?.directory_page_id, 10) || 0,
                directory_visibility: data?.directory_visibility || 'public',
                tour_base_slug: data?.tour_base_slug || 'tour',
                pwa_enable: parseInt(data?.pwa_enable, 10) || 0,
                pwa_app_name: data?.pwa_app_name || 'Community Tour',
                pwa_short_name: data?.pwa_short_name || 'Tour',
                pwa_theme_color: data?.pwa_theme_color || '#000000',
                pwa_bg_color: data?.pwa_bg_color || '#ffffff',
                pwa_icon_url: data?.pwa_icon_url || '',
                vapid_public_key: data?.vapid_public_key || '',
                vapid_private_key: data?.vapid_private_key || '',
                new_story_email_digest_delay_minutes: parseInt(data?.new_story_email_digest_delay_minutes, 10) || 0,
                docs_heading: data?.docs_heading || 'How to use the tours',
                docs_intro: data?.docs_intro || 'Clear guidance for people joining a tour and for people creating one, with screenshots and clips placed exactly where they help.'
            };
            setWpPages(pages || []);
            setGlobalSettings(loaded);
            setSavedSettings(loaded);
        } catch (err) {
            console.error(err);
            setLoadError(err.message || 'The server could not be reached.');
        }
    }, []);

    // Load once, so that switching tabs does not replace unsaved changes.
    const loaded = savedSettings !== null;
    useEffect(() => {
        if (view === 'settings' && !loaded) loadSettings();
    }, [view, loaded, loadSettings]);

    const showView = async (next) => {
        if (view === 'docs' && next !== 'docs' && docsDirtyRef.current
            && !(await confirmAction('Leave without saving your help text?', 'Unsaved Changes', 'Leave', 'Stay'))) return;
        docsDirtyRef.current = false;
        setView(next);
    };

    const handleDocsDirty = useCallback((dirty) => {
        docsDirtyRef.current = dirty;
    }, []);

    const saveSettings = async (e) => {
        e.preventDefault();
        const changes = Object.fromEntries(
            Object.entries(globalSettings).filter(([key, value]) => value !== savedSettings[key])
        );
        if (!Object.keys(changes).length) {
            addToast('Nothing has changed.', 'info');
            return;
        }
        setSaving(true);
        try {
            const res = await apiPost('settings', changes.tour_creators
                ? { ...changes, tour_creators: changes.tour_creators.map(person => person.id) }
                : changes);
            const stored = {
                ...globalSettings,
                tour_base_slug: res?.tour_base_slug || globalSettings.tour_base_slug,
                docs_page_url: res?.docs_page_url || globalSettings.docs_page_url
            };
            setGlobalSettings(stored);
            setSavedSettings(stored);
            if (window.communityTourAdminData) {
                window.communityTourAdminData.baseSlug = stored.tour_base_slug;
                window.communityTourAdminData.docsPageUrl = stored.docs_page_url;
            }
            addToast('Global settings saved.', 'success');
        } catch (err) {
            console.error(err);
            addToast(err.message || 'Failed to save global settings.', 'error');
        }
        setSaving(false);
    };

    const handleRegisterOpenverse = async (e) => {
        e.preventDefault();
        if (!openverseEmail) {
            addToast('Please enter an email address.', 'error');
            return;
        }
        setRegisteringOpenverse(true);
        try {
            const data = await apiPost('media/openverse/register', { email: openverseEmail });
            setGlobalSettings(prev => ({
                ...prev,
                openverse_client_id: data.client_id,
                openverse_client_secret: data.client_secret
            }));
            addToast('Openverse registered. Check your email to verify your address.', 'success');
        } catch (err) {
            addToast(`Failed to register: ${err.message}`, 'error');
        }
        setRegisteringOpenverse(false);
    };

    return (
        <div className="community-tour-admin-wrapper bg-slate-50 min-h-screen text-slate-800">
            <div className="max-w-6xl mx-auto px-6 pt-6 flex gap-4 border-b border-slate-200 pb-4">
                <button 
                    onClick={() => showView('tours')}
                    className={`px-4 py-2 rounded-lg font-bold text-sm transition-colors ${view === 'tours' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}
                >
                    Manage Tours
                </button>
                <button 
                    onClick={() => showView('settings')}
                    className={`px-4 py-2 rounded-lg font-bold text-sm transition-colors ${view === 'settings' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}
                >
                    Global App Settings
                </button>
                <button 
                    onClick={() => showView('docs')}
                    className={`px-4 py-2 rounded-lg font-bold text-sm transition-colors ${view === 'docs' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}
                >
                    Help
                </button>
            </div>
            
            {view === 'tours' ? (
                <TourManager />
            ) : view === 'docs' ? (
                <div className="p-6 max-w-7xl mx-auto">
                    <DocsEditor scope="global" title="Global Help" onDirtyChange={handleDocsDirty} />
                </div>
            ) : !loaded ? (
                <div className="p-6 max-w-6xl mx-auto">
                    <div role={loadError ? 'alert' : 'status'} className="max-w-2xl rounded-lg bg-white p-6 shadow">
                        {loadError ? (
                            <>
                                <p className="font-bold text-rose-800">The settings could not be loaded, so nothing can be saved.</p>
                                <p className="mt-2 text-sm text-slate-600">{loadError}</p>
                                <button type="button" onClick={loadSettings} className="mt-4 rounded bg-indigo-600 px-5 py-2 text-sm font-bold text-white">Try again</button>
                            </>
                        ) : (
                            <p className="text-slate-600">Loading settings...</p>
                        )}
                    </div>
                </div>
            ) : (
                <div className="p-6 max-w-6xl mx-auto">
                    <div className="bg-white shadow rounded-lg p-6 h-fit max-w-2xl">
                        <h2 className="text-xl font-semibold mb-6">Global App Settings</h2>
                        <form onSubmit={saveSettings} className="space-y-6">
                            <h3 className="text-lg font-semibold mb-4 border-b pb-2">Directory Visibility</h3>
                            <div className="mb-6">
                                <label className="block text-sm font-medium text-gray-700 mb-1">Who can view the main tour directory list?</label>
                                <select 
                                    className="w-full md:w-1/2 border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                    value={globalSettings.directory_visibility || 'public'}
                                    onChange={e => setGlobalSettings({...globalSettings, directory_visibility: e.target.value})}
                                >
                                    <option value="public">Public (Everyone)</option>
                                    <option value="logged_in">Logged-in Users Only</option>
                                </select>
                            </div>

                            <h3 className="text-lg font-semibold mb-4 border-b pb-2">Who can create tours</h3>
                            <div className="mb-6">
                                <PeopleField
                                    label="Besides administrators"
                                    hint={'They get a "New tour" button on the page with the list of tours, and organise the tours they create.'}
                                    people={globalSettings.tour_creators || []}
                                    onChange={people => setGlobalSettings({...globalSettings, tour_creators: people})}
                                />
                            </div>

                            {/* NEW: Routing & Permalinks Section */}
                            <h3 className="text-lg font-semibold mb-4 border-b pb-2">Routing &amp; Permalinks</h3>
                            
                            <div className="bg-slate-50 border border-slate-200 rounded-lg p-4 mb-6">
                                <p className="text-sm text-slate-600 mb-4">
                                    How should users access your tours? By default, tours live at <code className="bg-slate-200 px-1 rounded">/tour/tour-name/</code>.
                                    If you assign a &quot;Tour Directory Page&quot;, the plugin will automatically nest tours under that page&apos;s URL and make sure the routing updates automatically if you rename the page.
                                </p>

                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                                    <div>
                                        <label className="block text-sm font-medium text-gray-700 mb-1">Tour Directory Page</label>
                                        <select 
                                            className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                            value={globalSettings.directory_page_id}
                                            onChange={e => setGlobalSettings({...globalSettings, directory_page_id: parseInt(e.target.value, 10) || 0})}
                                        >
                                            <option value={0}>-- None (Use Custom Fallback) --</option>
                                            {wpPages.map(page => (
                                                <option key={page.id} value={page.id}>{page.title} (/{page.slug}/)</option>
                                            ))}
                                        </select>
                                    </div>
                                    
                                    {Number(globalSettings.directory_page_id) === 0 && (
                                        <div className="animate-in fade-in">
                                            <label className="block text-sm font-medium text-gray-700 mb-1">Custom Base Slug</label>
                                            <input 
                                                type="text" 
                                                className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                                value={globalSettings.tour_base_slug}
                                                placeholder="e.g. journeys"
                                                onChange={e => setGlobalSettings({...globalSettings, tour_base_slug: e.target.value})}
                                            />
                                        </div>
                                    )}
                                </div>

                                <div className="mt-4 p-3 bg-white border border-slate-200 rounded text-sm text-slate-700">
                                    <strong>Shortcode Helpers:</strong>
                                    <ul className="list-disc pl-5 mt-2 space-y-2 text-xs">
                                        <li>Place <code className="bg-indigo-50 text-indigo-700 px-1.5 py-0.5 rounded select-all font-mono">[community_tour_directory]</code> on your selected Directory Page to show the grid of available tours inside your theme.</li>
                                        <li>Place <code className="bg-indigo-50 text-indigo-700 px-1.5 py-0.5 rounded select-all font-mono">[community_tour id="1"]</code> on any page or post to embed a specific tour within your theme&apos;s layout.</li>
                                        <li>Place <code className="bg-indigo-50 text-indigo-700 px-1.5 py-0.5 rounded select-all font-mono">[community_tour_help]</code> on your help page to show the help section.</li>
                                    </ul>
                                    {globalSettings.docs_page_url && (
                                        <a href={globalSettings.docs_page_url} target="_blank" rel="noreferrer" className="mt-3 inline-flex items-center text-xs font-bold text-emerald-700 hover:text-emerald-800">
                                            <Icon name="book-open" className="mr-1.5" /> Open help section
                                        </a>
                                    )}
                                </div>
                            </div>

                            <h3 className="text-lg font-semibold mb-4 border-b pb-2">Notifications</h3>
                            <div className="bg-slate-50 border border-slate-200 rounded-lg p-4 mb-6">
                                <label className="block text-sm font-medium text-gray-700 mb-1">New Story Email Digest Window</label>
                                <div className="flex items-center gap-3">
                                    <input
                                        type="number"
                                        min="0"
                                        max="10080"
                                        step="5"
                                        className="w-32 border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                        value={globalSettings.new_story_email_digest_delay_minutes}
                                        onChange={e => setGlobalSettings({...globalSettings, new_story_email_digest_delay_minutes: parseInt(e.target.value, 10) || 0})}
                                    />
                                    <span className="text-sm text-slate-600">minutes</span>
                                </div>
                                <p className="text-xs text-gray-500 mt-2">Default is 60 minutes. New-story emails are grouped per recipient and tour during this window; mentions and replies still send immediately.</p>
                            </div>

                            <h3 className="text-lg font-semibold mb-4 border-b pb-2">Help Section</h3>
                            <div className="bg-emerald-50 border border-emerald-100 rounded-lg p-4 mb-6 space-y-4">
                                <p className="text-sm text-emerald-900">
                                    These fields control the main heading and introduction shown at the top of the public help section.
                                </p>
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-1">Help Heading</label>
                                    <input
                                        type="text"
                                        className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                        value={globalSettings.docs_heading || ''}
                                        onChange={e => setGlobalSettings({...globalSettings, docs_heading: e.target.value})}
                                        placeholder="How to use the tours"
                                    />
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-1">Help Intro Text</label>
                                    <textarea
                                        rows={3}
                                        className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                        value={globalSettings.docs_intro || ''}
                                        onChange={e => setGlobalSettings({...globalSettings, docs_intro: e.target.value})}
                                        placeholder="Clear guidance for people joining a tour and for people creating one..."
                                    />
                                </div>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                              <div>
                                <label className="block text-sm font-medium text-gray-700 mb-1">Stadia browser key</label>
                                <input 
                                    type="text" 
                                    className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                    value={globalSettings.stadia_browser_api_key || ''}
                                    onChange={e => setGlobalSettings({...globalSettings, stadia_browser_api_key: e.target.value})}
                                />
                                <p className="text-xs text-gray-500 mt-1">Expose only a referrer-restricted key for browser map tiles.</p>
                              </div>
                              <div>
                                <label className="block text-sm font-medium text-gray-700 mb-1">Stadia server key</label>
                                <input 
                                    type="password"
                                    autoComplete="new-password"
                                    className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                    value={globalSettings.stadia_server_api_key || ''}
                                    onChange={e => setGlobalSettings({...globalSettings, stadia_server_api_key: e.target.value})}
                                />
                                <p className="text-xs text-gray-500 mt-1">Server-only route key; never sent with page data.</p>
                              </div>
                              <div>
                                <label className="block text-sm font-medium text-gray-700 mb-1">Google Maps browser key</label>
                                <input
                                    type="text"
                                    className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                    value={globalSettings.google_maps_browser_api_key || ''}
                                    onChange={e => setGlobalSettings({...globalSettings, google_maps_browser_api_key: e.target.value})}
                                />
                                <p className="text-xs text-gray-500 mt-1">Restrict by HTTP referrer and browser APIs only.</p>
                              </div>
                              <div>
                                <label className="block text-sm font-medium text-gray-700 mb-1">Google Maps server key</label>
                                <input
                                    type="password"
                                    autoComplete="new-password"
                                    className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                    value={globalSettings.google_maps_server_api_key || ''}
                                    onChange={e => setGlobalSettings({...globalSettings, google_maps_server_api_key: e.target.value})}
                                />
                                <p className="text-xs text-gray-500 mt-1">Restrict by server IP and only Places, Geocoding, and Routes APIs.</p>
                              </div>
                              <div className="md:col-span-2">
                                <label className="block text-sm font-medium text-gray-700 mb-1">Google Maps map ID (optional)</label>
                                <input
                                    type="text"
                                    className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                    value={globalSettings.google_maps_map_id || ''}
                                    onChange={e => setGlobalSettings({...globalSettings, google_maps_map_id: e.target.value})}
                                    placeholder="Use a Google cloud-managed map ID when advanced styling is needed"
                                />
                                <p className="text-xs text-gray-500 mt-1">Leave blank for the standard vector renderer. A map ID is immutable for a running map, so changing it intentionally recreates only the Google engine.</p>
                              </div>
                            </div>

                            {/* Openverse Keys */}
                            <h3 className="text-lg font-semibold mt-8 mb-4 border-b pb-2">Openverse API Settings</h3>
                            <p className="text-sm text-gray-600 mb-4">
                                Openverse provides free access to openly licensed media. Anonymous requests are heavily rate-limited and often blocked (403). To ensure reliable access, please register your application.
                            </p>
                            
                            {(!globalSettings.openverse_client_id || !globalSettings.openverse_client_secret) && (
                                <div className="bg-indigo-50 border border-indigo-100 rounded-lg p-4 mb-6">
                                    <h4 className="text-sm font-bold text-indigo-800 mb-2">Register Automatically</h4>
                                    <p className="text-xs text-indigo-700 mb-3">
                                        Enter your email below to instantly register an application with Openverse. We'll fetch the Client ID and Secret and save them for you.
                                    </p>
                                    <div className="flex gap-2">
                                        <input 
                                            type="email" 
                                            placeholder="Your email address" 
                                            className="flex-1 border border-indigo-200 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                            value={openverseEmail}
                                            onChange={e => setOpenverseEmail(e.target.value)}
                                        />
                                        <button 
                                            type="button" 
                                            onClick={handleRegisterOpenverse}
                                            disabled={registeringOpenverse || !openverseEmail}
                                            className="bg-indigo-600 text-white px-4 py-2 rounded text-sm font-bold hover:bg-indigo-700 transition-colors disabled:opacity-50 whitespace-nowrap"
                                        >
                                            {registeringOpenverse ? 'Registering...' : 'Register & Save'}
                                        </button>
                                    </div>
                                    <p className="text-xs text-indigo-600 mt-2 font-medium">
                                        <Icon name="circle-info" className="mr-1" /> You must click the verification link sent to your email after registering!
                                    </p>

                                    <div className="mt-4 border-t border-indigo-100 pt-3">
                                        <button 
                                            type="button" 
                                            onClick={() => setShowManualOpenverse(!showManualOpenverse)}
                                            className="text-xs text-indigo-600 hover:text-indigo-800 font-medium"
                                        >
                                            Registration failed? Register from your own computer instead.
                                        </button>
                                        {showManualOpenverse && (
                                            <div className="mt-3 p-4 bg-white border border-indigo-100 rounded shadow-sm text-xs text-slate-700">
                                                <p className="mb-2">Openverse sometimes refuses requests from web servers. Run this command in a terminal on your computer (macOS, Linux or WSL). The answer contains your client ID and secret:</p>
                                                <pre className="bg-slate-900 text-green-400 p-3 rounded overflow-x-auto select-all whitespace-pre-wrap leading-relaxed">
{`curl -X POST https://api.openverse.org/v1/auth_tokens/register/ \\
  -H "Content-Type: application/json" \\
  -d '{"name": "Community Tour App", "description": "Fetching openly licensed images for my site", "email": "${openverseEmail || 'your@email.com'}"}'`}
                                                </pre>
                                                <p className="mt-2 text-indigo-600">Copy the <code className="bg-slate-100 text-slate-800 px-1 rounded">client_id</code> and <code className="bg-slate-100 text-slate-800 px-1 rounded">client_secret</code> from the response and paste them below.</p>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            )}

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-1">Client ID</label>
                                    <input 
                                        type="text" 
                                        className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                        value={globalSettings.openverse_client_id || ''}
                                        onChange={e => setGlobalSettings({...globalSettings, openverse_client_id: e.target.value})}
                                    />
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-1">Client Secret</label>
                                    <input 
                                        type="password" 
                                        className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                        value={globalSettings.openverse_client_secret || ''}
                                        onChange={e => setGlobalSettings({...globalSettings, openverse_client_secret: e.target.value})}
                                    />
                                </div>
                            </div>

                            <h3 className="text-lg font-semibold mt-8 mb-4 border-b pb-2">AI assistants</h3>
                            <div className="flex items-center gap-2 mb-2">
                                <input
                                    type="checkbox"
                                    id="mcp_enable"
                                    checked={!!globalSettings.mcp_enable}
                                    onChange={e => setGlobalSettings({...globalSettings, mcp_enable: e.target.checked ? 1 : 0})}
                                    className="w-4 h-4 text-indigo-600 rounded focus:ring-indigo-500"
                                />
                                <label htmlFor="mcp_enable" className="text-sm font-medium text-gray-700 cursor-pointer">
                                    Let people use the tours with an AI assistant (MCP)
                                </label>
                            </div>
                            <p className="text-sm text-slate-600 mb-2">
                                An assistant acts for the person who uses it, and sees and does no more than that person can here. What it reads, stories included, goes to the company that runs the assistant, so your privacy notice should mention it.
                            </p>
                            {!!globalSettings.mcp_enable && (
                                <div className="space-y-3 mb-2 text-sm text-slate-600">
                                    <fieldset>
                                        <legend className="font-medium text-gray-700 mb-1">What assistants may do</legend>
                                        {[
                                            ['full', 'Whatever the person may do', 'Before it deletes something, shares a tour or sends messages, it is told to ask.'],
                                            ['read', 'Only read', 'Through this address, nobody can change or post anything.'],
                                        ].map(([value, label, hint]) => (
                                            <label key={value} className="flex items-start gap-2 py-1 cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="mcp_access"
                                                    value={value}
                                                    checked={globalSettings.mcp_access === value}
                                                    onChange={() => setGlobalSettings({...globalSettings, mcp_access: value})}
                                                    className="mt-0.5 w-4 h-4 text-indigo-600 focus:ring-indigo-500"
                                                />
                                                <span><span className="font-medium text-gray-700">{label}.</span> {hint}</span>
                                            </label>
                                        ))}
                                    </fieldset>
                                    <p>
                                        Connect it to <code className="bg-slate-100 text-slate-800 px-1 rounded break-all select-all">{globalSettings.mcp_url}</code>.{' '}
                                        {globalSettings.mcp_has_sign_in_page
                                            ? 'Apps that can sign in through a website open the sign-in page of this one, which says what the app may do and asks for a yes. Others need a WordPress user name and an Application Password'
                                            : 'Sign in with a WordPress user name and an Application Password'}, which people create under Users &gt; Profile.
                                    </p>
                                </div>
                            )}

                            {/* PWA & Push Notifications Section */}
                            <h3 className="text-lg font-semibold mt-8 mb-4 border-b pb-2">PWA &amp; Push Notifications</h3>
                            
                            <div className="bg-slate-50 border border-slate-200 rounded-lg p-4 mb-6">
                                <h4 className="font-semibold text-slate-800 mb-2">PWA &amp; Push Notifications Guide</h4>
                                <p className="text-sm text-slate-600 mb-2">
                                    A Progressive Web App (PWA) allows users to &quot;install&quot; your tours to their device&apos;s home screen, providing an app-like experience. 
                                    <strong> Important:</strong> PWAs and Push Notifications require your site to be served over <strong>HTTPS</strong>.
                                </p>
                                <p className="text-sm text-slate-600 mb-2">
                                    To enable Push Notifications, you must generate a set of VAPID keys. These keys identify your server to the push services (like Google, Apple, or Mozilla).
                                </p>
                                <a 
                                    href="https://www.stevefenton.co.uk/tools/vapid-key-generator/" 
                                    target="_blank" 
                                    rel="noopener noreferrer"
                                    className="text-indigo-600 hover:text-indigo-800 text-sm font-medium inline-flex items-center"
                                >
                                    <Icon name="external-link-alt" className="mr-2" /> Generate VAPID Keys Here
                                </a>
                            </div>

                            <div className="flex items-center gap-2 mb-4">
                                <input
                                    type="checkbox"
                                    id="pwa_enable"
                                    checked={!!globalSettings.pwa_enable}
                                    onChange={e => setGlobalSettings({...globalSettings, pwa_enable: e.target.checked ? 1 : 0})}
                                    className="w-4 h-4 text-indigo-600 rounded focus:ring-indigo-500"
                                />
                                <label htmlFor="pwa_enable" className="text-sm font-medium text-gray-700 cursor-pointer">
                                    Enable PWA Features (Manifest &amp; Service Worker)
                                </label>
                            </div>


                            {!!globalSettings.pwa_enable && (
                                <div className="space-y-4 mb-6 pl-6 border-l-2 border-indigo-100">
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-1">App Name</label>
                                            <input 
                                                type="text" 
                                                className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                                value={globalSettings.pwa_app_name}
                                                onChange={e => setGlobalSettings({...globalSettings, pwa_app_name: e.target.value})}
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-1">Short Name</label>
                                            <input 
                                                type="text" 
                                                className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                                value={globalSettings.pwa_short_name}
                                                onChange={e => setGlobalSettings({...globalSettings, pwa_short_name: e.target.value})}
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-1">Theme Color</label>
                                            <input 
                                                type="color" 
                                                className="w-full border border-gray-300 rounded h-10 px-1 py-1 focus:ring-2 focus:ring-indigo-500 outline-none cursor-pointer"
                                                value={globalSettings.pwa_theme_color}
                                                onChange={e => setGlobalSettings({...globalSettings, pwa_theme_color: e.target.value})}
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-1">Background Color</label>
                                            <input 
                                                type="color" 
                                                className="w-full border border-gray-300 rounded h-10 px-1 py-1 focus:ring-2 focus:ring-indigo-500 outline-none cursor-pointer"
                                                value={globalSettings.pwa_bg_color}
                                                onChange={e => setGlobalSettings({...globalSettings, pwa_bg_color: e.target.value})}
                                            />
                                        </div>
                                        <div className="md:col-span-2">
                                            <label className="block text-sm font-medium text-gray-700 mb-1">App Icon URL (192x192 or 512x512 PNG)</label>
                                            <input 
                                                type="url" 
                                                className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                                                value={globalSettings.pwa_icon_url}
                                                onChange={e => setGlobalSettings({...globalSettings, pwa_icon_url: e.target.value})}
                                                placeholder="https://yoursite.com/icon.png"
                                            />
                                        </div>
                                    </div>

                                    <div className="mt-4 pt-4 border-t border-slate-100 grid grid-cols-1 md:grid-cols-2 gap-4">
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-1">VAPID Public Key</label>
                                            <input 
                                                type="text" 
                                                className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none font-mono"
                                                value={globalSettings.vapid_public_key}
                                                onChange={e => setGlobalSettings({...globalSettings, vapid_public_key: e.target.value})}
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-1">VAPID Private Key</label>
                                            <input 
                                                type="password" 
                                                className="w-full border border-gray-300 rounded px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none font-mono"
                                                value={globalSettings.vapid_private_key}
                                                onChange={e => setGlobalSettings({...globalSettings, vapid_private_key: e.target.value})}
                                            />
                                        </div>
                                    </div>
                                </div>
                            )}

                            <button 
                                type="submit" 
                                disabled={saving}
                                className="bg-indigo-600 text-white rounded px-6 py-2 text-sm font-bold hover:bg-indigo-700 disabled:opacity-50 transition-colors shadow-sm mt-4"
                            >
                                {saving ? 'Saving...' : 'Save Settings'}
                            </button>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
