import React, { useEffect, useMemo, useRef, useState } from 'react';

import { apiDelete, apiPost, apiPut } from '../api/client';
import { useToast } from '../context/ToastContext';
import { useLinkedStoryPhoto } from '../features/stories/useStoryFeeds';
import StoryEditDialog from '../features/stories/StoryEditDialog';
import StoryLightbox from '../features/stories/StoryLightbox';
import { useInlineEdit } from '../hooks/useInlineEdit';
import { useTourStore } from '../store/tourStore';
import { hasOpenDialog } from '../utils/historyLayers';
import { idsMatch } from '../utils/idUtils';
import { isNavigationKey } from '../utils/keyboard';
import {
    canonicalMediaKey,
    getLargeUrl,
    getStopGalleryMedia,
    isSameMedia,
    normalizeMediaItem,
    splitImageUrls,
    uniqueMediaItems,
} from '../utils/mediaUtils';
import { getStopAddress } from '../utils/tourUtils';
import { useLeaveForm } from '../utils/unsavedChanges';
import MediaLibraryModal from './admin/MediaLibraryModal';
import StopContentPanel from './stop/StopContentPanel';
import StopFullscreenHeader from './stop/StopFullscreenHeader';
import { useDialog } from './ui/useDialog';
import { __, _n, sprintf } from '../i18n';

const MIN_SWIPE_DISTANCE = 60;

function useStopEditing(stop) {
    const updateStopLocally = useTourStore(state => state.updateStopLocally);
    const allStops = useTourStore(state => state.allStops);
    const { addToast, confirmAction } = useToast();
    const [mediaModalMode, setMediaModalMode] = useState(null);

    const saveStop = async (payload, patch, { done, failed }) => {
        try {
            await apiPut(`stops/${stop.id}`, payload);
        } catch (error) {
            addToast(`${failed} ${error.message}`, 'error');
            return;
        }
        updateStopLocally(stop.id, patch);
        setMediaModalMode(null);
        addToast(done, 'success');
    };

    const setCover = (url) => saveStop(
        { image_url: url },
        { image: url },
        { done: __('Cover image updated.'), failed: __('The cover was not changed.') },
    );

    const addMedia = (selection) => {
        const items = [selection].flat().map(normalizeMediaItem).filter(Boolean);
        if (items.length === 0) {
            setMediaModalMode(null);
            return undefined;
        }
        const firstImage = items.find(media => media.type !== 'video');
        const cover = !stop.image && firstImage ? getLargeUrl(firstImage) : '';
        return saveStop(
            { append_media: items, ...(cover ? { image_url: cover } : {}) },
            { media: uniqueMediaItems([...(stop.media || []), ...items]), ...(cover ? { image: cover } : {}) },
            {
                done: sprintf(_n('Photo added to this stop.', '%d photos added to this stop.', items.length), items.length),
                failed: __('The photos were not added.'),
            },
        );
    };

    const removeMedia = async (item) => {
        if (!(await confirmAction(__('Remove this photo from this stop? It stays in the media library.'), __('Remove photo'), __('Remove')))) return;

        const changes = {};
        if (item.__gallerySource !== 'media') {
            const coverKey = canonicalMediaKey(item.__coverUrl || getLargeUrl(item));
            changes.image = splitImageUrls(stop.image).filter(url => canonicalMediaKey(url) !== coverKey).join(',');
        }
        if (item.__gallerySource !== 'cover') {
            changes.media = (stop.media || []).filter(media => !isSameMedia(media, item));
        }
        await saveStop(
            { ...('image' in changes ? { image_url: changes.image } : {}), ...('media' in changes ? { media: changes.media } : {}) },
            changes,
            { done: __('Photo removed from this stop.'), failed: __('The photo was not removed.') },
        );
    };

    const others = allStops.filter(other => !idsMatch(other.id, stop.id));
    const address = getStopAddress(stop).toLowerCase();
    const matchingStops = {
        name: others.filter(other => other.title && other.title.toLowerCase() === stop.title?.toLowerCase()),
        address: address ? others.filter(other => getStopAddress(other).toLowerCase() === address) : [],
    };

    const copyCoverTo = async (matches) => {
        if (!(await confirmAction(sprintf(_n('Replace the cover of %d stop with this one?', 'Replace the cover of %d stops with this one?', matches.length), matches.length), __('Copy cover'), __('Replace')))) return;
        const results = await Promise.allSettled(
            matches.map(match => apiPut(`stops/${match.id}`, { image_url: stop.image })),
        );
        const updated = matches.filter((_, index) => results[index].status === 'fulfilled');
        updated.forEach(match => updateStopLocally(match.id, { image: stop.image }));
        addToast(
            updated.length === matches.length
                ? sprintf(_n('%d stop updated.', '%d stops updated.', updated.length), updated.length)
                : sprintf(_n(
                    '%1$d of %2$d stop updated. Please try the others again.',
                    '%1$d of %2$d stops updated. Please try the others again.',
                    matches.length
                ), updated.length, matches.length),
            updated.length === matches.length ? 'success' : 'error',
        );
    };

    return { addMedia, copyCoverTo, matchingStops, mediaModalMode, removeMedia, setCover, setMediaModalMode };
}

