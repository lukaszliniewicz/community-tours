import React, { useState } from 'react';

import { apiDelete } from '../../api/client';
import Icon from '../../components/Icon';
import { useToast } from '../../context/ToastContext';
import { useTourStore } from '../../store/tourStore';
import { formatDateTime } from '../../utils/dayDate';
import { isPinned } from './announcements';
import AnnouncementText from './AnnouncementText';
import { __, sprintf } from '../../i18n';

function Announcement({ announcement, canEdit, isCurrent }) {
  const removeAnnouncement = useTourStore((state) => state.removeAnnouncement);
  const tourId = useTourStore((state) => state.tourId);
  const { addToast, confirmAction } = useToast();
  const [isDeleting, setIsDeleting] = useState(false);
  const { audience, author_name: author, created_at: createdAt, id, message, pinned_until: until } = announcement;

  const remove = async () => {
    if (!(await confirmAction(__('It disappears from the tour. Emails and alerts that have already gone out cannot be taken back.'), __('Delete this announcement'), __('Delete')))) return;
    setIsDeleting(true);
    try {
      await apiDelete(`tours/${tourId}/announcements/${id}`);
      removeAnnouncement(id);
      addToast(__('The announcement was deleted.'), 'success');
    } catch (error) {
      addToast(sprintf(__('The announcement was not deleted. %s'), error.message), 'error');
      setIsDeleting(false);
    }
  };

  return (
    <li className={`rounded-xl border p-4 ${isCurrent ? 'border-amber-400 bg-amber-100' : 'border-slate-200 bg-white'}`}>
      <p className="whitespace-pre-line break-words text-base leading-relaxed text-slate-900"><AnnouncementText>{message}</AnnouncementText></p>
      <div className="mt-2 flex items-end justify-between gap-3 text-sm text-slate-700">
        <p>
          {[author, formatDateTime(createdAt)].filter(Boolean).join(', ')}
          {canEdit && isCurrent && <span className="block">{until ? sprintf(__('At the top until %s'), formatDateTime(until)) : __('At the top until you delete it')}</span>}
          {canEdit && audience === 'everyone' && <span className="block">{__('Everyone who can open the tour can read it')}</span>}
        </p>
        {canEdit && (
          <button
            type="button"
            onClick={remove}
            disabled={isDeleting}
            className="min-h-11 shrink-0 rounded-lg border border-slate-300 bg-white px-4 font-bold text-slate-700 transition-colors hover:border-red-300 hover:text-red-700 disabled:opacity-50"
          >
            {__('Delete')}
          </button>
        )}
      </div>
    </li>
  );
}

/** Everything the organisers have announced. Organisers write and delete announcements here. */
export default function AnnouncementList() {
  const announcements = useTourStore((state) => state.tourDetails?.announcements) || [];
  const canEdit = useTourStore((state) => state.canEdit);
  const setShowAnnouncementDialog = useTourStore((state) => state.setShowAnnouncementDialog);
  const [isOpen, setIsOpen] = useState(false);
  if (announcements.length === 0 && !canEdit) return null;

  const current = announcements.filter((item) => isPinned(item));
  const earlier = announcements.filter((item) => !isPinned(item));
  const renderList = (items, isCurrent) => (
    <ul className="mt-4 space-y-3">
      {items.map((item) => <Announcement key={item.id} announcement={item} canEdit={canEdit} isCurrent={isCurrent} />)}
    </ul>
  );

  return (
    <section>
      <h2 className="text-2xl font-bold text-slate-800">{__('Announcements')}</h2>
      {current.length > 0 && renderList(current, true)}
      {canEdit && (
        <>
          {announcements.length === 0 && <p className="mt-2 text-base text-slate-700">{__('Tell everybody on the tour what they need to know, such as a new departure time.')}</p>}
          <button
            type="button"
            onClick={() => setShowAnnouncementDialog(true)}
            className="mt-4 flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 shadow-sm transition-colors hover:text-indigo-600"
          >
            <Icon name="bullhorn" className="mr-2" /> {__('Write an announcement')}
          </button>
        </>
      )}
      {earlier.length > 0 && (
        <>
          <button
            type="button"
            aria-expanded={isOpen}
            onClick={() => setIsOpen((open) => !open)}
            className="mt-2 flex min-h-11 items-center text-sm font-bold text-indigo-700 hover:text-indigo-900"
          >
            {sprintf(__('Earlier announcements (%d)'), earlier.length)}
            <Icon name={isOpen ? 'chevron-up' : 'chevron-down'} className="ml-2" />
          </button>
          {isOpen && renderList(earlier, false)}
        </>
      )}
    </section>
  );
}
