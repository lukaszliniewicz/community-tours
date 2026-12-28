import React, { useRef, useState } from 'react';

import { apiPut } from '../../api/client';
import RichTextEditor from '../../components/DeferredRichTextEditor';
import Icon from '../../components/Icon';
import ResponsiveSelect from '../../components/ResponsiveSelect';
import { useDialog } from '../../components/ui/useDialog';
import { useToast } from '../../context/ToastContext';
import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import { isReply } from '../../store/storyThreads';
import { useTourStore } from '../../store/tourStore';
import { idsMatch } from '../../utils/idUtils';
import { getStoryMedia, isSameMedia } from '../../utils/mediaUtils';
import { useConfirmDiscard, useIsOpen, useUnsavedChanges } from '../../utils/unsavedChanges';
import { getStoryCoordinates } from '../media/mediaCoordinates';
import FormError from './FormError';
import ParticipantsOnlyField from './ParticipantsOnlyField';
import { explainKeptPhotos, getRemovedMediaIds, getStoryChanges, hasVisibleContent } from './storyContent';
import { buildStoryLocationOptions } from './storyLocation';
import StoryPhotoList from './StoryPhotoList';
import StoryUploader from './StoryUploader';
import { useFailedUploads } from './useFailedUploads';
import { useStoryActions } from './useStoryActions';
import { __, _n, sprintf } from '../../i18n';

const toForm = (story) => ({
  content: story.content || '',
  media: getStoryMedia(story),
  stop_id: String(story.stop_id || 0),
  visibility: story.visibility || 'tour',
});

