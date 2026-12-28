import { useEffect } from 'react';
import { useTourStore } from '../store/tourStore';
import { getUniqueStopImageUrls } from '../utils/mediaUtils';

const CRITICAL_LOADING_IMAGE_LIMIT = 5;
// The tour is usable before its pictures are, so a slow one does not hold it up.
const MAX_IMAGE_WAIT_MS = 3000;

export function TourProvider({ tourId, children }) {
    const initTour = useTourStore(state => state.initTour);
    const finishLoading = useTourStore(state => state.finishLoading);
    const setProgress = useTourStore(state => state.setProgress);
    const setTourId = useTourStore(state => state.setTourId);
    
    // Auto-calculate loading progress if images are present
    const allStops = useTourStore(state => state.allStops);
    const tourDetails = useTourStore(state => state.tourDetails);

    useEffect(() => {
        setTourId(tourId);
        initTour(tourId);
    }, [tourId, initTour, setTourId]);

    useEffect(() => {
        if (!tourDetails || !useTourStore.getState().loading) return;

        if (tourDetails.disable_loading_screen == 1 || tourDetails.disable_loading_screen === true) {
            finishLoading();
            return;
        }

        if (allStops.length === 0) return;

        const imageUrls = getUniqueStopImageUrls(allStops, CRITICAL_LOADING_IMAGE_LIMIT);
        if (imageUrls.length === 0) {
            finishLoading(tourDetails.loading_min_time);
            return;
        }

        const finish = () => finishLoading(tourDetails.loading_min_time);
        const timer = setTimeout(finish, MAX_IMAGE_WAIT_MS);
        let cancelled = false;
        let loaded = 0;
        const total = imageUrls.length;
        const images = [];

        const markComplete = () => {
            if (cancelled) return;
            loaded += 1;
            setProgress(Math.floor((loaded / total) * 100));
            if (loaded >= total) {
                clearTimeout(timer);
                finish();
            }
        };

        imageUrls.forEach(imageUrl => {
            const img = new Image();
            images.push(img);
            img.onload = markComplete;
            img.onerror = markComplete;
            img.src = imageUrl;
        });

        return () => {
            cancelled = true;
            clearTimeout(timer);
            images.forEach(img => {
                img.onload = null;
                img.onerror = null;
            });
        };
    }, [allStops, tourDetails, finishLoading, setProgress]);

    return children;
}

