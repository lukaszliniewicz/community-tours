import { useState } from 'react';
import { apiGet, apiPut } from '../../../api/client';
import { uploadFileChunked } from '../../../utils/uploadUtil';
import publishCreatorDraft from './publishCreatorDraft';

const count = (number, singular) => `${number} ${singular}${number === 1 ? '' : 's'}`;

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
                    `This deletes everything that is in the published itinerary: ${count(days, 'day')} and ${count(stops, 'stop')}. Their stories stay with the tour. This cannot be undone.`,
                    'Delete the whole itinerary?', 'Delete everything'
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
            addToast('Your changes are published.', 'success');
        } catch (error) {
            console.error(error);
            setPublishError({
                message: error?.message || 'The changes could not be published.',
                isConflict: error?.status === 409
            });
        } finally {
            setSaving(false);
        }
    };

    const publishOverOthers = async () => {
        const confirmed = await confirmAction(
            'The days, stops and route lines of this tour will be exactly as on your screen. What somebody else added or changed there since you opened the tour will be lost.',
            'Replace the other version?', 'Replace it'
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
