import React, { useState, useEffect, useRef, useMemo, useCallback, useReducer } from 'react';
import { useTourStore } from '../store/tourStore';
import { useToast } from '../context/ToastContext';
import { checkPictureSize, checkUploadFile, isVideoFile, MAX_BATCH_FILES } from '../utils/uploadUtil';
import { convertHeicToJpeg, getHeicConversionErrorMessage, IMAGE_VIDEO_ACCEPT, isHeicFile } from '../utils/heicUtils';
import { apiDelete, apiPost } from '../api/client';
import ImageAnnotator from './ImageAnnotator';
import { hasAnnotations } from './AnnotationOverlay';
import { extractMediaMetadata } from '../utils/mediaMetadata';
import Icon from './Icon';
import BatchUploadSourceStep from './batch-upload/BatchUploadSourceStep';
import BatchUploadWorkspace from './batch-upload/BatchUploadWorkspace';
import BatchUploadStatus from './batch-upload/BatchUploadStatus';
import useBatchDraft from './batch-upload/useBatchDraft';
import useBatchUploads from './batch-upload/useBatchUploads';
import useLeaveGuard from './batch-upload/useLeaveGuard';
import { createAnnotationSource, readPicture } from './batch-upload/imageSources';
import { forgetUploads } from './batch-upload/uploadCache';
import { submitBatch } from './batch-upload/submitBatch';
import {
    batchUploadReducer,
    initialBatchUploadWorkflow
} from './batch-upload/batchUploadReducer';
import {
    buildBatchBuckets,
    buildBatchStopDayGroups,
    buildBatchStopOptionGroups,
    buildBatchStopSchedule,
    buildCoordinateStopGroups,
    clearPostedText,
    describeMixedVisibility,
    getBatchDayGroupStats,
    getBatchReadyStats,
    getBatchStopFileCounts,
    getDefaultBucketMeta,
    getFingerprint,
    hasFileCoordinates,
    isMissingFile,
    listPublicParts,
    planStories,
    storedBytes
} from './batch-upload/batchUploadModel';
import { __, _n, sprintf } from '../i18n';

const MAX_ANNOTATION_BYTES = 32 * 1024;

const countStories = (count) => sprintf(_n('%d story', '%d stories', count), count);

