import React, { useEffect, useRef, useState } from 'react';
import { useTourStore } from '../store/tourStore';
import { useModalBackNavigation } from '../hooks/useModalBackNavigation';
import { findById, idsMatch } from '../utils/idUtils';

import SearchWorker from '../workers/searchWorker?worker';
import { wrap } from 'comlink';
import Icon from './Icon';
import { useDialog } from './ui/useDialog';
import { __, sprintf } from '../i18n';

const worker = new SearchWorker();
const searchApi = wrap(worker);

const getStoryParentId = (story) => {
    const parentId = parseInt(story.parent_id, 10);
    return parentId > 0 ? parentId : story.id;
};

const getMapTarget = (stop) => {
    if (!Array.isArray(stop?.coords) || stop.coords.length < 2) return null;

    const lat = parseFloat(stop.coords[0]);
    const lng = parseFloat(stop.coords[1]);
    if (!Number.isFinite(lat) || !Number.isFinite(lng) || (lat === 0 && lng === 0)) return null;

    return { lat, lng };
};

function ResultCard({ result, onOpen }) {
    return (
        <button
            type="button"
            onClick={() => onOpen(result)}
            className="w-full text-left bg-white hover:bg-indigo-50 border border-slate-200 hover:border-indigo-200 rounded-2xl p-3 flex gap-3 transition-all shadow-sm group"
        >
            <div className="w-16 h-16 rounded-xl bg-slate-100 overflow-hidden shrink-0 flex items-center justify-center border border-slate-200">
                {result.image ? (
                    <img src={result.image} alt="" className="w-full h-full object-cover group-hover:scale-105 transition-transform" loading="lazy" decoding="async" />
                ) : (
                    <Icon name={result.type === 'stop' ? 'map-location-dot' : 'comments'} className="text-slate-500 text-2xl" />
                )}
            </div>
            <div className="min-w-0 flex-1">
                <div className="font-bold leading-snug text-slate-800 group-hover:text-indigo-700 line-clamp-2">{result.title}</div>
                {result.subtitle && <div className="truncate text-sm text-slate-600">{result.subtitle}</div>}
                {result.snippet && <div className="mt-1 text-sm leading-snug text-slate-600 line-clamp-2">{result.snippet}</div>}
            </div>
            <div className="self-center text-slate-500 group-hover:text-indigo-700 transition-colors">
                <Icon name="arrow-right" />
            </div>
        </button>
    );
}

