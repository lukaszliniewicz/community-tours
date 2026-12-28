import { useCallback, useEffect, useRef, useState } from 'react';
import { uploadFileChunked } from '../../utils/uploadUtil.js';
import { isMissingFile, normalizeUploadedMedia } from './batchUploadModel.js';
import { getUploadId, recallUpload, rememberUpload } from './uploadCache.js';
import { runUploads } from './uploadRunner.js';
import { __ } from '../../i18n';

export default function useBatchUploads({ filesRef, setFiles, setProgress, tourId, tourTimeZone }) {
    const [uploadStates, setUploadStates] = useState({});
    const controllerRef = useRef(null);

    useEffect(() => () => controllerRef.current?.abort(), []);

    const setState = useCallback((id, state) => {
        setUploadStates(previous => ({ ...previous, [id]: state }));
    }, []);

    /** Upload whichever of these files are not on the server yet. */
    const uploadFiles = useCallback(async (ids) => {
        const wanted = new Set(ids);
        const items = filesRef.current.filter(file => wanted.has(file.id) && !file.uploadedMedia);
        const missing = items.filter(isMissingFile);
        missing.forEach(file => setState(file.id, { state: 'failed', error: __('Not saved with the draft. Add this photo again.') }));

        const controller = new AbortController();
        controllerRef.current = controller;
        let done = 0;
        const { failed, cancelled } = await runUploads({
            items: items.filter(file => !isMissingFile(file)),
            signal: controller.signal,
            onState: setState,
            upload: async (item, { signal, onProgress }) => (
                recallUpload(tourId, item.fingerprint)
                || uploadFileChunked(item.file, tourId, onProgress, {
                    signal,
                    tourTimeZone,
                    uploadId: getUploadId(item.fingerprint),
                    metadata: {
                        lat: item.lat,
                        lng: item.lng,
                        capturedDate: item.capturedDate,
                        capturedMinutes: item.capturedMinutes,
                        captureCandidates: item.captureCandidates,
                        orientation: item.orientation
                    }
                })
            ),
            onUploaded: (item, media) => {
                const uploadedMedia = normalizeUploadedMedia(media, item.file);
                rememberUpload(tourId, item.fingerprint, uploadedMedia);
                setFiles(previous => previous.map(file => file.id === item.id ? { ...file, uploadedMedia } : file));
                done += 1;
                setProgress(Math.round((done / items.length) * 100));
            }
        });
        controllerRef.current = null;
        return { failed: failed.length + missing.length, cancelled };
    }, [filesRef, setFiles, setProgress, setState, tourId, tourTimeZone]);

    const cancelUploads = useCallback(() => controllerRef.current?.abort(), []);
    const clearUploadStates = useCallback(() => setUploadStates({}), []);

    return { uploadStates, uploadFiles, cancelUploads, clearUploadStates };
}
