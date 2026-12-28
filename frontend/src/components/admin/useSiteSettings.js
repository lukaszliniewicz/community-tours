import { useCallback, useState } from 'react';
import { apiGet, apiPost } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { __, sprintf } from '../../i18n';

const asNumber = (value) => parseInt(value, 10) || 0;

/** Saves settings and tells the rest of the page, which got its data when it was loaded. */
export async function saveSettings(values) {
    const { success: _success, ...answer } = await apiPost('settings', values) || {};
    const pageData = window.communityTourAdminData;
    if (pageData) {
        pageData.firstSteps = answer;
        pageData.baseSlug = answer.tour_base_slug;
        pageData.docsPageUrl = answer.docs_page_url;
    }
    return answer;
}

/**
 * The settings of the whole website: as the server has them, and as they stand in the form. They
 * live above the tabs, so that looking at the tours does not lose what was typed.
 */
export default function useSiteSettings() {
    const { addToast } = useToast();
    // Both are null until the settings have been read.
    const [saved, setSaved] = useState(null);
    const [draft, setDraft] = useState(null);
    const [pages, setPages] = useState([]);
    const [error, setError] = useState('');
    const [isSaving, setIsSaving] = useState(false);

    const load = useCallback(async () => {
        setError('');
        try {
            const [data, wpPages] = await Promise.all([apiGet('settings'), apiGet('wp-pages')]);
            if (!data) throw new Error(__('The server sent no settings.'));
            const loaded = {
                ...data,
                directory_page_id: asNumber(data.directory_page_id),
                pwa_enable: asNumber(data.pwa_enable),
                mcp_enable: asNumber(data.mcp_enable),
                delete_data: asNumber(data.delete_data),
                new_story_email_digest_delay_minutes: asNumber(data.new_story_email_digest_delay_minutes)
            };
            setPages(wpPages || []);
            setSaved(loaded);
            setDraft(loaded);
        } catch (failure) {
            console.error(failure);
            setError(failure.message || __('The server could not be reached.'));
        }
    }, []);

    const change = (values) => setDraft(current => ({ ...current, ...values }));

    /** Takes over what the server has now. What was typed since the settings were sent stays. */
    const accept = ({ create_directory_page: isPageNew, ...values }) => {
        if (!saved) return;
        setSaved(current => ({ ...current, ...values }));
        setDraft(current => ({
            ...current,
            ...Object.fromEntries(Object.entries(values).filter(([key]) => current[key] === draft[key]))
        }));
        if (isPageNew) apiGet('wp-pages').then(wpPages => setPages(wpPages || [])).catch(console.error);
    };

    /** Saves the given values, or everything that differs from what the server has. */
    const save = async (values = null) => {
        const changes = values || Object.fromEntries(Object.entries(draft).filter(([key, value]) => value !== saved[key]));
        if (!Object.keys(changes).length) {
            addToast(__('Nothing has changed.'), 'info');
            return;
        }
        setIsSaving(true);
        try {
            const answer = await saveSettings(changes.tour_creators
                ? { ...changes, tour_creators: changes.tour_creators.map(person => person.id) }
                : changes);
            accept({ ...changes, ...answer });
            addToast(__('Saved.'), 'success');
        } catch (failure) {
            console.error(failure);
            addToast(sprintf(__('Nothing was saved. %s'), failure.message), 'error');
        }
        setIsSaving(false);
    };

    return { accept, change, draft, error, isSaving, load, pages, save, saved };
}