export default function SearchModal({ onClose }) {
    const dialogRef = useRef(null);
    const [query, setQuery] = useState('');
    const [results, setResults] = useState({ stops: [], stories: [] });
    const [isSearching, setIsSearching] = useState(false);

    const allStops = useTourStore(state => state.allStops);
    const filteredStops = useTourStore(state => state.filteredStops);
    const allTourStories = useTourStore(state => state.allTourStories);
    const itinerary = useTourStore(state => state.itinerary);
    const stopTypeFilter = useTourStore(state => state.stopTypeFilter);
    const setActiveStep = useTourStore(state => state.setActiveStep);
    const setStopTypeFilter = useTourStore(state => state.setStopTypeFilter);
    const setFullscreenStop = useTourStore(state => state.setFullscreenStop);
    const setFullscreenTour = useTourStore(state => state.setFullscreenTour);
    const setTourFullscreenTab = useTourStore(state => state.setTourFullscreenTab);
    const setActiveGlobalStoryId = useTourStore(state => state.setActiveGlobalStoryId);
    const setShowProfileView = useTourStore(state => state.setShowProfileView);
    const setMapClickLocation = useTourStore(state => state.setMapClickLocation);
    const setMapPanTarget = useTourStore(state => state.setMapPanTarget);

    useModalBackNavigation(true, onClose);

    useDialog(dialogRef, onClose);

    useEffect(() => {
        if (!query.trim()) {
            setResults({ stops: [], stories: [] });
            setIsSearching(false);
            return;
        }

        setIsSearching(true);
        let isActive = true;

        const performSearch = async () => {
            try {
                // Pass raw data to the worker. For extremely large arrays, consider not doing this on every keystroke,
                // but for typical tour sizes (<1000 items), postMessage cloning is extremely fast.
                const res = await searchApi.searchTour(query, allStops, allTourStories, itinerary);
                if (isActive) {
                    setResults(res);
                    setIsSearching(false);
                }
            } catch (error) {
                console.error('Search worker error:', error);
                if (isActive) setIsSearching(false);
            }
        };

        const debounceTimer = setTimeout(performSearch, 150);
        return () => {
            isActive = false;
            clearTimeout(debounceTimer);
        };
    }, [query, allStops, allTourStories, itinerary]);

    const openStop = (searchStop) => {
        const stop = findById(filteredStops, searchStop?.id) || findById(allStops, searchStop?.id) || searchStop;
        if (!stop?.id) return;

        const isVisibleOnMap = filteredStops.some(item => idsMatch(item.id, stop.id));
        if (!isVisibleOnMap && stopTypeFilter !== 'all') {
            setStopTypeFilter('all');
        }

        const mapTarget = getMapTarget(stop);
        setShowProfileView(false);
        setFullscreenTour(false);
        setActiveGlobalStoryId(null);
        setMapClickLocation(null);
        setActiveStep(stop.id);
        if (mapTarget) setMapPanTarget(mapTarget);
        setFullscreenStop(stop);
        onClose();
    };

    const openStory = (story) => {
        setShowProfileView(false);
        setFullscreenStop(null);
        setFullscreenTour(true);
        setTourFullscreenTab('stories');
        const parentId = getStoryParentId(story);
        setActiveGlobalStoryId(findById(allTourStories, parentId)?.id ?? parentId);
        onClose();
    };

    const openResult = (result) => (result.type === 'stop' ? openStop(result.stop) : openStory(result.story));

    const totalResults = results.stops.length + results.stories.length;
    const hasQuery = query.trim().length > 0;

    return (
        <div className="fixed inset-0 z-[1000005] flex items-start justify-center bg-slate-950/70 sm:p-6" onClick={onClose}>
            <div ref={dialogRef} role="dialog" aria-modal="true" aria-label={__('Search')} tabIndex={-1} className="outline-none w-full flex h-full max-w-3xl flex-col overflow-hidden bg-slate-50 shadow-2xl sm:mt-10 sm:h-auto sm:rounded-2xl animate-in fade-in zoom-in-95 duration-200" onClick={e => e.stopPropagation()}>
                <div className="flex shrink-0 items-center gap-3 border-b border-slate-200 bg-white py-2 pl-4 pr-2">
                    <Icon name="magnifying-glass" className="text-lg text-slate-600" />
                    <input
                        data-autofocus
                        type="search"
                        aria-label={__('Search the tour')}
                        value={query}
                        onChange={e => setQuery(e.target.value)}
                        placeholder={__('Search stops and stories')}
                        className="flex-1 bg-transparent outline-none min-h-11 text-lg text-slate-800 placeholder:text-slate-500 min-w-0"
                    />
                    <button type="button" onClick={onClose} aria-label={__('Close search')} className="h-11 shrink-0 rounded-full px-3 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100">
                        {__('Close')}
                    </button>
                </div>

                <div className="min-h-0 flex-1 overflow-y-auto custom-scrollbar p-4 sm:max-h-[70dvh] sm:p-5">
                    {!hasQuery ? (
                        <p className="px-2 py-6 text-center text-base text-slate-600">{__('Type a place, a topic or a person. The search looks in stops, stories and photo captions.')}</p>
                    ) : isSearching && totalResults === 0 ? (
                        <div role="status" className="text-center py-12 px-6 font-bold text-slate-600">
                            <Icon name="circle-notch" className="animate-spin mr-2" /> {__('Searching...')}
                        </div>
                    ) : totalResults === 0 ? (
                        <div className="text-center py-12 px-6 text-slate-600">
                            <p className="text-base font-bold text-slate-800">{sprintf(__('Nothing found for “%s”'), query)}</p>
                            <p className="text-sm mt-1">{__('Try a shorter word, or the name of a place or a person.')}</p>
                        </div>
                    ) : (
                        <div className="space-y-5">
                            {results.stops.length > 0 && (
                                <section>
                                    <h2 className="mb-2 px-1 text-base font-bold text-slate-800">{__('Stops')}</h2>
                                    <div className="space-y-2">
                                        {results.stops.map(result => <ResultCard key={result.id} result={result} onOpen={openResult} />)}
                                    </div>
                                </section>
                            )}
                            {results.stories.length > 0 && (
                                <section>
                                    <h2 className="mb-2 px-1 text-base font-bold text-slate-800">{__('Stories')}</h2>
                                    <div className="space-y-2">
                                        {results.stories.map(result => <ResultCard key={result.id} result={result} onOpen={openResult} />)}
                                    </div>
                                </section>
                            )}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
