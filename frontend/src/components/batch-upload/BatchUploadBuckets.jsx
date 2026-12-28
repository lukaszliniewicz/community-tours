import React from 'react';

import MoreOptions from '../../features/stories/MoreOptions';
import ParticipantsOnlyField from '../../features/stories/ParticipantsOnlyField';
import RatingField from '../../features/stories/RatingField';
import { hasAnnotations } from '../AnnotationOverlay';
import Icon from '../Icon';
import MentionInput from '../MentionInput';
import { describeUploadState } from './BatchUploadStatus';
import {
    clusterByPlaceAndDay,
    formatCaptureLabel,
    getDefaultBucketMeta,
    getFilePreviewUrl,
    getMetaKey,
    MAX_STORY_MEDIA,
    UNASSIGNED
} from './batchUploadModel';
import { getStopTextClass } from '../../utils/stopColor';
import { __, _n, sprintf } from '../../i18n';

const DROP_TARGET = ['ring-2', 'ring-indigo-400', 'bg-indigo-50'];

/** A small picture: press it to open the photo, press its circle to choose several. */
const PhotoTile = React.memo(function PhotoTile({
    assignFilesToBucket,
    endFileHold,
    file,
    getDraggedFileIds,
    isPlacing,
    isSelected,
    isSelecting,
    onOpen,
    startFileDrag,
    startFileHold,
    targetVal,
    toggleFileSelection,
    tourId,
    updateFileCaption,
    uploadState
}) {
    const label = formatCaptureLabel(file, { short: true });
    const uploadNote = describeUploadState(file, uploadState);
    const chooseLabel = sprintf(file.isVideo ? __('Choose video %s') : __('Choose photo %s'), file.name);
    const openLabel = sprintf(file.isVideo ? __('Open video %s') : __('Open photo %s'), file.name);

    return (
        <div
            className="flex min-w-0 flex-col gap-1 md:w-32 md:shrink-0 md:cursor-grab md:active:cursor-grabbing"
            draggable
            onDragStart={(e) => startFileDrag(e, file.id)}
            onDragEnd={endFileHold}
            onDragOver={(e) => {
                e.preventDefault();
                e.stopPropagation();
                e.currentTarget.classList.add('opacity-60', 'scale-95');
            }}
            onDragLeave={(e) => e.currentTarget.classList.remove('opacity-60', 'scale-95')}
            onDrop={(e) => {
                e.preventDefault();
                e.stopPropagation();
                e.currentTarget.classList.remove('opacity-60', 'scale-95');
                const sourceIds = getDraggedFileIds(e);
                if (sourceIds.length && !sourceIds.includes(file.id)) assignFilesToBucket(sourceIds, targetVal, file.id);
                endFileHold();
            }}
        >
            <div className={`relative aspect-square w-full overflow-hidden rounded-lg border-2 bg-slate-100 ${isPlacing ? 'border-amber-500' : isSelected ? 'border-indigo-600 ring-2 ring-indigo-200' : 'border-slate-200'}`} onPointerDown={startFileHold}>
                <button
                    type="button"
                    onClick={() => (isSelecting ? toggleFileSelection(file.id) : onOpen(file.id))}
                    aria-label={isSelecting ? chooseLabel : openLabel}
                    className="absolute inset-0 h-full w-full"
                >
                    {file.isVideo ? (
                        <span className="flex h-full w-full items-center justify-center bg-slate-800 text-2xl text-white"><Icon name="video" /></span>
                    ) : (
                        <img src={getFilePreviewUrl(file)} draggable={false} className="h-full w-full object-cover" alt="" loading="lazy" decoding="async" />
                    )}
                </button>
                <button
                    type="button"
                    onClick={() => toggleFileSelection(file.id)}
                    aria-pressed={isSelected}
                    aria-label={chooseLabel}
                    className="absolute left-0 top-0 flex h-11 w-11 items-start justify-start p-1.5"
                >
                    <span className={`flex h-6 w-6 items-center justify-center rounded-full border-2 border-white text-xs text-white shadow ${isSelected ? 'bg-indigo-600' : 'bg-slate-900/50'}`}>
                        {isSelected && <Icon name="check" />}
                    </span>
                </button>
                {hasAnnotations(file.annotations) && (
                    <span className="pointer-events-none absolute right-1.5 top-1.5 flex h-6 w-6 items-center justify-center rounded-full bg-slate-900/70 text-xs text-white" title={__('Has a drawing')}>
                        <Icon name="pen-nib" />
                    </span>
                )}
                {label && (
                    <span className="pointer-events-none absolute inset-x-0 bottom-0 truncate bg-slate-900/70 px-1 py-0.5 text-center text-xs text-white">{label}</span>
                )}
            </div>
            {uploadNote && (
                <p className={`text-xs ${uploadState?.state === 'failed' ? 'font-bold text-red-700' : 'text-slate-700'}`}>{uploadNote}</p>
            )}
            {file.caption && <p className="truncate text-xs text-slate-700 md:hidden">{file.caption}</p>}
            <div className="hidden md:block">
                <MentionInput
                    as="input"
                    placeholder={__('Caption')}
                    ariaLabel={sprintf(__('Caption: %s'), file.name)}
                    className="min-h-9 w-full rounded border border-slate-300 bg-white px-2 text-xs text-slate-800 outline-none focus:border-indigo-500"
                    value={file.caption || ''}
                    onChange={(e) => updateFileCaption(file.id, e.target.value)}
                    tourId={tourId}
                />
            </div>
        </div>
    );
});

