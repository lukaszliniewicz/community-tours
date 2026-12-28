import { getLargeUrl, normalizeMediaItem, uniqueMediaItems } from '../../../utils/mediaUtils.js';
import {
    getEmptiedItinerary,
    getItineraryToSave,
    getSettingsToSave,
    markItinerarySaved,
    markSettingsSaved,
    validateMapProviderConfigDraft
} from './tourCreatorModel.js';
import { __, sprintf } from '../../../i18n.js';

const findPendingUpload = (days) => days
    .flatMap(day => day.stops || [])
    .flatMap(stop => stop.pendingUploads || [])[0];

const replacePendingUpload = (days, upload, media) => days.map(day => ({
    ...day,
    stops: (day.stops || []).map(stop => {
        if (!stop.pendingUploads?.some(({ id }) => id === upload.id)) return stop;
        const updated = { ...stop, pendingUploads: stop.pendingUploads.filter(({ id }) => id !== upload.id) };
        if (upload.role === 'cover') {
            updated.image = [stop.image, getLargeUrl(media)].filter(Boolean).join(',');
        } else {
            updated.media = uniqueMediaItems([...(stop.media || []), media]);
        }
        return updated;
    })
}));

/**
 * Saves what changed: first new photos, then days and stops, then settings and route lines, which
 * refer to the saved stops. The draft takes over each part as soon as it is saved, so publishing
 * again after a failure continues where it stopped, and edits made meanwhile stay unsaved changes.
 *
 * @param {object} options
 * @param {() => object} options.getDraft
 * @param {(change: (draft: object) => object) => void} options.updateDraft
 * @param {(file: File) => Promise<object>} options.uploadPhoto
 * @param {(endpoint: string, data: object) => Promise<any>} options.put
 * @param {(emptied: { days: number, stops: number }) => Promise<boolean>} options.confirmEmptying
 * @returns {Promise<{ url?: string, shareToken?: string } | null>} Null if the person decided against it.
 */
export default async function publishCreatorDraft({
    confirmEmptying,
    getDraft,
    put,
    tourId,
    updateDraft,
    uploadPhoto
}) {
    validateMapProviderConfigDraft(getDraft().settings.map_provider_config);

    const emptied = getEmptiedItinerary(getDraft());
    if (emptied && !(await confirmEmptying(emptied))) return null;

    let upload;
    while ((upload = findPendingUpload(getDraft().days))) {
        const current = upload;
        let media;
        try {
            media = normalizeMediaItem(await uploadPhoto(current.file));
        } catch (error) {
            error.message = sprintf(__('The photo %1$s could not be uploaded. %2$s'), current.file.name, error.message);
            throw error;
        }
        updateDraft(draft => ({ ...draft, days: replacePendingUpload(draft.days, current, media) }));
    }

    const sent = getDraft();
    const days = getItineraryToSave(sent);
    if (days) {
        const response = await put(`tours/${tourId}/itinerary`, {
            days,
            revision: sent.revision,
            confirm_empty: Boolean(emptied) || sent.overwrite
        });
        updateDraft(draft => markItinerarySaved(draft, sent, response));
    }

    // As sent above, but with the ids and the revision the server has just given.
    const { ids, revision, saved } = getDraft();
    const sentSettings = { ...sent, ids, revision, saved };
    const settings = getSettingsToSave(sentSettings);
    if (!settings) {
        updateDraft(draft => markSettingsSaved(draft, sentSettings));
        return {};
    }
    try {
        const response = await put(`tours/${tourId}`, { ...settings, revision });
        updateDraft(draft => markSettingsSaved(draft, sentSettings, response));
        return { url: response.url, shareToken: response.share_token };
    } catch (error) {
        if (days) error.message = sprintf(__('The days and stops are published, but the settings and route lines are not. %s'), error.message);
        throw error;
    }
}
