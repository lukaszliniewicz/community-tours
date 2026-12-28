import React, { useState } from 'react';

import { hasAnnotations } from '../../components/AnnotationOverlay';
import Icon from '../../components/Icon';
import ImageAnnotator from '../../components/ImageAnnotator';
import MentionInput from '../../components/MentionInput';
import ResponsiveSelect from '../../components/ResponsiveSelect';
import { getLargeUrl, getThumbUrl, isSameMedia } from '../../utils/mediaUtils';
import { __, sprintf } from '../../i18n';

const DROP_TARGET = ['ring-2', 'ring-indigo-500', 'shadow-md'];

const reorder = (media, from, to) => {
  if (!Number.isInteger(from) || from < 0 || from >= media.length || to < 0 || to >= media.length) return media;
  const result = [...media];
  const [moved] = result.splice(from, 1);
  result.splice(to, 0, moved);
  return result;
};

/** The photos and videos of a story being written: captions, order and annotations. */
export default function StoryPhotoList({
  canMove = () => false,
  media,
  moveOptions = [],
  onMove,
  setMedia,
  tourId,
}) {
  // The photo itself: its position may change while the annotator is open.
  const [annotated, setAnnotated] = useState(null);

  const update = (photo, patch) => setMedia((current) => current.map(
    (item) => (isSameMedia(item, photo) ? { ...item, ...patch } : item),
  ));
  const clearDropTarget = (event) => event.currentTarget.classList.remove(...DROP_TARGET);

  return (
    <>
      <ul className="grid grid-cols-1 gap-4 md:grid-cols-2">
        {media.map((item, index) => {
          const isAnnotated = hasAnnotations(item.annotations);
          /* translators: %d: number of the photo in the list; used in labels such as "Move up: photo 2" */
          const name = sprintf(__('photo %d'), index + 1);
          return (
            <li
              key={item.media_id || item.url}
              draggable
              onDragStart={(event) => event.dataTransfer.setData('text/plain', String(index))}
              onDragOver={(event) => {
                event.preventDefault();
                event.currentTarget.classList.add(...DROP_TARGET);
              }}
              onDragLeave={clearDropTarget}
              onDrop={(event) => {
                event.preventDefault();
                clearDropTarget(event);
                const from = Number.parseInt(event.dataTransfer.getData('text/plain'), 10);
                setMedia((current) => reorder(current, from, index));
              }}
              className="flex gap-3 rounded-xl border border-slate-200 bg-white p-3 shadow-sm transition-all"
            >
              <div className="relative h-24 w-24 shrink-0 overflow-hidden rounded-lg border border-slate-200 bg-slate-100">
                {item.type === 'video' ? (
                  <div className="flex h-full w-full items-center justify-center bg-slate-800 text-white">
                    <Icon name="video" />
                  </div>
                ) : (
                  <>
                    <img src={getThumbUrl(item)} alt={item.caption || ''} loading="lazy" decoding="async" className="h-full w-full object-cover" />
                    <button
                      type="button"
                      onClick={() => setAnnotated(item)}
                      className={`absolute right-0 top-0 flex h-11 w-11 items-center justify-center rounded-bl-lg text-white ${isAnnotated ? 'bg-indigo-600' : 'bg-black/60 hover:bg-black/80'}`}
                      title={isAnnotated ? __('Change the drawing') : __('Draw or write on it')}
                      aria-label={sprintf(isAnnotated ? __('Change the drawing: %s') : __('Draw or write on it: %s'), name)}
                    >
                      <Icon name="pen-nib" />
                    </button>
                  </>
                )}
              </div>

              <div className="flex min-w-0 flex-1 flex-col justify-center gap-2">
                <MentionInput
                  as="input"
                  placeholder={__('Caption')}
                  ariaLabel={sprintf(__('Caption: %s'), name)}
                  className="w-full rounded-lg border border-slate-300 bg-white p-2.5 text-base outline-none transition-colors focus:ring-1 focus:ring-indigo-500"
                  value={item.caption || ''}
                  onChange={(event) => update(item, { caption: event.target.value })}
                  tourId={tourId}
                />
                <div className="flex flex-wrap items-center justify-end gap-1">
                  {canMove(item) && (
                    <ResponsiveSelect
                      className="min-w-0 flex-1"
                      value=""
                      options={moveOptions}
                      title={__('Move the photo to a stop')}
                      searchPlaceholder={__('Search stops')}
                      buttonLabel={__('Move to...')}
                      buttonClassName="w-full rounded-lg border border-slate-200 bg-white min-h-11 px-2 text-left text-sm font-bold text-slate-700 outline-none transition-colors hover:border-indigo-300"
                      onChange={(stopId) => onMove(item, stopId)}
                    />
                  )}
                  <button
                    type="button"
                    onClick={() => setMedia((current) => reorder(current, index, index - 1))}
                    disabled={index === 0}
                    className="ml-auto flex h-11 w-11 items-center justify-center rounded-lg text-slate-700 hover:bg-slate-100 disabled:text-slate-400"
                    title={__('Move up')}
                    aria-label={sprintf(__('Move up: %s'), name)}
                  >
                    <Icon name="chevron-up" />
                  </button>
                  <button
                    type="button"
                    onClick={() => setMedia((current) => reorder(current, index, index + 1))}
                    disabled={index === media.length - 1}
                    className="flex h-11 w-11 items-center justify-center rounded-lg text-slate-700 hover:bg-slate-100 disabled:text-slate-400"
                    title={__('Move down')}
                    aria-label={sprintf(__('Move down: %s'), name)}
                  >
                    <Icon name="chevron-down" />
                  </button>
                  <button
                    type="button"
                    onClick={() => setMedia((current) => current.filter((other) => !isSameMedia(other, item)))}
                    className="flex h-11 w-11 items-center justify-center rounded-lg text-red-700 hover:bg-red-50"
                    title={__('Delete')}
                    aria-label={sprintf(__('Delete: %s'), name)}
                  >
                    <Icon name="trash" />
                  </button>
                </div>
              </div>
            </li>
          );
        })}
      </ul>

      {annotated && (
        <ImageAnnotator
          imageUrl={getLargeUrl(annotated)}
          initialAnnotations={annotated.annotations}
          onSave={(annotations) => {
            update(annotated, { annotations: hasAnnotations(annotations) ? annotations : null });
            setAnnotated(null);
          }}
          onCancel={() => setAnnotated(null)}
        />
      )}
    </>
  );
}