export const BatchBucketSection = React.memo(function BatchBucketSection({
    title,
    fileArray,
    bucketKey,
    stop = null,
    isCustom = false,
    isUnassigned = false,
    metaValue,
    selectedFileIdSet,
    showEmptyStops,
    placingFiles,
    tourId,
    canUseParticipantVisibility,
    getDraggedFileIds,
    assignFilesToBucket,
    endFileHold,
    updateBucketMeta,
    beginMapAssignment,
    openPhoto,
    startFileDrag,
    startFileHold,
    toggleFileSelection,
    updateFileCaption,
    uploadStates
}) {
    const targetVal = isCustom ? 0 : (isUnassigned ? UNASSIGNED : bucketKey);
    const metaKey = isCustom ? 'custom' : (!isUnassigned ? getMetaKey(bucketKey) : null);
    const meta = metaKey ? { ...getDefaultBucketMeta(), ...(metaValue || {}) } : getDefaultBucketMeta();
    const hasStoryDetails = metaKey && (String(meta.content || '').trim() || meta.rating > 0);
    const isExpanded = isUnassigned || isCustom || fileArray.length > 0 || hasStoryDetails || meta.expanded;

    if (isCustom && fileArray.length === 0 && !hasStoryDetails) return null;
    if (isUnassigned && fileArray.length === 0) return null;

    const dropHandlers = {
        onDragLeave: (e) => e.currentTarget.classList.remove(...DROP_TARGET),
        onDragOver: (e) => {
            e.preventDefault();
            e.currentTarget.classList.add(...DROP_TARGET);
        },
        onDrop: (e) => {
            e.preventDefault();
            e.currentTarget.classList.remove(...DROP_TARGET);
            const ids = getDraggedFileIds(e);
            if (ids.length) assignFilesToBucket(ids, targetVal);
            endFileHold();
        }
    };
    const marker = stop && (
        <span className={`flex h-7 min-w-7 shrink-0 items-center justify-center rounded-full px-1 text-xs font-bold ${stop.color || 'bg-indigo-600'} ${getStopTextClass(stop.color)}`}>{stop.marker_label || stop.sort_order || ''}</span>
    );

    // A phone lists only the stops with something in them, unless asked for all.
    if (!isExpanded) {
        return (
            <div
                className={`mb-2 min-h-12 items-center justify-between gap-3 rounded-xl border border-dashed border-slate-300 bg-white px-3 ${showEmptyStops ? 'flex' : 'hidden md:flex'}`}
                {...dropHandlers}
            >
                <div className="flex min-w-0 items-center gap-2 text-sm">
                    {marker}
                    <span className="truncate text-slate-700">{title}</span>
                </div>
                <button
                    type="button"
                    onClick={() => metaKey && updateBucketMeta(metaKey, { expanded: true })}
                    className="min-h-11 shrink-0 px-2 text-sm font-bold text-indigo-700 hover:text-indigo-900"
                >
                    {__('Add text')}
                </button>
            </div>
        );
    }

    return (
        <section
            aria-label={title}
            className={`mb-4 rounded-xl border p-3 sm:p-4 ${isUnassigned ? 'border-amber-400 bg-amber-50' : fileArray.length === 0 ? 'border-dashed border-slate-300 bg-white' : 'border-slate-200 bg-white'}`}
            {...dropHandlers}
        >
            <div className="mb-3 flex items-center gap-2">
                {marker}
                <h3 className="min-w-0 flex-1 text-base font-bold leading-snug text-slate-800">{title}</h3>
                {fileArray.length > 0 && <span className="shrink-0 text-sm text-slate-600">{sprintf(_n('%d photo', '%d photos', fileArray.length), fileArray.length)}</span>}
                {metaKey && fileArray.length === 0 && (
                    <button type="button" onClick={() => updateBucketMeta(metaKey, { content: '', expanded: false, rating: 0 })} className="min-h-11 shrink-0 px-2 text-sm font-bold text-slate-700 hover:text-slate-900">
                        {__('Remove')}
                    </button>
                )}
            </div>

            {isUnassigned && (
                <p className="mb-3 text-sm text-slate-800">{__('These say neither where nor clearly when they were taken. Press a photo to choose its place, or mark several first.')}</p>
            )}
            {isCustom && clusterByPlaceAndDay(fileArray).length > 1 && (
                <p className="mb-3 text-sm text-slate-600">{sprintf(_n(
                    'These are from %d different place or day, so each becomes its own story. The text below goes with the first.',
                    'These are from %d different places or days, so each becomes its own story. The text below goes with the first.',
                    clusterByPlaceAndDay(fileArray).length
                ), clusterByPlaceAndDay(fileArray).length)}</p>
            )}
            {!isCustom && !isUnassigned && fileArray.length > MAX_STORY_MEDIA && (
                <p className="mb-3 text-sm text-slate-600">{sprintf(
                    /* translators: 1: photos a story holds, 2: number of stories */
                    _n('A story holds %1$d photos, so these become %2$d story.', 'A story holds %1$d photos, so these become %2$d stories.', Math.ceil(fileArray.length / MAX_STORY_MEDIA)),
                    MAX_STORY_MEDIA,
                    Math.ceil(fileArray.length / MAX_STORY_MEDIA)
                )}</p>
            )}

            {fileArray.length > 0 && (
                <div className="grid grid-cols-3 gap-2 custom-scrollbar md:flex md:gap-3 md:overflow-x-auto md:pb-2">
                    {fileArray.map((file) => (
                        <PhotoTile
                            key={file.id}
                            assignFilesToBucket={assignFilesToBucket}
                            endFileHold={endFileHold}
                            file={file}
                            getDraggedFileIds={getDraggedFileIds}
                            isPlacing={placingFiles.includes(file.id)}
                            isSelected={selectedFileIdSet.has(file.id)}
                            isSelecting={selectedFileIdSet.size > 0}
                            onOpen={openPhoto}
                            startFileDrag={startFileDrag}
                            startFileHold={startFileHold}
                            targetVal={targetVal}
                            toggleFileSelection={toggleFileSelection}
                            tourId={tourId}
                            updateFileCaption={updateFileCaption}
                            uploadState={uploadStates[file.id]}
                        />
                    ))}
                </div>
            )}

            {isUnassigned && (
                <button
                    type="button"
                    onClick={() => beginMapAssignment(fileArray.map(f => f.id))}
                    className="mt-3 min-h-12 w-full rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-800 transition-colors hover:bg-slate-100"
                >
                    {sprintf(_n('Place it on the map', 'Place all %d on the map', fileArray.length), fileArray.length)}
                </button>
            )}

            {metaKey && (
                <div className="mt-3 space-y-2">
                    <MentionInput
                        as="textarea"
                        rows={3}
                        placeholder={fileArray.length > 0 ? __('Write about these photos') : __('Write about this stop')}
                        ariaLabel={sprintf(__('Text: %s'), title)}
                        className="block w-full resize-y rounded-lg border border-slate-300 bg-white p-3 text-base text-slate-800 outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"
                        value={meta.content || ''}
                        onChange={(e) => updateBucketMeta(metaKey, { content: e.target.value })}
                        tourId={tourId}
                    />
                    {canUseParticipantVisibility && (
                        <ParticipantsOnlyField visibility={meta.visibility} onChange={(visibility) => updateBucketMeta(metaKey, { visibility })} />
                    )}
                    <MoreOptions set={[meta.rating > 0 && sprintf(__('%s out of 5 stars'), meta.rating)]}>
                        <RatingField value={meta.rating} onChange={(rating) => updateBucketMeta(metaKey, { rating })} />
                    </MoreOptions>
                </div>
            )}
        </section>
    );
});

