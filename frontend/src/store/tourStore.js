import { create } from 'zustand';
import { apiGet, apiGetPage, getApiConfig } from '../api/client';
import { calculateDistance, calculateFilteredStops, getCurrentStopForTour } from '../utils/tourUtils';
import { formatMentionsInHtml } from '../utils/mentions';
import { idsMatch } from '../utils/idUtils';
import { canonicalMediaKey } from '../utils/mediaUtils';
import { withoutStory } from '../utils/removeStory';
import { readRouteLines } from '../utils/routeLines';
import { preloadMapRuntime } from '../features/map/preloadMapRuntime';
import { fetchProfile } from './fetchProfile';
import { forgetIfClosed, openTour, refreshCopy } from '../offline/savedTours';
import { readOpeningPart } from './tourOpening';
import {
    STORIES_PER_PAGE,
    countThreads,
    getNextPage,
    groupByStop,
    isReply,
    refreshFirstPage,
    replaceThreads,
} from './storyThreads';
import { __ } from '../i18n';

let loadingStartedAt = Date.now();
let loadingFinishTimer = null;
let activeTourRequestId = 0;
// Goes up with every change of the announcements, so that an older answer cannot undo a newer one.
let announcementsVersion = 0;

const clearLoadingFinishTimer = () => {
    if (loadingFinishTimer) {
        clearTimeout(loadingFinishTimer);
        loadingFinishTimer = null;
    }
};

const normalizeMinLoadingTime = (minTime) => {
    const parsed = Number(minTime);
    return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
};

const filterStopsByType = (stops, type) => {
    if (type === 'all') return stops;
    if (type === 'highlights') return stops.filter(stop => stop.type === 'landmark' || stop.type === 'activity');
    return stops.filter(stop => stop.type === type);
};

const getFilteredStops = (allStops, type, tourDetails) => calculateFilteredStops(
    filterStopsByType(allStops, type),
    tourDetails?.parsed_route_legs || {},
    type === 'all'
);

const withStories = (allTourStories) => ({ allTourStories, stories: groupByStop(allTourStories) });

const MAX_ATTRIBUTION_PAGES = 20;
const MAX_PAGES_LOADED_AHEAD = 10;

// Photo addresses are signed anew in every response, so credits are also
// filed under the part of the address that stays the same.
const fetchAttributions = async (tourId, firstPage) => {
    const attributions = {};
    for (let page = 1; page <= MAX_ATTRIBUTION_PAGES; page += 1) {
        const { data, hasMore } = page === 1
            ? await firstPage
            : await apiGetPage(`tours/${tourId}/attributions?page=${page}&per_page=100`);
        Object.entries(data || {}).forEach(([url, attribution]) => {
            attributions[url] = attribution;
            attributions[canonicalMediaKey(url)] = attribution;
        });
        if (!hasMore) break;
    }
    return attributions;
};