function useStopBookmark(stop) {
    const bookmarks = useTourStore(state => state.bookmarks);
    const tourId = useTourStore(state => state.tourDetails?.id);
    const { addToast } = useToast();
    const bookmark = bookmarks?.find(item => idsMatch(item.stop_id, stop.id));

    const toggleBookmark = async () => {
        try {
            if (bookmark) {
                await apiDelete(`tours/${tourId}/bookmarks/${bookmark.id}`);
                useTourStore.setState(state => ({ bookmarks: state.bookmarks.filter(item => item.id !== bookmark.id) }));
                addToast(__('Bookmark removed.'), 'info');
            } else {
                const added = await apiPost(`tours/${tourId}/bookmarks`, { stop_id: stop.id, title: stop.title });
                useTourStore.setState(state => ({ bookmarks: [added, ...state.bookmarks] }));
                addToast(__('Stop bookmarked.'), 'success');
            }
        } catch (error) {
            addToast(sprintf(__('The bookmark was not changed. %s'), error.message), 'error');
        }
    };

    return { isBookmarked: Boolean(bookmark), toggleBookmark };
}

/** Render it with the stop's id as its key: nothing typed for one stop may reach another. */
export default function StopFullscreenView() {
    const item = useTourStore(state => state.fullscreenStop);
    const setFullscreenStop = useTourStore(state => state.setFullscreenStop);
    const setFullscreenTour = useTourStore(state => state.setFullscreenTour);
    const setActiveStep = useTourStore(state => state.setActiveStep);
    const returnToTourFullscreen = useTourStore(state => state.returnToTourFullscreen);
    const setReturnToTourFullscreen = useTourStore(state => state.setReturnToTourFullscreen);
    const filteredStops = useTourStore(state => state.filteredStops);
    const autoOpenLightbox = useTourStore(state => state.autoOpenLightbox);
    const setAutoOpenLightbox = useTourStore(state => state.setAutoOpenLightbox);
    const updateStopLocally = useTourStore(state => state.updateStopLocally);

    const [lightboxData, setLightboxData] = useState(null);
    const [editedStory, setEditedStory] = useState(null);
    const galleryMedia = useMemo(() => getStopGalleryMedia(item), [item]);
    const leaveForm = useLeaveForm();
    const editing = useStopEditing(item);
    const bookmark = useStopBookmark(item);
    const inlineEdit = useInlineEdit(async (field, value) => {
        const response = await apiPut(`stops/${item.id}`, field === 'title' ? { title: value } : { description: value });
        updateStopLocally(item.id, field === 'title'
            ? { title: value }
            : { desc: value, mentions: response?.mentions || item.mentions });
    });

    const currentIndex = filteredStops.findIndex(stop => idsMatch(stop.id, item.id));
    const previousStop = filteredStops[currentIndex - 1] || null;
    const nextStop = currentIndex === -1 ? null : filteredStops[currentIndex + 1] || null;

    const goToStop = (stop) => stop && leaveForm(() => {
        setActiveStep(stop.id);
        setFullscreenStop(stop);
    });
    const close = () => leaveForm(() => {
        setFullscreenStop(null);
        if (returnToTourFullscreen) setFullscreenTour(true);
        setReturnToTourFullscreen(false);
    });
    const showOnMap = () => leaveForm(() => {
        setActiveStep(item.id);
        setFullscreenStop(null);
        setReturnToTourFullscreen(false);
    });

    const viewRef = useRef(null);
    useDialog(viewRef, () => { if (!hasOpenDialog()) void close(); });

    const goToStopRef = useRef(null);
    useEffect(() => {
        goToStopRef.current = (direction) => {
            if (!inlineEdit.field && !hasOpenDialog()) void goToStop(direction > 0 ? nextStop : previousStop);
        };
    });
    useEffect(() => {
        const handleKeyDown = (event) => {
            if (isNavigationKey(event)) goToStopRef.current(event.key === 'ArrowRight' ? 1 : -1);
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, []);

    const touchStart = useRef(null);
    const handleTouchStart = (event) => {
        touchStart.current = event.touches.length === 1 && !event.target.closest('.no-swipe')
            ? { x: event.touches[0].clientX, y: event.touches[0].clientY }
            : null;
    };
    const handleTouchEnd = (event) => {
        const start = touchStart.current;
        touchStart.current = null;
        if (!start) return;
        const x = event.changedTouches[0].clientX - start.x;
        const y = event.changedTouches[0].clientY - start.y;
        if (Math.abs(x) > MIN_SWIPE_DISTANCE && Math.abs(x) > Math.abs(y) * 1.5) goToStopRef.current(x < 0 ? 1 : -1);
    };

    const openGalleryPhoto = (index) => setLightboxData({ media: galleryMedia, index, mentions: item.mentions });

    useLinkedStoryPhoto(true, setLightboxData);
    useEffect(() => {
        if (!autoOpenLightbox?.isStopMedia || !idsMatch(autoOpenLightbox.stopId, item.id)) return;
        setAutoOpenLightbox(null);
        if (galleryMedia.length === 0) return;
        setLightboxData({
            media: galleryMedia,
            index: Math.min(Number(autoOpenLightbox.mediaIndex) || 0, galleryMedia.length - 1),
            mentions: item.mentions,
        });
    }, [autoOpenLightbox, galleryMedia, item, setAutoOpenLightbox]);

    return (
        <div
            ref={viewRef}
            role="dialog"
            aria-modal="true"
            aria-label={item.title}
            tabIndex={-1}
            className="fixed inset-0 z-[1000000] bg-slate-50 block lg:flex overflow-y-auto outline-none lg:overflow-hidden"
            onTouchStart={handleTouchStart}
            onTouchEnd={handleTouchEnd}
        >
            <StopFullscreenHeader
                {...bookmark}
                editing={editing}
                inlineEdit={inlineEdit}
                item={item}
                nextStop={nextStop}
                onClose={close}
                onGoToStop={goToStop}
                previousStop={previousStop}
                returnsToTour={returnToTourFullscreen}
            />
            <StopContentPanel
                galleryMedia={galleryMedia}
                inlineEdit={inlineEdit}
                item={item}
                nextInList={nextStop}
                onEditStory={setEditedStory}
                onGoToStop={goToStop}
                onOpenGalleryPhoto={openGalleryPhoto}
                onOpenStoryPhoto={setLightboxData}
                onRemoveGalleryMedia={editing.removeMedia}
                onShowOnMap={showOnMap}
                previousStop={previousStop}
            />

            {editedStory && (
                <StoryEditDialog key={editedStory.id} story={editedStory} onClose={() => setEditedStory(null)} />
            )}
            <StoryLightbox
                annotationMarkerPrefix="stop-fullscreen"
                data={lightboxData}
                onShowPhotoLocation={() => setFullscreenStop(null)}
                returnContext={{ source: 'stop-fullscreen', stopId: item.id }}
                setData={setLightboxData}
                stopId={item.id}
            />
            {editing.mediaModalMode && (
                <MediaLibraryModal
                    onClose={() => editing.setMediaModalMode(null)}
                    onSelect={editing.mediaModalMode === 'append' ? editing.addMedia : editing.setCover}
                    multiple={editing.mediaModalMode === 'append'}
                />
            )}
        </div>
    );
}
