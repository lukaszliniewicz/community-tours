import React, { useEffect, useRef, useState } from 'react';

import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import { hasAnnotations } from '../AnnotationOverlay';
import Icon from '../Icon';
import MentionInput from '../MentionInput';
import ResponsiveSelect from '../ResponsiveSelect';
import DialogHeader from '../ui/DialogHeader';
import { useDialog } from '../ui/useDialog';
import { describeUploadState } from './BatchUploadStatus';
import { UNASSIGNED, formatCaptureLabel, getFilePreviewUrl, hasFileCoordinates, listBuckets } from './batchUploadModel';
import { __, sprintf } from '../../i18n';

const action = 'flex min-h-12 items-center justify-center rounded-lg border border-slate-300 bg-white px-3 text-sm font-bold text-slate-800 transition-colors hover:bg-slate-100 disabled:text-slate-400';

export const toBucketTarget = (value) => {
  if (value === 'custom') return 0;
  return value === 'unassigned' ? UNASSIGNED : Number.parseInt(value, 10);
};

/** One photo of the batch: its caption, place and order, with a way to the next one. */
export default function BatchPhotoDialog({
  allStops,
  assignFilesToBucket,
  beginMapAssignment,
  buckets,
  fileId,
  getStopOptionGroups,
  moveFile,
  onAnnotate,
  onClose,
  setFiles,
  tourId,
  updateFileCaption,
  uploadStates,
}) {
  // The order when the dialog opened: a photo that gets a place moves to another
  // part of the list, and "Next" must still lead to the one that came after it.
  const [order] = useState(() => listBuckets(buckets, allStops).flatMap((bucket) => bucket.files.map((file) => file.id)));
  const [currentId, setCurrentId] = useState(fileId);
  const dialogRef = useRef(null);
  useDialog(dialogRef, onClose);
  useModalBackNavigation(true, onClose);

  const all = listBuckets(buckets, allStops);
  const bucket = all.find(({ files }) => files.some((file) => file.id === currentId));
  const isGone = !bucket;
  useEffect(() => {
    // It was posted while the dialog was open.
    if (isGone) onClose();
  }, [isGone, onClose]);
  if (isGone) return null;

  const file = bucket.files.find((item) => item.id === currentId);
  const remaining = order.filter((id) => all.some(({ files }) => files.some((item) => item.id === id)));
  const index = remaining.indexOf(currentId);
  const place = bucket.files.indexOf(file);
  const uploadNote = describeUploadState(file, uploadStates[file.id]);
  const kind = file.isVideo ? __('Video') : __('Photo');

  const remove = () => {
    const next = remaining[index + 1] ?? remaining[index - 1];
    setFiles((current) => current.filter((item) => item.id !== currentId));
    if (next) setCurrentId(next);
    else onClose();
  };

  return (
    <div className="fixed inset-0 z-[1000005] flex items-center justify-center bg-slate-900/70 sm:p-6" onClick={onClose}>
      <div
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-label={kind}
        tabIndex={-1}
        onClick={(event) => event.stopPropagation()}
        className="flex h-[100dvh] w-full max-w-lg flex-col overflow-hidden bg-white shadow-2xl outline-none sm:h-auto sm:max-h-[92dvh] sm:rounded-2xl"
      >
        <DialogHeader onClose={onClose}>
          {sprintf(file.isVideo ? __('Video %1$s of %2$s') : __('Photo %1$s of %2$s'), index + 1, remaining.length)}
        </DialogHeader>

        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto bg-slate-50 p-4">
          {file.isVideo ? (
            <div className="flex h-40 items-center justify-center rounded-xl bg-slate-800 text-3xl text-white"><Icon name="video" /></div>
          ) : (
            <img src={getFilePreviewUrl(file)} alt={file.name} className="mx-auto max-h-[34dvh] rounded-xl object-contain" />
          )}
          <p className="text-center text-sm text-slate-600">
            {[formatCaptureLabel(file) || __('The time is not known'), uploadNote].filter(Boolean).join('. ')}
          </p>

          <div>
            <span className="mb-1 block text-sm font-bold text-slate-700">{__('Caption')}</span>
            <MentionInput
              as="input"
              ariaLabel={__('Caption')}
              className="min-h-12 w-full rounded-xl border border-slate-300 bg-white px-4 text-base text-slate-800 outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"
              value={file.caption || ''}
              onChange={(event) => updateFileCaption(file.id, event.target.value)}
              tourId={tourId}
            />
          </div>

          <div>
            <span className="mb-1 block text-sm font-bold text-slate-700">{__('Place')}</span>
            <ResponsiveSelect
              value={bucket.key}
              options={getStopOptionGroups(file, { includeCustom: true, includeUnassigned: true })}
              title={__('Where was this taken?')}
              searchPlaceholder={__('Search stops')}
              onChange={(value) => {
                // Without a point of its own, the photo is placed on the map next.
                if (value === 'custom' && !hasFileCoordinates(file)) onClose();
                assignFilesToBucket([file.id], toBucketTarget(value));
              }}
            />
          </div>

          <div className="grid grid-cols-2 gap-2">
            <button type="button" onClick={() => { onClose(); beginMapAssignment([file.id]); }} className={action}>
              {__('Choose on the map')}
            </button>
            {!file.isVideo && (
              <button type="button" onClick={() => onAnnotate(file.id)} className={action}>
                {hasAnnotations(file.annotations) ? __('Change the drawing') : __('Draw or write on it')}
              </button>
            )}
            <button type="button" disabled={place === 0} onClick={() => moveFile(file.id, -1, bucket.files)} className={action}>
              {__('Move earlier')}
            </button>
            <button type="button" disabled={place === bucket.files.length - 1} onClick={() => moveFile(file.id, 1, bucket.files)} className={action}>
              {__('Move later')}
            </button>
            <button type="button" onClick={remove} className={`${action} col-span-2 text-red-700 hover:bg-red-50`}>
              {__('Remove from this batch')}
            </button>
          </div>
        </div>

        <div className="flex shrink-0 gap-2 border-t border-slate-200 bg-white p-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))]">
          <button type="button" disabled={index <= 0} onClick={() => setCurrentId(remaining[index - 1])} className={`${action} flex-1`}>
            <Icon name="chevron-left" className="mr-2" /> {__('Previous')}
          </button>
          {index < remaining.length - 1 ? (
            <button type="button" onClick={() => setCurrentId(remaining[index + 1])} className="flex min-h-12 flex-1 items-center justify-center rounded-lg bg-indigo-600 px-3 text-sm font-bold text-white hover:bg-indigo-700">
              {__('Next')} <Icon name="chevron-right" className="ml-2" />
            </button>
          ) : (
            <button type="button" onClick={onClose} className="min-h-12 flex-1 rounded-lg bg-indigo-600 px-3 text-sm font-bold text-white hover:bg-indigo-700">
              {__('Done')}
            </button>
          )}
        </div>
      </div>
    </div>
  );
}
