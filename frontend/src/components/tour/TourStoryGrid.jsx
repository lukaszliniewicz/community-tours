import React, { useEffect, useMemo } from 'react';

import { getStoryCoordinates } from '../../features/media/mediaCoordinates';
import FeedStatus from '../../features/stories/FeedStatus';
import { StoryBadges, StoryByline, StoryManageButtons } from '../../features/stories/StoryByline';
import { filterAndSortTourStories, getReportedStories } from '../../features/stories/storyFilters';
import { getStoryPlace } from '../../features/stories/storyLocation';
import { useStoryActions } from '../../features/stories/useStoryActions';
import { useTourFeed } from '../../features/stories/useStoryFeeds';
import { useTourStore } from '../../store/tourStore';
import { formatDayDate } from '../../utils/dayDate';
import { idsMatch } from '../../utils/idUtils';
import { getMediaDisplayUrl, getStoryMedia } from '../../utils/mediaUtils';
import Icon from '../Icon';
import { __, _n, sprintf } from '../../i18n';

const actionButton = 'flex min-h-12 min-w-[9rem] flex-1 items-center justify-center whitespace-nowrap rounded-lg px-4 text-sm font-bold transition-colors disabled:opacity-50 md:min-h-11 md:min-w-0 md:flex-none';
const mainAction = `${actionButton} bg-indigo-600 text-white hover:bg-indigo-700`;
const otherAction = `${actionButton} bg-indigo-100 text-indigo-800 hover:bg-indigo-200`;
const filterSelect = 'min-w-[140px] flex-1 min-h-11 rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-700 outline-none focus:ring-1 focus:ring-indigo-500';

function StoryFilters({ authors, filters, onChange }) {
  const itinerary = useTourStore((state) => state.itinerary);
  const days = itinerary.filter((day) => filters.day === 'all' || idsMatch(day.id, filters.day));

  return (
    <div className="mb-6 flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm sm:flex-row sm:flex-wrap">
      <select aria-label={__('Day')} className={filterSelect} value={filters.day} onChange={(event) => onChange({ day: event.target.value, stop: 'all' })}>
        <option value="all">{__('All days')}</option>
        <option value="custom">{__('Not at a stop')}</option>
        {itinerary.map((day) => (
          <option key={day.id} value={day.id}>{formatDayDate(day) || day.title || sprintf(__('Day %s'), day.day_number)}</option>
        ))}
      </select>
      {filters.day !== 'custom' && (
        <select aria-label={__('Stop')} className={filterSelect} value={filters.stop} onChange={(event) => onChange({ stop: event.target.value })}>
          <option value="all">{__('All stops')}</option>
          {days.flatMap((day) => day.stops || []).map((stop) => (
            <option key={stop.id} value={stop.id}>{stop.title}</option>
          ))}
        </select>
      )}
      <select aria-label={__('Written by')} className={filterSelect} value={filters.author} onChange={(event) => onChange({ author: event.target.value })}>
        <option value="all">{__('Everybody')}</option>
        {authors.map((author) => <option key={author} value={author}>{author}</option>)}
      </select>
      <select aria-label={__('Order')} className={filterSelect} value={filters.sortBy} onChange={(event) => onChange({ sortBy: event.target.value })}>
        <option value="date_desc">{__('Newest first')}</option>
        <option value="date_asc">{__('Oldest first')}</option>
        <option value="tour_order">{__('In tour order')}</option>
      </select>
    </div>
  );
}

/** For the organisers, who find in the story itself what was reported and by whom. */
function ReportedStories({ count, isFiltered, onToggle }) {
  if (count === 0) return null;
  return (
    <div className="mb-6 flex flex-wrap items-center justify-between gap-x-4 rounded-xl border border-red-200 bg-red-50 py-1 pl-4 pr-1 text-sm text-red-950">
      <span className="flex items-center py-2">
        <Icon name="flag" className="mr-2 shrink-0" /> {sprintf(_n('Something in one story was reported.', 'Something in %d stories was reported.', count), count)}
      </span>
      <button type="button" onClick={onToggle} className="min-h-11 rounded-lg px-3 font-bold underline hover:bg-red-100">
        {isFiltered ? __('Show all stories') : _n('Show it', 'Show them', count)}
      </button>
    </div>
  );
}

