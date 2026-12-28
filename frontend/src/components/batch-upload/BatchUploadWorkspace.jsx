import React, { useCallback, useState } from 'react';

import MoreOptions from '../../features/stories/MoreOptions';
import { useMediaQuery } from '../../hooks/useMediaQuery';
import ParticipantAuthorSelect from '../ParticipantAuthorSelect';
import ResponsiveSelect from '../ResponsiveSelect';
import BatchPhotoDialog, { toBucketTarget } from './BatchPhotoDialog';
import { BatchBucketSection, BatchDaySection } from './BatchUploadBuckets';
import BatchUploadMap from './BatchUploadMapFeatures';
import { __, _n, sprintf, withElements } from '../../i18n';

const secondary = 'flex min-h-12 items-center justify-center rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-800 transition-colors hover:bg-slate-100 disabled:text-slate-400';
const NO_STATS = { autoPhotoCount: 0, photoCount: 0, storyDetailCount: 0 };

const formatRadius = (meters) => (meters >= 1000 ? sprintf(__('%s km'), (meters / 1000).toFixed(1)) : sprintf(__('%s m'), meters));

function RadiusField({ className = '', onChange, value }) {
    return (
        <label className={`block text-sm text-slate-800 ${className}`}>
            {withElements(
                /* translators: %s: a distance, such as "500 m" */
                sprintf(__('A photo goes to a stop when it was taken within <strong>%s</strong> of it.'), formatRadius(value)),
                { strong: <strong /> }
            )}
            <input type="range" min="50" max="5000" step="50" value={value} onChange={e => onChange(parseInt(e.target.value, 10))} className="mt-1 h-11 w-full accent-indigo-600" />
        </label>
    );
}

