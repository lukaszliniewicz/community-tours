import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { apiClient, apiDelete, apiGet, apiPost, apiPut } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { DocsMarkdownView } from '../docs/DocumentationPage';
import AnnotationOverlay, { hasAnnotations } from '../AnnotationOverlay';
import ImageAnnotator from '../ImageAnnotator';
import { extractMediaIds, extractMediaPlaceholders, mediaArrayToMap } from '../../utils/docsMarkdown';
import { convertHeicToJpeg, IMAGE_VIDEO_ACCEPT, isHeicFile } from '../../utils/heicUtils';
import Icon from '../Icon';
import { __, _n, sprintf, withElements } from '../../i18n';

const emptySlot = (placeholderId) => ({
    id: null,
    placeholder_id: placeholderId,
    file_url: '',
    mime_type: '',
    alt_text: '',
    caption: '',
    poster_url: '',
    annotations: null
});

const isVideo = (slot) => (slot?.mime_type || '').startsWith('video/') || /\.(mp4|webm|mov|m4v)$/i.test(slot?.file_url || '');
const getDocsImagePreviewUrl = (slot) => slot?.card_url || slot?.thumb_url || slot?.large_url || slot?.file_url || '';
const getDocsImageAnnotatorUrl = (slot) => slot?.large_url || slot?.hero_url || slot?.file_url || '';
const getDocsVideoPosterUrl = (slot) => slot?.poster_url || slot?.thumb_url || slot?.card_url || '';

