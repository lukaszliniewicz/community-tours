import { apiDelete, apiPost, apiPut } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { isReply } from '../../store/storyThreads';
import { useTourStore } from '../../store/tourStore';
import { findById, idsMatch } from '../../utils/idUtils';
import { getLargeUrl, getStoryMedia, isSameMedia } from '../../utils/mediaUtils';
import { canManageStory, canRotateStoryMedia } from '../../utils/storyPermissions';
import { explainKeptPhotos, getPhotoReference, getRemovedMediaIds, hasVisibleContent, withCaption, withNewCover } from './storyContent';

const getState = () => useTourStore.getState();
const findStory = (storyId) => findById(getState().allTourStories, storyId);
const count = (number, one, many) => (number > 0 ? `${number} ${number === 1 ? one : many}` : '');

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
    const name = isReply(story) ? 'reply' : 'story';
    const lost = [
      count(getStoryMedia(story).length, 'photo', 'photos'),
      count(getState().allTourStories.filter((other) => idsMatch(other.parent_id, story.id)).length, 'reply', 'replies'),
    ].filter(Boolean).join(' and ');
    if (!(await confirmAction(`Permanently delete this ${name}${lost && ` with ${lost}`}?`, `Delete ${name}`, 'Delete'))) return false;
    let result;
    try {
      result = await apiDelete(`stories/${story.id}`);
    } catch (error) {
      addToast(`The ${name} was not deleted. ${error.message}`, 'error');
      return false;
    }
    getState().removeStory(story.id);
    if (idsMatch(getState().activeGlobalStoryId, story.id)) getState().setActiveGlobalStoryId(null);
    addToast(`The ${name} was deleted.${explainKeptPhotos(result?.photos_kept)}`, 'success');
    return true;
  };

  /** @returns The photos the story has left, or null when nothing was deleted. */
  const deletePhoto = async (storyId, photo) => {
    const kind = photo.type === 'video' ? 'video' : 'photo';
    const story = findStory(storyId);
    if (!story) return null;
    const isAllThereIs = getStoryMedia(story).length === 1 && !hasVisibleContent(story.content);
    if (isAllThereIs) return (await deleteStory(story)) ? [] : null;

    if (!(await confirmAction(`Permanently delete this ${kind}? The rest of the ${isReply(story) ? 'reply' : 'story'} stays.`, `Delete ${kind}`, 'Delete'))) return null;
    try {
      await getState().loadStory(storyId);
      const current = getStoryMedia(findStory(storyId));
      const media = current.filter((item) => !isSameMedia(item, photo));
      if (media.length === current.length) throw new Error('It is not in this story any more.');
      const result = await apiPut(`stories/${storyId}`, { media, removed_media_ids: getRemovedMediaIds(current, media) });
      getState().patchStory(storyId, { media });
      addToast(
        result?.photos_kept ? `The ${kind} is out of the story.${explainKeptPhotos(1)}` : `The ${kind} was deleted.`,
        'success',
      );
      return media;
    } catch (error) {
      addToast(`The ${kind} was not deleted. ${error.message}`, 'error');
      return null;
    }
  };

  /** An organiser has read what was reported and leaves the story where it is. */
  const keepStory = async (story) => {
    try {
      await apiDelete(`stories/${story.id}/report`);
      getState().patchStory(story.id, { reports: [], user_has_reported: false });
      addToast(`The ${isReply(story) ? 'reply' : 'story'} stays.`, 'success');
    } catch (error) {
      addToast(`This was not saved. ${error.message}`, 'error');
    }
  };

  const canManage = (story) => !savedAt && canManageStory(story, { currentUserId, canEdit, isAdmin });

  const toggleLike = async (story) => {
    if (!canComment && !savedAt) {
      addToast('Log in to like stories.', 'info');
      return;
    }
    try {
      const result = await apiPost(`stories/${story.id}/like`);
      getState().patchStory(story.id, {
        user_has_liked: result.liked,
        likes_count: result.likes_count,
      });
    } catch (error) {
      addToast(`Your like was not saved. ${error.message}`, 'error');
    }
  };

  /** @returns The id of the story that has the photo now, or null when it was not moved. */
  const movePhoto = async (storyId, photo, targetStopId) => {
    if (!targetStopId) return null;
    const stop = findById(getState().allStops, targetStopId);
    if (!(await confirmAction(`Move this photo to ${stop?.title || 'another stop'} now?`, 'Move photo', 'Move'))) return null;
    try {
      const result = await apiPost(`stories/${storyId}/move-media`, {
        ...getPhotoReference(photo),
        target_stop_id: Number(targetStopId),
      });
      await getState().refreshStories([storyId, result.story_id]);
      addToast('Photo moved.', 'success');
      return result.story_id;
    } catch (error) {
      addToast(`The photo was not moved. ${error.message}`, 'error');
      return null;
    }
  };

  /** @returns The rotated photo, or null. */
  const rotatePhoto = async (storyId, photo, index, angle) => {
    const warning = photo.annotations ? ' Drawings on it may no longer fit.' : '';
    if (!(await confirmAction(`Rotate this photo permanently?${warning}`, 'Rotate photo', 'Rotate'))) return null;
    try {
      const result = await apiPost(`stories/${storyId}/media/${index}/rotate`, {
        ...getPhotoReference(photo),
        angle,
      });
      void getState().refreshStories([storyId]);
      addToast('Photo rotated.', 'success');
      return result.media;
    } catch (error) {
      addToast(`The photo was not rotated. ${error.message}`, 'error');
      return null;
    }
  };

  /** Rejects when the caption was not saved: the lightbox then says so and keeps the text. */
  const saveCaption = async ({ storyId, media, index }) => {
    await getState().loadStory(storyId);
    const story = findStory(storyId);
    if (!story) throw new Error('This story is no longer available.');
    const updated = withCaption(story, media[index]);
    await apiPut(`stories/${storyId}`, { media: updated });
    getState().patchStory(storyId, { media: updated });
  };

  const setStopCover = async (storyId, photo) => {
    const story = findStory(storyId);
    const stop = findById(getState().allStops, story?.stop_id);
    if (!stop) {
      addToast('This story does not belong to a stop, so its photo cannot be a stop cover.', 'error');
      return;
    }
    const audience = story.visibility === 'participants_only'
      ? ' The story is for participants only, but everyone who can see the tour will see the cover.'
      : '';
    const others = stop.image ? ' Its other covers are kept.' : '';
    if (!(await confirmAction(`Show this photo first on the cover of ${stop.title}?${others}${audience}`, 'Set stop cover', 'Set as cover'))) return;
    try {
      const covers = withNewCover(stop, getLargeUrl(photo));
      await apiPut(`stops/${stop.id}`, { image_url: covers });
      getState().updateStopLocally(stop.id, { image: covers });
      addToast('Stop cover updated.', 'success');
    } catch (error) {
      addToast(`The cover was not changed. ${error.message}`, 'error');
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
