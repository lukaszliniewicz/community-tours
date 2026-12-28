import React from 'react';

import Icon from '../../components/Icon';
import Avatar from '../../components/ui/Avatar';
import { formatDate, formatDateTime } from '../../utils/dayDate';
import { __, sprintf } from '../../i18n';


export function StoryByline({ isSmall = false, story, withTime = false }) {
  return (
    <div className="flex min-w-0 items-center gap-3">
      <Avatar src={story.author_avatar} className={isSmall ? 'h-8 w-8 text-xs' : 'h-10 w-10 text-sm'} />
      <div className="min-w-0">
        <div className="truncate text-sm font-bold text-slate-800">{story.author_name}</div>
        <div className="text-xs text-slate-600">{withTime ? formatDateTime(story.created_at) : formatDate(story.created_at)}</div>
      </div>
    </div>
  );
}

export function StoryBadges({ story }) {
  const rating = Number(story.rating) || 0;
  return (
    <>
      {rating > 0 && (
        <div className="mb-2 text-sm text-amber-500" role="img" aria-label={sprintf(__('Rated %s out of 5'), rating)}>
          {[1, 2, 3, 4, 5].map((star) => (
            <Icon key={star} name="star" className={star <= rating ? 'fill-current' : ''} />
          ))}
        </div>
      )}
      {story.visibility === 'participants_only' && (
        <div className="mb-3 inline-flex w-fit items-center rounded-full bg-amber-50 px-2.5 py-1 text-xs font-bold text-amber-800 ring-1 ring-amber-200">
          <Icon name="lock" className="mr-1.5" /> {__('Only for participants')}
        </div>
      )}
    </>
  );
}

export function StoryManageButtons({ name = 'story', onDelete, onEdit }) {
  const button = 'flex h-11 w-11 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-700 transition-colors';
  const press = (action) => (event) => {
    event.stopPropagation();
    action();
  };
  const editLabel = name === 'reply' ? __('Edit reply') : __('Edit story');
  const deleteLabel = name === 'reply' ? __('Delete reply') : __('Delete story');
  return (
    <div className="flex shrink-0 items-center gap-1">
      <button type="button" onClick={press(onEdit)} className={`${button} hover:bg-indigo-50 hover:text-indigo-600`} title={editLabel} aria-label={editLabel}>
        <Icon name="pen" />
      </button>
      <button type="button" onClick={press(onDelete)} className={`${button} hover:bg-red-50 hover:text-red-600`} title={deleteLabel} aria-label={deleteLabel}>
        <Icon name="trash" />
      </button>
    </div>
  );
}