function StoryCard({ actions, onEdit, onOpen, onShowOnMap, place, replyCount, reported, story }) {
  const formatTextWithMentions = useTourStore((state) => state.formatTextWithMentions);
  const media = getStoryMedia(story);
  const shown = media.slice(0, 4);

  return (
    <article
      onClick={onOpen}
      className="flex h-full cursor-pointer flex-col rounded-2xl border border-slate-200 bg-white p-4 shadow-sm transition-colors hover:border-indigo-300 hover:shadow-md"
    >
      <div className="mb-3 flex items-start justify-between gap-2">
        <StoryByline story={story} isSmall />
        {actions.canManage(story) && (
          <StoryManageButtons onEdit={onEdit} onDelete={() => actions.deleteStory(story)} />
        )}
      </div>
      {place && (getStoryCoordinates(story) ? (
        <button
          type="button"
          onClick={(event) => { event.stopPropagation(); onShowOnMap(); }}
          className="mb-2 inline-flex min-h-11 max-w-full items-center self-start rounded-lg bg-slate-100 px-3 text-sm font-bold text-slate-700 transition-colors hover:bg-indigo-50 hover:text-indigo-700"
          title={__('Show story on map')}
        >
          <Icon name="map-location-dot" className="mr-1 shrink-0" /><span className="truncate">{place}</span>
        </button>
      ) : (
        <div className="mb-2 max-w-full self-start truncate text-sm font-bold text-slate-700">{place}</div>
      ))}
      {reported && (
        <div className="mb-3 inline-flex w-fit items-center rounded-full bg-red-50 px-2.5 py-1 text-xs font-bold text-red-900 ring-1 ring-red-200">
          <Icon name="flag" className="mr-1.5" /> {reported}
        </div>
      )}
      <StoryBadges story={story} />
      {story.content && (
        <div className="rich-text-content mb-3 line-clamp-4 overflow-hidden text-sm leading-relaxed text-slate-700" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(story.content, story.mentions) }} />
      )}
      {shown.length > 0 && (
        <div className={`mb-3 grid gap-1 overflow-hidden rounded-lg border border-slate-100 ${shown.length === 1 ? 'grid-cols-1' : 'grid-cols-2'}`}>
          {shown.map((item, index) => (
            <div
              key={item.media_id || item.url}
              className={`relative bg-slate-100 ${shown.length === 1 ? 'aspect-video' : shown.length === 3 && index === 0 ? 'col-span-2 aspect-[2/1]' : 'aspect-square'}`}
            >
              {item.type === 'video' ? (
                <div className="flex h-full w-full items-center justify-center bg-slate-800 text-white"><Icon name="video" className="text-xl" /></div>
              ) : (
                <img src={getMediaDisplayUrl(item, shown.length === 1 ? 'card' : 'thumb')} className="h-full w-full object-cover" loading="lazy" decoding="async" alt="" />
              )}
              {index === 3 && media.length > 4 && (
                <div className="absolute inset-0 flex items-center justify-center bg-black/60 text-lg font-bold text-white">+{media.length - 4}</div>
              )}
            </div>
          ))}
        </div>
      )}
      <div className="mt-auto flex items-center justify-between border-t border-slate-100 pt-1 text-sm font-bold text-slate-600">
        <div className="flex gap-4">
          <span className={story.user_has_liked ? 'text-rose-700' : ''}>
            <Icon name="heart" className={`mr-1.5 ${story.user_has_liked ? 'fill-current' : ''}`} /><span className="sr-only">{__('Likes:')} </span>{story.likes_count || 0}
          </span>
          <span><Icon name="comment" className="mr-1.5" /><span className="sr-only">{__('Replies:')} </span>{replyCount}</span>
        </div>
        <button type="button" onClick={onOpen} className="-mr-3 min-h-11 px-3 text-indigo-700 hover:text-indigo-900" aria-label={sprintf(__('Open the story by %s'), story.author_name)}>
          {__('Open')}
        </button>
      </div>
    </article>
  );
}

