import React, { useMemo, useState } from 'react';

import { apiPost } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import FormError from '../../features/stories/FormError';
import MoreOptions from '../../features/stories/MoreOptions';
import ParticipantsOnlyField from '../../features/stories/ParticipantsOnlyField';
import RatingField from '../../features/stories/RatingField';
import { explainFailedPost, hasVisibleContent } from '../../features/stories/storyContent';
import {
  buildStopSchedule,
  getAutoStoryPlacement,
  getStoryDestination,
} from '../../features/stories/storyLocation';
import StoryPhotoList from '../../features/stories/StoryPhotoList';
import StoryPlacementField from '../../features/stories/StoryPlacementField';
import StoryUploader from '../../features/stories/StoryUploader';
import { useFailedUploads } from '../../features/stories/useFailedUploads';
import { useTourStore } from '../../store/tourStore';
import { useIsOpen, useUnsavedChanges } from '../../utils/unsavedChanges';
import RichTextEditor from '../DeferredRichTextEditor';
import ParticipantAuthorSelect from '../ParticipantAuthorSelect';
import { __ } from '../../i18n';

/** Writes a new story for a stop, a point on the map, or the tour as a whole. */
export default function StoryComposerPanel({ item, onCancel, onPosted }) {
  const allStops = useTourStore((state) => state.allStops);
  const canEdit = useTourStore((state) => state.canEdit);
  const canSeeParticipants = useTourStore((state) => state.canEdit || state.isParticipant);
  const itinerary = useTourStore((state) => state.itinerary);
  const refreshStories = useTourStore((state) => state.refreshStories);
  const tourId = useTourStore((state) => state.tourId);
  const { addToast } = useToast();

  const [content, setContent] = useState('');
  const [media, setMedia] = useState([]);
  const [rating, setRating] = useState(0);
  const [visibility, setVisibility] = useState('tour');
  const [author, setAuthor] = useState(null);
  const [placement, setPlacement] = useState({
    mode: item.defaultStopId ? 'stop' : 'auto',
    stopId: item.defaultStopId ? String(item.defaultStopId) : '',
    point: null,
  });
  const [isUploading, setIsUploading] = useState(false);
  const [isPosting, setIsPosting] = useState(false);
  const [error, setError] = useState('');

  const stopSchedule = useMemo(() => buildStopSchedule(itinerary), [itinerary]);
  const auto = useMemo(
    () => getAutoStoryPlacement({ storyMedia: media, allStops, stopSchedule }),
    [allStops, media, stopSchedule],
  );
  const isBlank = !hasVisibleContent(content) && media.length === 0;
  useUnsavedChanges(!isBlank || isUploading, isPosting);
  const isOpen = useIsOpen();
  const { confirmWithoutFailed, setFailedCount } = useFailedUploads();

  const post = async (event) => {
    event.preventDefault();
    if (!(await confirmWithoutFailed())) return;
    setError('');
    setIsPosting(true);
    try {
      const { coordinates, endpoint } = getStoryDestination({ auto, item, placement, tourId });
      const { id } = await apiPost(endpoint, {
        content,
        media,
        parent_id: 0,
        rating,
        visibility,
        ...(author?.id ? { author_user_id: author.id } : {}),
        ...coordinates,
      });
      addToast(__('Your story was posted.'), 'success');
      void refreshStories([id]);
      if (isOpen.current) onPosted();
    } catch (requestError) {
      const message = explainFailedPost(requestError);
      if (!isOpen.current) addToast(message, 'error');
      setError(message);
      setIsPosting(false);
    }
  };

  return (
    <form onSubmit={post} className="flex min-h-0 flex-1 flex-col">
      <div className="custom-scrollbar min-h-0 flex-1 space-y-4 overflow-y-auto bg-slate-50 p-4 sm:p-6">
        <div>
          <p className="mb-1.5 text-sm font-bold text-slate-800">{__('Your story')}</p>
          <RichTextEditor label={__('Your story')} value={content} onChange={setContent} minHeight="120px" tourId={tourId} />
        </div>
        <StoryUploader onBusyChange={setIsUploading} onFailedChange={setFailedCount} setMedia={setMedia} />
        {media.length > 0 && <StoryPhotoList media={media} setMedia={setMedia} tourId={tourId} />}
        {item.generalTourStory && (
          <StoryPlacementField auto={auto} hasPhotos={media.length > 0} value={placement} onChange={setPlacement} />
        )}
        {canSeeParticipants && (
          <ParticipantsOnlyField visibility={visibility} onChange={setVisibility} />
        )}
        <MoreOptions set={[rating > 0 && `${rating} out of 5 stars`, author && `Posted as ${author.name}`]}>
          <RatingField value={rating} onChange={setRating} />
          {canEdit && (
            <ParticipantAuthorSelect tourId={tourId} selectedUser={author} onChange={setAuthor} />
          )}
        </MoreOptions>
      </div>

      <div className="shrink-0 space-y-2 border-t border-slate-200 bg-white p-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] sm:px-6">
        <FormError>{error}</FormError>
        <div className="flex items-center justify-end gap-2">
          <button type="button" onClick={onCancel} className="min-h-12 rounded-lg px-5 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100">
            {__('Cancel')}
          </button>
          <button
            type="submit"
            disabled={isPosting || isUploading || isBlank}
            className="min-h-12 flex-1 rounded-lg bg-indigo-600 px-8 text-base font-bold text-white transition-colors hover:bg-indigo-700 disabled:bg-slate-200 disabled:text-slate-600 sm:flex-none"
          >
            {isPosting ? __('Posting...') : isUploading ? __('Uploading...') : __('Post story')}
          </button>
        </div>
      </div>
    </form>
  );
}
