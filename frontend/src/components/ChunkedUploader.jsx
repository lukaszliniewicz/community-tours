import React, { useEffect, useRef, useState } from 'react';
import { useToast } from '../context/ToastContext';
import { UPLOAD_ACCEPT } from '../utils/heicUtils';
import { checkUploadFile, uploadFileChunked } from '../utils/uploadUtil';
import { runUploads } from './batch-upload/uploadRunner';
import Icon from './Icon';
import { __, sprintf } from '../i18n';

/**
 * `onUploadComplete` receives the files that uploaded. Failed ones stay listed
 * with "Try again". Closing the form cancels, so nothing arrives late.
 * `onBusyChange` (optional) lets the form hold its Post or Save button, and
 * `onFailedChange` (optional) tells it how many files are waiting for "Try again".
 */
export default function ChunkedUploader({ onUploadComplete, onBusyChange, onFailedChange, tourId, tourTimeZone = 'UTC', multiple = false, label = __('Choose files') }) {
    const [progress, setProgress] = useState(null);
    const [failed, setFailed] = useState([]);
    const controllerRef = useRef(null);
    const inputRef = useRef(null);
    const toast = useToast();
    const uploading = progress !== null;

    useEffect(() => { onFailedChange?.(failed.length); }, [failed.length, onFailedChange]);

    const goneRef = useRef(false);
    const busyRef = useRef(onBusyChange);
    busyRef.current = onBusyChange;
    useEffect(() => {
        goneRef.current = false;
        return () => {
            goneRef.current = true;
            controllerRef.current?.abort();
            busyRef.current?.(false);
        };
    }, []);

    const upload = async (files) => {
        const controller = new AbortController();
        controllerRef.current = controller;
        setFailed([]);
        setProgress(0);
        busyRef.current?.(true);

        const items = files.map((file, index) => ({ id: index, file }));
        const parts = items.map(() => 0);
        const { results, failed: errors } = await runUploads({
            items,
            signal: controller.signal,
            onState: (id, state) => {
                parts[id] = state.state === 'done' || state.state === 'failed' ? 100 : (state.progress || 0);
                if (!controller.signal.aborted) setProgress(Math.round(parts.reduce((sum, part) => sum + part, 0) / parts.length));
            },
            upload: async ({ file }, { signal, onProgress }) => {
                const problem = checkUploadFile(file);
                // HEIC is converted on the way, so its type is checked after that.
                if (problem && !/\.(heic|heif)$/i.test(file.name)) throw new Error(problem);
                return uploadFileChunked(file, tourId, onProgress, { signal, tourTimeZone });
            }
        });
        if (goneRef.current) return;
        const cancelled = controller.signal.aborted;
        controllerRef.current = null;
        setProgress(null);
        busyRef.current?.(false);

        const uploaded = items.map(item => results.get(item.id)).filter(Boolean);
        setFailed(cancelled ? [] : errors.map(({ item, error }) => ({ file: item.file, error })));
        if (errors.length && !cancelled) {
            toast?.addToast(sprintf(__('Not uploaded: %s'), errors.map(({ item }) => item.file.name).join(', ')), 'error');
        }
        if (uploaded.length) onUploadComplete?.(uploaded);
    };

    const handleFileChange = (event) => {
        const files = Array.from(event.target.files);
        event.target.value = '';
        if (files.length) upload(files);
    };

    return (
        <div className="flex flex-col gap-2">
            <input
                type="file"
                onChange={handleFileChange}
                multiple={multiple}
                accept={UPLOAD_ACCEPT}
                ref={inputRef}
                className="hidden"
                disabled={uploading}
            />
            {/* The browser's own file field speaks the language of the computer, and is small. */}
            {!uploading && (
                <button
                    type="button"
                    onClick={() => inputRef.current?.click()}
                    className="flex min-h-12 w-full items-center justify-center rounded-xl border-2 border-dashed border-indigo-300 bg-white px-4 text-sm font-bold text-indigo-800 transition-colors hover:bg-indigo-50"
                >
                    <Icon name="images" className="mr-2" /> {label}
                </button>
            )}
            {uploading && (
                <div className="flex items-center gap-3">
                    <div role="progressbar" aria-valuenow={progress} aria-valuemin={0} aria-valuemax={100} aria-label={__('Upload')} className="flex-1 bg-slate-100 rounded-full h-2.5 overflow-hidden border border-slate-200">
                        <div className="bg-indigo-500 h-2.5 rounded-full transition-all duration-300" style={{ width: `${progress}%` }}></div>
                    </div>
                    <button type="button" onClick={() => controllerRef.current?.abort()} className="min-h-11 rounded-lg bg-slate-200 px-4 text-sm font-bold text-slate-800">{__('Cancel')}</button>
                </div>
            )}
            {failed.length > 0 && (
                <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm">
                    <p className="font-bold text-red-700">{sprintf(__('Not uploaded: %d'), failed.length)}</p>
                    <ul className="my-1">
                        {failed.map((item, index) => (
                            <li key={index} className="break-all text-slate-700"><strong>{item.file.name}</strong>: {item.error}</li>
                        ))}
                    </ul>
                    <button type="button" onClick={() => upload(failed.map(item => item.file))} className="min-h-11 rounded-lg bg-indigo-600 px-4 font-bold text-white">{__('Try again')}</button>
                </div>
            )}
        </div>
    );
}
