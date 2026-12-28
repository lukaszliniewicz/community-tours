import { useState } from 'react';
import { apiGet, apiPut } from '../../../api/client';
import { uploadFileChunked } from '../../../utils/uploadUtil';
import publishCreatorDraft from './publishCreatorDraft';
import { __, _n, sprintf } from '../../../i18n';

export default function useTourPublisher({ addToast, confirmAction, getDraft, tourId, updateDraft }) {
    const [saving, setSaving] = useState(false);
    // Why the last attempt failed: { message, isConflict }
    const [publishError, setPublishError] = useState(null);
    const [publishedUrl, setPublishedUrl] = useState('');
    const [shareToken, setShareToken] = useState('');

    const publish = async () => {
        setSaving(true);
        setPublishError(null);
        try {
            const result = await publishCreatorDraft({
                confirmEmptying: ({ days, stops }) => confirmAction(
                    sprintf(
                    /* translators: %1$s: number of days, such as "3 days". %2$s: number of stops */
                    __('This deletes everything that is in the published itinerary: %1$s and %2$s. Their stories stay with the tour. This cannot be undone.'),
                    sprintf(_n('%d day', '%d days', days), days),
                    sprintf(_n('%d stop', '%d stops', stops), stops)
                ),
                    __('Delete the whole itinerary?'), __('Delete everything')
                ),
                getDraft,
                put: apiPut,
                tourId,
                updateDraft,
                uploadPhoto: file => uploadFileChunked(file, tourId, undefined, {
                    tourTimeZone: getDraft().settings.timezone
                })
            });
            if (!result) return;
            if (result.url) setPublishedUrl(result.url);
            if (result.shareToken) setShareToken(result.shareToken);
            addToast(__('Your changes are published.'), 'success');
        } catch (error) {
            console.error(error);
            setPublishError({
                message: error?.message || __('The changes could not be published.'),
                isConflict: error?.status === 409
            });
        } finally {
            setSaving(false);
        }
    };

    const publishOverOthers = async () => {
        const confirmed = await confirmAction(
            __('The days, stops and route lines of this tour will be exactly as on your screen. What somebody else added or changed there since you opened the tour will be lost.'),
            __('Replace the other version?'), __('Replace it')
        );
        if (!confirmed) return;
        try {
            const { revision } = await apiGet(`tours/${tourId}`);
            updateDraft(draft => ({ ...draft, revision, overwrite: true }));
        } catch (error) {
            setPublishError({ message: error.message, isConflict: true });
            return;
        }
        await publish();
    };

    return { publish, publishedUrl, publishError, publishOverOthers, saving, shareToken };
}
