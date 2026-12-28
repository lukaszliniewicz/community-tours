import React, { useState, useEffect, useRef } from 'react';
import { useTourStore } from '../store/tourStore';
import { useToast } from '../context/ToastContext';
import { apiDelete } from '../api/client';
import { formatDate } from '../utils/dayDate';
import { getStoryMedia, getThumbUrl } from '../utils/mediaUtils';
import { formatMentionsInHtml } from '../utils/mentions';
import { StoryManageButtons } from '../features/stories/StoryByline';
import StoryEditDialog from '../features/stories/StoryEditDialog';
import { useStoryActions } from '../features/stories/useStoryActions';
import ProfileShareDialog from './app/ProfileShareDialog';
import Avatar from './ui/Avatar';
import { useDialog } from './ui/useDialog';
import Icon from './Icon';
import { __, _n, sprintf } from '../i18n';

export default function ProfileFullscreenView({ sharedData, onClose }) {
    const currentUser = useTourStore(state => state.currentUser);
    const myStories = useTourStore(state => state.myStories);
    const bookmarks = useTourStore(state => state.bookmarks);
    const canInteract = useTourStore(state => state.canInteract);
    const storyDrafts = useTourStore(state => state.storyDrafts);
    const allStops = useTourStore(state => state.allStops);
    const savedAt = useTourStore(state => state.savedAt);
    const setActiveStep = useTourStore(state => state.setActiveStep);
    const setFullscreenStop = useTourStore(state => state.setFullscreenStop);
    const setMapPanTarget = useTourStore(state => state.setMapPanTarget);
    const setFullscreenTour = useTourStore(state => state.setFullscreenTour);
    const setTourFullscreenTab = useTourStore(state => state.setTourFullscreenTab);
    const setAutoOpenLightbox = useTourStore(state => state.setAutoOpenLightbox);
    const setActiveGlobalStoryId = useTourStore(state => state.setActiveGlobalStoryId);
    const setBatchDraftToResume = useTourStore(state => state.setBatchDraftToResume);
    const setShowBatchWizard = useTourStore(state => state.setShowBatchWizard);
    const { addToast } = useToast();
    const storyActions = useStoryActions();
    const [editedStory, setEditedStory] = useState(null);
    const [sharing, setSharing] = useState(false);

    const [activeTab, setActiveTab] = useState('stories'); // 'stories' or 'bookmarks'

    const dialogRef = useRef(null);
    useDialog(dialogRef, () => onClose?.(), { open: true });

    // Determine data source (shared vs current user)
    const isSharedView = !!sharedData;
    const displayStories = isSharedView ? sharedData.stories : myStories;
    const displayBookmarks = isSharedView ? sharedData.bookmarks : bookmarks;
    const displayDrafts = isSharedView ? [] : (storyDrafts || []);
    const userName = isSharedView ? sharedData.user.name : (currentUser?.name || window.communityTourData?.userName || __('My stories'));
    const userAvatar = isSharedView ? sharedData.user.avatar : (currentUser?.avatar || window.communityTourData?.userAvatar);

    const handleBookmarkClick = (bookmark) => {
        // Official Tour Stop (ID > 0)
        if (bookmark.stop_id && parseInt(bookmark.stop_id) > 0) {
            const stopId = parseInt(bookmark.stop_id);
            setActiveGlobalStoryId(null);
            setFullscreenTour(false);
            setActiveStep(stopId);
            const stopItem = allStops.find(i => String(i.id) === String(stopId));
            if (stopItem) setFullscreenStop(stopItem);
        }
        // Custom Map Pin (Lat/Lng)
        else if (bookmark.lat && bookmark.lng) {
            setActiveGlobalStoryId(null);
            setMapPanTarget({ lat: parseFloat(bookmark.lat), lng: parseFloat(bookmark.lng) });
            setFullscreenStop(null); // Clear any active stop card to reveal the map
            setFullscreenTour(false);
        }

        if (onClose) onClose();
    };

    const getStoryCoordinates = (story) => {
        const lat = Number(story?.lat);
        const lng = Number(story?.lng);
        if (!Number.isFinite(lat) || !Number.isFinite(lng) || (lat === 0 && lng === 0)) return null;
        return { lat, lng };
    };

    const handleDeleteBookmark = async (e, bookmarkId) => {
        e.stopPropagation(); // Don't trigger the row click
        if (isSharedView) return; // Can't delete someone else's bookmarks

        try {
            const tourId = useTourStore.getState().tourDetails?.id;
            await apiDelete(`tours/${tourId}/bookmarks/${bookmarkId}`);
            useTourStore.setState(state => ({ bookmarks: state.bookmarks.filter(b => b.id !== bookmarkId) }));
            addToast(__('Bookmark removed.'), "info");
        } catch (error) {
            addToast(__('The bookmark was not removed.'), "error");
        }
    };

    return (
        <div ref={dialogRef} role="dialog" aria-modal="true" aria-label={userName} tabIndex={-1} className="outline-none fixed inset-0 z-[1000000] bg-slate-50 flex flex-col overflow-hidden animate-in slide-in-from-bottom-4 duration-300">
            {/* Header */}
            <div className="bg-white border-b border-slate-200 shrink-0 sticky top-0 z-50 shadow-sm relative">
                <div className="flex items-center justify-between p-4 max-w-5xl mx-auto">
                    <div className="flex items-center gap-4">
                        <Avatar src={userAvatar} className="h-10 w-10 text-lg shadow-sm md:h-12 md:w-12 md:text-xl" />
                        <div>
                            <h2 className="text-lg md:text-xl font-bold text-slate-800 leading-tight">{userName}</h2>
                            <p className="text-sm text-slate-600">{isSharedView ? __('Stories and bookmarks') : __('My stories and bookmarks')}</p>
                        </div>
                    </div>

                    <div className="flex items-center gap-2 md:gap-3">
                        {!isSharedView && !savedAt && (
                            <button
                                onClick={() => setSharing(true)}
                                className="flex min-h-11 items-center rounded-xl bg-indigo-100 px-4 text-sm font-bold text-indigo-800 transition-colors hover:bg-indigo-200"
                            >
                                <Icon name="share-nodes" className="mr-2" /> {__('Share')}
                            </button>
                        )}
                        {onClose && (
                            <button
                                onClick={onClose}
                                aria-label={__('Close')} title={__('Close')}
                                className="w-11 h-11 bg-slate-100 hover:bg-slate-200 text-slate-600 rounded-full flex items-center justify-center transition-colors"
                            >
                                <Icon name="xmark" className="text-base md:text-lg" />
                            </button>
                        )}
                    </div>
                </div>

                {/* Tabs */}
                <div className="max-w-5xl mx-auto px-2 flex overflow-x-auto no-scrollbar">
                    <button
                        onClick={() => setActiveTab('stories')}
                        className={`min-h-12 px-3 text-sm font-bold whitespace-nowrap transition-colors border-b-2 ${activeTab === 'stories' ? 'border-indigo-500 text-indigo-700' : 'border-transparent text-slate-600 hover:text-slate-700'}`}
                    >
                        {sprintf(__('Stories (%s)'), displayStories?.length || 0)}
                    </button>
                    <button
                        onClick={() => setActiveTab('bookmarks')}
                        className={`min-h-12 px-3 text-sm font-bold whitespace-nowrap transition-colors border-b-2 ${activeTab === 'bookmarks' ? 'border-indigo-500 text-indigo-700' : 'border-transparent text-slate-600 hover:text-slate-700'}`}
                    >
                        {sprintf(__('Bookmarks (%s)'), displayBookmarks?.length || 0)}
                    </button>
                    {!isSharedView && (
                        <button
                            onClick={() => setActiveTab('drafts')}
                            className={`min-h-12 px-3 text-sm font-bold whitespace-nowrap transition-colors border-b-2 ${activeTab === 'drafts' ? 'border-indigo-500 text-indigo-700' : 'border-transparent text-slate-600 hover:text-slate-700'}`}
                        >
                            {sprintf(__('Drafts (%s)'), displayDrafts?.length || 0)}
                        </button>
                    )}
                </div>
            </div>

            {/* Scrollable Content */}
            <div className="flex-1 overflow-y-auto p-4 md:p-8">
                <div className="max-w-5xl mx-auto pb-24">
                    {activeTab === 'stories' && (
                        <div>
                            {displayStories?.length > 0 ? (
                                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                                    {displayStories.map(story => {
                                            const mediaList = getStoryMedia(story);
                                            const storyCoords = getStoryCoordinates(story);
                                            const openStory = () => {
                                                setFullscreenTour(true);
                                                setTourFullscreenTab('stories');
                                                setActiveGlobalStoryId(story.parent_id && story.parent_id !== "0" && story.parent_id !== 0 ? story.parent_id : story.id);
                                                setAutoOpenLightbox(mediaList.length > 0 ? { isStopMedia: false, storyId: story.id, mediaIndex: 0 } : null);
                                                if (onClose) onClose();
                                            };

                                            return (
                                            <div key={story.id}
                                                  className="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden flex flex-col cursor-pointer hover:border-indigo-300 hover:shadow-md transition-all text-left group h-full"
                                                  onClick={openStory}
                                            >
                                                {mediaList.length > 0 && (
                                                    <div className="h-48 bg-slate-100 relative shrink-0">
                                                        <img src={getThumbUrl(mediaList[0])} alt="" loading="lazy" decoding="async" className="w-full h-full object-cover" />
                                                        {mediaList.length > 1 && (
                                                            <span className="absolute top-2 right-2 bg-black/60 text-white text-xs font-bold px-2 py-1 rounded-full backdrop-blur-md">
                                                                {sprintf(_n('+%d photo', '+%d photos', mediaList.length - 1), mediaList.length - 1)}
                                                            </span>
                                                        )}
                                                    </div>
                                                )}
                                                <div className="p-4 flex-1 flex flex-col min-h-0">
                                                    <div className="mb-2 shrink-0 text-sm text-slate-600">
                                                        {story.stop_title && <div className="font-bold leading-snug text-slate-800">{story.stop_title}</div>}
                                                        {formatDate(story.created_at)}
                                                    </div>
                                                    <div
                                                        className="text-sm text-slate-700 mb-2 flex-1 line-clamp-3 sm:line-clamp-4 overflow-hidden"
                                                        onClick={(e) => {
                                                            if (e.target.closest('a')) e.stopPropagation();
                                                        }}
                                                        dangerouslySetInnerHTML={{ __html: formatMentionsInHtml(story.content || '', story.mentions) }}
                                                    ></div>
                                                    <div className="mt-auto flex shrink-0 items-center gap-4 pt-2">
                                                        <button type="button" onClick={(e) => { e.stopPropagation(); openStory(); }} className="min-h-11 text-sm font-bold text-indigo-700 hover:text-indigo-900">
                                                            {__('Open story')}
                                                        </button>
                                                        {story.stop_id && parseInt(story.stop_id) > 0 ? (
                                                            <button
                                                                onClick={(e) => { e.stopPropagation(); handleBookmarkClick({ stop_id: story.stop_id }); }}
                                                                className="min-h-11 text-left text-sm font-bold text-indigo-700 hover:text-indigo-900 flex items-center"
                                                            >
                                                                {__('Open stop')}
                                                            </button>
                                                        ) : storyCoords && !savedAt ? (
                                                            <button
                                                                onClick={(e) => { e.stopPropagation(); handleBookmarkClick({ lat: storyCoords.lat, lng: storyCoords.lng }); }}
                                                                className="min-h-11 text-left text-sm font-bold text-indigo-700 hover:text-indigo-900 flex items-center"
                                                            >
                                                                {__('Show on map')}
                                                            </button>
                                                        ) : null}
                                                        {!isSharedView && storyActions.canManage(story) && (
                                                            <div className="ml-auto">
                                                                <StoryManageButtons onEdit={() => setEditedStory(story)} onDelete={() => storyActions.deleteStory(story)} />
                                                            </div>
                                                        )}
                                                    </div>
                                                </div>
                                            </div>
                                            );
                                    })}
                                </div>
                            ) : (
                                <div className="text-center py-20 text-slate-600 font-medium bg-white rounded-2xl border border-slate-200 border-dashed">
                                    <Icon name="ghost" className="text-4xl mb-4 text-slate-500" />
                                    <p>{__('No stories yet.')}</p>
                                </div>
                            )}
                        </div>
                    )}

                    {activeTab === 'bookmarks' && (
                        <div>
                            {displayBookmarks?.length > 0 ? (
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    {displayBookmarks.map(bookmark => (
                                            <div key={bookmark.id} className="relative h-full">
                                                <button
                                                    onClick={() => handleBookmarkClick(bookmark)}
                                                    disabled={Boolean(savedAt) && !(Number.parseInt(bookmark.stop_id, 10) > 0)}
                                                    className="w-full h-full bg-white hover:bg-slate-50 transition-colors rounded-2xl shadow-sm border border-slate-200 p-4 flex flex-col text-left group"
                                                >
                                                    <div className="flex items-start justify-between gap-4 mb-2">
                                                        <h3 className="font-bold text-slate-800 text-lg group-hover:text-indigo-600 transition-colors pr-12 leading-snug">{bookmark.title || __('A place without a name')}</h3>
                                                    </div>
                                                    <span className="mt-auto text-sm text-slate-600">
                                                        {sprintf(
                                                            Number.parseInt(bookmark.stop_id, 10) > 0 ? __('A stop of the tour, saved %s') : __('A place on the map, saved %s'),
                                                            formatDate(bookmark.created_at)
                                                        )}
                                                    </span>
                                                </button>

                                                {!isSharedView && !savedAt && (
                                                    <button
                                                        onClick={(e) => handleDeleteBookmark(e, bookmark.id)}
                                                        className="absolute right-2 top-2 flex h-11 w-11 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-700 transition-colors hover:border-red-200 hover:bg-red-50 hover:text-red-700"
                                                        title={__('Remove bookmark')}
                                                        aria-label={__('Remove bookmark')}
                                                    >
                                                        <Icon name="trash" />
                                                    </button>
                                                )}
                                            </div>
                                    ))}
                                </div>
                            ) : (
                                <div className="text-center py-20 text-slate-600 font-medium bg-white rounded-2xl border border-slate-200 border-dashed">
                                    <Icon name="bookmark" className="text-4xl mb-4 text-slate-500" />
                                    <p>{__('No bookmarks yet.')}</p>
                                    {!isSharedView && <p className="mt-2 text-sm text-slate-600">{canInteract ? __('Open a stop and press its ribbon, or press an empty spot on the map.') : __('Open a stop and press its ribbon.')}</p>}
                                </div>
                            )}
                        </div>
                    )}

                    {activeTab === 'drafts' && !isSharedView && (
                        <div>
                            {displayDrafts?.length > 0 ? (
                                <div className="grid grid-cols-1 gap-4">
                                    {displayDrafts.map(draft => (
                                            <div key={draft.id} className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                                                <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                                                    <div className="min-w-0">
                                                        <h3 className="truncate text-base font-bold text-slate-800">{draft.title || __('Photos without a title')}</h3>
                                                        <p className="mt-1 text-sm text-slate-600">
                                                            {sprintf(
                                                                _n('%1$d photo, last changed %2$s', '%1$d photos, last changed %2$s', Number(draft.summary?.photo_count || 0)),
                                                                draft.summary?.photo_count || 0,
                                                                formatDate(draft.updated_at)
                                                            )}
                                                        </p>
                                                    </div>
                                                    <button
                                                        onClick={() => {
                                                            setBatchDraftToResume(draft.id);
                                                            setShowBatchWizard(true);
                                                            if (onClose) onClose();
                                                        }}
                                                        className="min-h-12 shrink-0 rounded-xl bg-indigo-600 px-5 text-sm font-bold text-white transition-colors hover:bg-indigo-700"
                                                    >
                                                        {__('Continue')}
                                                    </button>
                                                </div>
                                            </div>
                                    ))}
                                </div>
                            ) : (
                                <div className="text-center py-20 text-slate-600 font-medium bg-white rounded-2xl border border-slate-200 border-dashed">
                                    <Icon name="floppy-disk" className="text-4xl mb-4 text-slate-500" />
                                    <p>{__('No drafts.')}</p>
                                    <p className="mt-2 text-sm text-slate-600">{__('Photos you added together and have not posted yet appear here.')}</p>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>
            {editedStory && (
                <StoryEditDialog key={editedStory.id} story={editedStory} onClose={() => setEditedStory(null)} />
            )}
            {sharing && <ProfileShareDialog onClose={() => setSharing(false)} />}
        </div>
    );
}