export default function BatchUploadWizard() {
    const showBatchWizard = useTourStore(state => state.showBatchWizard);
    const setShowBatchWizard = useTourStore(state => state.setShowBatchWizard);
    const allStops = useTourStore(state => state.allStops);
    const itinerary = useTourStore(state => state.itinerary);
    const tourDetails = useTourStore(state => state.tourDetails);
    const tourId = useTourStore(state => state.tourId);
    const canEdit = useTourStore(state => state.canEdit);
    const isParticipant = useTourStore(state => state.isParticipant);
    const batchDraftToResume = useTourStore(state => state.batchDraftToResume);
    const setBatchDraftToResume = useTourStore(state => state.setBatchDraftToResume);
    const handleStoryAdded = useTourStore(state => state.handleStoryAdded);
    const { addToast, confirmAction } = useToast();
    const [files, setFilesState] = useState([]);
    // Always current, also between a change and the next render, so that
    // nothing running in the background works from an old list.
    const filesRef = useRef(files);
    const setFiles = useCallback(update => {
        filesRef.current = typeof update === 'function' ? update(filesRef.current) : update;
        setFilesState(filesRef.current);
    }, []);
    const [rejected, setRejected] = useState([]);
    const [posting, setPosting] = useState(false);
    const lastActionRef = useRef('post');
    const [radiusMeters, setRadiusMeters] = useState(500);
    const [sidebarWidthPercent, setSidebarWidthPercent] = useState(40);
    const [workflow, dispatchWorkflow] = useReducer(
        batchUploadReducer,
        initialBatchUploadWorkflow
    );
    const uploading = workflow.phase === 'uploading';
    const processingFiles = workflow.phase === 'processing';
    const overallProgress = workflow.progress;
    const setUploading = useCallback(value => {
        dispatchWorkflow({
            type: value ? 'upload-started' : 'upload-finished'
        });
    }, []);
    const setProcessingFiles = useCallback(value => {
        dispatchWorkflow({
            type: value ? 'processing-started' : 'processing-finished'
        });
    }, []);
    const setOverallProgress = useCallback(progress => {
        dispatchWorkflow({ type: 'progress-changed', progress });
    }, []);
    
    // State for map-click assignment
    const [placingFiles, setPlacingFiles] = useState([]); // Array of file IDs currently being placed
    const [selectedFileIds, setSelectedFileIds] = useState([]);
    const [bucketMeta, setBucketMeta] = useState({});
    const [dayOpenOverrides, setDayOpenOverrides] = useState({});
    const [annotatingFileId, setAnnotatingFileId] = useState(null);
    
    const fileInputRef = useRef(null);
    const stopListRef = useRef(null);
    const dragWheelScrollRef = useRef(false);
    const resizingSidebarRef = useRef(false);
    const canUseParticipantVisibility = canEdit || isParticipant;

    const tourTimeZone = tourDetails?.timezone || 'UTC';
    const { uploadStates, uploadFiles, cancelUploads, clearUploadStates } = useBatchUploads({
        filesRef,
        setFiles,
        setProgress: setOverallProgress,
        tourId,
        tourTimeZone
    });

    const {
        activeDraftId,
        availableDrafts,
        draftTitle,
        handleClose,
        handleDeleteDraft,
        handleSaveDraft,
        hasDraftableWork,
        hasUnsavedDraftChanges,
        loadDraft,
        loadingDrafts,
        openingDraft,
        refreshDrafts,
        resetDraft,
        savingDraft,
        setDraftTitle,
        setStoryAuthorUser,
        storyAuthorUser,
        updateDraft
    } = useBatchDraft({
        addToast,
        batchDraftToResume,
        bucketMeta,
        confirmAction,
        files,
        filesRef,
        lastActionRef,
        radiusMeters,
        setAnnotatingFileId,
        setBatchDraftToResume,
        setBucketMeta,
        setDayOpenOverrides,
        setFiles,
        setOverallProgress,
        setPlacingFiles,
        setRadiusMeters,
        setSelectedFileIds,
        setShowBatchWizard,
        showBatchWizard,
        tourId,
        uploadFiles,
        uploading
    });

    useEffect(() => {
        const existingIds = new Set(files.map(file => file.id));
        setSelectedFileIds(prev => prev.filter(id => existingIds.has(id)));
        if (annotatingFileId && !existingIds.has(annotatingFileId)) setAnnotatingFileId(null);
    }, [files, annotatingFileId]);

    useEffect(() => {
        const stopDragScroll = () => { dragWheelScrollRef.current = false; };
        const handleWheel = (event) => {
            if (!dragWheelScrollRef.current || !stopListRef.current) return;
            event.preventDefault();
            stopListRef.current.scrollTop += event.deltaY;
        };

        window.addEventListener('wheel', handleWheel, { passive: false, capture: true });
        window.addEventListener('pointerup', stopDragScroll, true);
        window.addEventListener('mouseup', stopDragScroll, true);
        window.addEventListener('dragend', stopDragScroll, true);
        return () => {
            window.removeEventListener('wheel', handleWheel, true);
            window.removeEventListener('pointerup', stopDragScroll, true);
            window.removeEventListener('mouseup', stopDragScroll, true);
            window.removeEventListener('dragend', stopDragScroll, true);
        };
    }, []);

    useEffect(() => {
        const handlePointerMove = (event) => {
            if (!resizingSidebarRef.current) return;
            const next = ((window.innerWidth - event.clientX) / Math.max(window.innerWidth, 1)) * 100;
            setSidebarWidthPercent(Math.min(60, Math.max(28, next)));
        };
        const stopResize = () => { resizingSidebarRef.current = false; };

        window.addEventListener('pointermove', handlePointerMove);
        window.addEventListener('pointerup', stopResize);
        window.addEventListener('pointercancel', stopResize);
        return () => {
            window.removeEventListener('pointermove', handlePointerMove);
            window.removeEventListener('pointerup', stopResize);
            window.removeEventListener('pointercancel', stopResize);
        };
    }, []);

    useEffect(() => {
        const timer = setTimeout(() => window.dispatchEvent(new Event('resize')), 0);
        return () => clearTimeout(timer);
    }, [sidebarWidthPercent]);

    const startSidebarResize = (event) => {
        event.preventDefault();
        resizingSidebarRef.current = true;
    };

    const handleFilesAdded = async (e) => {
        e.preventDefault?.();
        const newFiles = Array.from(e.target?.files || e.dataTransfer?.files || []);
        if (fileInputRef.current) fileInputRef.current.value = '';
        if (!newFiles.length || uploading || savingDraft || openingDraft || processingFiles) return;
        setProcessingFiles(true);
        setRejected([]);

        const refused = [];
        const reject = (file, reason) => refused.push({ name: file.name, reason });
        let convertedCount = 0;

        try {
            for (const originalFile of newFiles) {
                const fingerprint = getFingerprint(originalFile);
                const known = filesRef.current.find(file => file.fingerprint === fingerprint);
                if (known && !isMissingFile(known)) {
                    reject(originalFile, __('Already added.'));
                    continue;
                }
                if (!known && filesRef.current.length >= MAX_BATCH_FILES) {
                    reject(originalFile, sprintf(_n(
                        'A batch holds %d file. Post these first, then add this one.',
                        'A batch holds %d files. Post these first, then add this one.',
                        MAX_BATCH_FILES
                    ), MAX_BATCH_FILES));
                    continue;
                }

                let file = originalFile;
                let picture = null;
                const metadata = await extractMediaMetadata(originalFile, tourTimeZone);
                try {
                    file = await convertHeicToJpeg(originalFile);
                    if (file !== originalFile && isHeicFile(originalFile)) convertedCount++;
                } catch (err) {
                    console.error('HEIC conversion failed', err);
                    reject(originalFile, err.message || getHeicConversionErrorMessage(originalFile));
                    continue;
                }

                const isVideo = isVideoFile(file);
                let problem = checkUploadFile(file);
                if (!problem && !isVideo) {
                    try {
                        picture = await readPicture(file);
                        problem = checkPictureSize(picture);
                    } catch (err) {
                        problem = err.message;
                    }
                }
                if (problem) {
                    reject(originalFile, problem);
                    continue;
                }

                const content = {
                    file,
                    name: file.name,
                    fingerprint,
                    objectUrl: picture?.thumbnail || '',
                    isVideo
                };
                // A photo a draft lost keeps its caption and place when added again.
                setFiles(prev => known
                    ? prev.map(item => item.id === known.id ? { ...item, ...content } : item)
                    : [...prev, {
                        ...content,
                        id: Math.random().toString(36).substring(2),
                        lat: metadata.lat,
                        lng: metadata.lng,
                        capturedDate: metadata.capturedDate,
                        capturedMinutes: metadata.capturedMinutes,
                        captureCandidates: metadata.captureCandidates,
                        orientation: metadata.orientation,
                        manualStopId: null,
                        caption: '',
                        annotations: null
                    }]);
            }

            clearUploadStates();
            if (convertedCount > 0) {
                addToast(sprintf(_n(
                    '%d HEIC photo was converted to JPEG before upload.',
                    '%d HEIC photos were converted to JPEG before upload.',
                    convertedCount
                ), convertedCount), 'info');
            }
        } finally {
            setRejected(refused);
            setProcessingFiles(false);
        }
    };

    const stopSchedule = useMemo(
        () => buildBatchStopSchedule(itinerary),
        [itinerary]
    );

    const getStopOptionGroups = useCallback(
        (file = null, options = {}) => buildBatchStopOptionGroups({
            file,
            allStops,
            stopSchedule,
            ...options
        }),
        [allStops, stopSchedule]
    );

    const buckets = useMemo(
        () => buildBatchBuckets({
            files,
            allStops,
            radiusMeters,
            stopSchedule
        }),
        [files, allStops, radiusMeters, stopSchedule]
    );
    const stopGroups = useMemo(
        () => buildCoordinateStopGroups(allStops),
        [allStops]
    );
    const stopDayGroups = useMemo(
        () => buildBatchStopDayGroups({ allStops, itinerary }),
        [allStops, itinerary]
    );
    const stopFileCounts = useMemo(
        () => getBatchStopFileCounts(buckets),
        [buckets]
    );
    const dayGroupStats = useMemo(
        () => getBatchDayGroupStats({
            stopDayGroups,
            buckets,
            bucketMeta
        }),
        [stopDayGroups, buckets, bucketMeta]
    );
    const selectedFileIdSet = useMemo(
        () => new Set(selectedFileIds),
        [selectedFileIds]
    );
    const selectedMoveFile = useMemo(
        () => selectedFileIds.length === 1
            ? files.find(file => file.id === selectedFileIds[0])
            : null,
        [files, selectedFileIds]
    );
    const readyStats = useMemo(
        () => getBatchReadyStats({ buckets, bucketMeta }),
        [buckets, bucketMeta]
    );

    const getDraggedFileIds = useCallback((event) => {
        const raw = event.dataTransfer?.getData('application/x-ct-file-ids');
        if (raw) {
            try {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) return parsed.filter(Boolean);
            } catch (e) {}
        }

        const fallback = event.dataTransfer?.getData('text/plain');
        return fallback ? [fallback] : [];
    }, []);

    const assignFilesToBucket = useCallback((fileIds, targetVal, beforeFileId = null) => {
        const chosen = new Set((fileIds || []).filter(Boolean));
        // A photo that does not say where it was taken needs a point on the map first.
        const unplaced = targetVal === 0
            ? filesRef.current.filter(file => chosen.has(file.id) && !hasFileCoordinates(file)).map(file => file.id)
            : [];
        if (unplaced.length) setPlacingFiles(unplaced);
        const ids = [...chosen].filter(id => !unplaced.includes(id));
        if (!ids.length) return;

        setFiles(prev => {
            const movingSet = new Set(ids);

            if (beforeFileId && !movingSet.has(beforeFileId)) {
                const moving = [];
                const remaining = [];
                prev.forEach(file => {
                    if (movingSet.has(file.id)) moving.push({ ...file, manualStopId: targetVal });
                    else remaining.push(file);
                });

                const insertAt = remaining.findIndex(file => file.id === beforeFileId);
                if (insertAt === -1) return prev.map(file => movingSet.has(file.id) ? { ...file, manualStopId: targetVal } : file);
                remaining.splice(insertAt, 0, ...moving);
                return remaining;
            }

            return prev.map(file => movingSet.has(file.id) ? { ...file, manualStopId: targetVal } : file);
        });
    }, [setFiles]);

    const updateBucketMeta = useCallback((metaKey, patch) => {
        setBucketMeta(prev => ({
            ...prev,
            [metaKey]: { ...getDefaultBucketMeta(), ...(prev[metaKey] || {}), ...patch }
        }));
    }, []);

    const toggleFileSelection = useCallback((fileId) => {
        setSelectedFileIds(prev => prev.includes(fileId) ? prev.filter(id => id !== fileId) : [...prev, fileId]);
    }, []);

    const beginMapAssignment = useCallback((fileIds) => {
        const nextIds = Array.from(new Set((fileIds || []).filter(Boolean)));
        if (!nextIds.length) return;
        setPlacingFiles(nextIds);
    }, []);

    const finishMapAssignment = useCallback(() => {
        setPlacingFiles([]);
        setSelectedFileIds([]);
    }, []);

    const cancelMapAssignment = useCallback(() => setPlacingFiles([]), []);

    const startFileDrag = useCallback((event, fileId) => {
        dragWheelScrollRef.current = true;
        const ids = selectedFileIdSet.has(fileId) ? selectedFileIds.filter(Boolean) : [fileId];
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('application/x-ct-file-ids', JSON.stringify(ids));
        event.dataTransfer.setData('text/plain', ids[0]);
    }, [selectedFileIdSet, selectedFileIds]);

    const startFileHold = useCallback(() => {
        dragWheelScrollRef.current = true;
    }, []);

    const endFileHold = useCallback(() => {
        dragWheelScrollRef.current = false;
    }, []);

    const updateFileCaption = useCallback((id, caption) => {
        setFiles(prev => prev.map(f => f.id === id ? { ...f, caption } : f));
    }, [setFiles]);

    const moveFile = useCallback((fileId, dir, bucketFiles) => {
        const idx = bucketFiles.findIndex(f => f.id === fileId);
        if (idx === -1 || idx + dir < 0 || idx + dir >= bucketFiles.length) return;
        const targetId = bucketFiles[idx + dir].id;
        setFiles(prev => {
            const arr = [...prev];
            const i1 = arr.findIndex(f => f.id === fileId);
            const i2 = arr.findIndex(f => f.id === targetId);
            const temp = arr[i1];
            arr[i1] = arr[i2];
            arr[i2] = temp;
            return arr;
        });
    }, [setFiles]);

    const placeFilesOnMap = useCallback((fileIds, latlng) => {
        setFiles(prev => prev.map(f => fileIds.includes(f.id) ? { ...f, lat: latlng.lat, lng: latlng.lng, manualStopId: null } : f));
    }, [setFiles]);

    const toggleDayOpen = useCallback((dayKey, defaultOpen) => {
        setDayOpenOverrides(prev => ({
            ...prev,
            [dayKey]: !(prev[dayKey] ?? defaultOpen)
        }));
    }, []);

    const failedUploadsMessage = (count, cancelled) => cancelled
        ? __('Upload cancelled. Nothing was posted.')
        : sprintf(_n(
            '%d file did not upload. Nothing was posted. Press "Try again".',
            '%d files did not upload. Nothing was posted. Press "Try again".',
            count
        ), count);

    const arrangedStories = () => planStories({
        buckets: buildBatchBuckets({ files: filesRef.current, allStops, radiusMeters, stopSchedule }),
        bucketMeta
    });

    // Text and captions can be edited while photos upload; these hold the latest.
    const arrangedStoriesRef = useRef(arrangedStories);
    arrangedStoriesRef.current = arrangedStories;
    const bucketMetaRef = useRef(bucketMeta);
    bucketMetaRef.current = bucketMeta;

    const postBatches = (batches) => {
        setPosting(true);
        return apiPost(`tours/${tourId}/batch-stories`, {
            batches,
            ...(storyAuthorUser?.id ? { author_user_id: storyAuthorUser.id } : {})
        });
    };

    const removePosted = ({ fileIds, metaKeys }) => {
        const sent = new Set(fileIds);
        forgetUploads(tourId, filesRef.current.filter(file => sent.has(file.id)).map(file => file.fingerprint));
        setFiles(prev => prev.filter(file => !sent.has(file.id)));
        setBucketMeta(prev => clearPostedText(prev, metaKeys));
    };

    const handleUpload = async () => {
        lastActionRef.current = 'post';
        const waiting = buckets.unassigned.files.length;
        if (waiting > 0 && !(await confirmAction(
            sprintf(_n(
                '%d file still needs a place and will not be posted now. It stays here. Post the rest?',
                '%d files still need a place and will not be posted now. They stay here. Post the rest?',
                waiting
            ), waiting),
            __('Post without them'), __('Post the rest')
        ))) return;

        const agreed = new Set();
        const approveVisibility = async () => {
            const stories = arrangedStoriesRef.current();
            const message = describeMixedVisibility(stories, bucketMetaRef.current);
            const parts = listPublicParts(stories);
            if (!message || parts.every(part => agreed.has(part))) return true;
            if (!(await confirmAction(message, __('Who will see your stories'), __('Post')))) return false;
            parts.forEach(part => agreed.add(part));
            return true;
        };

        setUploading(true);
        setOverallProgress(0);
        let wakeLock = null;
        try {
            // A sleeping phone stops uploading.
            wakeLock = await navigator.wakeLock?.request('screen').catch(() => null);
            const { photos, stories, failed, cancelled, declined, error } = await submitBatch({
                getStories: () => arrangedStoriesRef.current(),
                approve: approveVisibility,
                upload: uploadFiles,
                post: postBatches,
                onPosted: removePosted
            });
            if (declined) return;
            if (failed || cancelled) {
                await updateDraft();
                addToast(failedUploadsMessage(failed, cancelled), 'error');
                return;
            }

            if (stories) handleStoryAdded();
            if (error) {
                if (stories) await updateDraft();
                // Without a clear refusal, some of it may have been saved.
                const reason = error.status >= 400 && error.status < 500
                    ? error.message
                    : __('The site did not confirm this, so check the tour before you try again.');
                const outcome = stories
                    ? sprintf(_n('Posted %d story, but not the rest.', 'Posted %d stories, but not the rest.', stories), stories)
                    : __('The stories were not posted.');
                addToast(`${outcome} ${reason}`, 'error');
                return;
            }

            // Everything was taken away while it uploaded. A saved draft stays.
            if (!stories) {
                addToast(__('There was nothing left to post.'), 'info');
                return;
            }

            const posted = photos
                /* translators: 1: number of photos, such as "3 photos", 2: number of stories */
                ? sprintf(__('Posted %1$s in %2$s.'), sprintf(_n('%d photo', '%d photos', photos), photos), countStories(stories))
                : sprintf(_n('Posted %d story.', 'Posted %d stories.', stories), stories);
            const left = filesRef.current.length;
            if (left > 0) {
                await updateDraft();
                addToast(`${posted} ${sprintf(_n('%d file still needs a place.', '%d files still need a place.', left), left)}`, 'info');
                return;
            }
            if (activeDraftId) {
                try {
                    await apiDelete(`story-drafts/${activeDraftId}`);
                    await refreshDrafts();
                } catch {
                    addToast(__('Posted, but the saved draft could not be deleted. Delete it so the photos are not posted twice.'), 'error');
                }
            }
            addToast(posted, 'success');
            resetDraft();
            setShowBatchWizard(false);
        } finally {
            wakeLock?.release().catch(() => {});
            setPosting(false);
            setUploading(false);
        }
    };

    const retryFailed = () => (lastActionRef.current === 'save' ? handleSaveDraft() : handleUpload());

    const bucketSectionSharedProps = useMemo(() => ({
        selectedFileIdSet,
        placingFiles,
        tourId,
        canUseParticipantVisibility,
        getDraggedFileIds,
        assignFilesToBucket,
        endFileHold,
        updateBucketMeta,
        beginMapAssignment,
        startFileDrag,
        startFileHold,
        toggleFileSelection,
        updateFileCaption,
        uploadStates
    }), [
        selectedFileIdSet,
        placingFiles,
        tourId,
        canUseParticipantVisibility,
        getDraggedFileIds,
        assignFilesToBucket,
        endFileHold,
        updateBucketMeta,
        beginMapAssignment,
        startFileDrag,
        startFileHold,
        toggleFileSelection,
        updateFileCaption,
        uploadStates
    ]);

    const clearBatch = useCallback(async () => {
        if (!(await confirmAction(__('All photos and texts on this screen will be removed.'), __('Remove everything?'), __('Remove')))) return;
        setFiles([]);
        setSelectedFileIds([]);
        setBucketMeta({});
        setDayOpenOverrides({});
        setAnnotatingFileId(null);
        setRejected([]);
        clearUploadStates();
        resetDraft();
    }, [clearUploadStates, confirmAction, resetDraft, setFiles]);

    const busy = uploading || savingDraft || processingFiles;

    useLeaveGuard({
        active: showBatchWizard,
        unsaved: busy || hasUnsavedDraftChanges,
        onBack: () => { if (!busy) handleClose(); },
        onFiles: files_ => handleFilesAdded({ target: { files: files_ } })
    });

    const [annotationSource, setAnnotationSource] = useState(null);
    useEffect(() => {
        if (!annotatingFileId) return undefined;
        const file = filesRef.current.find(item => item.id === annotatingFileId);
        if (!file) return undefined;
        let url = null;
        let stale = false;
        createAnnotationSource(file).then(created => {
            url = created;
            if (stale) URL.revokeObjectURL(url);
            else setAnnotationSource({ id: annotatingFileId, url });
        }).catch(error => {
            if (stale) return;
            addToast(error.message, 'error');
            setAnnotatingFileId(null);
        });
        return () => {
            stale = true;
            if (url) URL.revokeObjectURL(url);
            setAnnotationSource(null);
        };
    }, [annotatingFileId, addToast]);

    if (!showBatchWizard) return null;

    const annotatingFile = files.find(file => file.id === annotatingFileId);

    return (
        <div className="fixed inset-0 z-[1000000] flex h-screen h-[100dvh] w-screen flex-col overflow-hidden bg-white">
            <div className="relative z-20 flex shrink-0 items-center justify-between gap-3 border-b border-slate-200 bg-white py-1 pl-4 pr-1 sm:py-2 sm:pl-6 sm:pr-3">
                <h2 className="text-lg font-bold text-slate-800 sm:text-xl">{__('Add many photos')}</h2>
                <button type="button" onClick={handleClose} disabled={busy} aria-label={__('Close')} title={__('Close')} className="flex h-12 w-12 items-center justify-center rounded-full text-slate-700 transition-colors hover:bg-slate-100 disabled:text-slate-400"><Icon name="xmark" className="text-xl" /></button>
            </div>

            <input type="file" multiple accept={IMAGE_VIDEO_ACCEPT} className="hidden" ref={fileInputRef} onChange={handleFilesAdded} />

            <BatchUploadStatus
                files={files}
                uploadStates={uploadStates}
                rejected={rejected}
                busy={uploading || savingDraft}
                canCancel={(uploading && !posting) || savingDraft}
                onCancel={cancelUploads}
                onRetry={retryFailed}
                onDismissRejected={() => setRejected([])}
            />

            {files.length === 0 && !hasDraftableWork ? (
                <BatchUploadSourceStep
                    availableDrafts={availableDrafts}
                    fileInputRef={fileInputRef}
                    handleDeleteDraft={handleDeleteDraft}
                    loadDraft={loadDraft}
                    loadingDrafts={loadingDrafts}
                    openingDraft={openingDraft}
                    processingFiles={processingFiles}
                />
            ) : (
                <BatchUploadWorkspace
                    activeDraftId={activeDraftId}
                    allStops={allStops}
                    assignFilesToBucket={assignFilesToBucket}
                    beginMapAssignment={beginMapAssignment}
                    bucketMeta={bucketMeta}
                    bucketSectionSharedProps={bucketSectionSharedProps}
                    buckets={buckets}
                    canEdit={canEdit}
                    cancelMapAssignment={cancelMapAssignment}
                    clearBatch={clearBatch}
                    dayGroupStats={dayGroupStats}
                    dayOpenOverrides={dayOpenOverrides}
                    draftTitle={draftTitle}
                    fileInputRef={fileInputRef}
                    finishMapAssignment={finishMapAssignment}
                    getDraggedFileIds={getDraggedFileIds}
                    getStopOptionGroups={getStopOptionGroups}
                    handleSaveDraft={handleSaveDraft}
                    handleUpload={handleUpload}
                    hasDraftableWork={hasDraftableWork}
                    moveFile={moveFile}
                    overallProgress={overallProgress}
                    placeFilesOnMap={placeFilesOnMap}
                    placingFiles={placingFiles}
                    posting={posting}
                    processingFiles={processingFiles}
                    radiusMeters={radiusMeters}
                    readyStats={readyStats}
                    savingDraft={savingDraft}
                    selectedFileIds={selectedFileIds}
                    selectedMoveFile={selectedMoveFile}
                    setAnnotatingFileId={setAnnotatingFileId}
                    setDraftTitle={setDraftTitle}
                    setFiles={setFiles}
                    setRadiusMeters={setRadiusMeters}
                    setSelectedFileIds={setSelectedFileIds}
                    setStoryAuthorUser={setStoryAuthorUser}
                    sidebarWidthPercent={sidebarWidthPercent}
                    startSidebarResize={startSidebarResize}
                    stopDayGroups={stopDayGroups}
                    stopFileCounts={stopFileCounts}
                    stopGroups={stopGroups}
                    stopListRef={stopListRef}
                    storyAuthorUser={storyAuthorUser}
                    toggleDayOpen={toggleDayOpen}
                    tourId={tourId}
                    updateFileCaption={updateFileCaption}
                    uploadStates={uploadStates}
                    uploading={uploading}
                />
            )}

            {annotatingFile && !annotatingFile.isVideo && annotationSource?.id === annotatingFile.id && (
                <ImageAnnotator
                    imageUrl={annotationSource.url}
                    initialAnnotations={annotatingFile.annotations}
                    onSave={(annotations) => {
                        if (storedBytes(annotations) > MAX_ANNOTATION_BYTES) {
                            addToast(__('This drawing is too detailed to save. Undo some strokes and save again.'), 'error');
                            return;
                        }
                        setFiles(prev => prev.map(file => file.id === annotatingFile.id ? { ...file, annotations: hasAnnotations(annotations) ? annotations : null } : file));
                        setAnnotatingFileId(null);
                    }}
                    onCancel={() => setAnnotatingFileId(null)}
                />
            )}
        </div>
    );
}
