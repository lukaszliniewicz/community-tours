import React, { useRef, useState } from 'react';

import { useLinkedStoryPhoto, useStopStories, useTourFeed } from '../features/stories/useStoryFeeds';
import StoryEditDialog from '../features/stories/StoryEditDialog';
import StoryLightbox from '../features/stories/StoryLightbox';
import { useModalBackNavigation } from '../hooks/useModalBackNavigation';
import { useTourStore } from '../store/tourStore';
import { getStoryCoordinates } from '../features/media/mediaCoordinates';
import { useLeaveForm } from '../utils/unsavedChanges';
import StoryComposerPanel from './story-modal/StoryComposerPanel';
import StoryFeed from './story-modal/StoryFeed';
import DialogHeader from './ui/DialogHeader';
import { useDialog } from './ui/useDialog';
import { __ } from '../i18n';

const isSamePoint = (story, point) => {
  const coordinates = getStoryCoordinates(story);
  return Boolean(coordinates)
    && coordinates.lat === Number(point.lat)
    && coordinates.lng === Number(point.lng);
};

/** The stories of a stop, of a point on the map, or without a place. */
function useFeed(item) {
  const isPlaceless = Boolean(item.generalTourStory || item.isCustomLocation);
  const stopFeed = useStopStories(isPlaceless ? 0 : item.id);
  const tourFeed = useTourFeed();
  if (!isPlaceless) return stopFeed;

  return {
    ...tourFeed,
    stories: tourFeed.stories.filter((story) => (
      !Number(story.stop_id) && (item.isCustomLocation
        ? isSamePoint(story, item.latlng)
        : !getStoryCoordinates(story))
    )),
  };
}

function OpenStoryModal({ item }) {
  const setStoryModalItem = useTourStore((state) => state.setStoryModalItem);
  const canPostStory = useTourStore((state) => state.canPostStory);
  const [isComposing, setIsComposing] = useState(Boolean(item.openAddStory && canPostStory));
  const [editedStory, setEditedStory] = useState(null);
  const [lightboxData, setLightboxData] = useState(null);
  const feed = useFeed(item);
  const leaveForm = useLeaveForm();
  const isPlaceless = Boolean(item.generalTourStory || item.isCustomLocation);

  const close = () => leaveForm(() => setStoryModalItem(null));
  const dialogRef = useRef(null);
  const isTopDialog = useModalBackNavigation(true, close);
  useDialog(dialogRef, () => { if (isTopDialog()) void close(); });
  useLinkedStoryPhoto(true, setLightboxData);

  const title = isComposing ? __('Add story') : __('Stories');

  return (
    <>
      <div className={`fixed inset-0 z-[1000005] flex items-center justify-center ${isComposing ? 'p-0 sm:p-6' : 'p-3 sm:p-6'}`}>
        <div className="absolute inset-0 bg-slate-900/80 backdrop-blur-md" onClick={close} />
        <div
          ref={dialogRef}
          role="dialog"
          aria-modal="true"
          aria-label={title}
          tabIndex={-1}
          className={`relative z-10 flex w-full flex-col overflow-hidden bg-white shadow-2xl outline-none ${isComposing ? 'h-[100dvh] max-w-3xl rounded-none sm:h-auto sm:max-h-[90vh] sm:rounded-2xl' : 'h-[90dvh] max-w-6xl rounded-2xl'}`}
        >
          <DialogHeader onClose={close}>
            {title}
            {!(isComposing && item.generalTourStory) && (
              <span className="block truncate text-sm font-normal text-slate-600">{item.title}</span>
            )}
          </DialogHeader>

          {isComposing ? (
            <StoryComposerPanel
              item={item}
              onCancel={() => (item.openAddStory ? close() : leaveForm(() => setIsComposing(false)))}
              onPosted={() => (isPlaceless ? setStoryModalItem(null) : setIsComposing(false))}
            />
          ) : (
            <StoryFeed
              canPostStory={canPostStory}
              feed={feed}
              onAddStory={() => leaveForm(() => setIsComposing(true))}
              onEditStory={setEditedStory}
              onOpenPhoto={setLightboxData}
            />
          )}
        </div>
      </div>

      {editedStory && (
        <StoryEditDialog
          key={editedStory.id}
          story={editedStory}
          onClose={() => setEditedStory(null)}
        />
      )}
      <StoryLightbox
        annotationMarkerPrefix="story-modal"
        data={lightboxData}
        onShowPhotoLocation={() => setStoryModalItem(null)}
        returnContext={{ source: 'story-modal', storyModalItem: { ...item, openAddStory: false } }}
        setData={setLightboxData}
        stopId={item.id}
        zIndexClass="z-[1000015]"
      />
    </>
  );
}

export default function StoryModal() {
  const item = useTourStore((state) => state.storyModalItem);
  return item ? <OpenStoryModal item={item} /> : null;
}
