import React, { useCallback, useRef, useState, useEffect } from 'react';
import ChunkedUploader from '../ChunkedUploader';
import { apiClient, apiDelete, apiGet, apiPost } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import Icon from '../Icon';
import DialogHeader from '../ui/DialogHeader';
import { useDialog } from '../ui/useDialog';
import { getLargeUrl, getThumbUrl } from '../../utils/mediaUtils';
import { htmlToPlainText } from '../../utils/htmlSafety';
import { __, _n, sprintf } from '../../i18n';

const LIBRARY_FOLDERS = [
    { id: 'current', label: __('This tour'), empty: __('There are no photos or videos in this tour yet.') },
    { id: 'starred', label: __('With a star'), empty: __('Nothing has a star yet. A photo with a star is kept even if no tour uses it.') },
    { id: 'unassigned', label: __('Not in any tour'), empty: __('There is nothing here.') }
];

const Spinner = ({ children }) => (
    <p role="status" className="flex items-center justify-center gap-3 py-10 text-sm text-slate-700">
        <Icon name="circle-notch" className="animate-spin" /> {children}
    </p>
);

const primaryButton = 'min-h-11 rounded-lg bg-indigo-600 px-5 text-sm font-bold text-white transition-colors hover:bg-indigo-700 disabled:opacity-60';

/** What a photo is called for people who cannot see it. */
const describeItem = (item, index) => {
    if (item.mime_type.startsWith('video')) {
        return item.caption ? sprintf(__('Video: %s'), item.caption) : sprintf(__('Video %d'), index + 1);
    }
    return item.caption ? sprintf(__('Photo: %s'), item.caption) : sprintf(__('Photo %d'), index + 1);
};

