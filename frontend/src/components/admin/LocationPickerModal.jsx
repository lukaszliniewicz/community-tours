import React, { useCallback, useRef, useState } from 'react';
import { apiGet } from '../../api/client';
import MapLibrePointPicker from '../../features/map/MapLibrePointPicker';
import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import { useTourStore } from '../../store/tourStore';
import Icon from '../Icon';
import DialogHeader from '../ui/DialogHeader';
import { useDialog } from '../ui/useDialog';
import { __, _n, sprintf } from '../../i18n';

export default function LocationPickerModal({ tourId, initialCoords, initialSearch, onConfirm, onCancel, title = __('Choose a place on the map'), confirmLabel = __('Use this place'), zIndexClass = 'z-[1000000]', preferredProvider }) {
    // Without a place to start from, the map opens where the tour is.
    const [coords, setCoords] = useState(() => (
        [initialCoords, ...useTourStore.getState().allStops.map(stop => stop.coords)]
            .find(place => place?.some(Number))?.map(Number) || [0, 0]
    ));
    const [searchQuery, setSearchQuery] = useState(initialSearch || '');
    const [selectedLocationName, setSelectedLocationName] = useState(initialSearch || '');
    const [searchResults, setSearchResults] = useState([]);
    const [isSearching, setIsSearching] = useState(false);
    const [searchError, setSearchError] = useState('');
    const googleKey = window.communityTourData?.googleMapsApiKey || window.communityTourAdminData?.googleMapsApiKey;
    const initialProvider = preferredProvider === 'google' && googleKey ? 'google' : (preferredProvider === 'osm' ? 'osm' : (googleKey ? 'google' : 'osm'));
    const [provider, setProvider] = useState(initialProvider);

    const dialogRef = useRef(null);
    useModalBackNavigation(true, onCancel);
    useDialog(dialogRef, onCancel);

    const movePin = useCallback((place) => {
        setCoords(place);
        // The name found by the search belongs to the place that was found.
        setSelectedLocationName('');
    }, []);

    const handleSearch = async (e) => {
        e?.preventDefault();
        if (!searchQuery.trim() || !Number.isInteger(Number(tourId)) || Number(tourId) <= 0) return;
        setIsSearching(true);
        setSearchError('');
        try {
            const results = await apiGet(`locations/search?query=${encodeURIComponent(searchQuery)}&provider=${provider}&tour_id=${encodeURIComponent(String(tourId))}`);
            
            setSearchResults(results);
            if (results.length > 0) {
                setCoords([results[0].lat, results[0].lng]);
                setSelectedLocationName(results[0].name);
            } else {
                setSearchError(__('Nothing was found. Try a shorter address, or tap the place on the map.'));
            }
        } catch (err) {
            console.error('Search failed', err);
            setSearchError(err.message);
        }
        setIsSearching(false);
    };

    return (
        <div className={`fixed inset-0 ${zIndexClass} bg-slate-900/60 backdrop-blur-sm flex items-center justify-center sm:p-6`} onClick={(e) => { if(e.target === e.currentTarget) onCancel(); }}>
            <div ref={dialogRef} role="dialog" aria-modal="true" aria-label={title} tabIndex={-1} className="outline-none bg-white shadow-2xl w-full max-w-5xl flex flex-col h-[100dvh] sm:h-[85dvh] sm:rounded-2xl overflow-hidden animate-in zoom-in-95 duration-200">
                <DialogHeader onClose={onCancel}>{title}</DialogHeader>

                <div className="p-3 bg-white flex flex-col sm:flex-row gap-3 sm:p-4 sm:pb-0 shrink-0">
                    <div className="flex-1 flex flex-col sm:flex-row gap-2">
                        <div className="flex flex-1 gap-2">
                            <input 
                                type="text" 
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                onKeyDown={(e) => e.key === 'Enter' && handleSearch(e)}
                                aria-label={__('Search for a place')}
                                placeholder={__('Address or place')}
                                className="min-h-11 min-w-0 flex-1 border border-slate-300 rounded-lg px-4 text-base focus:ring-2 focus:ring-indigo-500 outline-none"
                            />
                            {googleKey && (
                                <select 
                                    value={provider} 
                                    onChange={(e) => setProvider(e.target.value)}
                                    aria-label={__('Search with')}
                                    className="min-h-11 border border-slate-300 rounded-lg px-3 text-sm focus:ring-2 focus:ring-indigo-500 outline-none bg-slate-50"
                                >
                                    <option value="google">{__('Google Maps')}</option>
                                    <option value="osm">{__('OpenStreetMap')}</option>
                                </select>
                            )}
                        </div>
                        <button type="button" onClick={handleSearch} disabled={isSearching} className="bg-indigo-600 hover:bg-indigo-700 text-white min-h-11 px-6 rounded-lg text-sm font-bold transition-colors disabled:opacity-50 whitespace-nowrap shadow-sm">
                            {isSearching ? <Icon name="circle-notch" className="animate-spin" /> : __('Search')}
                        </button>
                    </div>
                </div>
                
                <p className="shrink-0 bg-white px-4 pb-2 text-sm text-slate-700 sm:pt-2">
                    {__('Tap the map or drag the pin.')}
                    <span role="status" className="sr-only">{searchResults.length > 0 && sprintf(_n('%d place found', '%d places found', searchResults.length), searchResults.length)}</span>
                </p>
                {searchError && <p role="alert" className="shrink-0 bg-red-50 px-4 py-2 text-sm text-red-800">{searchError}</p>}

                <div className="flex-1 relative bg-slate-100 z-0">
                    <MapLibrePointPicker
                        coordinates={coords}
                        onChange={movePin}
                    />
                    
                    {/* Overlay for search results */}
                    {searchResults.length > 0 && (
                        <div className="absolute top-4 left-4 right-4 sm:right-auto sm:w-96 bg-white/95 backdrop-blur-md rounded-xl shadow-2xl border border-slate-200 max-h-72 overflow-y-auto z-[1000] custom-scrollbar">
                            <div className="py-1 pl-4 pr-1 border-b border-slate-100 flex justify-between items-center sticky top-0 bg-white/95 backdrop-blur-md">
                                <span className="text-sm font-bold text-slate-800">{__('Found')}</span>
                                <button type="button" onClick={() => setSearchResults([])} aria-label={__('Close the list')} className="flex h-11 w-11 items-center justify-center rounded-full text-slate-700 transition-colors hover:bg-slate-100"><Icon name="xmark" /></button>
                            </div>
                            <div className="py-1">
                                {searchResults.map((res, i) => (
                                    <button 
                                        key={i}
                                        type="button"
                                        onClick={() => {
                                            setCoords([res.lat, res.lng]);
                                            setSelectedLocationName(res.name);
                                            setSearchResults([]);
                                        }}
                                        className="w-full text-left px-4 py-3 hover:bg-indigo-50 border-b border-slate-100 last:border-0 text-sm transition-colors flex items-start gap-3 group"
                                    >
                                        <Icon name="location-dot" className="text-slate-600 mt-0.5 transition-colors" />
                                        <span className="text-slate-700 group-hover:text-indigo-800">{res.name}</span>
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                </div>
                
                <div className="p-3 border-t border-slate-200 bg-white flex sm:p-4 justify-between items-center z-10 shrink-0">
                    <p className="mr-4 hidden min-w-0 truncate text-sm text-slate-600 sm:block">{selectedLocationName}</p>
                    <div className="flex gap-3 w-full sm:w-auto">
                        <button type="button" onClick={onCancel} className="flex-1 sm:flex-none min-h-12 px-6 rounded-lg text-sm font-bold text-slate-600 bg-white border border-slate-300 hover:bg-slate-50 hover:text-slate-800 transition-colors">{__('Cancel')}</button>
                        <button type="button" onClick={() => onConfirm(coords, selectedLocationName)} className="flex-1 sm:flex-none min-h-12 px-6 rounded-lg text-sm font-bold text-white bg-indigo-600 hover:bg-indigo-700 shadow-md transition-colors flex items-center justify-center">
                            {confirmLabel}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
