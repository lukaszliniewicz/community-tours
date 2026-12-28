import { useCallback, useEffect, useRef, useState } from 'react';
import { apiClient } from '../../../api/client';
import { createCreatorDraft } from './tourCreatorModel';
import { __ } from '../../../i18n';

/**
 * Loads a tour for editing. The page may have been open for hours, so nothing already in it is used.
 */
async function loadDraft(tourId) {
    const [tourResponse, itineraryResponse] = await Promise.all([
        apiClient(`tours/${tourId}`),
        apiClient(`tours/${tourId}/itinerary`)
    ]);
    const [tour, days] = await Promise.all([tourResponse.json(), itineraryResponse.json()]);
    if (!tour?.id || !Array.isArray(days)) throw new Error(__('The answer of the server could not be read.'));
    // If somebody saved between the two answers, the lower revision makes publishing notice it.
    const revisions = [tour.revision, itineraryResponse.headers.get('X-Community-Tour-Revision')];
    const revision = Math.min(...revisions.map(Number).filter(Boolean));

    return { tour, draft: createCreatorDraft(tour, days, Number.isFinite(revision) ? revision : undefined) };
}

/**
 * The draft lives in a ref as well, because publishing has to see edits made while it is running.
 */
export default function useCreatorDraft(tourId) {
    const [tour, setTour] = useState(null);
    const [draft, setDraft] = useState(null);
    const [loadError, setLoadError] = useState('');
    const [attempt, setAttempt] = useState(0);
    const draftRef = useRef(null);

    const getDraft = useCallback(() => draftRef.current, []);
    const updateDraft = useCallback((change) => {
        draftRef.current = change(draftRef.current);
        setDraft(draftRef.current);
    }, []);

    useEffect(() => {
        let isCurrent = true;
        loadDraft(tourId).then((loaded) => {
            if (!isCurrent) return;
            setTour(loaded.tour);
            updateDraft(() => loaded.draft);
        }).catch((error) => {
            console.error(error);
            if (isCurrent) setLoadError(error?.message || __('The server could not be reached.'));
        });
        return () => { isCurrent = false; };
    }, [attempt, tourId, updateDraft]);

    const retry = () => {
        setLoadError('');
        setAttempt(previous => previous + 1);
    };

    return { draft, getDraft, loadError, retry, tour, updateDraft };
}