/** The photos arranged by stop. A phone shows the map only while photos are being placed on it. */
export default function BatchUploadWorkspace({
    activeDraftId,
    allStops,
    assignFilesToBucket,
    beginMapAssignment,
    bucketMeta,
    bucketSectionSharedProps,
    buckets,
    canEdit,
    cancelMapAssignment,
    clearBatch,
    dayGroupStats,
    dayOpenOverrides,
    draftTitle,
    fileInputRef,
    finishMapAssignment,
    getDraggedFileIds,
    getStopOptionGroups,
    handleSaveDraft,
    handleUpload,
    hasDraftableWork,
    moveFile,
    overallProgress,
    placeFilesOnMap,
    placingFiles,
    posting,
    processingFiles,
    radiusMeters,
    readyStats,
    savingDraft,
    selectedFileIds,
    selectedMoveFile,
    setAnnotatingFileId,
    setDraftTitle,
    setFiles,
    setRadiusMeters,
    setSelectedFileIds,
    setStoryAuthorUser,
    sidebarWidthPercent,
    startSidebarResize,
    stopDayGroups,
    stopFileCounts,
    stopGroups,
    stopListRef,
    storyAuthorUser,
    toggleDayOpen,
    tourId,
    updateFileCaption,
    uploadStates,
    uploading
}) {
    const [openPhotoId, setOpenPhotoId] = useState(null);
    const closePhoto = useCallback(() => setOpenPhotoId(null), []);
    const [showEmptyStops, setShowEmptyStops] = useState(false);
    const isWide = useMediaQuery('(min-width: 768px)');
    const isPlacing = placingFiles.length > 0;
    const sectionProps = { ...bucketSectionSharedProps, openPhoto: setOpenPhotoId, showEmptyStops };
    const selected = selectedFileIds.length;

    return (
        <div className="ct-batch-workspace relative flex flex-1 flex-col overflow-hidden md:flex-row" style={{ '--ct-sidebar-width': `${sidebarWidthPercent}%` }}>
            {(isWide || isPlacing) && (
                <div inert={posting} className={`ct-batch-map-pane relative z-0 ${isPlacing ? 'cursor-crosshair' : ''}`}>
                    <BatchUploadMap
                        activeFileIds={placingFiles}
                        allStops={allStops}
                        customFiles={buckets.custom.files}
                        fileCounts={stopFileCounts}
                        getDraggedFileIds={getDraggedFileIds}
                        onAssignFiles={assignFilesToBucket}
                        onPlaceFiles={placeFilesOnMap}
                        onPlacementComplete={finishMapAssignment}
                        radiusMeters={radiusMeters}
                        stopGroups={stopGroups}
                    />
                    {isPlacing ? (
                        <div role="status" className="absolute inset-x-3 top-3 z-[1000] flex items-center gap-3 rounded-xl border border-slate-300 bg-white py-2 pl-4 pr-2 shadow-xl">
                            <p className="min-w-0 flex-1 text-base text-slate-800">
                                {sprintf(_n(
                                    'Tap the stop, or the place where the photo was taken.',
                                    'Tap the stop, or the place where the %d photos were taken.',
                                    placingFiles.length
                                ), placingFiles.length)}
                            </p>
                            <button type="button" onClick={cancelMapAssignment} className={secondary}>{__('Cancel')}</button>
                        </div>
                    ) : (
                        <RadiusField className="absolute left-6 top-6 z-[1000] w-72 rounded-xl border border-slate-200 bg-white p-4 shadow-xl" value={radiusMeters} onChange={setRadiusMeters} />
                    )}
                </div>
            )}

            <div
                className="ct-batch-sidebar-resizer absolute bottom-0 top-0 z-30 hidden w-2 -translate-x-1/2 cursor-col-resize bg-transparent transition-colors hover:bg-indigo-400/20 md:block"
                style={{ right: 'calc(var(--ct-sidebar-width) - 1px)' }}
                onPointerDown={startSidebarResize}
                title={__('Drag to make the list wider')}
            >
                <div className="absolute left-1/2 top-1/2 h-16 w-1 -translate-x-1/2 -translate-y-1/2 rounded-full bg-slate-400"></div>
            </div>

            <div className={`ct-batch-sidebar min-h-0 flex-col bg-slate-50 md:relative md:z-10 md:flex md:border-l md:border-slate-200 ${isPlacing ? 'hidden' : 'flex'}`}>
                {selected > 0 && (
                    <div inert={posting} className="flex shrink-0 flex-wrap items-center gap-2 border-b border-slate-200 bg-white p-3">
                        <p className="mr-auto text-sm font-bold text-slate-800">{sprintf(_n('%d chosen', '%d chosen', selected), selected)}</p>
                        <button type="button" onClick={() => setSelectedFileIds([])} className="min-h-11 px-3 text-sm font-bold text-indigo-700">{__('Done')}</button>
                        <div className="grid w-full grid-cols-2 gap-2">
                            <ResponsiveSelect
                                value=""
                                options={getStopOptionGroups(selectedMoveFile, { includeCustom: true, includeUnassigned: true })}
                                title={__('Where were these taken?')}
                                searchPlaceholder={__('Search stops')}
                                buttonLabel={__('Choose a stop')}
                                buttonClassName={`${secondary} w-full`}
                                onChange={(value) => {
                                    if (!value) return;
                                    assignFilesToBucket(selectedFileIds, toBucketTarget(value));
                                    setSelectedFileIds([]);
                                }}
                            />
                            <button type="button" onClick={() => beginMapAssignment(selectedFileIds)} className={secondary}>{__('Choose on the map')}</button>
                        </div>
                    </div>
                )}

                <div ref={stopListRef} inert={posting} className="custom-scrollbar min-h-0 flex-1 overflow-y-auto p-3 sm:p-4">
                    <BatchBucketSection title={__('These need a place')} fileArray={buckets.unassigned.files} bucketKey="unassigned" isUnassigned {...sectionProps} />
                    <BatchBucketSection title={__('Away from the stops')} fileArray={buckets.custom.files} bucketKey="custom" isCustom metaValue={bucketMeta.custom} {...sectionProps} />
                    {stopDayGroups.map(group => {
                        const stats = dayGroupStats[group.key] || NO_STATS;
                        return (
                            <BatchDaySection
                                key={group.key}
                                group={group}
                                stats={stats}
                                isOpen={dayOpenOverrides[group.key] ?? stats.storyDetailCount > 0}
                                onToggle={toggleDayOpen}
                                buckets={buckets}
                                bucketMeta={bucketMeta}
                                bucketSectionSharedProps={sectionProps}
                            />
                        );
                    })}
                    <button type="button" aria-expanded={showEmptyStops} onClick={() => setShowEmptyStops(!showEmptyStops)} className={`${secondary} mb-3 w-full md:hidden`}>
                        {showEmptyStops ? __('Show only stops with photos') : __('Write about another stop')}
                    </button>

                    {!uploading && !savingDraft && (
                        <MoreOptions set={[storyAuthorUser && sprintf(__('Posted as %s'), storyAuthorUser.name)]}>
                            {canEdit && (
                                <ParticipantAuthorSelect tourId={tourId} selectedUser={storyAuthorUser} onChange={setStoryAuthorUser} />
                            )}
                            <label className="block text-sm font-bold text-slate-700">
                                {__('Name of the draft')}
                                <input
                                    type="text"
                                    value={draftTitle}
                                    onChange={(e) => setDraftTitle(e.target.value)}
                                    className="mt-1 min-h-12 w-full rounded-xl border border-slate-300 bg-white px-4 text-base font-normal text-slate-800 outline-none focus:border-indigo-500"
                                />
                            </label>
                            <RadiusField className="md:hidden" value={radiusMeters} onChange={setRadiusMeters} />
                            <button type="button" onClick={clearBatch} className={`${secondary} w-full text-red-700`}>{__('Remove everything')}</button>
                        </MoreOptions>
                    )}
                </div>

                <div className="shrink-0 border-t border-slate-200 bg-white p-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] sm:p-4">
                    {uploading || savingDraft ? (
                        <div>
                            <div className="mb-2 flex justify-between text-sm font-bold text-slate-800">
                                <span>{savingDraft ? __('Saving the draft...') : posting ? __('Posting your stories...') : __('Uploading...')}</span>
                                {!posting && <span>{overallProgress}%</span>}
                            </div>
                            <div role="progressbar" aria-label={__('Upload')} aria-valuenow={overallProgress} aria-valuemin={0} aria-valuemax={100} className="h-3 w-full overflow-hidden rounded-full bg-slate-200">
                                <div className="h-full bg-indigo-600 transition-all duration-300 ease-out" style={{ width: `${overallProgress}%` }}></div>
                            </div>
                        </div>
                    ) : (
                        <div className="space-y-2">
                            <button
                                type="button"
                                onClick={handleUpload}
                                disabled={readyStats.readyStoryCount === 0 || processingFiles}
                                className="min-h-12 w-full rounded-lg bg-indigo-600 px-4 text-base font-bold text-white transition-colors hover:bg-indigo-700 disabled:bg-slate-200 disabled:text-slate-600"
                            >
                                {processingFiles
                                    ? __('Reading your photos...')
                                    : sprintf(
                                        /* translators: 1: number of stories, such as "2 stories", 2: number of photos */
                                        __('Post %1$s (%2$s)'),
                                        sprintf(_n('%d story', '%d stories', readyStats.readyStoryCount), readyStats.readyStoryCount),
                                        sprintf(_n('%d photo', '%d photos', readyStats.readyPhotoCount), readyStats.readyPhotoCount)
                                    )}
                            </button>
                            <div className="grid grid-cols-2 gap-2">
                                <button type="button" onClick={() => fileInputRef.current.click()} disabled={processingFiles} className={secondary}>{__('Add photos')}</button>
                                <button type="button" onClick={handleSaveDraft} disabled={!hasDraftableWork || processingFiles} className={secondary}>{activeDraftId ? __('Save changes') : __('Save as draft')}</button>
                            </div>
                        </div>
                    )}
                </div>
            </div>

            {openPhotoId && !posting && (
                <BatchPhotoDialog
                    allStops={allStops}
                    assignFilesToBucket={assignFilesToBucket}
                    beginMapAssignment={beginMapAssignment}
                    buckets={buckets}
                    fileId={openPhotoId}
                    getStopOptionGroups={getStopOptionGroups}
                    moveFile={moveFile}
                    onAnnotate={setAnnotatingFileId}
                    onClose={closePhoto}
                    setFiles={setFiles}
                    tourId={tourId}
                    updateFileCaption={updateFileCaption}
                    uploadStates={uploadStates}
                />
            )}
        </div>
    );
}