/** Edits a posted story or reply. Render it with the story's id as its key. */
export default function StoryEditDialog({ onClose, story }) {
  const allStops = useTourStore((state) => state.allStops);
  const canSeeParticipants = useTourStore((state) => state.canEdit || state.isParticipant);
  const refreshStories = useTourStore((state) => state.refreshStories);
  const tourId = useTourStore((state) => state.tourDetails?.id);
  const { addToast } = useToast();
  const { confirmWithoutFailed, setFailedCount } = useFailedUploads();
  const { canMovePhoto, movePhoto } = useStoryActions();

  const [saved, setSaved] = useState(() => toForm(story));
  const [form, setForm] = useState(saved);
  const [isUploading, setIsUploading] = useState(false);
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState('');

  const changes = getStoryChanges(saved, form);
  const isDirty = Object.keys(changes).length > 0 || isUploading;
  const removedMediaIds = getRemovedMediaIds(saved.media, form.media);
  const isBlank = !hasVisibleContent(form.content) && form.media.length === 0;
  const reply = isReply(story);
  const editLabel = reply ? __('Edit reply') : __('Edit story');

  const setField = (field) => (value) => setForm((current) => ({
    ...current,
    [field]: typeof value === 'function' ? value(current[field]) : value,
  }));

  useUnsavedChanges(isDirty, isSaving);
  const isOpen = useIsOpen();
  const confirmDiscard = useConfirmDiscard();
  const close = async () => {
    if (!isDirty || await confirmDiscard()) onClose();
  };
  const dialogRef = useRef(null);
  useDialog(dialogRef, close);
  useModalBackNavigation(true, close);

  const save = async () => {
    if (!(await confirmWithoutFailed())) return;
    setIsSaving(true);
    setError('');
    let result;
    try {
      result = await apiPut(`stories/${story.id}`, {
        ...changes,
        removed_media_ids: removedMediaIds,
      });
    } catch (requestError) {
      if (!isOpen.current) addToast(sprintf(__('Your changes were not saved. %s'), requestError.message), 'error');
      setError(sprintf(__('Your changes were not saved. %s'), requestError.message));
      setIsSaving(false);
      return;
    }
    void refreshStories([story.id]);
    addToast(sprintf(__('Your changes were saved.%s'), explainKeptPhotos(result?.photos_kept)), 'success');
    if (isOpen.current) onClose();
  };

  const move = async (photo, stopId) => {
    const movedTo = await movePhoto(story.id, photo, stopId);
    if (!movedTo) return;

    // A story moves along with its only photo; otherwise the photo leaves it.
    const update = idsMatch(movedTo, story.id)
      ? (current) => ({ ...current, stop_id: String(stopId) })
      : (current) => ({ ...current, media: current.media.filter((item) => !isSameMedia(item, photo)) });
    const nextSaved = update(saved);
    setSaved(nextSaved);
    setForm((current) => ({
      ...update(current),
      ...(current.media === saved.media ? { media: nextSaved.media } : {}),
    }));
  };

  return (
    <div
      className="fixed inset-0 z-[1000010] flex items-center justify-center bg-slate-900/80 p-0 backdrop-blur-md sm:p-6"
      onClick={close}
    >
      <div
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-label={editLabel}
        tabIndex={-1}
        className="relative z-10 flex h-[100dvh] w-full max-w-4xl flex-col overflow-hidden bg-white shadow-2xl outline-none animate-in zoom-in-95 duration-200 sm:h-auto sm:max-h-[90vh] sm:rounded-2xl"
        onClick={(event) => event.stopPropagation()}
      >
        <div className="flex shrink-0 items-center justify-between border-b border-slate-200 bg-white py-2 pl-4 pr-2 sm:px-6 sm:py-4">
          <h2 className="text-xl font-bold text-slate-800">{editLabel}</h2>
          <button
            type="button"
            onClick={close}
            className="flex h-11 w-11 items-center justify-center rounded-full text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-700"
            aria-label={__('Close')} title={__('Close')}
          >
            <Icon name="xmark" className="text-lg" />
          </button>
        </div>

        <div className="custom-scrollbar flex-1 space-y-6 overflow-y-auto bg-slate-50 p-4 sm:p-6">
          {!reply && (
            <div>
              <span className="mb-2 block text-sm font-bold text-slate-600">{__('Place')}</span>
              <ResponsiveSelect
                value={form.stop_id}
                options={buildStoryLocationOptions(allStops, true, Boolean(getStoryCoordinates(story)))}
                title={__('Choose where the story appears')}
                searchPlaceholder={__('Search stops')}
                onChange={setField('stop_id')}
              />
            </div>
          )}

          {!reply && canSeeParticipants && (
            <ParticipantsOnlyField visibility={form.visibility} onChange={setField('visibility')} />
          )}

          <div>
            <span className="mb-2 block text-sm font-bold text-slate-600">{__('Text')}</span>
            <RichTextEditor value={form.content} onChange={setField('content')} minHeight="120px" tourId={tourId} />
          </div>

          <StoryUploader onBusyChange={setIsUploading} onFailedChange={setFailedCount} setMedia={setField('media')} />
          {form.media.length > 0 && (
            <StoryPhotoList
              media={form.media}
              setMedia={setField('media')}
              tourId={tourId}
              canMove={(photo) => canMovePhoto(story) && saved.media.includes(photo)}
              moveOptions={buildStoryLocationOptions(allStops)}
              onMove={move}
            />
          )}
        </div>

        <div className="shrink-0 space-y-3 border-t border-slate-100 bg-white p-4 sm:p-5">
          <FormError>{error || (isBlank && __('Write something or add a photo.'))}</FormError>
          {removedMediaIds.length > 0 && (
            <p role="status" className="text-sm text-slate-600">
              {sprintf(_n(
                'When you save, the photo or video you took out is deleted permanently.',
                'When you save, the %d photos or videos you took out are deleted permanently.',
                removedMediaIds.length,
              ), removedMediaIds.length)}
            </p>
          )}
          <div className="flex justify-end gap-3">
            <button
              type="button"
              onClick={close}
              className="min-h-12 rounded-xl px-6 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100"
            >
              {__('Cancel')}
            </button>
            <button
              type="button"
              onClick={save}
              disabled={isSaving || isUploading || isBlank || !isDirty}
              className="flex min-h-12 flex-1 items-center justify-center rounded-xl bg-indigo-600 px-8 text-sm font-bold text-white sm:flex-none transition-colors hover:bg-indigo-700 disabled:opacity-50"
            >
              {isSaving ? __('Saving...') : isUploading ? __('Uploading...') : __('Save changes')}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