export const BatchDaySection = React.memo(function BatchDaySection({ group, stats, isOpen, onToggle, buckets, bucketMeta, bucketSectionSharedProps }) {
    const isEmpty = stats.photoCount === 0 && !group.stops.some(stop => {
        const meta = bucketMeta[getMetaKey(stop.id)];
        return meta?.expanded || meta?.rating > 0 || String(meta?.content || '').trim();
    });

    return (
        <section className={`mb-3 ${isEmpty && !bucketSectionSharedProps.showEmptyStops ? 'hidden md:block' : ''}`}>
            <button
                type="button"
                onClick={() => onToggle(group.key, stats.storyDetailCount > 0)}
                className="flex min-h-12 w-full items-center gap-3 rounded-lg px-1 text-left transition-colors hover:bg-slate-100"
                aria-expanded={isOpen}
            >
                <Icon name={isOpen ? 'chevron-down' : 'chevron-right'} className="shrink-0 text-slate-600" />
                <h2 className="min-w-0 flex-1 truncate text-base font-bold text-slate-800">
                    {group.subtitle && <span className="text-indigo-700">{group.subtitle} </span>}
                    {group.title}
                </h2>
                <span className="shrink-0 text-sm text-slate-600">
                    {stats.photoCount > 0
                        ? sprintf(_n('%d photo', '%d photos', stats.photoCount), stats.photoCount)
                        : stats.storyDetailCount > 0
                            ? __('Text only')
                            : sprintf(_n('%d stop', '%d stops', group.stops.length), group.stops.length)}
                </span>
            </button>

            {isOpen && (
                <div className="pt-1">
                    {group.stops.map(stop => (
                        <BatchBucketSection
                            key={stop.id}
                            bucketKey={stop.id}
                            stop={stop}
                            title={stop.title}
                            fileArray={buckets.stops[stop.id]?.files || []}
                            metaValue={bucketMeta[getMetaKey(stop.id)]}
                            {...bucketSectionSharedProps}
                        />
                    ))}
                </div>
            )}
        </section>
    );
});
