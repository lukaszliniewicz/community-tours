import React, { useState } from 'react';

import FeedStatus from '../../features/stories/FeedStatus';
import ReplyForm from '../../features/stories/ReplyForm';
import { StoryBadges, StoryByline } from '../../features/stories/StoryByline';
import { StoryButtons, StoryReports } from '../../features/stories/StoryReports';
import { toLightboxData } from '../../features/stories/storyContent';
import { useStoryActions } from '../../features/stories/useStoryActions';
import { useTourStore } from '../../store/tourStore';
import { idsMatch } from '../../utils/idUtils';
import { pressable } from '../../utils/keyboard';
import { findAttribution, getMediaDisplayUrl, getOriginalUrl, getStoryMedia } from '../../utils/mediaUtils';
import { shareBaseUrl } from '../../utils/shareUrl';
import { useLeaveForm } from '../../utils/unsavedChanges';
import Attribution from '../Attribution';
import Icon from '../Icon';
import LinkCopyMenu from '../LinkCopyMenu';
import { __, sprintf } from '../../i18n';

function StoryGallery({ onOpenPhoto, story }) {
  const attributions = useTourStore((state) => state.attributions);
  const media = getStoryMedia(story);
  if (media.length === 0) return null;

  const shown = media.slice(0, 4);
  return (
    <div className={`mt-auto grid gap-1 overflow-hidden rounded-lg border border-slate-100 ${shown.length === 1 ? 'grid-cols-1' : 'grid-cols-2'}`}>
      {shown.map((item, index) => (
        <div
          key={item.media_id || item.url}
          {...pressable(() => onOpenPhoto(toLightboxData(story, index)), item.caption || sprintf(__('Open photo %1$d of %2$d'), index + 1, media.length))}
          className={`group relative cursor-pointer overflow-hidden bg-slate-100 ${shown.length === 1 ? 'aspect-video' : shown.length === 3 && index === 0 ? 'col-span-2 aspect-[2/1]' : 'aspect-square'}`}
        >
          {item.type === 'video' ? (
            <div className="relative h-full w-full bg-black">
              <video src={item.url} preload="metadata" className="h-full w-full object-cover opacity-90" />
              <Icon name="play" className="absolute inset-0 m-auto text-3xl text-white drop-shadow-md" />
            </div>
          ) : (
            <>
              <img src={getMediaDisplayUrl(item, shown.length === 1 ? 'card' : 'thumb')} alt={item.caption || ''} loading="lazy" decoding="async" className="h-full w-full object-cover transition-transform duration-500 group-hover:scale-105" />
              <Attribution url={getOriginalUrl(item)} attribution={findAttribution(attributions, item)} />
            </>
          )}
          {index === 3 && media.length > 4 && (
            <div className="absolute inset-0 flex items-center justify-center bg-black/60 text-3xl font-bold text-white">
              +{media.length - 4}
            </div>
          )}
        </div>
      ))}
    </div>
  );
}

