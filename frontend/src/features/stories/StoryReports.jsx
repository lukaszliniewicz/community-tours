import React, { useRef, useState } from 'react';
import { createPortal } from 'react-dom';

import Icon from '../../components/Icon';
import { isReply } from '../../store/storyThreads';
import { formatDate } from '../../utils/dayDate';
import ReportStoryDialog from './ReportStoryDialog';
import { StoryManageButtons } from './StoryByline';
import { __, _n, sprintf } from '../../i18n';

function ReportButton({ story }) {
  const buttonRef = useRef(null);
  const [dialogRoot, setDialogRoot] = useState(null);
  const reply = isReply(story);
  const reportedLabel = reply ? __('You have reported this reply') : __('You have reported this story');
  const reportLabel = reply ? __('Report this reply') : __('Report this story');
  const label = story.user_has_reported ? reportedLabel : reportLabel;
  return (
    <>
      <button
        ref={buttonRef}
        type="button"
        onClick={() => setDialogRoot(buttonRef.current.closest('.community-tour-root') || document.body)}
        title={label}
        aria-label={label}
        className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-full transition-colors hover:bg-slate-100 ${story.user_has_reported ? 'text-red-700' : 'text-slate-600'}`}
      >
        <Icon name="flag" className={story.user_has_reported ? 'fill-current' : ''} />
      </button>
      {dialogRoot && createPortal(<ReportStoryDialog story={story} onClose={() => setDialogRoot(null)} />, dialogRoot)}
    </>
  );
}

/** Edit and delete for those who may, and a way to report the story for everybody else. */
export function StoryButtons({ actions, onEdit, story }) {
  if (actions.canManage(story)) {
    return (
      <StoryManageButtons
        name={isReply(story) ? 'reply' : 'story'}
        onEdit={() => onEdit(story)}
        onDelete={() => actions.deleteStory(story)}
      />
    );
  }
  return actions.canReport(story) ? <ReportButton story={story} /> : null;
}

/** What people reported about a story, for the organisers, until one of them has decided. */
export function StoryReports({ actions, story }) {
  const reports = story.reports || [];
  if (reports.length === 0 || !actions.canManage(story)) return null;

  const reply = isReply(story);
  let title = reply ? __('This reply was reported') : __('This story was reported');
  if (reports.length > 1) {
    title = sprintf(reply
      ? _n('This reply was reported %d time', 'This reply was reported %d times', reports.length)
      : _n('This story was reported %d time', 'This story was reported %d times', reports.length), reports.length);
  }
  const button = 'min-h-11 rounded-lg px-4 text-sm font-bold transition-colors';
  return (
    <section aria-label={title} className="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-950">
      <p className="flex items-center font-bold"><Icon name="flag" className="mr-2 shrink-0" /> {title}</p>
      <ul className="mt-3 max-h-60 space-y-3 overflow-y-auto">
        {reports.map((report) => (
          <li key={report.id}>
            <p className="whitespace-pre-line break-words">{report.reason}</p>
            <p className="mt-0.5 text-xs text-red-900">{[report.author_name, formatDate(report.created_at)].filter(Boolean).join(', ')}</p>
          </li>
        ))}
      </ul>
      <div className="mt-3 flex flex-wrap gap-2">
        <button type="button" onClick={() => actions.keepStory(story)} className={`${button} border border-red-300 bg-white text-red-900 hover:bg-red-100`}>
          {reply ? __('Keep the reply') : __('Keep the story')}
        </button>
        <button type="button" onClick={() => actions.deleteStory(story)} className={`${button} bg-red-700 text-white hover:bg-red-800`}>
          {reply ? __('Delete the reply') : __('Delete the story')}
        </button>
      </div>
    </section>
  );
}
