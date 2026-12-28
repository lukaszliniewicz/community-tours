import React, { useEffect, useState } from 'react';

import { getStoryCoordinates } from '../../features/media/mediaCoordinates';
import ReplyForm from '../../features/stories/ReplyForm';
import { StoryBadges, StoryByline } from '../../features/stories/StoryByline';
import { StoryButtons, StoryReports } from '../../features/stories/StoryReports';
import { toLightboxData } from '../../features/stories/storyContent';
import { useStoryActions } from '../../features/stories/useStoryActions';
import { isReply } from '../../store/storyThreads';
import { useTourStore } from '../../store/tourStore';
import { getLoginUrl, returnToThisView } from '../../utils/accountLinks';
import { findById, idsMatch } from '../../utils/idUtils';
import { getMediaDisplayUrl, getStoryMedia } from '../../utils/mediaUtils';
import { shareBaseUrl } from '../../utils/shareUrl';
import Icon from '../Icon';
import LinkCopyMenu from '../LinkCopyMenu';
import { __, _n, sprintf, withElements } from '../../i18n';

/** One conversation, by the id of its story or of a reply; fetched when it is not in the feed yet. */
function useConversation(storyId) {
  const allTourStories = useTourStore((state) => state.allTourStories);
  const loadStory = useTourStore((state) => state.loadStory);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState(null);

  const linked = findById(allTourStories, storyId);
  const story = linked && isReply(linked) ? findById(allTourStories, linked.parent_id) : linked;
  const isLoaded = Boolean(story);

  useEffect(() => {
    if (isLoaded) return undefined;
    let isCurrent = true;
    loadStory(storyId).then(
      (found) => { if (isCurrent && !found) setResult({ isMissing: true }); },
      (error) => { if (isCurrent) setResult({ error: error.message }); },
    );
    return () => { isCurrent = false; };
  }, [attempt, isLoaded, loadStory, storyId]);

  return {
    error: result?.error || '',
    isMissing: Boolean(result?.isMissing),
    replies: story
      ? allTourStories
        .filter((other) => idsMatch(other.parent_id, story.id))
        .sort((first, second) => Number(first.id) - Number(second.id))
      : [],
    retry: () => {
      setResult(null);
      setAttempt((count) => count + 1);
    },
    story,
  };
}

function Photos({ isSmall = false, onOpenPhoto, story }) {
  const formatTextWithMentions = useTourStore((state) => state.formatTextWithMentions);
  const media = getStoryMedia(story);
  if (media.length === 0) return null;

  const grid = isSmall
    ? 'mt-3 flex gap-2 overflow-x-auto pb-1'
    : `mb-8 grid gap-2 ${media.length === 1 ? 'grid-cols-1' : media.length === 2 ? 'grid-cols-2' : 'grid-cols-2 md:grid-cols-3'}`;
  const imageSize = isSmall ? 'thumb' : media.length === 1 ? 'large' : 'card';
  const tile = isSmall ? 'h-20 w-20 shrink-0' : media.length === 1 ? 'aspect-video max-h-96 w-full' : 'aspect-square';

  return (
    <div className={grid}>
      {media.map((item, index) => (
        <button
          key={item.media_id || item.url}
          type="button"
          onClick={() => onOpenPhoto(toLightboxData(story, index))}
          aria-label={sprintf(__('Open photo %1$d of %2$d'), index + 1, media.length)}
          className={`relative overflow-hidden rounded-xl border border-slate-200 bg-slate-100 shadow-sm transition-colors hover:border-indigo-300 ${tile}`}
        >
          {item.type === 'video' ? (
            <span className="flex h-full w-full items-center justify-center bg-slate-900 text-white">
              <Icon name="play" className={isSmall ? 'text-lg' : 'text-3xl'} />
            </span>
          ) : (
            <img src={getMediaDisplayUrl(item, imageSize)} className="h-full w-full object-cover" alt="" loading="lazy" decoding="async" />
          )}
          {!isSmall && item.caption && (
            <span
              className="absolute inset-x-0 bottom-0 line-clamp-2 bg-gradient-to-t from-black/80 to-transparent p-3 pt-6 text-left text-sm leading-tight text-white"
              dangerouslySetInnerHTML={{ __html: formatTextWithMentions(item.caption, story.mentions) }}
            />
          )}
        </button>
      ))}
    </div>
  );
}

function PlaceButton({ onOpenStop, onShowOnMap, story }) {
  const stop = useTourStore((state) => findById(state.allStops, story.stop_id));
  const hasMap = useTourStore((state) => !state.savedAt);
  const button = 'flex min-h-11 items-center rounded-full bg-indigo-100 px-4 text-sm font-bold text-indigo-800 transition-colors hover:bg-indigo-200';
  if (stop) {
    return (
      <button type="button" onClick={() => onOpenStop(stop)} className={button}>
        <Icon name="map-location-dot" className="mr-1.5" /> {sprintf(__('Stop %s'), stop.marker_label || '')}
      </button>
    );
  }
  if (hasMap && getStoryCoordinates(story)) {
    return (
      <button type="button" onClick={() => onShowOnMap(story)} className={button}>
        <Icon name="map-location-dot" className="mr-1.5" /> {__('Show on map')}
      </button>
    );
  }
  return <span className="text-sm font-bold text-slate-600">{getStoryCoordinates(story) ? __('A place on the map') : __('The whole tour')}</span>;
}

