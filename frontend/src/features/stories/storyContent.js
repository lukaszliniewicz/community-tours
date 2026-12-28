import { getStoryMedia, isSameMedia, splitImageUrls, canonicalMediaKey, stripHtml } from '../../utils/mediaUtils.js';
import { __, _n, sprintf } from '../../i18n';

/** Mirrors the server: an empty editor still holds "<p></p>". */
export const hasVisibleContent = (html) => (
  /<(?:img|video|audio|iframe|embed|object)\b/i.test(html || '')
  || stripHtml(html).replace(/[\s\u200b\ufeff]+/g, '') !== ''
);

/** Without an answer from the site the story may be there already, so "try again" would double it. */
export const explainFailedPost = (error, name = 'story') => {
  const reply = name === 'reply';
  if (error.code === 'network_error' || error.status >= 500 || error instanceof SyntaxError) {
    return reply
      ? __('The site did not confirm your reply. Look at the tour before you try again, so it is not posted twice.')
      : __('The site did not confirm your story. Look at the tour before you try again, so it is not posted twice.');
  }
  return sprintf(reply ? __('Your reply was not posted. %s') : __('Your story was not posted. %s'), error.message);
};

/**
 * Names a photo itself. Its position is not enough: the story may have been
 * reordered or shortened since it was loaded.
 */
export const getPhotoReference = (media) => ({
  ...(media.media_id ? { media_id: Number(media.media_id) } : {}),
  media_url: media.url,
});

/** The story's photos as they are now, with one caption changed. */
export const withCaption = (story, photo) => {
  const media = getStoryMedia(story);
  if (!media.some((item) => isSameMedia(item, photo))) {
    throw new Error(__('This photo is no longer in the story.'));
  }
  return media.map((item) => (
    isSameMedia(item, photo) ? { ...item, caption: photo.caption } : item
  ));
};

/** The ids of the uploads that were taken out of a story, so that the server can delete them. */
export const getRemovedMediaIds = (before, after) => before
  .filter((item) => item.media_id && !after.some((other) => isSameMedia(other, item)))
  .map((item) => Number(item.media_id));

/** Added to "it was deleted" when that is not true of every photo. */
export const explainKeptPhotos = (count) => {
  if (!(count > 0)) return '';
  return ` ${sprintf(_n(
    'One photo stays in the photo library of the tour, because it has a star, is used elsewhere or was sent by somebody else.',
    '%d photos stay in the photo library of the tour, because they have a star, are used elsewhere or were sent by somebody else.',
    count,
  ), count)}`;
};

/** The stop's covers with this photo first. */
export const withNewCover = (stop, url) => {
  const key = canonicalMediaKey(url);
  const covers = splitImageUrls(stop?.image || stop?.image_url);
  return [url, ...covers.filter((cover) => canonicalMediaKey(cover) !== key)].join(',');
};

/** Only what was changed, so that an edit does not undo someone else's. */
export const getStoryChanges = (saved, draft) => Object.fromEntries(
  Object.entries(draft).filter(([field, value]) => value !== saved[field]),
);

export const toLightboxData = (story, index = 0) => {
  const media = getStoryMedia(story);
  if (media.length === 0) return null;
  return {
    storyId: story.id,
    userId: story.user_id,
    media,
    index: Math.max(0, Math.min(Number.parseInt(index, 10) || 0, media.length - 1)),
    mentions: story.mentions,
  };
};