export default function TourStoryGrid({ filters, onEditStory, onLeave, onShowOnMap, setFilters }) {
  const allStops = useTourStore((state) => state.allStops);
  const canPostStory = useTourStore((state) => state.canPostStory);
  const itinerary = useTourStore((state) => state.itinerary);
  const setActiveGlobalStoryId = useTourStore((state) => state.setActiveGlobalStoryId);
  const setShowBatchWizard = useTourStore((state) => state.setShowBatchWizard);
  const setShowStorySlideshow = useTourStore((state) => state.setShowStorySlideshow);
  const setSlideshowStartIndex = useTourStore((state) => state.setSlideshowStartIndex);
  const setSlideshowStories = useTourStore((state) => state.setSlideshowStories);
  const setStoryModalItem = useTourStore((state) => state.setStoryModalItem);
  const tourName = useTourStore((state) => state.tourDetails.name);
  const actions = useStoryActions();
  const feed = useTourFeed();
  const canEdit = useTourStore((state) => state.canEdit && !state.savedAt);
  const loadReportedStories = useTourStore((state) => state.loadReportedStories);
  const { author, day, isOpen, onlyReported, sortBy, stop } = filters;

  useEffect(() => {
    if (canEdit) void loadReportedStories();
  }, [canEdit, loadReportedStories]);

  const reported = useMemo(() => (
    canEdit ? getReportedStories({ replies: feed.replies, stories: feed.stories }) : new Map()
  ), [canEdit, feed.replies, feed.stories]);
  const isFiltered = Boolean(onlyReported) && reported.size > 0;
  const addStory = () => setStoryModalItem({ generalTourStory: true, title: tourName, openAddStory: true });

  const displayed = useMemo(() => filterAndSortTourStories({
    allStops,
    filterAuthor: author,
    filterDay: day,
    filterStop: stop,
    itinerary,
    sortBy,
    stories: isFiltered ? feed.stories.filter((story) => reported.has(Number(story.id))) : feed.stories,
  }), [allStops, author, day, feed.stories, isFiltered, itinerary, reported, sortBy, stop]);

  const authors = [...new Set(feed.stories.map((story) => story.author_name))].filter(Boolean).sort();
  const isTourOrder = sortBy === 'tour_order';
  const sections = [];
  displayed.forEach((story) => {
    const place = isTourOrder ? getStoryPlace(story, allStops) : '';
    const last = sections[sections.length - 1];
    if (last?.place === place) last.stories.push(story);
    else sections.push({ place, stories: [story] });
  });

  return (
    <div>
      <div className="mb-6 flex flex-col justify-between gap-4 md:flex-row md:items-center">
        <h2 className="text-2xl font-bold text-slate-800">{__('Stories')}</h2>
        <div className="flex flex-wrap items-center gap-2">
          {canPostStory && (
            <>
              <button type="button" onClick={addStory} className={mainAction}>
                <Icon name="plus" className="mr-2" /> {__('Add story')}
              </button>
              <button type="button" onClick={() => onLeave(() => setShowBatchWizard(true))} className={otherAction}>
                <Icon name="images" className="mr-2" /> {__('Add many photos')}
              </button>
            </>
          )}
          <button
            type="button"
            onClick={() => {
              setSlideshowStories(displayed);
              setSlideshowStartIndex(0);
              setShowStorySlideshow(true);
            }}
            disabled={displayed.length === 0}
            className={otherAction}
          >
            <Icon name="play" className="mr-2" /> {__('Slideshow')}
          </button>
          <button
            type="button"
            aria-expanded={isOpen}
            onClick={() => setFilters({ isOpen: !isOpen })}
            className={`${otherAction} md:hidden`}
          >
            <Icon name="filter" className="mr-2" /> {__('Filter')}
          </button>
        </div>
      </div>

      <ReportedStories
        count={reported.size}
        isFiltered={isFiltered}
        onToggle={() => setFilters(isFiltered ? { onlyReported: false } : { author: 'all', day: 'all', stop: 'all', onlyReported: true })}
      />
      {isOpen && <StoryFilters authors={authors} filters={filters} onChange={setFilters} />}

      <div className="space-y-6">
        {sections.map((section, index) => (
          <section key={section.stories[0].id} aria-label={section.place || undefined}>
            {section.place && (
              <div className={`mb-4 flex items-center gap-4 px-2 ${index > 0 ? 'pt-4' : ''}`}>
                <div className="h-px flex-1 bg-slate-200" />
                <h3 className="flex items-center rounded-full border border-indigo-100 bg-indigo-50 px-3 py-1.5 text-sm font-bold text-indigo-800">
                  <Icon name="location-dot" className="mr-1.5" /> {section.place}
                </h3>
                <div className="h-px flex-1 bg-slate-200" />
              </div>
            )}
            <div className="grid grid-cols-1 gap-6 px-1 md:grid-cols-2">
              {section.stories.map((story) => (
                <StoryCard
                  key={story.id}
                  actions={actions}
                  onEdit={() => onEditStory(story)}
                  onOpen={() => setActiveGlobalStoryId(story.id)}
                  onShowOnMap={() => onShowOnMap(story)}
                  place={isTourOrder ? '' : getStoryPlace(story, allStops)}
                  replyCount={feed.replies.filter((reply) => idsMatch(reply.parent_id, story.id)).length}
                  reported={reported.get(Number(story.id))}
                  story={story}
                />
              ))}
            </div>
          </section>
        ))}

        {displayed.length === 0 && feed.stories.length > 0 && (
          <div className="rounded-2xl border border-dashed border-slate-200 bg-white py-10 text-center">
            <p className="font-bold text-slate-700">{__('No stories match these filters')}</p>
            <button
              type="button"
              onClick={() => setFilters({ author: 'all', day: 'all', stop: 'all' })}
              className="mt-3 min-h-11 text-sm font-bold text-indigo-600 hover:text-indigo-800"
            >
              {__('Show all stories')}
            </button>
          </div>
        )}
        <FeedStatus {...feed} isEmpty={feed.stories.length === 0}>
          <div className="rounded-2xl border border-dashed border-slate-200 bg-white py-10 text-center">
            <Icon name="images" className="mb-3 text-3xl text-indigo-500" />
            <h3 className="mb-1 font-bold text-slate-700">{__('No stories yet')}</h3>
            <p className="text-sm text-slate-600">{__('Be the first to share your experience.')}</p>
          </div>
        </FeedStatus>
      </div>
    </div>
  );
}
