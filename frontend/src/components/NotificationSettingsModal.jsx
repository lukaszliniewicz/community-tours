import React, { useState, useEffect, useRef } from 'react';
import { apiGet, apiPut } from '../api/client';
import { useToast } from '../context/ToastContext';
import { useModalBackNavigation } from '../hooks/useModalBackNavigation';
import Icon from './Icon';
import DialogHeader from './ui/DialogHeader';
import { useDialog } from './ui/useDialog';
import { createNotificationSettings } from './app/notificationSettings';
import { disablePush, enablePush, getPushSubscription, isPushAvailable } from './app/pushAlerts';
import { __, sprintf } from '../i18n';

const OPTIONS = [
    ['notify_announcements', __('Announcements'), __('An organiser tells everybody on the tour something, such as a new departure time')],
    ['notify_new_story', __('Stories and replies'), __('Somebody adds a story to a tour you are in, or replies to yours')],
    ['notify_mentions', __('Mentions'), __('Somebody writes your name in a story, a caption or a stop')],
    ['notify_likes', __('Likes'), __('Somebody likes your story')],
];
const rowClass = 'flex items-center space-x-3 p-3 bg-white border border-slate-300 rounded-lg cursor-pointer hover:bg-slate-100 transition-colors';
const checkboxClass = 'w-5 h-5 shrink-0 text-indigo-600 rounded focus:ring-indigo-500';

export default function NotificationSettingsModal({ onClose }) {
    const { addToast } = useToast();
    const dialogRef = useRef(null);
    const [store] = useState(() => createNotificationSettings({ get: apiGet, put: apiPut }));
    const [settings, setSettings] = useState(null);
    const [loadError, setLoadError] = useState('');
    const [attempt, setAttempt] = useState(0);
    const [saving, setSaving] = useState(false);
    const [pushAvailable] = useState(isPushAvailable);
    const [pushOn, setPushOn] = useState(false);
    const [pushBusy, setPushBusy] = useState(false);

    useModalBackNavigation(true, onClose);
    useDialog(dialogRef, onClose);

    useEffect(() => {
        let active = true;
        setLoadError('');
        store.load()
            .then(data => { if (active) setSettings(data); })
            .catch(error => { if (active) setLoadError(error?.message || __('Please try again.')); });
        return () => { active = false; };
    }, [store, attempt]);

    useEffect(() => {
        if (!pushAvailable) return;
        getPushSubscription()
            .then(subscription => setPushOn(Boolean(subscription)))
            .catch(() => setPushOn(false));
    }, [pushAvailable]);

    const togglePush = async (next) => {
        setPushBusy(true);
        try {
            await (next ? enablePush() : disablePush());
            setPushOn(next);
            addToast(next ? __('Alerts are on for this device.') : __('Alerts are off for this device.'), 'success');
        } catch (error) {
            const failed = next ? __('Alerts could not be turned on. %s') : __('Alerts could not be turned off. %s');
            addToast(sprintf(failed, error?.message || '').trim(), 'error');
        }
        setPushBusy(false);
    };

    const handleSave = async () => {
        setSaving(true);
        try {
            await store.save(settings);
            addToast(__('Your notifications were saved.'), "success");
            onClose();
        } catch (error) {
            addToast(sprintf(__('Your notifications were not saved. %s'), error?.message || __('Please try again.')), "error");
        }
        setSaving(false);
    };

    return (
        <div className="fixed inset-0 z-[1000005] bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 sm:p-6" onClick={onClose}>
            <div ref={dialogRef} role="dialog" aria-modal="true" aria-label={__('Notifications')} tabIndex={-1} className="outline-none bg-white rounded-2xl shadow-2xl w-full max-w-md max-h-[90dvh] flex flex-col overflow-hidden animate-in zoom-in-95 duration-200" onClick={e => e.stopPropagation()}>
                <DialogHeader onClose={onClose}>{__('Notifications')}</DialogHeader>

                <div className="p-6 bg-white flex-1 overflow-y-auto">
                    {pushAvailable && (
                        <label className={`${rowClass} mb-4`}>
                            <input type="checkbox" className={checkboxClass} checked={pushOn} disabled={pushBusy} onChange={e => togglePush(e.target.checked)} />
                            <div>
                                <div className="text-base font-bold text-slate-800">{__('Alerts on this device')}</div>
                                <div className="text-sm text-slate-600">{__('Messages appear on this phone or computer, also when the tour is closed')}</div>
                            </div>
                        </label>
                    )}
                    {loadError ? (
                        <div role="alert" className="text-center">
                            <p className="mb-4 text-sm text-slate-600">{__('Your notifications could not be loaded, so they have been left as they are.')} {loadError}</p>
                            <button type="button" onClick={() => setAttempt(n => n + 1)} className="min-h-11 rounded-lg bg-indigo-600 px-6 text-sm font-bold text-white hover:bg-indigo-700">{__('Try again')}</button>
                        </div>
                    ) : !settings ? (
                        <div role="status" aria-label={__('Loading')} className="flex justify-center items-center h-32">
                            <Icon name="circle-notch" className="animate-spin text-indigo-500 text-3xl" />
                        </div>
                    ) : (
                        <div className="space-y-4">
                            <p className="text-base text-slate-700">{__('Tell me by email and on the website when:')}</p>
                            {OPTIONS.map(([key, title, description]) => (
                                <label key={key} className={rowClass}>
                                    <input
                                        type="checkbox"
                                        className={checkboxClass}
                                        checked={settings[key] === 1}
                                        onChange={e => setSettings({ ...settings, [key]: e.target.checked ? 1 : 0 })}
                                    />
                                    <div>
                                        <div className="text-base font-bold text-slate-800">{title}</div>
                                        <div className="text-sm text-slate-600">{description}</div>
                                    </div>
                                </label>
                            ))}
                        </div>
                    )}
                </div>

                <div className="p-4 border-t border-slate-200 bg-slate-50 flex justify-end gap-3 shrink-0">
                    <button onClick={onClose} className="min-h-11 px-6 py-2.5 rounded-lg text-sm font-bold border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 transition-colors">{__('Cancel')}</button>
                    <button onClick={handleSave} disabled={saving || !settings || Boolean(loadError)} className="min-h-11 px-6 py-2.5 rounded-lg text-sm font-bold text-white bg-indigo-600 hover:bg-indigo-700 shadow-md transition-colors flex items-center justify-center disabled:opacity-50">
                        {saving ? <Icon name="circle-notch" className="animate-spin mr-2" /> : null}
                        {__('Save')}
                    </button>
                </div>
            </div>
        </div>
    );
}