function StoryCard({ actions, isReplying, onEditStory, onOpenPhoto, onReplied, onToggleReply, replies, story }) {
  const canComment = useTourStore((state) => state.canComment);
  const formatTextWithMentions = useTourStore((state) => state.formatTextWithMentions);

  return (
    <article className="mb-6 flex break-inside-avoid flex-col rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
      <div className="mb-4 flex items-center justify-between gap-2">
        <StoryByline story={story} />
        <div className="flex shrink-0 gap-1">
          <StoryButtons actions={actions} onEdit={onEditStory} story={story} />
          <LinkCopyMenu
            className="shrink-0"
            buttonClassName="flex h-11 w-11 items-center justify-center rounded-full text-slate-700 transition-colors hover:bg-slate-200 hover:text-slate-700"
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
      <div className="rich-text-content mb-4 flex-1 text-sm leading-relaxed text-slate-700" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(story.content, story.mentions) }} />
      <StoryGallery story={story} onOpenPhoto={onOpenPhoto} />

      <div className="mt-4 border-t border-slate-100 pt-3">
        <div className="mb-2 flex items-center gap-4">
          {canComment && (
            <button type="button" onClick={onToggleReply} className="flex min-h-11 items-center text-sm font-bold text-indigo-700 hover:text-indigo-900">
              <Icon name="reply" className="mr-1.5" /> {__('Reply')}
            </button>
          )}
          <button
            type="button"
            onClick={() => actions.toggleLike(story)}
            aria-pressed={Boolean(story.user_has_liked)}
            aria-label={sprintf(__('Like (%s)'), story.likes_count || 0)}
            className={`flex min-h-11 min-w-11 items-center text-sm font-bold transition-colors ${story.user_has_liked ? 'text-rose-700 hover:text-rose-900' : 'text-slate-600 hover:text-rose-700'}`}
          >
            <Icon name="heart" className={`mr-1.5 ${story.user_has_liked ? 'fill-current' : ''}`} /> {story.likes_count || 0}
          </button>
        </div>

        {replies.length > 0 && (
          <div className="mt-3 space-y-3 border-l-2 border-indigo-100 pl-4">
            {replies.map((reply) => (
              <div key={reply.id} className="rounded-lg bg-slate-50 p-3 text-sm">
                <div className="mb-1 flex items-center justify-between gap-2">
                  <StoryByline story={reply} isSmall />
                  <StoryButtons actions={actions} onEdit={onEditStory} story={reply} />
                </div>
                <StoryReports actions={actions} story={reply} />
                <div className="rich-text-content text-sm text-slate-700" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(reply.content, reply.mentions) }} />
                {getStoryMedia(reply).length > 0 && (
                  <div className="mt-2 max-w-40"><StoryGallery story={reply} onOpenPhoto={onOpenPhoto} /></div>
                )}
              </div>
            ))}
          </div>
        )}
        {isReplying && (
          <div className="mt-3"><ReplyForm key={story.id} story={story} onDone={onReplied} /></div>
        )}
      </div>
    </article>
  );
}

const oldestFirst = (first, second) => (
  String(first.created_at).localeCompare(String(second.created_at)) || Number(first.id) - Number(second.id)
);

export default function StoryFeed({ canPostStory, feed, onAddStory, onEditStory, onOpenPhoto }) {
  const actions = useStoryActions();
  const leaveForm = useLeaveForm();
  const [replyingTo, setReplyingTo] = useState(null);
  const { replies, stories } = feed;

  return (
    <>
      <div className="custom-scrollbar flex-1 overflow-y-auto bg-slate-50/50 p-4 sm:p-6">
        {stories.length > 0 && (
          <div className="columns-1 gap-6 md:columns-2 lg:columns-3">
            {stories.map((story) => {
              const isReplying = idsMatch(replyingTo, story.id);
              return (
                <StoryCard
                  key={story.id}
                  actions={actions}
                  isReplying={isReplying}
                  onEditStory={onEditStory}
                  onOpenPhoto={onOpenPhoto}
                  onReplied={() => setReplyingTo(null)}
                  onToggleReply={() => leaveForm(() => setReplyingTo(isReplying ? null : story.id))}
                  replies={replies.filter((reply) => idsMatch(reply.parent_id, story.id)).sort(oldestFirst)}
                  story={story}
                />
              );
            })}
          </div>
        )}
        <FeedStatus {...feed} isEmpty={stories.length === 0}>
          <div className="flex flex-col items-center justify-center py-16 text-center">
            <Icon name="images" className="mb-4 text-5xl text-indigo-500" />
            <h3 className="mb-2 text-xl font-bold text-slate-700">{__('No stories yet')}</h3>
            <p className="max-w-md text-slate-600">{__('Be the first to add one.')}</p>
          </div>
        </FeedStatus>
      </div>
      {canPostStory && (
        <div className="shrink-0 border-t border-slate-200 bg-white p-3 text-center sm:p-4">
          <button type="button" onClick={onAddStory} className="inline-flex min-h-12 w-full items-center justify-center rounded-xl bg-indigo-600 px-8 text-base sm:w-auto font-bold text-white shadow-md transition-colors hover:bg-indigo-700">
            <Icon name="plus" className="mr-2" /> {__('Add story')}
          </button>
        </div>
      )}
    </>
  );
}