function MediaSlot({ slot, scope, tourId, onUploaded, onUpdated }) {
    const { addToast, confirmAction } = useToast();
    const [uploading, setUploading] = useState(false);
    const [savingMeta, setSavingMeta] = useState(false);
    const [dragging, setDragging] = useState(false);
    // Only what has been typed here, so that other slots, uploads and saves do not discard it.
    const [edits, setEdits] = useState({});
    const draft = { ...slot, ...edits };
    const edit = (field, value) => setEdits(current => ({ ...current, [field]: value }));
    const [annotating, setAnnotating] = useState(false);
    const inputRef = useRef(null);

    const handleUpload = async (file) => {
        if (!file) return;
        setUploading(true);
        try {
            const uploadFile = await convertHeicToJpeg(file);
            if (uploadFile !== file && isHeicFile(file)) {
                addToast(__('HEIC photo converted to JPEG before upload.'), 'info');
            }

            const formData = new FormData();
            formData.append('scope', scope);
            formData.append('tour_id', tourId || 0);
            formData.append('placeholder_id', slot.placeholder_id);
            formData.append('alt_text', draft.alt_text || '');
            formData.append('caption', draft.caption || '');
            formData.append('poster_url', draft.poster_url || '');
            formData.append('file', uploadFile);

            const response = await apiClient('docs/media', { method: 'POST', body: formData });
            const item = await response.json();
            onUploaded(item);
            setEdits({});
            addToast(__('Media uploaded.'), 'success');
        } catch (err) {
            console.error(err);
            addToast(err.message || __('Upload failed.'), 'error');
        } finally {
            setUploading(false);
            if (inputRef.current) inputRef.current.value = '';
        }
    };

    const importFromWpMedia = () => {
        if (!window.wp?.media) {
            addToast(__('WordPress media library is not available here.'), 'error');
            return;
        }

        const mediaFrame = window.wp.media({
            title: __('Select Help Media'),
            multiple: false,
            library: { type: ['image', 'video'] },
            button: { text: __('Use in help') }
        });

        mediaFrame.on('select', async () => {
            const attachment = mediaFrame.state().get('selection').first()?.toJSON();
            if (!attachment?.id) return;

            setUploading(true);
            try {
                const item = await apiPost('docs/media', {
                    scope,
                    tour_id: tourId || 0,
                    placeholder_id: slot.placeholder_id,
                    attachment_id: attachment.id,
                    alt_text: draft.alt_text || attachment.alt || '',
                    caption: draft.caption || attachment.caption || attachment.description || '',
                    poster_url: draft.poster_url || ''
                });
                onUploaded(item);
                setEdits({});
                addToast(__('Media copied into the help library.'), 'success');
            } catch (err) {
                console.error(err);
                addToast(err.message || __('Failed to import WordPress media.'), 'error');
            } finally {
                setUploading(false);
            }
        });

        mediaFrame.open();
    };

    const handleDragOver = (event) => {
        event.preventDefault();
        event.stopPropagation();
        const types = Array.from(event.dataTransfer?.types || []);
        if (!types.includes('Files')) return;
        if (!uploading) setDragging(true);
    };

    const handleDragLeave = (event) => {
        event.preventDefault();
        event.stopPropagation();
        setDragging(false);
    };

    const handleDrop = (event) => {
        event.preventDefault();
        event.stopPropagation();
        setDragging(false);
        if (uploading) return;

        const files = Array.from(event.dataTransfer?.files || []);
        const file = files.find(item => item.type.startsWith('image/') || item.type.startsWith('video/') || isHeicFile(item));
        if (!file) {
            addToast(__('Drop an image, HEIC photo, or browser-friendly video clip.'), 'info');
            return;
        }

        handleUpload(file);
    };

    const saveMetadata = async () => {
        if (!draft.id) {
            addToast(__('Upload media before saving its details.'), 'info');
            return;
        }
        setSavingMeta(true);
        try {
            const item = await apiPut(`docs/media/${draft.id}`, {
                alt_text: draft.alt_text || '',
                caption: draft.caption || '',
                poster_url: draft.poster_url || '',
                annotations: draft.annotations || null
            });
            onUpdated(item);
            setEdits({});
            addToast(__('Media details saved.'), 'success');
        } catch (err) {
            addToast(err.message || __('Failed to save media details.'), 'error');
        } finally {
            setSavingMeta(false);
        }
    };

    const saveAnnotations = async (annotations) => {
        if (!draft.id) {
            addToast(__('Upload media before annotating it.'), 'info');
            return;
        }

        try {
            const item = await apiPut(`docs/media/${draft.id}`, {
                alt_text: draft.alt_text || '',
                caption: draft.caption || '',
                poster_url: draft.poster_url || '',
                annotations: hasAnnotations(annotations) ? annotations : null
            });
            onUpdated(item);
            setEdits({});
            setAnnotating(false);
            addToast(__('Annotations saved.'), 'success');
        } catch (err) {
            addToast(err.message || __('Failed to save annotations.'), 'error');
        }
    };

    const removeMedia = async () => {
        if (!draft.id) return;
        if (!(await confirmAction(__('The text keeps its place for a file.'), __('Remove this file?'), __('Remove')))) return;

        try {
            const item = await apiDelete(`docs/media/${draft.id}`);
            onUpdated(item);
            addToast(__('Media removed from slot.'), 'success');
        } catch (err) {
            addToast(err.message || __('Failed to remove media.'), 'error');
        }
    };

    return (
        <div
            className={`rounded-lg border bg-white p-4 transition-all ${dragging ? 'border-indigo-300 ring-4 ring-indigo-100' : 'border-slate-200'}`}
            onDragEnter={handleDragOver}
            onDragOver={handleDragOver}
            onDragLeave={handleDragLeave}
            onDrop={handleDrop}
        >
            <div className="mb-3 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div className="font-mono text-sm font-bold text-indigo-700">{`{{media:${slot.placeholder_id}}}`}</div>
                    <div className={`mt-1 text-xs font-bold ${slot.file_url ? 'text-emerald-800' : 'text-amber-800'}`}>
                        {slot.file_url ? __('Has a file') : __('No file yet')}
                    </div>
                </div>
                <div className="flex flex-wrap gap-2">
                    {slot.file_url && !isVideo(slot) && (
                        <button
                            type="button"
                            onClick={() => setAnnotating(true)}
                            disabled={uploading || !slot.id}
                            className="rounded-lg bg-emerald-50 px-3 min-h-11 text-sm font-bold text-emerald-700 transition-colors hover:bg-emerald-100 disabled:opacity-50"
                        >
                            <Icon name="highlighter" className="mr-2" />{__('Draw on it')}
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={importFromWpMedia}
                        disabled={uploading}
                        className="rounded-lg bg-indigo-50 px-3 min-h-11 text-sm font-bold text-indigo-700 transition-colors hover:bg-indigo-100 disabled:opacity-50"
                    >
                        <Icon name="photo-film" className="mr-2" />{__('Library of the site')}
                    </button>
                    <button
                        type="button"
                        onClick={() => inputRef.current?.click()}
                        disabled={uploading}
                        className="rounded-lg bg-slate-950 px-3 min-h-11 text-sm font-bold text-white transition-colors hover:bg-slate-800 disabled:opacity-50"
                    >
                        {uploading ? <><Icon name="circle-notch" className="animate-spin mr-2" />{__('Uploading')}</> : <><Icon name="upload" className="mr-2" />{slot.file_url ? __('Replace') : __('Upload')}</>}
                    </button>
                </div>
                <input
                    ref={inputRef}
                    type="file"
                    accept={IMAGE_VIDEO_ACCEPT}
                    className="hidden"
                    onChange={e => handleUpload(e.target.files?.[0])}
                />
            </div>

            <div className={`mb-4 overflow-hidden rounded-xl border border-dashed transition-colors ${dragging ? 'border-indigo-400 bg-indigo-50' : 'border-slate-200 bg-slate-50'}`}>
                {slot.file_url ? (
                    <div className="aspect-video bg-slate-950">
                    {isVideo(slot) ? (
                        <video src={slot.file_url} poster={getDocsVideoPosterUrl(slot) || undefined} controls className="h-full w-full object-contain" />
                    ) : (
                        <div className="relative h-full w-full">
                            <img src={getDocsImagePreviewUrl(slot)} alt={slot.alt_text || slot.placeholder_id} className="h-full w-full object-cover" />
                            {hasAnnotations(slot.annotations) && (
                                <AnnotationOverlay annotations={slot.annotations} markerPrefix={`docs-admin-${slot.placeholder_id}`} preserveAspectRatio="xMidYMid slice" />
                            )}
                        </div>
                    )}
                    </div>
                ) : (
                    <div className="flex aspect-video flex-col items-center justify-center p-5 text-center text-slate-600">
                        <Icon name="images" className="mb-3 text-3xl text-slate-300" />
                        <div className="text-sm font-black text-slate-700">{__('Drop a photo or video here')}</div>
                        <div className="mt-1 text-xs leading-5 text-slate-600">{__('or use the buttons above')}</div>
                    </div>
                )}
                {slot.file_url && (
                    <div className="border-t border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-600">
                        {__('Drop a new file here to replace this one.')}
                    </div>
                )}
            </div>

            <div className="space-y-3">
                <div>
                    <label htmlFor={`docs-alt-${slot.placeholder_id}`} className="mb-1 block text-sm font-bold text-slate-700">{__('Description for people who cannot see it')}</label>
                    <input
                        id={`docs-alt-${slot.placeholder_id}`}
                        type="text"
                        value={draft.alt_text || ''}
                        onChange={e => edit('alt_text', e.target.value)}
                        maxLength={255}
                        className="min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition-all focus:bg-white focus:ring-2 focus:ring-indigo-500"
                        placeholder={__('For example, map with an open stop')}
                    />
                </div>
                <div>
                    <label htmlFor={`docs-caption-${slot.placeholder_id}`} className="mb-1 block text-sm font-bold text-slate-700">{__('Caption')}</label>
                    <textarea
                        id={`docs-caption-${slot.placeholder_id}`}
                        value={draft.caption || ''}
                        onChange={e => edit('caption', e.target.value)}
                        maxLength={10000}
                        rows={2}
                        className="w-full resize-y rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition-all focus:bg-white focus:ring-2 focus:ring-indigo-500"
                        placeholder={__('Shown under the picture')}
                    />
                </div>
                {isVideo(slot) && (
                    <div>
                        <label htmlFor={`docs-poster-${slot.placeholder_id}`} className="mb-1 block text-sm font-bold text-slate-700">{__('Web address of the picture before it plays')}</label>
                        <input
                            id={`docs-poster-${slot.placeholder_id}`}
                            type="url"
                            value={draft.poster_url || ''}
                            onChange={e => edit('poster_url', e.target.value)}
                            maxLength={1024}
                            className="min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition-all focus:bg-white focus:ring-2 focus:ring-indigo-500"
                            placeholder="https://"
                        />
                    </div>
                )}
                <div className="flex gap-2">
                    <button
                        type="button"
                        onClick={saveMetadata}
                        disabled={savingMeta || !draft.id}
                        className="flex-1 rounded-lg bg-indigo-50 px-3 min-h-11 text-sm font-bold text-indigo-700 transition-colors hover:bg-indigo-100 disabled:opacity-50"
                    >
                        {savingMeta ? __('Saving…') : __('Save description and caption')}
                    </button>
                    {slot.file_url && (
                        <button
                            type="button"
                            onClick={removeMedia}
                            aria-label={__('Remove media')}
                            className="rounded-lg bg-rose-50 px-3 min-h-11 text-sm font-bold text-rose-700 transition-colors hover:bg-rose-100"
                        >
                            <Icon name="trash" />
                        </button>
                    )}
                </div>
            </div>
            {annotating && draft.file_url && !isVideo(draft) && (
                <ImageAnnotator
                    imageUrl={getDocsImageAnnotatorUrl(draft)}
                    initialAnnotations={draft.annotations}
                    onSave={saveAnnotations}
                    onCancel={() => setAnnotating(false)}
                />
            )}
        </div>
    );
}

export default function DocsEditor({ scope = 'global', tourId = 0, title = __('Help'), onBack = null, onDirtyChange = null }) {
    const { addToast, confirmAction } = useToast();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState('');
    const [saving, setSaving] = useState(false);
    const [markdown, setMarkdown] = useState('');
    // The text and revision last read from or written to the server.
    const [saved, setSaved] = useState({ markdown: '', revision: '' });
    const [conflict, setConflict] = useState(false);
    const [media, setMedia] = useState([]);
    const [activeTrack, setActiveTrack] = useState('viewer');
    const textareaRef = useRef(null);

    const query = `scope=${encodeURIComponent(scope)}&tour_id=${encodeURIComponent(tourId || 0)}`;
    const appData = window.communityTourAdminData || window.communityTourData || {};
    const helpBaseSlug = appData.baseSlug || 'tour';
    const helpPageUrl = appData.docsPageUrl || `${window.location.origin}/${helpBaseSlug}/help/`;
    const dirty = !loading && !loadError && markdown !== saved.markdown;

    const loadDocs = useCallback(async () => {
        setLoading(true);
        setLoadError('');
        try {
            const data = await apiGet(`docs?${query}`);
            if (typeof data?.markdown !== 'string') throw new Error(__('The server sent no help text.'));
            setMarkdown(data.markdown);
            setSaved({ markdown: data.markdown, revision: data.revision || '' });
            setMedia(data.media || []);
            setConflict(false);
        } catch (err) {
            console.error(err);
            setLoadError(err.message || __('The server could not be reached.'));
        } finally {
            setLoading(false);
        }
    }, [query]);

    useEffect(() => {
        loadDocs();
    }, [loadDocs]);

    useEffect(() => {
        onDirtyChange?.(dirty);
        if (!dirty) return undefined;
        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty, onDirtyChange]);

    const placeholderMeta = useMemo(() => extractMediaPlaceholders(markdown), [markdown]);
    const placeholderIds = useMemo(() => extractMediaIds(markdown), [markdown]);
    const savedIds = useMemo(() => extractMediaIds(saved.markdown), [saved.markdown]);
    const placeholderMetaById = useMemo(() => placeholderMeta.reduce((acc, item) => {
        acc[item.id] = item;
        return acc;
    }, {}), [placeholderMeta]);
    const mediaById = useMemo(() => mediaArrayToMap(media), [media]);
    const unusedMedia = useMemo(
        () => media.filter(item => item.file_url && !placeholderIds.includes(item.placeholder_id)),
        [media, placeholderIds]
    );
    const slots = useMemo(() => placeholderIds.map(id => {
        const slot = mediaById[id] || emptySlot(id);
        const meta = placeholderMetaById[id] || {};
        return {
            ...slot,
            caption: slot.caption || meta.caption || '',
            alt_text: slot.alt_text || meta.alt_text || '',
            poster_url: slot.poster_url || meta.poster_url || '',
            annotations: slot.annotations || null
        };
    }), [placeholderIds, mediaById, placeholderMetaById]);

    const filledCount = slots.filter(s => s.file_url).length;

    const save = async (revision) => {
        setSaving(true);
        const sent = markdown;
        try {
            const data = await apiPost('docs', { scope, tour_id: tourId || 0, markdown: sent, base_revision: revision });
            setSaved({ markdown: sent, revision: data?.revision || '' });
            setMedia(data?.media || media);
            setConflict(false);
            addToast(__('Help saved.'), 'success');
        } catch (err) {
            console.error(err);
            if (err.status === 409) setConflict(true);
            addToast(err.message || __('The help page could not be saved. Please try again.'), 'error');
        } finally {
            setSaving(false);
        }
    };

    const saveOverTheirs = async () => {
        if (!(await confirmAction(__('Replace the version saved by someone else with the text in your editor?'), __('Save Over Their Text'), __('Replace theirs')))) return;
        try {
            const data = await apiGet(`docs?${query}`);
            await save(data?.revision || '');
        } catch (err) {
            addToast(err.message || __('The help page could not be saved. Please try again.'), 'error');
        }
    };

    const loadTheirs = async () => {
        if (!(await confirmAction(__('Discard the text in your editor and load the saved version?'), __('Load Saved Version'), __('Discard mine')))) return;
        loadDocs();
    };

    const goBack = async () => {
        if (dirty && !(await confirmAction(__('Leave without saving your changes?'), __('Unsaved Changes'), __('Leave'), __('Stay')))) return;
        onBack();
    };

    const deleteUnused = async (item) => {
        if (!(await confirmAction(sprintf(__('Permanently delete the file uploaded for {{media:%s}}?'), item.placeholder_id), __('Delete File'), __('Delete')))) return;
        try {
            await apiDelete(`docs/media/${item.id}`);
            setMedia(prev => prev.filter(other => other.id !== item.id));
            addToast(__('File deleted.'), 'success');
        } catch (err) {
            addToast(err.message || __('Failed to delete the file.'), 'error');
        }
    };

    const pasteFromClipboard = async () => {
        try {
            const text = await navigator.clipboard.readText();
            if (!text.trim()) {
                addToast(__('There is no text to paste.'), 'info');
                return;
            }
            if (markdown.trim() && !(await confirmAction(__('Replace all the text in the editor with the clipboard?'), __('Replace Text'), __('Replace')))) return;
            setMarkdown(text);
            textareaRef.current?.focus();
            addToast(__('The text is in the editor.'), 'success');
        } catch (err) {
            textareaRef.current?.focus();
            addToast(__('Paste into the editor with your keyboard shortcut.'), 'info');
        }
    };

    const exportDocs = async () => {
        try {
            const data = await apiGet(`docs/export?${query}`);
            const blob = new Blob([data.export || data.markdown || ''], { type: 'text/markdown' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = data.filename || `community-tour-help-${scope}.md`;
            a.click();
            window.URL.revokeObjectURL(url);
            addToast(__('The file is saved in your downloads.'), 'success');
        } catch (err) {
            addToast(__('The file could not be made. Please try again.'), 'error');
        }
    };

    const replaceMediaItem = (item) => {
        setMedia(prev => {
            const without = prev.filter(m => m.placeholder_id !== item.placeholder_id);
            return [...without, item].sort((a, b) => a.placeholder_id.localeCompare(b.placeholder_id));
        });
    };

    if (loadError) {
        return (
            <div role="alert" className="rounded-2xl border border-rose-200 bg-rose-50 p-8 text-center text-rose-900">
                <p className="font-black">{__('The help page could not be loaded, so it cannot be edited.')}</p>
                <p className="mt-2 text-sm">{loadError}</p>
                <div className="mt-4 flex justify-center gap-2">
                    {onBack && (
                        <button type="button" onClick={onBack} className="rounded-xl border border-rose-200 bg-white px-4 min-h-11 text-sm font-bold">{__('Back')}</button>
                    )}
                    <button type="button" onClick={loadDocs} className="rounded-xl bg-rose-700 px-5 min-h-11 text-sm font-bold text-white">{__('Try again')}</button>
                </div>
            </div>
        );
    }

    if (loading) {
        return (
            <div className="flex min-h-[320px] items-center justify-center rounded-2xl border border-slate-200 bg-white text-slate-600">
                <Icon name="circle-notch" className="animate-spin mr-3 text-indigo-500" /> {__('Loading the help page…')}
            </div>
        );
    }

    return (
        <div className="@container space-y-6">
            <div className="flex flex-col gap-3">
                <div>
                    <h2 data-view-heading tabIndex={-1} className="text-lg font-bold text-slate-900 outline-none">{title}</h2>
                    <p className="mt-1 max-w-2xl text-sm leading-6 text-slate-600">
                        {withElements(
                            sprintf(
                                __('This text is written in Markdown. A note starts with <note>%1$s</note>. A photo or video goes where you write a line like <media>%2$s</media>.'),
                                '> [!TIP]',
                                __('{{media:intro-map | caption="Tap a stop to open details." | alt="Map with a stop card open"}}')
                            ),
                            {
                                note: <code className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700" />,
                                media: <code className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700" />
                            }
                        )}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {onBack && (
                        <button type="button" onClick={goBack} className="rounded-xl border border-slate-200 bg-white px-4 min-h-11 text-sm font-bold text-slate-700 hover:bg-slate-50">
                            <Icon name="arrow-left" className="mr-2" /> {__('Back')}
                        </button>
                    )}
                    <button type="button" onClick={pasteFromClipboard} className="rounded-xl bg-emerald-50 px-4 min-h-11 text-sm font-bold text-emerald-700 hover:bg-emerald-100">
                        <Icon name="paste" className="mr-2" /> {__('Paste a text')}
                    </button>
                    <button type="button" onClick={exportDocs} className="rounded-xl bg-slate-100 px-4 min-h-11 text-sm font-bold text-slate-700 hover:bg-slate-200">
                        <Icon name="file-export" className="mr-2" /> {__('Save as a file')}
                    </button>
                    <button type="button" onClick={() => save(saved.revision)} disabled={saving} className="rounded-xl bg-indigo-600 px-5 min-h-11 text-sm font-bold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50">
                        {saving ? <><Icon name="circle-notch" className="animate-spin mr-2" /> {__('Saving')}</> : <><Icon name="cloud-arrow-up" className="mr-2" /> {__('Save')}</>}
                    </button>
                </div>
            </div>

            {conflict && (
                <div role="alert" className="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
                    <p className="font-black">{__('Someone else saved this page after you opened it.')}</p>
                    <p className="mt-1">{__('Your text is still in the editor. You can copy it first, then choose which version to keep.')}</p>
                    <div className="mt-3 flex flex-wrap gap-2">
                        <button type="button" onClick={loadTheirs} className="rounded-lg border border-amber-300 bg-white px-3 min-h-11 text-sm font-bold">{__('Load their version')}</button>
                        <button type="button" onClick={saveOverTheirs} disabled={saving} className="rounded-lg bg-amber-700 px-3 min-h-11 text-sm font-bold text-white disabled:opacity-50">{__('Save mine over it')}</button>
                    </div>
                </div>
            )}

            <div className="grid gap-6 @5xl:grid-cols-2">
                <section className="min-w-0">
                    <div className="mb-3 flex items-center justify-between">
                        <h3 className="text-base font-bold text-slate-900">{__('Text')}</h3>
                                            </div>
                    <textarea
                        ref={textareaRef}
                        aria-label={__('Text of the help page')}
                        value={markdown}
                        onChange={e => setMarkdown(e.target.value)}
                        spellCheck={false}
                        className="h-[560px] w-full resize-y rounded-xl border border-slate-200 bg-slate-950 px-4 py-4 font-mono text-sm leading-6 text-slate-50 outline-none focus:ring-2 focus:ring-indigo-500"
                        placeholder={sprintf(__('# For travellers\n\nWrite clear steps here with [a helpful link](%s).\n\n> [!TIP]\n> Keep each step short and concrete.\n\n{{media:intro-map | caption="Tap a stop to open details." | alt="Map with a stop card open"}}'), helpPageUrl)}
                    />
                </section>

                <section className="min-w-0">
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-base font-bold text-slate-900">{__('How it will look')}</h3>
                        <div className="flex rounded-xl bg-slate-100 p-1">
                            <button
                                type="button"
                                aria-pressed={activeTrack === 'viewer'}
                                onClick={() => setActiveTrack('viewer')}
                                className={`min-h-11 rounded-lg px-3 text-sm font-bold ${activeTrack === 'viewer' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-700'}`}
                            >
                                {__('For participants')}
                            </button>
                            <button
                                type="button"
                                aria-pressed={activeTrack === 'creator'}
                                onClick={() => setActiveTrack('creator')}
                                className={`min-h-11 rounded-lg px-3 text-sm font-bold ${activeTrack === 'creator' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-700'}`}
                            >
                                {__('For organisers')}
                            </button>
                        </div>
                    </div>
                    <div className="h-[560px] overflow-y-auto rounded-xl border border-slate-100 bg-stone-50 p-5 custom-scrollbar">
                        <DocsMarkdownView markdown={markdown} media={mediaById} activeTrack={activeTrack} preview />
                    </div>
                </section>
            </div>

            <section className="border-t border-slate-200 pt-5">
                <div className="mb-4">
                    <div>
                        <h3 className="text-base font-bold text-slate-900">{__('Photos and videos in the text')}</h3>
                        <p className="mt-1 text-sm leading-6 text-slate-600">{withElements(sprintf(__('Every <code>%s</code> in the text has a place here for its file.'), '{{media:name}}'), { code: <span className="font-mono text-xs" /> })}</p>
                    </div>
                    <div className="mt-1 text-sm text-slate-700">
                        {sprintf(_n('%1$d of %2$d have a file', '%1$d of %2$d have a file', filledCount), filledCount, slots.length)}
                    </div>
                </div>

                {slots.length ? (
                    <div className="grid gap-4 @2xl:grid-cols-2 @5xl:grid-cols-3">
                        {slots.map(slot => (
                            <MediaSlot
                                key={slot.placeholder_id}
                                slot={slot}
                                scope={scope}
                                tourId={tourId}
                                onUploaded={replaceMediaItem}
                                onUpdated={replaceMediaItem}
                            />
                        ))}
                    </div>
                ) : (
                    <div className="py-4 text-slate-600">
                        <p className="text-sm">{__('There are none yet.')}</p>
                    </div>
                )}

                {unusedMedia.length > 0 && (
                    <div className="mt-6 border-t border-slate-200 pt-5">
                        <h3 className="text-sm font-black text-slate-900">{__('Files the text no longer uses')}</h3>
                        <p className="mt-1 text-sm text-slate-600">{__('They are kept until you delete them. Put the token back into the text to use one again.')}</p>
                        <ul className="mt-3 space-y-2">
                            {unusedMedia.map(item => (
                                <li key={item.placeholder_id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2">
                                    <a href={item.file_url} target="_blank" rel="noreferrer" className="font-mono text-sm font-bold text-indigo-700">{`{{media:${item.placeholder_id}}}`}</a>
                                    <button
                                        type="button"
                                        onClick={() => deleteUnused(item)}
                                        disabled={savedIds.includes(item.placeholder_id)}
                                        title={savedIds.includes(item.placeholder_id) ? __('Save the text first') : undefined}
                                        className="rounded-lg bg-rose-50 px-3 min-h-11 text-sm font-bold text-rose-700 disabled:opacity-50"
                                    >
                                        {__('Delete file')}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </section>
        </div>
    );
}