export const useTourStore = create((set, get) => ({
    // Basic Auth / Permissions
    isLoggedIn: false,
    canInteract: false,
    canPostStory: false,
    canComment: false,
    canEdit: false,
    isParticipant: false,
    
    // Core State
    tourId: null,
    loading: true,
    itineraryLoaded: false,
    error: null,
    errorStatus: 0,
    // When the copy on screen was made. Empty for a tour that comes from the site.
    savedAt: '',
    progress: 0,
    activeStep: null,
    defaultFocusedStep: null,
    itinerary: [],
    allStops: [],
    filteredStops: [],
    tourDetails: null,
    totalDistance: 0,
    stopTypeFilter: 'all',
    
    // Stories State
    stories: {},
    allTourStories: [],
    loadingStories: false,
    loadingMoreStories: false,
    storiesError: '',
    storyPage: 0,
    hasMoreStories: false,
    stopStories: {},
    storyModalItem: null,
    autoOpenLightbox: null,
    activeGlobalStoryId: null,

    // Profile State
    currentUser: null,
    bookmarks: [],
    myStories: [],
    storyDrafts: [],
    profileShareToken: '',
    profileSharePlaces: false,
    sharedProfileData: null,
    accessLinkToken: '',
    
    // UI State
    showTourDocs: false,
    showProfileView: false,
    fullscreenStop: null,
    fullscreenTour: false,
    tourFullscreenTab: 'overview',
    returnToTourFullscreen: false,
    activeMapLayer: 'default',
    mapClickLocation: null,
    mapPanTarget: null,
    photoLocationTarget: null,
    attributions: {},
    
    // Slideshow / Wizard
    showStorySlideshow: false,
    showBatchWizard: false,
    showAnnouncementDialog: false,
    showCalendarDialog: false,
    batchDraftToResume: null,
    slideshowStories: [],
    slideshowStartIndex: 0,
    isSlideshowPip: false,

    // Actions - Setters
    setTourId: (tourId) => set({ tourId }),
    setActiveStep: (step) => set((state) => ({
        activeStep: step,
        defaultFocusedStep: state.defaultFocusedStep && !idsMatch(state.defaultFocusedStep, step) ? null : state.defaultFocusedStep
    })),
    setStopTypeFilter: (filter) => set((state) => {
        const filteredStops = getFilteredStops(state.allStops, filter, state.tourDetails);
        const nextState = { stopTypeFilter: filter, filteredStops };

        if (filteredStops.length > 0 && state.activeStep && !filteredStops.find(stop => idsMatch(stop.id, state.activeStep))) {
            nextState.activeStep = filteredStops[0].id;
            nextState.defaultFocusedStep = idsMatch(state.defaultFocusedStep, state.activeStep) ? filteredStops[0].id : state.defaultFocusedStep;
        }

        return nextState;
    }),
    setStoryModalItem: (item) => set({ storyModalItem: item }),
    setAutoOpenLightbox: (item) => set({ autoOpenLightbox: item }),
    setActiveGlobalStoryId: (id) => set({ activeGlobalStoryId: id }),
    setShowTourDocs: (show) => set({ showTourDocs: show }),
    setShowProfileView: (show) => set(show ? { showProfileView: true } : { showProfileView: false, sharedProfileData: null }),
    setSharedProfileData: (data) => set({ sharedProfileData: data }),
    setFullscreenStop: (stop) => set(stop ? { fullscreenStop: stop, activeGlobalStoryId: null } : { fullscreenStop: stop }),
    setFullscreenTour: (show) => set(show ? { fullscreenTour: show } : { fullscreenTour: show, activeGlobalStoryId: null }),
    setTourFullscreenTab: (tab) => set({ tourFullscreenTab: tab }),
    setReturnToTourFullscreen: (val) => set({ returnToTourFullscreen: val }),
    setActiveMapLayer: (layer) => set({ activeMapLayer: layer }),
    setMapClickLocation: (loc) => set({ mapClickLocation: loc }),
    setMapPanTarget: (target) => set({ mapPanTarget: target }),
    setPhotoLocationTarget: (target) => set({ photoLocationTarget: target }),
    setShowStorySlideshow: (show) => set({ showStorySlideshow: show }),
    setShowBatchWizard: (show) => set({ showBatchWizard: show }),
    setShowAnnouncementDialog: (show) => set({ showAnnouncementDialog: show }),
    setShowCalendarDialog: (show) => set({ showCalendarDialog: show }),
    setBatchDraftToResume: (draftId) => set({ batchDraftToResume: draftId }),
    setSlideshowStories: (stories) => set({ slideshowStories: stories }),
    setSlideshowStartIndex: (idx) => set({ slideshowStartIndex: idx }),
    setIsSlideshowPip: (isPip) => set({ isSlideshowPip: isPip }),
    
    // Helper Methods
    formatTextWithMentions: (text, mentions = {}) => {
        if (!text) return '';
        return formatMentionsInHtml(text, mentions);
    },

    updateStopLocally: (stopId, updates) => set((state) => {
        // The prepared cover sizes belong to the old cover.
        const patch = 'image' in updates && !('cover_media' in updates)
            ? { ...updates, image_url: updates.image, cover_media: [] }
            : updates;
        const update = (stop) => (stop && idsMatch(stop.id, stopId) ? { ...stop, ...patch } : stop);
        const allStops = state.allStops.map(update);

        return {
            allStops,
            itinerary: state.itinerary.map(day => ({ ...day, stops: (day.stops || []).map(update) })),
            filteredStops: getFilteredStops(allStops, state.stopTypeFilter, state.tourDetails),
            fullscreenStop: update(state.fullscreenStop),
        };
    }),

    updateTourLocally: (updates) => set((state) => ({ tourDetails: { ...state.tourDetails, ...updates } })),

    addAnnouncement: (announcement) => {
        announcementsVersion += 1;
        get().updateTourLocally({
            announcements: [announcement, ...(get().tourDetails.announcements || []).filter(({ id }) => id !== announcement.id)],
        });
    },
    removeAnnouncement: (id) => {
        announcementsVersion += 1;
        get().updateTourLocally({
            announcements: (get().tourDetails.announcements || []).filter((item) => item.id !== id),
        });
    },
    /** Brings the announcements up to date. Without an answer, or with one from before a change, the known ones stay. */
    loadAnnouncements: async () => {
        const { tourId } = get();
        const requestId = activeTourRequestId;
        announcementsVersion += 1;
        const version = announcementsVersion;
        try {
            const answer = await apiGet(`tours/${tourId}/announcements`);
            if (requestId === activeTourRequestId && version === announcementsVersion && get().tourDetails && Array.isArray(answer?.announcements)) {
                get().updateTourLocally({ announcements: answer.announcements });
            }
            return answer;
        } catch (error) {
            console.warn('The announcements could not be loaded.', error);
            return null;
        }
    },

    // API Actions
    initTour: async (tourId) => {
        const requestId = ++activeTourRequestId;
        const isCurrentRequest = () => requestId === activeTourRequestId;
        clearLoadingFinishTimer();
        loadingStartedAt = Date.now();
        const winData = window.communityTourData || {};
        const isLoggedIn = Boolean(winData.isLoggedIn);
        set({
            tourId,
            isLoggedIn,
            loading: true,
            itineraryLoaded: false,
            progress: 0,
            error: null,
            errorStatus: 0,
            itinerary: [],
            allStops: [],
            filteredStops: [],
            tourDetails: null,
            stories: {},
            allTourStories: [],
            stopStories: {},
            storiesError: '',
            loadingMoreStories: false,
            storyPage: 0,
            hasMoreStories: false,
            activeStep: null,
            defaultFocusedStep: null,
        });

        try {
            const { apiUrl } = getApiConfig();
            if (apiUrl) {
                const opening = openTour(tourId);
                const getPart = async (name) => readOpeningPart(await opening, name);
                fetchAttributions(tourId, getPart('attributions')).then(attributions => {
                    if (isCurrentRequest()) set({ attributions });
                }).catch(() => {});
                void get().receiveStories(getPart('stories')).then(() => get().loadOlderStories());
                if (isLoggedIn) {
                    void get().receiveProfile(getPart('profile').then(({ data }) => fetchProfile(`tours/${tourId}/profile`, {}, data)));
                }

                const tourData = await opening;
                if (!isCurrentRequest()) return;

                const savedAt = tourData.saved_at || '';
                tourData.parsed_route_legs = readRouteLines(tourData.route_lines);
                if (!savedAt) {
                    refreshCopy(tourId, tourData).catch(error => console.warn('The saved copy of this tour could not be updated.', error));
                    void preloadMapRuntime(tourData, {
                        googleMapsApiKey: winData.googleMapsApiKey || '',
                        googleMapId: winData.googleMapId || '',
                        stadiaApiKey: winData.stadiaApiKey || '',
                    }).catch(() => {});
                }

                const canPostStory = !savedAt && Boolean(tourData?.can_post_story ?? winData.canPostStory);
                const canComment = !savedAt && Boolean(tourData?.can_comment ?? winData.canComment ?? isLoggedIn);

                const canInteract = canPostStory;
                const canEdit = !savedAt && Boolean(tourData?.can_edit);
                const isParticipant = tourData?.is_participant || false;

                set({
                    tourDetails: tourData,
                    savedAt,
                    accessLinkToken: winData.shareToken || tourData?.share_token || '',
                    canPostStory,
                    canComment,
                    canInteract,
                    canEdit,
                    isParticipant,
                    stopTypeFilter: tourData?.default_items_view || 'all'
                });

                const { data } = readOpeningPart(tourData, 'itinerary');
                if (data.length > 0) {
                    // Flatten stops
                    const flatStops = [];

                    data.forEach((day, dayIndex) => {
                        if (day.stops && day.stops.length > 0) {
                            const stopCount = day.stops.length;
                            day.stops.forEach((stop, sIdx) => {
                                stop.marker_label = stopCount > 1 ? `${dayIndex + 1}.${sIdx + 1}` : `${dayIndex + 1}`;
                                stop.color = day.color || stop.color || 'bg-blue-500';
                                stop.text = day.text || stop.text || 'text-blue-500';
                                if (stop.type === 'attraction') stop.type = 'landmark';
                                flatStops.push(stop);
                            });
                        }
                    });

                    const routeLegs = tourData?.parsed_route_legs || {};

                    flatStops.forEach((stop, i) => {
                        const nextStop = flatStops[i + 1];
                        stop.nextStopTitle = nextStop ? nextStop.title : '';
                        stop.nextStopId = nextStop ? nextStop.id : null;

                        let dist = 0;
                        let isEst = true;

                        if (nextStop) {
                            const legKey = `${stop.id}_${nextStop.id}`;
                            const legDist = routeLegs[legKey] ? parseFloat(routeLegs[legKey].distance) : 0;
                            if (legDist > 0) {
                                dist = legDist;
                                isEst = routeLegs[legKey].mode === 'straight';
                            } else {
                                dist = calculateDistance(stop.coords, nextStop.coords);
                            }
                        }

                        stop.distanceToNext = dist;
                        stop.isDistanceEstimate = isEst;
                    });

                    let hybridTotal = 0;
                    flatStops.forEach((stop, i) => {
                        if (i < flatStops.length - 1) hybridTotal += stop.distanceToNext;
                    });

                    const filteredStops = getFilteredStops(flatStops, get().stopTypeFilter, tourData);

                    const params = new URLSearchParams(window.location.search);
                    const stopParam = params.get('stop');
                    const stepParam = params.get('step');
                    const storyParam = params.get('story');
                    const viewParam = params.get('view');
                    const hasFullRouteTarget = stopParam === '0' || stepParam === '0';
                    const hasExplicitNavigationTarget = hasFullRouteTarget
                        || (stopParam && stopParam !== '0')
                        || (stepParam && stepParam !== '0')
                        || storyParam
                        || ['batch', 'profile', 'tour'].includes(viewParam);

                    const currentStop = !hasExplicitNavigationTarget
                        ? getCurrentStopForTour(data, tourData)
                        : null;
                    const currentFilteredStop = currentStop
                        ? filteredStops.find(stop => idsMatch(stop.id, currentStop.id))
                        : null;

                    set({
                        itineraryLoaded: true,
                        itinerary: data,
                        allStops: flatStops,
                        totalDistance: hybridTotal,
                        filteredStops,
                        ...(currentFilteredStop ? { activeStep: currentFilteredStop.id, defaultFocusedStep: currentFilteredStop.id } : { defaultFocusedStep: null })
                    });

                    if (flatStops.length === 0) {
                        get().finishLoading(tourData?.loading_min_time);
                    }

                    if (stopParam && stopParam !== '0') {
                        const linkedStop = flatStops.find(stop => String(stop.id) === String(stopParam));
                        set({ activeStep: linkedStop?.id ?? parseInt(stopParam), defaultFocusedStep: null });
                    } else if (stepParam && stepParam !== '0') {
                        const linkedStep = flatStops.find(stop => String(stop.id) === String(stepParam));
                        set({ activeStep: linkedStep?.id ?? parseInt(stepParam), defaultFocusedStep: null });
                    } else if (stopParam === '0' || stepParam === '0') {
                        set({ activeStep: null, defaultFocusedStep: null });
                    }
                } else {
                    set({ itineraryLoaded: true });
                    get().finishLoading(tourData?.loading_min_time);
                }
            } else {
                get().finishLoading();
            }
        } catch (error) {
            if (!isCurrentRequest()) return;
            clearLoadingFinishTimer();
            void forgetIfClosed(tourId, error).catch(() => {});
            set({
                loading: false,
                error: error.message || __('The tour could not be loaded. Please try again.'),
                errorStatus: error.status || 0,
            });
        }
    },

    // The newest stories of the tour. Also brings a loaded feed up to date
    // after a change, without dropping the older pages.
    loadStories: () => get().receiveStories(
        apiGetPage(`tours/${get().tourId}/stories?page=1&per_page=${STORIES_PER_PAGE}`),
    ),

    receiveStories: async (request) => {
        const requestId = activeTourRequestId;
        set({ loadingStories: get().allTourStories.length === 0, storiesError: '' });
        try {
            const { data, hasMore } = await request;
            if (requestId !== activeTourRequestId) return;
            set((state) => {
                const page = data || [];
                const loadedIds = new Set(state.allTourStories.map(story => String(story.id)));
                const continuesLoaded = state.storyPage > 1 && page.some(story => loadedIds.has(String(story.id)));
                return {
                    ...withStories(refreshFirstPage(state.allTourStories, page, hasMore)),
                    storyPage: continuesLoaded && hasMore ? state.storyPage : 1,
                    hasMoreStories: continuesLoaded ? hasMore && state.hasMoreStories : hasMore,
                    loadingStories: false,
                };
            });
        } catch (error) {
            if (requestId === activeTourRequestId) set({ loadingStories: false, storiesError: error.message });
        }
    },

    loadMoreStories: async () => {
        const { tourId, storyPage, hasMoreStories, loadingMoreStories, allTourStories } = get();
        if (!tourId || !hasMoreStories || loadingMoreStories) return;
        const requestId = activeTourRequestId;
        const page = getNextPage(storyPage, countThreads(allTourStories));
        set({ loadingMoreStories: true, storiesError: '' });
        try {
            const { data, hasMore } = await apiGetPage(`tours/${tourId}/stories?page=${page}&per_page=${STORIES_PER_PAGE}`);
            if (requestId !== activeTourRequestId) return;
            set((state) => ({
                ...withStories(replaceThreads(state.allTourStories, data || [])),
                storyPage: page,
                hasMoreStories: hasMore,
                loadingMoreStories: false,
            }));
        } catch (error) {
            if (requestId === activeTourRequestId) set({ loadingMoreStories: false, storiesError: error.message });
        }
    },

    // For organisers, also from pages that are not loaded yet. They got a mail about it
    // as well, so a failure is left for the next time.
    loadReportedStories: async () => {
        const { tourId } = get();
        const requestId = activeTourRequestId;
        try {
            const reported = await apiGet(`tours/${tourId}/stories?reported=1`) || [];
            if (requestId !== activeTourRequestId || !reported.length) return;
            set((state) => withStories(replaceThreads(state.allTourStories, reported)));
        } catch (error) {
            console.warn('The reported stories could not be loaded.', error);
        }
    },

    // Search, the slideshow, map pins, filters and sorting work on what is
    // loaded, so the older pages follow by themselves on all but huge tours.
    loadOlderStories: async () => {
        const requestId = activeTourRequestId;
        for (let page = 2; page <= MAX_PAGES_LOADED_AHEAD; page += 1) {
            const { hasMoreStories, loadingMoreStories, storiesError } = get();
            if (requestId !== activeTourRequestId || !hasMoreStories || loadingMoreStories || storiesError) return;
            await get().loadMoreStories();
        }
    },

    loadStopStories: async (stopId, { more = false } = {}) => {
        const { hasMoreStories, stopStories, stories, storyPage } = get();
        const current = stopStories[stopId] || { page: 0, hasMore: false };
        if (current.loading) return;
        const requestId = activeTourRequestId;
        const page = more ? getNextPage(current.page, countThreads(stories[stopId] || [])) : 1;
        const setStatus = (status) => set((state) => ({
            stopStories: { ...state.stopStories, [stopId]: { ...current, ...status } },
        }));

        const isTourFeedComplete = storyPage > 0 && !hasMoreStories;
        if (isTourFeedComplete) {
            setStatus({ loading: false, error: '', hasMore: false });
            return;
        }

        setStatus({ loading: true, error: '' });
        try {
            const { data, hasMore } = await apiGetPage(`stops/${stopId}/stories?page=${page}&per_page=${STORIES_PER_PAGE}`);
            if (requestId !== activeTourRequestId) return;
            set((state) => withStories(replaceThreads(state.allTourStories, data || [])));
            setStatus(page < current.page
                ? { loading: false, error: '' }
                : { loading: false, error: '', page, hasMore });
        } catch (error) {
            if (requestId === activeTourRequestId) setStatus({ loading: false, error: error.message });
        }
    },

    /**
     * Fetch one conversation, by the id of its story or of any reply in it.
     *
     * @returns The story at its head, or null when it is gone or hidden.
     */
    loadStory: async (storyId) => {
        const { tourId } = get();
        const requestId = activeTourRequestId;
        try {
            const thread = await apiGet(`tours/${tourId}/stories?story=${encodeURIComponent(storyId)}`) || [];
            if (requestId === activeTourRequestId) {
                set((state) => withStories(replaceThreads(state.allTourStories, thread)));
            }
            return thread.find(story => !isReply(story)) || null;
        } catch (error) {
            if (error.status !== 404) throw error;
            get().removeStory(storyId);
            return null;
        }
    },

    // After a change the server has accepted. The change itself is safe, so a
    // failure here only means that the page shows it later.
    refreshStories: async (storyIds) => {
        const { isLoggedIn, loadProfile, loadStory } = get();
        await Promise.all([
            ...[...new Set(storyIds.filter(Boolean).map(String))].map(id => loadStory(id).catch(() => {})),
            isLoggedIn ? loadProfile() : null,
        ]);
    },

    patchStory: (storyId, patch) => set((state) => withStories(
        state.allTourStories.map(story => (idsMatch(story.id, storyId) ? { ...story, ...patch } : story))
    )),

    removeStory: (storyId) => set((state) => withoutStory(state, storyId)),

    handleStoryAdded: async () => {
        const { isLoggedIn, loadProfile, loadStories } = get();
        await Promise.all([loadStories(), isLoggedIn ? loadProfile() : null]);
    },

    loadProfile: () => get().receiveProfile(fetchProfile(`tours/${get().tourId}/profile`)),

    // The tour works without it, so a failure is left for the next load.
    receiveProfile: async (request) => {
        const requestId = activeTourRequestId;
        try {
            const profile = await request;
            if (requestId !== activeTourRequestId || !profile) return;
            set({
                currentUser: profile.user || null,
                bookmarks: profile.bookmarks,
                myStories: profile.stories,
                storyDrafts: profile.story_drafts || [],
                profileShareToken: profile.share_token || '',
                profileSharePlaces: Boolean(profile.share_places),
            });
        } catch (error) {
            console.warn('The profile could not be loaded.', error);
        }
    },

    finishLoading: (minTime = 0) => {
        clearLoadingFinishTimer();
        const remaining = Math.max(0, normalizeMinLoadingTime(minTime) - (Date.now() - loadingStartedAt));

        if (remaining === 0) {
            set({ loading: false, progress: 100 });
            return;
        }

        loadingFinishTimer = setTimeout(() => {
            loadingFinishTimer = null;
            set({ loading: false, progress: 100 });
        }, remaining);
    },
    setProgress: (p) => set({ progress: p })
}));
