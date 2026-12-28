import React, { useState } from 'react';

import { apiPost } from '../../api/client';
import RichTextEditor from '../../components/DeferredRichTextEditor';
import Icon from '../../components/Icon';
import { useToast } from '../../context/ToastContext';
import { useTourStore } from '../../store/tourStore';
import { getThumbUrl } from '../../utils/mediaUtils';
import { useConfirmDiscard, useIsOpen, useUnsavedChanges } from '../../utils/unsavedChanges';
import FormError from './FormError';
import { explainFailedPost, hasVisibleContent } from './storyContent';
import StoryUploader from './StoryUploader';
import { useFailedUploads } from './useFailedUploads';
import { __, sprintf } from '../../i18n';

/** Render it with the story's id as its key, so a draft stays with its story. */
export default function ReplyForm({ onDone, story }) {
  const tourId = useTourStore((state) => state.tourDetails?.id);
  const refreshStories = useTourStore((state) => state.refreshStories);
  const { addToast } = useToast();
  const [content, setContent] = useState('');
  const [media, setMedia] = useState([]);
  const [isUploading, setIsUploading] = useState(false);
  const [isPosting, setIsPosting] = useState(false);
  const [error, setError] = useState('');
  const isBlank = !hasVisibleContent(content) && media.length === 0;

  useUnsavedChanges(!isBlank || isUploading, isPosting);
  const isOpen = useIsOpen();
  const { confirmWithoutFailed, setFailedCount } = useFailedUploads();
  const confirmDiscard = useConfirmDiscard();

  const post = async () => {
    if (!(await confirmWithoutFailed())) return;
    setIsPosting(true);
    setError('');
    const reply = { content, media, parent_id: story.id, rating: 0 };
    try {
      if (Number(story.stop_id) > 0) {
        await apiPost(`stops/${story.stop_id}/stories`, reply);
      } else {
        await apiPost(`tours/${tourId}/stories`, { ...reply, lat: story.lat || 0, lng: story.lng || 0 });
      }
    } catch (requestError) {
      const message = explainFailedPost(requestError, 'reply');
      if (!isOpen.current) addToast(message, 'error');
      setError(message);
      setIsPosting(false);
      return;
    }
    setContent('');
    setMedia([]);
    setIsPosting(false);
    addToast(__('Reply posted.'), 'success');
    void refreshStories([story.id]);
    if (isOpen.current) onDone?.();
  };

  return (
    <div className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
      <h5 className="text-sm font-bold text-slate-800">{__('Write a reply')}</h5>
      <RichTextEditor value={content} onChange={setContent} minHeight="80px" tourId={tourId} />
      <StoryUploader onBusyChange={setIsUploading} onFailedChange={setFailedCount} setMedia={setMedia} />
      {media.length > 0 && (
        <div className="flex gap-3 overflow-x-auto pt-2">
          {media.map((item, index) => (
            <div key={item.media_id || item.url} className="relative h-24 w-24 shrink-0 overflow-hidden rounded-lg border border-slate-200 bg-slate-100">
              {item.type === 'video'
                ? <Icon name="video" className="absolute inset-0 m-auto text-slate-600" />
                : <img src={getThumbUrl(item)} className="h-full w-full rounded object-cover" alt="" />}
              <button
                type="button"
                onClick={() => setMedia((current) => current.filter((other) => other !== item))}
                className="absolute right-0 top-0 flex h-11 w-11 items-center justify-center rounded-bl-lg bg-slate-900/70 text-white"
                aria-label={sprintf(__('Remove photo %s'), index + 1)}
              >
                <Icon name="xmark" />
              </button>
            </div>
          ))}
        </div>
      )}
      <FormError>{error}</FormError>
      <div className="flex justify-end gap-2">
        {onDone && (
          <button
            type="button"
            onClick={async () => { if (isBlank || await confirmDiscard()) onDone(); }}
            className="min-h-11 rounded-lg px-4 text-sm font-bold text-slate-600 hover:bg-slate-100"
          >
            {__('Cancel')}
          </button>
        )}
        <button
          type="button"
          onClick={post}
          disabled={isPosting || isUploading || isBlank}
          className="flex min-h-11 items-center rounded-lg bg-indigo-600 px-6 text-sm font-bold text-white shadow-sm transition-colors hover:bg-indigo-700 disabled:opacity-50"
        >
          {isPosting ? __('Posting...') : isUploading ? __('Uploading...') : __('Reply')}
        </button>
      </div>
    </div>
  );
}
