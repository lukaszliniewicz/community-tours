import React, { useLayoutEffect, useMemo } from 'react';

import Icon from '../../components/Icon';
import ResponsiveSelect from '../../components/ResponsiveSelect';
import { useTourStore } from '../../store/tourStore';
import { findById } from '../../utils/idUtils';
import { findAttribution, getThumbUrl, isSameMedia } from '../../utils/mediaUtils';
import { shareBaseUrl } from '../../utils/shareUrl';
import { useLeaveForm } from '../../utils/unsavedChanges';
import { getMediaCoordinates } from '../media/mediaCoordinates';
import MediaLightbox from '../media/MediaLightbox';
import { useMediaLightbox } from '../media/useMediaLightbox';
import { buildStoryLocationOptions } from './storyLocation';
import { useStoryActions } from './useStoryActions';
import { __ } from '../../i18n';

const actionButton = 'flex h-11 shrink-0 items-center justify-center rounded-lg border border-white/20 bg-black/70 text-white shadow-lg transition-colors';

/**
 * The photo viewer with everything that can be done to a photo of a story.
 * Without a storyId in `data` it shows the photos of the stop `stopId`.
 */
export default function StoryLightbox({
  annotationMarkerPrefix,
  data,
  onShowPhotoLocation,
  returnContext,
  setData,
  stopId,
  zIndexClass,
}) {
  const allStops = useTourStore((state) => state.allStops);
  const attributions = useTourStore((state) => state.attributions);
  const canEdit = useTourStore((state) => state.canEdit);
  const formatTextWithMentions = useTourStore((state) => state.formatTextWithMentions);
  const setMapPanTarget = useTourStore((state) => state.setMapPanTarget);
  const setPhotoLocationTarget = useTourStore((state) => state.setPhotoLocationTarget);
  const tourId = useTourStore((state) => state.tourDetails?.id);
  const story = useTourStore((state) => findById(state.allTourStories, data?.storyId));
  const actions = useStoryActions();
  const leaveForm = useLeaveForm();
  const controller = useMediaLightbox({ enabled: true, lightboxData: data, setLightboxData: setData });
  const { setShowAnnotations, setZoomFallbackUrls } = controller;
  const isOpen = Boolean(data);

  useLayoutEffect(() => {
    if (isOpen) setShowAnnotations(false);
  }, [isOpen, setShowAnnotations]);

  const shown = useMemo(() => (data ? {
    ...data,
    media: data.media.map((item) => ({ ...item, attribution: findAttribution(attributions, item) })),
  } : null), [attributions, data]);

  const photo = data?.media[data.index];
  const isStoryImage = Boolean(story) && photo?.type === 'image';
  const canManage = Boolean(story) && actions.canManage(story);
  const deleteLabel = photo?.type === 'video' ? __('Delete this video') : __('Delete this photo');

  const showOnMap = (event) => {
    event.stopPropagation();
    // The view below closes, and a reply may be half written there.
    void leaveForm(() => {
      const coordinates = getMediaCoordinates(photo);
      setPhotoLocationTarget({
        ...coordinates,
        title: photo.caption || story?.author_name || __('Story photo'),
        thumbUrl: getThumbUrl(photo),
        returnContext: { ...returnContext, storyId: data.storyId, mediaIndex: data.index },
      });
      setMapPanTarget({ ...coordinates, zoom: 18 });
      setData(null);
      onShowPhotoLocation();
    });
  };

  const rotate = async (event, angle) => {
    event.stopPropagation();
    const rotated = await actions.rotatePhoto(data.storyId, photo, data.index, angle);
    if (!rotated) return;
    setZoomFallbackUrls({});
    setData((current) => (current && {
      ...current,
      media: current.media.map((item) => (isSameMedia(item, photo) ? rotated : item)),
    }));
  };

  const move = async (targetStopId) => {
    if (await actions.movePhoto(data.storyId, photo, targetStopId)) setData(null);
  };

  const remove = async () => {
    const media = await actions.deletePhoto(data.storyId, photo);
    if (!media) return;
    setData((current) => (current && media.length > 0
      ? { ...current, media, index: Math.min(current.index, media.length - 1) }
      : null));
  };

  return (
    <MediaLightbox
      annotationMarkerPrefix={annotationMarkerPrefix}
      attributions={attributions}
      buildShareUrl={() => {
        const url = shareBaseUrl();
        if (data.storyId) url.searchParams.set('story', data.storyId);
        else url.searchParams.set('stop', stopId);
        url.searchParams.set('media', data.index);
        return url;
      }}
      canEditCaption={canManage}
      canRotate={isStoryImage && actions.canRotate(story)}
      controller={controller}
      data={shown}
      formatCaption={formatTextWithMentions}
      onCaptionSave={actions.saveCaption}
      onRotate={rotate}
      onShowPhotoLocation={showOnMap}
      setData={setData}
      showPhotoLocation={Boolean(getMediaCoordinates(photo))}
      tourId={tourId}
      zIndexClass={zIndexClass}
      actions={canManage ? (
        <>
          <button type="button" onClick={remove} title={deleteLabel} aria-label={deleteLabel} className={`${actionButton} w-11 hover:bg-red-700`}>
            <Icon name="trash" />
          </button>
          {isStoryImage && canEdit && Number(story.stop_id) > 0 && (
            <button
              type="button"
              onClick={() => actions.setStopCover(data.storyId, photo)}
              title={__('Use as the photo of the stop')}
              aria-label={__('Use as the photo of the stop')}
              className={`${actionButton} w-11 hover:bg-black/90`}
            >
              <Icon name="image" />
            </button>
          )}
          {isStoryImage && actions.canMovePhoto(story) && (
            <ResponsiveSelect
              value=""
              options={buildStoryLocationOptions(allStops)}
              title={__('Move photo to stop')}
              searchPlaceholder={__('Search stops')}
              buttonLabel={__('Move to another stop')}
              className="min-w-0"
              buttonClassName={`${actionButton} max-w-full px-4 text-sm font-bold hover:bg-black/90`}
              onChange={move}
            />
          )}
        </>
      ) : null}
    />
  );
}
