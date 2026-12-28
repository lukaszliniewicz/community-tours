import { apiDelete, apiPost, apiPut } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { isReply } from '../../store/storyThreads';
import { useTourStore } from '../../store/tourStore';
import { findById, idsMatch } from '../../utils/idUtils';
import { getLargeUrl, getStoryMedia, isSameMedia } from '../../utils/mediaUtils';
import { canManageStory, canRotateStoryMedia } from '../../utils/storyPermissions';
import { explainKeptPhotos, getPhotoReference, getRemovedMediaIds, hasVisibleContent, withCaption, withNewCover } from './storyContent';
import { __, _n, sprintf } from '../../i18n';

const getState = () => useTourStore.getState();
const findStory = (storyId) => findById(getState().allTourStories, storyId);

/** The question before a story goes, with what goes along with it. One whole sentence for each case. */
const askToDelete = (story) => {
    const reply = isReply(story);
    const photos = getStoryMedia(story).length;
    const replies = getState().allTourStories.filter((other) => idsMatch(other.parent_id, story.id)).length;
    const photoCount = sprintf(_n('%d photo', '%d photos', photos), photos);
    const replyCount = sprintf(_n('%d reply', '%d replies', replies), replies);
    if (photos > 0 && replies > 0) {
        /* translators: %1$s: "2 photos", %2$s: "1 reply" */
        return sprintf(reply ? __('Permanently delete this reply with %1$s and %2$s?') : __('Permanently delete this story with %1$s and %2$s?'), photoCount, replyCount);
    }
    if (photos > 0 || replies > 0) {
        /* translators: %s: "2 photos" or "1 reply" */
        return sprintf(reply ? __('Permanently delete this reply with %s?') : __('Permanently delete this story with %s?'), photos > 0 ? photoCount : replyCount);
    }
    return reply ? __('Permanently delete this reply?') : __('Permanently delete this story?');
};

