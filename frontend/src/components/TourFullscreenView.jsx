import React, { useMemo, useRef, useState } from 'react';

import { apiPut } from '../api/client';
import { getStoryCoordinates } from '../features/media/mediaCoordinates';
import StoryEditDialog from '../features/stories/StoryEditDialog';
import StoryLightbox from '../features/stories/StoryLightbox';
import { useLinkedStoryPhoto } from '../features/stories/useStoryFeeds';
import { useInlineEdit } from '../hooks/useInlineEdit';
import { useTourStore } from '../store/tourStore';
import { hasOpenDialog } from '../utils/historyLayers';
import { buildAccommodationEntries } from '../utils/tourUtils';
import { useLeaveForm } from '../utils/unsavedChanges';
import TourAccommodationPanel from './tour/TourAccommodationPanel';
import TourFullscreenHeader from './tour/TourFullscreenHeader';
import TourFullscreenTabs from './tour/TourFullscreenTabs';
import TourItineraryPanel from './tour/TourItineraryPanel';
import TourOverviewPanel from './tour/TourOverviewPanel';
import TourStoriesPanel from './tour/TourStoriesPanel';
import { useDialog } from './ui/useDialog';

export default function TourFullscreenView() {
    const activeGlobalStoryId = useTourStore(state => state.activeGlobalStoryId);
    const canEdit = useTourStore(state => state.canEdit);
    const itinerary = useTourStore(state => state.itinerary);
    const setActiveGlobalStoryId = useTourStore(state => state.setActiveGlobalStoryId);
    const setActiveStep = useTourStore(state => state.setActiveStep);
    const setFullscreenStop = useTourStore(state => state.setFullscreenStop);
    const setFullscreenTour = useTourStore(state => state.setFullscreenTour);
    const setMapPanTarget = useTourStore(state => state.setMapPanTarget);
    const setReturnToTourFullscreen = useTourStore(state => state.setReturnToTourFullscreen);
    const setTourFullscreenTab = useTourStore(state => state.setTourFullscreenTab);
    const tab = useTourStore(state => state.tourFullscreenTab);
    const tourId = useTourStore(state => state.tourDetails.id);
    const tourName = useTourStore(state => state.tourDetails.name);
    const updateTourLocally = useTourStore(state => state.updateTourLocally);

    const [lightboxData, setLightboxData] = useState(null);
    const [editedStory, setEditedStory] = useState(null);
    const [filters, setFilters] = useState(() => ({
        author: 'all',
        day: 'all',
        stop: 'all',
        sortBy: 'date_desc',
        isOpen: window.innerWidth >= 768,
    }));
    const accommodationEntries = useMemo(() => buildAccommodationEntries(itinerary), [itinerary]);
    const leaveForm = useLeaveForm();
    // Only the field that was edited: the server derives nothing else from it.
    const inlineEdit = useInlineEdit(async (field, value) => {
        const change = field === 'title' ? { name: value } : { description: value };
        await apiPut(`tours/${tourId}`, change);
        updateTourLocally(change);
    });

    useLinkedStoryPhoto(tab === 'stories', setLightboxData);

    const leaveView = (open) => leaveForm(() => {
        setFullscreenTour(false);
        open?.();
    });
    const viewRef = useRef(null);
    useDialog(viewRef, () => { if (!hasOpenDialog()) void leaveView(); });
    const openStop = (stop) => leaveView(() => {
        setActiveStep(stop.id);
        setFullscreenStop(stop);
        setReturnToTourFullscreen(true);
    });
    const showStoryOnMap = (story) => leaveView(() => setMapPanTarget(getStoryCoordinates(story)));

    return (
        <div
            ref={viewRef}
            role="dialog"
            aria-modal="true"
            aria-label={tourName}
            tabIndex={-1}
            className="fixed inset-0 z-[1000000] bg-slate-50 block overflow-y-auto outline-none lg:flex lg:h-[100dvh] lg:flex-row lg:overflow-hidden"
        >
            <TourFullscreenHeader inlineEdit={inlineEdit} onClose={() => leaveView()} />

            <div className="w-full lg:w-3/5 min-w-0 bg-slate-50 relative z-0 flex flex-col overflow-visible lg:h-full lg:flex-1 lg:overflow-hidden">
                <TourFullscreenTabs
                    activeTab={tab}
                    hiddenTabs={accommodationEntries.length === 0 && !canEdit ? ['accommodation'] : []}
                    onChange={(nextTab) => leaveForm(() => {
                        inlineEdit.reset();
                        setTourFullscreenTab(nextTab);
                    })}
                />

                <div
                    role="tabpanel"
                    id="ct-tour-tab-panel"
                    aria-labelledby={`ct-tour-tab-${tab}`}
                    className="relative p-6 custom-scrollbar lg:flex-1 lg:overflow-y-auto lg:p-12"
                >
                    {tab === 'overview' && <TourOverviewPanel inlineEdit={inlineEdit} />}
                    {tab === 'itinerary' && <TourItineraryPanel onOpenStop={openStop} />}
                    {tab === 'accommodation' && (
                        <TourAccommodationPanel accommodationEntries={accommodationEntries} onOpenStop={openStop} />
                    )}
                    {tab === 'stories' && (
                        <TourStoriesPanel
                            filters={filters}
                            onCloseStory={() => leaveForm(() => setActiveGlobalStoryId(null))}
                            onEditStory={setEditedStory}
                            onLeave={leaveView}
                            onOpenPhoto={setLightboxData}
                            onOpenStop={openStop}
                            onShowOnMap={showStoryOnMap}
                            setFilters={(change) => setFilters(current => ({ ...current, ...change }))}
                        />
                    )}
                </div>
            </div>

            {editedStory && (
                <StoryEditDialog key={editedStory.id} story={editedStory} onClose={() => setEditedStory(null)} />
            )}
            <StoryLightbox
                annotationMarkerPrefix="tour-fullscreen"
                data={lightboxData}
                onShowPhotoLocation={() => setFullscreenTour(false)}
                returnContext={{ source: 'tour-fullscreen', activeGlobalStoryId }}
                setData={setLightboxData}
            />
        </div>
    );
}