export default function MediaLibraryModal({ onSelect, onClose, multiple = false }) {
    const { addToast, confirmAction } = useToast();
    const tourId = window.communityTourData?.tourId || document.getElementById('community-tour-root')?.getAttribute('data-tour-id') || 0;
    const isAdmin = window.communityTourData?.isAdmin || window.communityTourAdminData?.isAdmin;
    const [tab, setTab] = useState('upload'); // upload, library, openverse
    const [mediaItems, setMediaItems] = useState([]);
    const [mediaPage, setMediaPage] = useState(1);
    const [mediaHasMore, setMediaHasMore] = useState(false);
    const [libraryError, setLibraryError] = useState('');
    const latestLibraryRequest = useRef(0);
    const [openverseQuery, setOpenverseQuery] = useState('');
    const [openverseResults, setOpenverseResults] = useState([]);
    const [loading, setLoading] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [selected, setSelected] = useState([]);
    const [activeFolder, setActiveFolder] = useState('current');
    const [openverseImageErrors, setOpenverseImageErrors] = useState({});

    const dialogRef = useRef(null);
    useModalBackNavigation(true, onClose);
    useDialog(dialogRef, onClose);

    const toMediaSelection = (item = {}) => ({
        media_id: item.media_id || item.id || null,
        url: item.file_url || item.url || '',
        thumb_url: item.thumb_url || item.file_url || item.url || '',
        large_url: item.large_url || item.file_url || item.url || '',
        type: item.type || (String(item.mime_type || '').startsWith('video') ? 'video' : 'image'),
        caption: item.caption || '',
        attribution: item.attribution || '',
        lat: item.lat ?? null,
        lng: item.lng ?? null,
        capturedDate: item.capturedDate || '',
        capturedMinutes: item.capturedMinutes ?? null,
        captureCandidates: Array.isArray(item.captureCandidates) ? item.captureCandidates : [],
        orientation: item.orientation ?? null
    });

    const fetchLibrary = useCallback(async (page = 1) => {
        const request = ++latestLibraryRequest.current;
        setLoading(true);
        setLibraryError('');
        try {
            const response = await apiClient(
                `media?tour_id=${encodeURIComponent(tourId)}&folder=${activeFolder}&page=${page}&per_page=50`
            );
            const data = await response.json();
            // Another folder may have been opened in the meantime.
            if (request !== latestLibraryRequest.current) return;
            const items = Array.isArray(data) ? data : [];
            setMediaItems(previous => page > 1 ? [...previous, ...items] : items);
            setMediaPage(page);
            setMediaHasMore(response.headers.get('X-Community-Tour-Has-More') === '1');
        } catch (error) {
            if (request !== latestLibraryRequest.current) return;
            setLibraryError(error.message || __('Your media could not be loaded.'));
        }
        setLoading(false);
    }, [tourId, activeFolder]);

    const openFolder = (folder) => {
        if (folder === activeFolder) return;
        setMediaItems([]);
        setMediaHasMore(false);
        setActiveFolder(folder);
    };

    const searchOpenverse = async (e) => {
        e?.preventDefault();
        if (!openverseQuery) return;
        setLoading(true);
        try {
            const data = await apiGet(`media/openverse?q=${encodeURIComponent(openverseQuery)}&tour_id=${encodeURIComponent(tourId)}`);
            setOpenverseResults(data?.results || []);
        } catch (error) {
            addToast(error.message || __('The search did not work. Please try again later.'), 'error');
        }
        setLoading(false);
    };

    useEffect(() => {
        if (tab === 'library') fetchLibrary();
    }, [fetchLibrary, tab]);

    const handleUploadComplete = (result) => {
        const items = (Array.isArray(result) ? result : [result]).filter(Boolean);
        if (!items.length) return;

        if (multiple) {
            onSelect(items);
        } else {
            onSelect(getLargeUrl(items[0]));
        }
        onClose();
    };

    const toggleProtect = async (item) => {
        try {
            const res = await apiPost(`media/${item.id}/toggle-protect`);
            setMediaItems(prev => prev.map(m => m.id === item.id ? { ...m, is_protected: res.is_protected } : m));
        } catch (err) {
            addToast(err.message || __('The star could not be changed. Please try again.'), 'error');
        }
    };

    const deleteItem = async (item) => {
        const isVideo = item.mime_type.startsWith('video');
        if (!(await confirmAction(
            isVideo ? __('Permanently delete this video?') : __('Permanently delete this photo?'),
            isVideo ? __('Delete video') : __('Delete photo'),
            __('Delete')
        ))) return;
        try {
            await apiDelete(`media/${item.id}`);
        } catch (error) {
            if (error.status !== 404) {
                addToast(error.message || (isVideo ? __('The video was not deleted. Please try again.') : __('The photo was not deleted. Please try again.')), 'error');
                return;
            }
        }
        setMediaItems(previous => previous.filter(other => other.id !== item.id));
        setSelected(previous => previous.filter(other => other.id !== item.id));
        addToast(isVideo ? __('The video was deleted.') : __('The photo was deleted.'), 'success');
    };

    const openWPGallery = () => {
        if (!window.wp || !window.wp.media) {
            addToast(__('The library of the site is not available here.'), 'error');
            return;
        }

        const mediaFrame = window.wp.media({
            title: __('Choose photos or videos'),
            multiple: multiple ? 'add' : false,
            library: { type: ['image', 'video'] },
            button: { text: __('Use in the tour') }
        });

        mediaFrame.on('select', async () => {
            const selection = mediaFrame.state().get('selection').toJSON();
            setProcessing(true);
            const results = [];
            let lastError = null;
            for (const attachment of selection) {
                try {
                    const response = await apiPost('media/sideload', {
                        url: attachment.url,
                        attachment_id: attachment.id,
                        attribution: attachment.caption || attachment.description || '',
                        source: 'wp_gallery',
                        tour_id: tourId
                    });
                    results.push(toMediaSelection(response));
                } catch (error) {
                    lastError = error;
                }
            }
            setProcessing(false);

            if (lastError) {
                addToast(
                    sprintf(
                        _n('%1$d of %2$d file could not be used. %3$s', '%1$d of %2$d files could not be used. %3$s', selection.length),
                        selection.length - results.length,
                        selection.length,
                        lastError.message || ''
                    ),
                    'error'
                );
            }
            if (results.length > 0) {
                onSelect(multiple ? results : getLargeUrl(results[0]));
                onClose();
            }
        });

        mediaFrame.open();
    };

    const handleSelectImage = async (item, isOpenverse = false) => {
        if (isOpenverse) {
            setProcessing(true);
            try {
                const attribution = item.html_attribution || item.attribution
                    || (item.creator ? sprintf(__('Photo by %s'), item.creator) : __('Photo by Unknown'));
                const response = await apiPost('media/sideload', {
                    url: item.url,
                    attribution: attribution,
                    source: 'openverse',
                    source_url: item.foreign_landing_url || item.url,
                    source_id: item.id,
                    creator: item.creator || '',
                    license: item.license || '',
                    foreign_landing_url: item.foreign_landing_url || '',
                    tour_id: tourId
                });
                
                if (multiple) {
                    onSelect([toMediaSelection({ ...response, type: 'image', caption: '', attribution: response.attribution || attribution })]);
                } else {
                    onSelect(response.large_url || response.url);
                }
                onClose();
            } catch (e) {
                addToast(e.message || __('This picture could not be used.'), 'error');
            }
            setProcessing(false);
        } else {
            if (multiple) {
                const isSelected = selected.find(s => s.id === item.id);
                if (isSelected) {
                    setSelected(selected.filter(s => s.id !== item.id));
                } else {
                    setSelected([...selected, item]);
                }
            } else {
                onSelect(item.large_url || item.file_url);
                onClose();
            }
        }
    };

    const confirmMultiple = () => {
        onSelect(selected.map(toMediaSelection));
        onClose();
    };

    const tabs = [
        { id: 'upload', label: __('Upload') },
        { id: 'library', label: __('Uploaded before') },
        { id: 'openverse', label: __('Free photos') }
    ];

    return (
        <div className="fixed inset-0 z-[1000005] flex items-center justify-center bg-slate-900/80 sm:p-4">
            <div ref={dialogRef} role="dialog" aria-modal="true" aria-labelledby="ct-media-library-title" tabIndex={-1} className="flex h-dvh w-full max-w-4xl flex-col overflow-hidden bg-white shadow-2xl outline-none sm:h-[80dvh] sm:rounded-2xl">
                <DialogHeader id="ct-media-library-title" onClose={onClose}>{__('Photos and videos')}</DialogHeader>

                <div className="flex shrink-0 flex-wrap border-b border-slate-200 px-2">
                    {tabs.map(({ id, label }) => (
                        <button
                            key={id}
                            type="button"
                            aria-pressed={tab === id}
                            onClick={() => setTab(id)}
                            className={`min-h-11 border-b-2 px-3 text-sm font-bold transition-colors ${tab === id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-700 hover:text-slate-950'}`}
                        >
                            {label}
                        </button>
                    ))}
                    {isAdmin && (
                        <button type="button" onClick={openWPGallery} className="min-h-11 border-b-2 border-transparent px-3 text-sm font-bold text-slate-700 hover:text-slate-950">
                            {__('Library of the site')}
                        </button>
                    )}
                </div>

                <div className="relative min-h-0 flex-1 overflow-y-auto p-4 sm:p-6">
                    {processing && (
                        <div className="absolute inset-0 z-10 flex items-center justify-center bg-white/90">
                            <Spinner>{__('Adding…')}</Spinner>
                        </div>
                    )}

                    {tab === 'upload' && (
                        <div className="mx-auto max-w-xl pt-4 sm:pt-10">
                            <p className="mb-4 text-sm leading-6 text-slate-700">
                                {multiple ? __('Choose photos or videos on this device.') : __('Choose a photo or video on this device.')}
                            </p>
                            <ChunkedUploader
                                multiple={multiple}
                                onUploadComplete={handleUploadComplete}
                                tourId={tourId}
                            />
                        </div>
                    )}

                    {tab === 'library' && (
                        <>
                            <div role="group" aria-label={__('Show')} className="mb-4 flex flex-wrap gap-2">
                                {LIBRARY_FOLDERS.map(({ id, label }) => (
                                    <button
                                        key={id}
                                        type="button"
                                        aria-pressed={activeFolder === id}
                                        onClick={() => openFolder(id)}
                                        className={`min-h-11 rounded-full border px-4 text-sm font-bold transition-colors ${activeFolder === id ? 'border-indigo-600 bg-indigo-50 text-indigo-800' : 'border-slate-300 text-slate-700 hover:bg-slate-100'}`}
                                    >
                                        {label}
                                    </button>
                                ))}
                            </div>

                            {loading && mediaItems.length === 0 && <Spinner>{__('Loading…')}</Spinner>}
                            {!loading && !libraryError && mediaItems.length === 0 && (
                                <p className="py-10 text-center text-sm text-slate-700">{LIBRARY_FOLDERS.find(({ id }) => id === activeFolder).empty}</p>
                            )}
                            <ul className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-5">
                                {mediaItems.map((item, index) => {
                                    const isSelected = selected.some(other => other.id === item.id);
                                    const isStarred = Number(item.is_protected) === 1;
                                    const name = describeItem(item, index);
                                    return (
                                        <li key={item.id} className="relative">
                                            <button
                                                type="button"
                                                aria-pressed={multiple ? isSelected : undefined}
                                                aria-label={name}
                                                onClick={() => handleSelectImage(item)}
                                                className={`block aspect-square w-full overflow-hidden rounded-lg border-4 ${isSelected ? 'border-indigo-600' : 'border-transparent hover:border-indigo-300'}`}
                                            >
                                                {item.mime_type.startsWith('video') ? (
                                                    <span className="flex h-full w-full items-center justify-center bg-slate-800 text-3xl text-white"><Icon name="play" /></span>
                                                ) : (
                                                    <img src={getThumbUrl({ url: item.file_url, thumb_url: item.thumb_url, large_url: item.large_url, mime_type: item.mime_type })} className="h-full w-full object-cover" alt="" loading="lazy" decoding="async" />
                                                )}
                                            </button>
                                            {isSelected && (
                                                <span className="pointer-events-none absolute right-2 top-2 flex h-7 w-7 items-center justify-center rounded-full bg-indigo-600 text-white"><Icon name="check" /></span>
                                            )}
                                            <button
                                                type="button"
                                                aria-pressed={isStarred}
                                                aria-label={sprintf(__('Star for %s'), name)}
                                                title={isStarred ? __('Kept even if no tour uses it') : __('Keep it even if no tour uses it')}
                                                onClick={() => toggleProtect(item)}
                                                className="absolute bottom-1 left-1 flex h-11 w-11 items-center justify-center"
                                            >
                                                <span className={`flex h-8 w-8 items-center justify-center rounded-full ${isStarred ? 'bg-amber-300 text-amber-950' : 'bg-white/90 text-slate-700'}`}>
                                                    <Icon name="star" fill={isStarred ? 'currentColor' : 'none'} />
                                                </span>
                                            </button>
                                            {item.can_delete && (
                                                <button
                                                    type="button"
                                                    aria-label={sprintf(__('Delete %s'), name)}
                                                    title={__('Delete')}
                                                    onClick={() => deleteItem(item)}
                                                    className="absolute bottom-1 right-1 flex h-11 w-11 items-center justify-center"
                                                >
                                                    <span className="flex h-8 w-8 items-center justify-center rounded-full bg-white/90 text-red-700"><Icon name="trash" /></span>
                                                </button>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>

                            {libraryError && (
                                <div role="alert" className="flex flex-wrap items-center justify-center gap-3 py-4 text-sm text-red-700">
                                    {libraryError}
                                    <button type="button" onClick={() => fetchLibrary(mediaItems.length > 0 ? mediaPage + 1 : 1)} className="min-h-11 px-2 font-bold underline">{__('Try again')}</button>
                                </div>
                            )}

                            {mediaHasMore && !libraryError && (
                                <div className="flex justify-center py-4">
                                    <button
                                        type="button"
                                        onClick={() => fetchLibrary(mediaPage + 1)}
                                        disabled={loading}
                                        className="min-h-11 rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 hover:bg-slate-100"
                                    >
                                        {loading ? __('Loading…') : __('Show more')}
                                    </button>
                                </div>
                            )}
                        </>
                    )}

                    {tab === 'openverse' && (
                        <>
                            <form onSubmit={searchOpenverse} className="mb-2 flex gap-2">
                                <input type="text" aria-label={__('Search for free photos')} value={openverseQuery} onChange={e => setOpenverseQuery(e.target.value)} placeholder={__('For example, Kyoto temple')} className="h-11 min-w-0 flex-1 rounded-lg border border-slate-300 px-3 text-sm text-slate-900 outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500" />
                                <button type="submit" className={primaryButton}>{__('Search')}</button>
                            </form>
                            <p className="mb-5 text-xs leading-5 text-slate-600">{__('The photos come from openverse.org. That site and the sites that keep the pictures can see your internet address. The name of the photographer is added to the picture.')}</p>

                            {loading ? <Spinner>{__('Searching…')}</Spinner> : (
                                <ul className="grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4">
                                    {openverseResults.map(item => {
                                        const errorState = openverseImageErrors[item.id];
                                        const previewSrc = errorState === 'fallback' ? item.url : (item.thumbnail || item.url);
                                        const attributionText = htmlToPlainText(
                                            item.html_attribution
                                            || item.attribution
                                            || (item.creator ? sprintf(__('Photo by %s'), item.creator) : __('Photo by Unknown'))
                                        );
                                        return (
                                            <li key={item.id}>
                                                <button type="button" aria-label={item.title ? sprintf(__('Use %s'), item.title) : __('Use this photo')} onClick={() => handleSelectImage(item, true)} className="flex aspect-square w-full items-center justify-center overflow-hidden rounded-lg border-4 border-transparent bg-slate-200 hover:border-indigo-300">
                                                    {errorState === 'broken' ? (
                                                        <span className="p-3 text-center text-sm text-slate-700">{__('The picture cannot be shown here')}</span>
                                                    ) : (
                                                        <img
                                                            src={previewSrc}
                                                            className="h-full w-full object-cover"
                                                            alt=""
                                                            loading="lazy"
                                                            decoding="async"
                                                            referrerPolicy="no-referrer"
                                                            onError={(e) => {
                                                                e.currentTarget.onerror = null;
                                                                setOpenverseImageErrors(prev => ({
                                                                    ...prev,
                                                                    [item.id]: errorState === 'fallback' || !item.thumbnail || item.thumbnail === item.url ? 'broken' : 'fallback'
                                                                }));
                                                            }}
                                                        />
                                                    )}
                                                </button>
                                                <p className="line-clamp-2 text-xs leading-5 text-slate-600">{attributionText}</p>
                                                <a href={item.foreign_landing_url || item.url} target="_blank" rel="noopener noreferrer" aria-label={item.title ? sprintf(__('Where %s comes from'), item.title) : __('Where this photo comes from')} className="flex min-h-11 items-center text-sm font-bold text-indigo-700 underline">{__('Where it comes from')}</a>
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </>
                    )}
                </div>

                {tab === 'library' && selected.length > 0 && (
                    <div className="flex shrink-0 items-center justify-between gap-3 border-t border-slate-200 px-4 py-3">
                        <p role="status" className="text-sm font-bold text-slate-800">{sprintf(_n('%d chosen', '%d chosen', selected.length), selected.length)}</p>
                        <button type="button" onClick={confirmMultiple} className={primaryButton}>{_n('Use it', 'Use them', selected.length)}</button>
                    </div>
                )}
            </div>
        </div>
    );
}