/** What visitors can do with a posted story, shared by every view that shows one. */
export function useStoryActions() {
  const { addToast, confirmAction } = useToast();
  const canEdit = useTourStore((state) => state.canEdit);
  const canComment = useTourStore((state) => state.canComment);
  const savedAt = useTourStore((state) => state.savedAt);
  const currentUserId = window.communityTourData?.userId;
  const isAdmin = window.communityTourData?.isAdmin;

  /** @returns Whether the story was deleted. */
  const deleteStory = async (story) => {
    const reply = isReply(story);
    if (!(await confirmAction(askToDelete(story), reply ? __('Delete reply') : __('Delete story'), __('Delete')))) return false;
    let result;
    try {
      result = await apiDelete(`stories/${story.id}`);
    } catch (error) {
      addToast(sprintf(reply ? __('The reply was not deleted. %s') : __('The story was not deleted. %s'), error.message), 'error');
      return false;
    }
    getState().removeStory(story.id);
    if (idsMatch(getState().activeGlobalStoryId, story.id)) getState().setActiveGlobalStoryId(null);
    addToast(sprintf(reply ? __('The reply was deleted.%s') : __('The story was deleted.%s'), explainKeptPhotos(result?.photos_kept)), 'success');
    return true;
  };

  /** @returns The photos the story has left, or null when nothing was deleted. */
  const deletePhoto = async (storyId, photo) => {
    const isVideo = photo.type === 'video';
    const story = findStory(storyId);
    if (!story) return null;
    const isAllThereIs = getStoryMedia(story).length === 1 && !hasVisibleContent(story.content);
    if (isAllThereIs) return (await deleteStory(story)) ? [] : null;

    let question;
    if (isReply(story)) question = isVideo ? __('Permanently delete this video? The rest of the reply stays.') : __('Permanently delete this photo? The rest of the reply stays.');
    else question = isVideo ? __('Permanently delete this video? The rest of the story stays.') : __('Permanently delete this photo? The rest of the story stays.');
    if (!(await confirmAction(question, isVideo ? __('Delete video') : __('Delete photo'), __('Delete')))) return null;
    try {
      await getState().loadStory(storyId);
      const current = getStoryMedia(findStory(storyId));
      const media = current.filter((item) => !isSameMedia(item, photo));
      if (media.length === current.length) throw new Error(__('It is not in this story any more.'));
      const result = await apiPut(`stories/${storyId}`, { media, removed_media_ids: getRemovedMediaIds(current, media) });
      getState().patchStory(storyId, { media });
      addToast(
        result?.photos_kept
                    ? sprintf(isVideo ? __('The video is out of the story.%s') : __('The photo is out of the story.%s'), explainKeptPhotos(1))
                    : (isVideo ? __('The video was deleted.') : __('The photo was deleted.')),
        'success',
      );
      return media;
    } catch (error) {
      addToast(sprintf(isVideo ? __('The video was not deleted. %s') : __('The photo was not deleted. %s'), error.message), 'error');
      return null;
    }
  };

  /** An organiser has read what was reported and leaves the story where it is. */
  const keepStory = async (story) => {
    try {
      await apiDelete(`stories/${story.id}/report`);
      getState().patchStory(story.id, { reports: [], user_has_reported: false });
      addToast(isReply(story) ? __('The reply stays.') : __('The story stays.'), 'success');
    } catch (error) {
      addToast(sprintf(__('This was not saved. %s'), error.message), 'error');
    }
  };

  const canManage = (story) => !savedAt && canManageStory(story, { currentUserId, canEdit, isAdmin });

  const toggleLike = async (story) => {
    if (!canComment && !savedAt) {
      addToast(__('Log in to like stories.'), 'info');
      return;
    }
    try {
      const result = await apiPost(`stories/${story.id}/like`);
      getState().patchStory(story.id, {
        user_has_liked: result.liked,
        likes_count: result.likes_count,
      });
    } catch (error) {
      addToast(sprintf(__('Your like was not saved. %s'), error.message), 'error');
    }
  };

  /** @returns The id of the story that has the photo now, or null when it was not moved. */
  const movePhoto = async (storyId, photo, targetStopId) => {
    if (!targetStopId) return null;
    const stop = findById(getState().allStops, targetStopId);
    const question = stop?.title ? sprintf(__('Move this photo to %s now?'), stop.title) : __('Move this photo to another stop now?');
        if (!(await confirmAction(question, __('Move photo'), __('Move')))) return null;
    try {
      const result = await apiPost(`stories/${storyId}/move-media`, {
        ...getPhotoReference(photo),
        target_stop_id: Number(targetStopId),
      });
      await getState().refreshStories([storyId, result.story_id]);
      addToast(__('Photo moved.'), 'success');
      return result.story_id;
    } catch (error) {
      addToast(sprintf(__('The photo was not moved. %s'), error.message), 'error');
      return null;
    }
  };

  /** @returns The rotated photo, or null. */
  const rotatePhoto = async (storyId, photo, index, angle) => {
    const question = photo.annotations ? __('Rotate this photo permanently? Drawings on it may no longer fit.') : __('Rotate this photo permanently?');
    if (!(await confirmAction(question, __('Rotate photo'), __('Rotate')))) return null;
    try {
      const result = await apiPost(`stories/${storyId}/media/${index}/rotate`, {
        ...getPhotoReference(photo),
        angle,
      });
      void getState().refreshStories([storyId]);
      addToast(__('Photo rotated.'), 'success');
      return result.media;
    } catch (error) {
      addToast(sprintf(__('The photo was not rotated. %s'), error.message), 'error');
      return null;
    }
  };

  /** Rejects when the caption was not saved: the lightbox then says so and keeps the text. */
  const saveCaption = async ({ storyId, media, index }) => {
    await getState().loadStory(storyId);
    const story = findStory(storyId);
    if (!story) throw new Error(__('This story is no longer available.'));
    const updated = withCaption(story, media[index]);
    await apiPut(`stories/${storyId}`, { media: updated });
    getState().patchStory(storyId, { media: updated });
  };

  const setStopCover = async (storyId, photo) => {
    const story = findStory(storyId);
    const stop = findById(getState().allStops, story?.stop_id);
    if (!stop) {
      addToast(__('This story does not belong to a stop, so its photo cannot be a stop cover.'), 'error');
      return;
    }
    const question = [
        sprintf(__('Show this photo first on the cover of %s?'), stop.title),
        stop.image && __('Its other covers are kept.'),
        story.visibility === 'participants_only' && __('The story is for participants only, but everyone who can see the tour will see the cover.'),
    ].filter(Boolean).join(' ');
    if (!(await confirmAction(question, __('Set stop cover'), __('Set as cover')))) return;
    try {
      const covers = withNewCover(stop, getLargeUrl(photo));
      await apiPut(`stops/${stop.id}`, { image_url: covers });
      getState().updateStopLocally(stop.id, { image: covers });
      addToast(__('Stop cover updated.'), 'success');
    } catch (error) {
      addToast(sprintf(__('The cover was not changed. %s'), error.message), 'error');
    }
  };

  return {
    canManage,
    canMovePhoto: (story) => (
      Boolean(story) && !isReply(story)
      && getStoryMedia(story).length > 0
      && canManage(story)
    ),
    canReport: (story) => !savedAt && !canManage(story),
    canRotate: (story) => !savedAt && canRotateStoryMedia(story, { currentUserId, isAdmin }),
    deletePhoto,
    deleteStory,
    keepStory,
    movePhoto,
    rotatePhoto,
    saveCaption,
    setStopCover,
    toggleLike,
  };
}