function Conversation({ onEditStory, onOpenPhoto, replies, story }) {
  const canComment = useTourStore((state) => state.canComment);
  const formatTextWithMentions = useTourStore((state) => state.formatTextWithMentions);
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const setShowStorySlideshow = useTourStore((state) => state.setShowStorySlideshow);
  const setSlideshowStartIndex = useTourStore((state) => state.setSlideshowStartIndex);
  const setSlideshowStories = useTourStore((state) => state.setSlideshowStories);
  const actions = useStoryActions();

  return (
    <div className="p-4 md:p-8">
      <div className="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <StoryByline story={story} withTime />
        <div className="flex flex-wrap items-center gap-1">
          <StoryButtons actions={actions} onEdit={onEditStory} story={story} />
          <button
            type="button"
            onClick={() => {
              setSlideshowStories([story]);
              setSlideshowStartIndex(story.id);
              setShowStorySlideshow(true);
            }}
            className="flex h-11 w-11 items-center justify-center rounded-full bg-indigo-50 text-indigo-600 transition-colors hover:bg-indigo-600 hover:text-white"
            title={__('Show as slideshow')}
            aria-label={__('Show as slideshow')}
          >
            <Icon name="play" />
          </button>
          <LinkCopyMenu
            className="shrink-0"
            buttonClassName="flex h-11 w-11 items-center justify-center rounded-full bg-slate-50 text-slate-600 transition-colors hover:bg-slate-200 hover:text-slate-700"
            iconClassName=""
            what="this story"
            menuAlign="right"
            buildUrl={() => {
              const url = shareBaseUrl();
              url.searchParams.set('story', story.id);
              return url;
            }}
          />
        </div>
      </div>

      <StoryReports actions={actions} story={story} />
      <StoryBadges story={story} />
      {story.content && (
        <div className="rich-text-content mb-6 text-base leading-relaxed text-slate-800" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(story.content, story.mentions) }} />
      )}
      <Photos story={story} onOpenPhoto={onOpenPhoto} />

      <div className="mb-6 border-y border-slate-100 py-4">
        <button
          type="button"
          onClick={() => actions.toggleLike(story)}
          aria-pressed={Boolean(story.user_has_liked)}
          className={`flex min-h-11 items-center rounded-full px-4 text-sm font-bold transition-colors ${story.user_has_liked ? 'bg-rose-50 text-rose-700 hover:bg-rose-100' : 'bg-slate-50 text-slate-600 hover:bg-slate-100 hover:text-rose-700'}`}
        >
          <Icon name="heart" className={`mr-2 ${story.user_has_liked ? 'fill-current' : ''}`} />
          {sprintf(_n('%d like', '%d likes', Number(story.likes_count || 0)), story.likes_count || 0)}
        </button>
      </div>

      <h3 className="mb-4 text-lg font-bold text-slate-800">
        {sprintf(__('Replies (%d)'), replies.length)}
      </h3>
      {replies.length > 0 && (
        <div className="mb-8 space-y-4">
          {replies.map((reply) => (
            <div key={reply.id} className="rounded-xl border border-slate-100 bg-slate-50 p-4">
              <div className="mb-2 flex items-center justify-between gap-2">
                <StoryByline story={reply} isSmall />
                <StoryButtons actions={actions} onEdit={onEditStory} story={reply} />
              </div>
              <StoryReports actions={actions} story={reply} />
              <div className="rich-text-content text-sm leading-relaxed text-slate-700" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(reply.content, reply.mentions) }} />
              <Photos isSmall story={reply} onOpenPhoto={onOpenPhoto} />
            </div>
          ))}
        </div>
      )}
      {canComment ? (
        <ReplyForm key={story.id} story={story} />
      ) : (
        <p className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-center text-sm font-medium text-slate-600">
          {isLoggedIn ? __('You cannot reply to stories on this tour.') : withElements(__('<link>Log in</link> to reply.'), {
            link: <a href={getLoginUrl()} onClick={returnToThisView} className="font-bold text-indigo-700 underline" />,
          })}
        </p>
      )}
    </div>
  );
}

export default function TourStoryDetail({
  onCloseStory,
  onEditStory,
  onOpenPhoto,
  onOpenStop,
  onShowOnMap,
  storyId,
}) {
  const { error, isMissing, replies, retry, story } = useConversation(storyId);

  return (
    <div className="flex flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl lg:max-h-[85vh]">
      <div className="z-10 flex shrink-0 items-center justify-between gap-3 border-b border-slate-200 bg-slate-50 p-4">
        <button type="button" onClick={onCloseStory} className="flex min-h-11 items-center text-sm font-bold text-slate-700 transition-colors hover:text-indigo-600">
          <Icon name="arrow-left" className="mr-2" /> {__('All stories')}
        </button>
        {story && <PlaceButton story={story} onOpenStop={onOpenStop} onShowOnMap={onShowOnMap} />}
      </div>

      <div className="custom-scrollbar flex-1 overflow-y-auto">
        {story && (
          <Conversation story={story} replies={replies} onEditStory={onEditStory} onOpenPhoto={onOpenPhoto} />
        )}
        {!story && isMissing && (
          <p className="p-8 text-center text-slate-600">{__('This story is no longer available. It may have been deleted, or it is only for participants.')}</p>
        )}
        {!story && error && (
          <div role="alert" className="p-8 text-center">
            <p className="text-slate-700">{__('The story could not be loaded.')} {error}</p>
            <button type="button" onClick={retry} className="mt-4 min-h-11 rounded-lg bg-indigo-600 px-5 text-sm font-bold text-white hover:bg-indigo-700">{__('Try again')}</button>
          </div>
        )}
        {!story && !isMissing && !error && (
          <div role="status" aria-label={__('Loading the story')} className="flex justify-center py-12">
            <Icon name="circle-notch" className="animate-spin text-3xl text-indigo-500" />
          </div>
        )}
      </div>
    </div>
  );
}
