import { useEffect, useRef } from 'react';

import { useTourStore } from '../store/tourStore';
import { connectView, syncHistory } from '../utils/historyLayers';
import { findById } from '../utils/idUtils';
import { buildNavigationSearch, hasControlledNavigationTarget, parseNavigationSearch } from '../utils/navigationState';
import { hasUnsavedChanges, useConfirmDiscard } from '../utils/unsavedChanges';

const getSearch = (currentSearch) => {
    const state = useTourStore.getState();
    return buildNavigationSearch(currentSearch, {
        ...state,
        fullscreenStopId: state.fullscreenStop?.id,
    });
};

/** Show what an address asks for. The stop in focus stays when it names none. */
const showView = (search) => {
    const { allStops, canPostStory } = useTourStore.getState();
    const target = parseNavigationSearch(search);
    const view = {
        activeGlobalStoryId: null,
        fullscreenStop: null,
        fullscreenTour: false,
        showBatchWizard: false,
        showProfileView: false,
    };
    const stop = target.stop && target.stop !== '0' ? findById(allStops, target.stop) : null;

    if (target.view === 'batch' && canPostStory) {
        view.showBatchWizard = true;
    } else if (target.story) {
        view.fullscreenTour = true;
        view.tourFullscreenTab = 'stories';
        view.activeGlobalStoryId = Number(target.story) || target.story;
    } else if (stop) {
        view.fullscreenStop = stop;
        view.activeStep = stop.id;
    } else if (target.view === 'tour') {
        view.fullscreenTour = true;
        if (target.tab) view.tourFullscreenTab = target.tab;
    } else if (target.view === 'profile') {
        view.showProfileView = true;
    } else if (target.step && target.step !== '0') {
        const step = findById(allStops, target.step);
        if (step) view.activeStep = step.id;
    }

    if (!view.fullscreenStop) view.returnToTourFullscreen = false;
    if (!view.showProfileView) view.sharedProfileData = null;
    useTourStore.setState(view);
};

const openLinkedMedia = ({ story, stop, media }) => {
    if (media === null) return;
    const mediaIndex = Math.max(0, Number.parseInt(media, 10) || 0);
    const { fullscreenStop, setAutoOpenLightbox } = useTourStore.getState();
    if (story) {
        setAutoOpenLightbox({ storyId: story, mediaIndex });
    } else if (stop && fullscreenStop) {
        setAutoOpenLightbox({ isStopMedia: true, stopId: fullscreenStop.id, mediaIndex });
    }
};

/** Keeps the address bar and the browser's Back button in step with the open view. */
export function useNavigationSync() {
    const isReady = useTourStore(state => state.itineraryLoaded && !state.loading);
    const activeStep = useTourStore(state => state.activeStep);
    const defaultFocusedStep = useTourStore(state => state.defaultFocusedStep);
    const fullscreenStop = useTourStore(state => state.fullscreenStop);
    const fullscreenTour = useTourStore(state => state.fullscreenTour);
    const tourFullscreenTab = useTourStore(state => state.tourFullscreenTab);
    const showProfileView = useTourStore(state => state.showProfileView);
    const showBatchWizard = useTourStore(state => state.showBatchWizard);
    const activeGlobalStoryId = useTourStore(state => state.activeGlobalStoryId);

    const confirmDiscard = useConfirmDiscard();
    const confirmDiscardRef = useRef(confirmDiscard);
    useEffect(() => { confirmDiscardRef.current = confirmDiscard; });

    useEffect(() => {
        if (!isReady) return undefined;

        const { search } = window.location;
        if (hasControlledNavigationTarget(search)) showView(search);
        openLinkedMedia(parseNavigationSearch(search));

        return connectView({
            getSearch,
            show: async (reachedSearch) => {
                if (!hasUnsavedChanges() || await confirmDiscardRef.current()) showView(reachedSearch);
            },
        });
    }, [isReady]);

    useEffect(() => {
        syncHistory();
    }, [activeGlobalStoryId, activeStep, defaultFocusedStep, fullscreenStop, fullscreenTour, showBatchWizard, showProfileView, tourFullscreenTab]);
}
