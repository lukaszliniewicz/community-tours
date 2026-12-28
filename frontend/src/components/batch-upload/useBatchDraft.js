import {
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState
} from 'react';
import {
    apiDelete,
    apiGet,
    apiPost,
    apiPut
} from '../../api/client';
import { useTourStore } from '../../store/tourStore';
import { formatDate } from '../../utils/dayDate';
import {
    getDraftSignature,
    hydrateDraftFile,
    serializeDraftFiles
} from './batchUploadModel';
import { __, _n, sprintf } from '../../i18n';

export default function useBatchDraft({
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
}) {
    const [savingDraft, setSavingDraft] = useState(false);
    const [loadingDrafts, setLoadingDrafts] = useState(false);
    const [openingDraft, setOpeningDraft] = useState(false);
    const closingRef = useRef(false);
    const [availableDrafts, setAvailableDrafts] = useState([]);
    const [activeDraftId, setActiveDraftId] = useState(null);
    const [draftTitle, setDraftTitle] = useState('');
    const [storyAuthorUser, setStoryAuthorUser] = useState(null);
    const [
        lastSavedDraftSignature,
        setLastSavedDraftSignature
    ] = useState('');

    const hasDraftableWork = useMemo(() => {
        if (files.length > 0) return true;
        return Object.values(bucketMeta).some(
            meta => String(meta?.content || '').trim()
                || Number(meta?.rating || 0) > 0
        );
    }, [files, bucketMeta]);

    const currentDraftSignature = useMemo(
        () => getDraftSignature({
            title: draftTitle,
            radiusMeters,
            bucketMeta,
            files,
            authorUser: storyAuthorUser
        }),
        [
            draftTitle,
            radiusMeters,
            bucketMeta,
            files,
            storyAuthorUser
        ]
    );
    const hasUnsavedDraftChanges = hasDraftableWork
        && currentDraftSignature !== lastSavedDraftSignature;

    const refreshDrafts = useCallback(async () => {
        if (!tourId) return [];
        setLoadingDrafts(true);
        try {
            const result = await apiGet(`tours/${tourId}/story-drafts`);
            const drafts = Array.isArray(result) ? result : [];
            setAvailableDrafts(drafts);
            useTourStore.setState({ storyDrafts: drafts });
            return drafts;
        } catch {
            return [];
        } finally {
            setLoadingDrafts(false);
        }
    }, [tourId]);

    const loadDraft = useCallback(async draftId => {
        if (!draftId) return;
        setOpeningDraft(true);
        try {
            const draft = await apiGet(`story-drafts/${draftId}`);
            const state = draft?.state || {};
            const hydratedFiles = Array.isArray(state.files)
                ? state.files.map(hydrateDraftFile)
                : [];
            const nextBucketMeta = state.bucketMeta
                && typeof state.bucketMeta === 'object'
                ? state.bucketMeta
                : {};
            const nextAuthorUser = state.authorUser?.id
                ? state.authorUser
                : null;
            const nextRadiusMeters = parseInt(state.radiusMeters, 10) || 500;
            const nextTitle = draft.title || '';

            setActiveDraftId(draft.id);
            setDraftTitle(nextTitle);
            setRadiusMeters(nextRadiusMeters);
            setBucketMeta(nextBucketMeta);
            setStoryAuthorUser(nextAuthorUser);
            setFiles(hydratedFiles);
            setLastSavedDraftSignature(getDraftSignature({
                title: nextTitle,
                radiusMeters: nextRadiusMeters,
                bucketMeta: nextBucketMeta,
                files: hydratedFiles,
                authorUser: nextAuthorUser
            }));
            setSelectedFileIds([]);
            setPlacingFiles([]);
            setDayOpenOverrides({});
            setAnnotatingFileId(null);
                    } catch {
            addToast(__('The draft could not be opened.'), 'error');
        } finally {
            setOpeningDraft(false);
            setBatchDraftToResume(null);
        }
    }, [
        addToast,
        setAnnotatingFileId,
        setBatchDraftToResume,
        setBucketMeta,
        setDayOpenOverrides,
        setFiles,
            setPlacingFiles,
        setRadiusMeters,
        setSelectedFileIds
    ]);

    useEffect(() => {
        if (!showBatchWizard) return;
        refreshDrafts();
    }, [showBatchWizard, refreshDrafts]);

    useEffect(() => {
        if (!showBatchWizard || !batchDraftToResume) return;
        loadDraft(batchDraftToResume);
    }, [showBatchWizard, batchDraftToResume, loadDraft]);

    // The draft as it is now, for saving after uploads that took a while.
    const latestRef = useRef({});
    latestRef.current = { activeDraftId, draftTitle, radiusMeters, bucketMeta, storyAuthorUser };

    const writeDraft = useCallback(async () => {
        const latest = latestRef.current;
        const title = latest.draftTitle
            || sprintf(__('Photos of %s'), formatDate(new Date()));
        const author = latest.storyAuthorUser;
        const snapshot = {
            title,
            radiusMeters: latest.radiusMeters,
            bucketMeta: latest.bucketMeta,
            files: filesRef.current,
            authorUser: author
        };
        const payload = {
            title,
            state: {
                version: 1,
                radiusMeters: snapshot.radiusMeters,
                bucketMeta: snapshot.bucketMeta,
                authorUser: author
                    ? { id: author.id, username: author.username, name: author.name, avatar: author.avatar }
                    : null,
                files: serializeDraftFiles(snapshot.files)
            }
        };
        const saved = latest.activeDraftId
            ? await apiPut(`story-drafts/${latest.activeDraftId}`, payload)
            : await apiPost(`tours/${tourId}/story-drafts`, payload);
        const savedTitle = saved?.title || title;

        setActiveDraftId(saved?.id || latest.activeDraftId);
        setDraftTitle(savedTitle);
        // A file that is not uploaded is only in this page, so leaving still asks.
        setLastSavedDraftSignature(snapshot.files.some(file => file.file && !file.uploadedMedia)
            ? ''
            : getDraftSignature({ ...snapshot, title: savedTitle }));
        return saved;
    }, [filesRef, tourId]);

    /** Bring an existing draft up to date after a partly successful post. */
    const updateDraft = useCallback(async () => {
        if (!latestRef.current.activeDraftId) return;
        try {
            await writeDraft();
        } catch (error) {
            addToast(sprintf(__('The saved draft could not be updated. %s'), error.message), 'error');
        }
    }, [addToast, writeDraft]);

    const handleSaveDraft = useCallback(async () => {
        if (!hasDraftableWork) {
            addToast(
                __('Add photos or story text before saving a draft.'),
                'info'
            );
            return null;
        }

        lastActionRef.current = 'save';
        setSavingDraft(true);
        setOverallProgress(0);
        try {
            const { failed } = await uploadFiles(filesRef.current.map(file => file.id));
            const saved = await writeDraft();
            await refreshDrafts();
            if (failed) {
                addToast(sprintf(_n(
                    'Draft saved, but %d file is not uploaded yet. Keep this page open and press "Try again".',
                    'Draft saved, but %d files are not uploaded yet. Keep this page open and press "Try again".',
                    failed
                ), failed), 'error');
                return null;
            }
            addToast(__('Draft saved.'), 'success');
            return saved;
        } catch (error) {
            addToast(sprintf(__('The draft was not saved. %s'), error.message), 'error');
            return null;
        } finally {
            setSavingDraft(false);
            setOverallProgress(0);
        }
    }, [
        addToast,
        filesRef,
        hasDraftableWork,
        lastActionRef,
        refreshDrafts,
        setOverallProgress,
        uploadFiles,
        writeDraft
    ]);

    const leaveBatch = useCallback(async () => {
        if (hasUnsavedDraftChanges) {
            const shouldSave = await confirmAction(
                __('Your photos and texts are not posted yet. Save them as a draft?'),
                __('Save a draft?'), __('Save draft'), __("Don't save")
            );
            if (shouldSave) {
                const saved = await handleSaveDraft();
                if (!saved) return;
                setShowBatchWizard(false);
                return;
            }

            const shouldDiscard = await confirmAction(
                __('The photos and texts on this screen will be lost.'),
                __('Leave without saving?'), __('Leave'), __('Go back')
            );
            if (!shouldDiscard) return;
        }
        setShowBatchWizard(false);
    }, [
        confirmAction,
        handleSaveDraft,
        hasUnsavedDraftChanges,
        setShowBatchWizard
    ]);

    // Pressing Back again must not answer the question that is already open.
    const handleClose = useCallback(async () => {
        if (uploading || savingDraft || closingRef.current) return;
        closingRef.current = true;
        try {
            await leaveBatch();
        } finally {
            closingRef.current = false;
        }
    }, [leaveBatch, savingDraft, uploading]);

    const handleDeleteDraft = useCallback(async draftId => {
        const confirmed = await confirmAction(
            __('The photos and texts in this draft will be lost.'),
            __('Delete this draft?'), __('Delete')
        );
        if (!confirmed) return;
        try {
            await apiDelete(`story-drafts/${draftId}`);
            if (String(activeDraftId) === String(draftId)) {
                setActiveDraftId(null);
                setLastSavedDraftSignature('');
            }
            await refreshDrafts();
            addToast(__('Draft deleted.'), 'success');
        } catch {
            addToast(__('The draft was not deleted.'), 'error');
        }
    }, [
        activeDraftId,
        addToast,
        confirmAction,
        refreshDrafts
    ]);

    const resetDraft = useCallback(() => {
        setActiveDraftId(null);
        setDraftTitle('');
        setLastSavedDraftSignature('');
    }, []);

    return {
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
    };
}
