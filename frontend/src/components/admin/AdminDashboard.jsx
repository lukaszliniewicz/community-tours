import React, { useState, useEffect, useCallback, useRef } from 'react';
import TourManager from './TourManager';
import DocsEditor from './DocsEditor';
import SettingsPanel from './SettingsPanel';
import useSiteSettings from './useSiteSettings';
import { useToast } from '../../context/ToastContext';
import { __ } from '../../i18n';

const VIEWS = [['tours', __('Tours')], ['settings', __('Settings')], ['docs', __('Help')]];

export default function AdminDashboard() {
    const { confirmAction } = useToast();
    const [view, setView] = useState('tours');
    const settings = useSiteSettings();
    const docsDirtyRef = useRef(false);

    const { load } = settings;
    const isLoaded = settings.saved !== null;
    // Load once, so that switching tabs does not replace unsaved changes.
    useEffect(() => {
        if (view === 'settings' && !isLoaded) load();
    }, [view, isLoaded, load]);

    const showView = async (next) => {
        if (view === 'docs' && next !== 'docs' && docsDirtyRef.current
            && !(await confirmAction(__('Leave without saving your help text?'), __('Unsaved Changes'), __('Leave'), __('Stay')))) return;
        docsDirtyRef.current = false;
        setView(next);
    };

    const handleDocsDirty = useCallback((dirty) => {
        docsDirtyRef.current = dirty;
    }, []);

    return (
        <div className="community-tour-admin-wrapper bg-slate-50 min-h-screen text-slate-800">
            <div className="max-w-6xl mx-auto px-6 pt-6 flex gap-4 border-b border-slate-200 pb-4">
                {VIEWS.map(([name, label]) => (
                    <button
                        key={name}
                        type="button"
                        aria-current={view === name ? 'page' : undefined}
                        onClick={() => showView(name)}
                        className={`px-4 py-2 rounded-lg font-bold text-sm transition-colors ${view === name ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50'}`}
                    >
                        {label}
                    </button>
                ))}
            </div>

            {view === 'tours' && <TourManager onSettingsSaved={settings.accept} />}
            {view === 'docs' && (
                <div className="p-6 max-w-7xl mx-auto">
                    <DocsEditor scope="global" title={__('Help')} onDirtyChange={handleDocsDirty} />
                </div>
            )}
            {view === 'settings' && (
                <div className="p-6 max-w-6xl mx-auto">
                    <SettingsPanel settings={settings} />
                </div>
            )}
        </div>
    );
}
