import React, { useState, useEffect, useMemo, useRef } from 'react';
import { useTourStore } from '../store/tourStore';
import { STOP_ARCHETYPES } from '../utils/tourUtils';
import { formatDate } from '../utils/dayDate';
import { getLargeUrl, getStopPrimaryImageUrl } from '../utils/mediaUtils';
import Avatar from './ui/Avatar';
import { useDialog } from './ui/useDialog';
import Icon from './Icon';
import SlideshowViewport from './slideshow/SlideshowViewport';
import { useStoryActions } from '../features/stories/useStoryActions';
import {
    SLIDESHOW_STOP_TYPES,
    buildSlideshowSlides,
    getAllSlideshowStopTypes,
    getHighlightSlideshowStopTypes,
} from '../features/slideshow/slideshowModel';
import { __, sprintf } from '../i18n';

const headerButton = 'w-11 h-11 rounded-full bg-black/40 hover:bg-black/60 backdrop-blur-md flex items-center justify-center text-white transition-colors shadow-lg z-[1000]';
// Above this many slides, separate bars become too thin to see.
const MAX_PROGRESS_SEGMENTS = 30;

function ProgressBar({ index, total }) {
    const continuous = total > MAX_PROGRESS_SEGMENTS;
    return (
        <div role="progressbar" aria-label={__('Slide')} aria-valuemin={1} aria-valuemax={total} aria-valuenow={index + 1} className="flex flex-1 items-center gap-1">
            {continuous ? (
                <>
                    <div className="h-1 flex-1 rounded-full bg-white/30 overflow-hidden">
                        <div className="h-full bg-white transition-all duration-300" style={{ width: `${((index + 1) / total) * 100}%` }} />
                    </div>
                    <span className="ml-2 text-xs font-bold text-white/80 whitespace-nowrap">{index + 1} / {total}</span>
                </>
            ) : Array.from({ length: total }, (_, idx) => (
                <div key={idx} className="h-1 flex-1 rounded-full bg-white/30 overflow-hidden">
                    <div className={`h-full bg-white transition-all duration-300 ${idx <= index ? 'w-full' : 'w-0'}`}></div>
                </div>
            ))}
        </div>
    );
}

function SettingsToggle({ checked, onChange, label }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            onClick={(e) => { e.stopPropagation(); onChange(!checked); }}
            className="flex min-h-11 w-full items-center justify-between gap-3 rounded-lg px-2 py-2 text-left text-sm font-bold text-slate-700 hover:bg-slate-50"
        >
            <span>{label}</span>
            <span className={`relative h-5 w-9 shrink-0 rounded-full transition-colors ${checked ? 'bg-indigo-600' : 'bg-slate-300'}`}>
                <span className={`absolute left-0 top-0.5 h-4 w-4 rounded-full bg-white shadow transition-transform ${checked ? 'translate-x-4' : 'translate-x-0.5'}`}></span>
            </span>
        </button>
    );
}

export default function StorySlideshow({ isViewMode, onCloseViewMode, onEnterPip }) {
    const showStorySlideshow = useTourStore(state => state.showStorySlideshow);
    const setShowStorySlideshow = useTourStore(state => state.setShowStorySlideshow);
    const setSlideshowStories = useTourStore(state => state.setSlideshowStories);
    const slideshowStories = useTourStore(state => state.slideshowStories);
    const slideshowStartIndex = useTourStore(state => state.slideshowStartIndex);
    const allStops = useTourStore(state => state.allStops);
    const itinerary = useTourStore(state => state.itinerary);
    const allTourStories = useTourStore(state => state.allTourStories);
    const activeStep = useTourStore(state => state.activeStep);
    const setActiveStep = useTourStore(state => state.setActiveStep);
    const attributions = useTourStore(state => state.attributions);
    const formatTextWithMentions = useTourStore(state => state.formatTextWithMentions);
    const isSlideshowPip = useTourStore(state => state.isSlideshowPip);
    const setIsSlideshowPip = useTourStore(state => state.setIsSlideshowPip);
    const tourDetails = useTourStore(state => state.tourDetails);
    const canPostStory = useTourStore(state => state.canPostStory);
    const setFullscreenTour = useTourStore(state => state.setFullscreenTour);
    const setTourFullscreenTab = useTourStore(state => state.setTourFullscreenTab);
    const setActiveGlobalStoryId = useTourStore(state => state.setActiveGlobalStoryId);
    const setStoryModalItem = useTourStore(state => state.setStoryModalItem);
    const [currentIndex, setCurrentIndex] = useState(0);
    const { canManage, deleteStory } = useStoryActions();

    const dialogRef = useRef(null);
    const touchStartRef = useRef(null);
    const touchEndRef = useRef(null);
    const minSwipeDistance = 50;

    const handleClose = () => {
        setIsSlideshowPip(false);
        setShowStorySlideshow(false);
        if (isViewMode && onCloseViewMode) onCloseViewMode();
    };

    const nextSlide = () => {
        if (index < slides.length - 1) {
            setCurrentIndex(index + 1);
        } else {
            handleClose();
        }
    };

    const prevSlide = () => {
        if (index > 0) setCurrentIndex(index - 1);
    };

    // The views behind the slideshow swipe between stops, so touches stay here.
    const onTouchStart = (e) => {
        e.stopPropagation();
        touchEndRef.current = null;
        touchStartRef.current = { x: e.targetTouches[0].clientX, y: e.targetTouches[0].clientY };
    };
    const onTouchMove = (e) => {
        e.stopPropagation();
        touchEndRef.current = { x: e.targetTouches[0].clientX, y: e.targetTouches[0].clientY };
    };
    const onTouchEndHandler = (e) => {
        e.stopPropagation();
        if (!touchStartRef.current || !touchEndRef.current) return;
        if (e.target.closest('.no-swipe')) return;

        const distanceX = touchStartRef.current.x - touchEndRef.current.x;
        const distanceY = touchStartRef.current.y - touchEndRef.current.y;
        
        if (Math.abs(distanceX) > minSwipeDistance && Math.abs(distanceX) > Math.abs(distanceY) * 1.5) {
            if (distanceX > 0) nextSlide();
            if (distanceX < 0) prevSlide();
        }
    };

    const isActive = showStorySlideshow || isViewMode || isSlideshowPip;
    const activeStories = isViewMode ? allTourStories : slideshowStories;

    const [settingsOpen, setSettingsOpen] = useState(false);
    const [enabledStopTypes, setEnabledStopTypes] = useState(getAllSlideshowStopTypes);
    const [includeStories, setIncludeStories] = useState(true);
    const [includeTransfers, setIncludeTransfers] = useState(true);
    const tourStopTypes = SLIDESHOW_STOP_TYPES.filter(type => allStops.some(stop => stop.type === type));

    const applySlideshowPreset = (preset) => {
        setEnabledStopTypes(preset === 'highlights' ? getHighlightSlideshowStopTypes() : getAllSlideshowStopTypes());
        if (preset === 'all') {
            setIncludeStories(true);
            setIncludeTransfers(true);
        }
        setCurrentIndex(0);
    };

    const toggleStopType = (type) => {
        setEnabledStopTypes(prev => {
            const next = { ...prev, [type]: !prev[type] };
            return Object.values(next).some(Boolean) ? next : prev;
        });
        setCurrentIndex(0);
    };

    const updateIncludeStories = (value) => {
        setIncludeStories(value);
        setCurrentIndex(0);
    };

    const updateIncludeTransfers = (value) => {
        setIncludeTransfers(value);
        setCurrentIndex(0);
    };

    const slides = useMemo(() => {
        if (!isActive) return [];
        return buildSlideshowSlides({
            activeStories,
            allStops,
            enabledStopTypes,
            includeStories,
            includeTransfers,
            itinerary
        });
    }, [activeStories, allStops, enabledStopTypes, includeStories, includeTransfers, isActive, itinerary]);

    // Sync slideshow index with map selection while in PIP
    useEffect(() => {
        if (isSlideshowPip && slides.length > 0) {
            const idx = slides.findIndex(s => s.type === 'cover' && s.stop.id === activeStep);
            if (idx >= 0 && idx !== currentIndex) {
                setCurrentIndex(idx);
            }
        }
    }, [activeStep, isSlideshowPip, slides, currentIndex]);

    // Filters and deletions can shorten the list under the current position.
    const index = Math.min(currentIndex, Math.max(0, slides.length - 1));
    useEffect(() => {
        if (index !== currentIndex) setCurrentIndex(index);
    }, [index, currentIndex]);

    useEffect(() => {
        [currentIndex - 1, currentIndex, currentIndex + 1].forEach(position => {
            const slide = slides[position];
            if (!slide || slide.type !== 'media' || slide.media?.type === 'video') return;
            const url = getLargeUrl(slide.media);
            if (!url) return;
            const img = new Image();
            img.src = url;
        });
    }, [currentIndex, slides]);

    const wasActive = useRef(false);
    useEffect(() => {
        if (isActive && !wasActive.current && slides.length > 0) {
            wasActive.current = true;
            if (isViewMode) {
                const startIdx = slides.findIndex(s => s.type === 'cover' && s.stop.id === activeStep);
                setCurrentIndex(startIdx >= 0 ? startIdx : 0);
            } else {
                const startingSlide = Math.max(0, slides.findIndex(s => s.story && s.story.id === slideshowStartIndex));
                setCurrentIndex(startingSlide);
            }
        }
        if (!isActive) {
            wasActive.current = false;
        }
    }, [isActive, isViewMode, activeStep, slideshowStartIndex, slides]);

    useDialog(dialogRef, () => (settingsOpen ? setSettingsOpen(false) : handleClose()), {
        open: isActive && !isSlideshowPip,
        onKeyDown: (event, target) => {
            if (target.closest?.('video, input, textarea, select')) return;
            if (event.key === 'ArrowRight' && slides.length) {
                event.preventDefault();
                nextSlide();
            } else if (event.key === 'ArrowLeft') {
                event.preventDefault();
                prevSlide();
            }
        },
    });

    if (!isActive) return null;

    const openStoryForEditing = (story) => {
        setShowStorySlideshow(false);
        setIsSlideshowPip(false);
        if (isViewMode && onCloseViewMode) onCloseViewMode();
        setFullscreenTour(true);
        setTourFullscreenTab('stories');
        setActiveGlobalStoryId(story.parent_id && story.parent_id !== "0" && story.parent_id !== 0 ? story.parent_id : story.id);
    };

    const manageControls = (story) => {
        if (!canManage(story)) return null;
        return (
            <div className="flex items-center gap-1">
                <button type="button" onClick={() => openStoryForEditing(story)} className={`${headerButton} hover:bg-indigo-600/80`} title={__('Edit story')} aria-label={__('Edit story')}>
                    <Icon name="pen" />
                </button>
                <button type="button" onClick={() => deleteStory(story)} className={`${headerButton} hover:bg-red-600/80`} title={__('Delete story')} aria-label={__('Delete story')}>
                    <Icon name="trash" />
                </button>
            </div>
        );
    };

    if (isSlideshowPip) {
        if (!slides.length) return null;
        const pipStop = slides[index]?.stop;
        const pipImage = pipStop ? getStopPrimaryImageUrl(pipStop, 'card') : '';
        return (
            <div 
                className="fixed bottom-24 right-4 md:bottom-8 md:right-8 w-44 h-28 sm:w-56 sm:h-36 bg-slate-900 rounded-xl shadow-[0_10px_40px_rgba(0,0,0,0.5)] z-[100000] overflow-hidden cursor-pointer group border-2 border-white/30 hover:border-indigo-400 transition-all transform hover:scale-105 pointer-events-auto animate-in slide-in-from-bottom-8 fade-in"
                onClick={() => setIsSlideshowPip(false)}
                role="button"
                tabIndex={0}
                aria-label={__('Resume slideshow')}
                onKeyDown={(e) => {
                    if (e.target === e.currentTarget && (e.key === 'Enter' || e.key === ' ')) {
                        e.preventDefault();
                        setIsSlideshowPip(false);
                    }
                }}
            >
                {pipImage ? (
                    <img src={pipImage} className="w-full h-full object-cover opacity-60 group-hover:opacity-40 transition-opacity" alt={__('PIP Preview')} />
                ) : (
                    <div className="w-full h-full bg-slate-800 flex items-center justify-center">
                        <Icon name={pipStop ? (STOP_ARCHETYPES[pipStop.type]?.icon || 'image') : 'image'} className="text-4xl text-slate-700 opacity-50" />
                    </div>
                )}
                <div className="absolute inset-0 flex flex-col items-center justify-center">
                    <div className="w-10 h-10 bg-indigo-600/90 backdrop-blur-sm rounded-full flex items-center justify-center mb-2 group-hover:scale-110 transition-transform shadow-lg border border-white/20">
                        <Icon name="play" className="text-white ml-1" />
                    </div>
                    <span className="text-white text-xs font-bold drop-shadow-md">{__('Resume slideshow')}</span>
                </div>
                {pipStop && (
                    <div className="absolute top-2 left-2 bg-black/60 backdrop-blur-sm text-white text-xs font-bold px-2 py-0.5 rounded shadow-sm truncate max-w-[70%] border border-white/10">
                        {sprintf(__('Stop %s'), pipStop.marker_label || '')}
                    </div>
                )}
                <button 
                    onClick={(e) => {
                        e.stopPropagation();
                        setIsSlideshowPip(false);
                        setShowStorySlideshow(false);
                        if (isViewMode && onCloseViewMode) onCloseViewMode();
                    }}
                    aria-label={__('Close slideshow')}
                    className="absolute top-0 right-0 w-11 h-11 bg-black/60 hover:bg-red-600 backdrop-blur-sm rounded-full flex items-center justify-center text-white transition-colors border border-white/10"
                    title={__('Close slideshow')}
                >
                    <Icon name="xmark" />
                </button>
            </div>
        );
    }

    const currentSlide = slides[index];

    const openAddStoryForCurrentSlide = (e) => {
        e.stopPropagation();
        if (!canPostStory || !currentSlide) return;

        setShowStorySlideshow(false);
        setIsSlideshowPip(false);
        if (isViewMode && onCloseViewMode) onCloseViewMode();

        if (currentSlide.stop?.id) {
            setStoryModalItem({ ...currentSlide.stop, openAddStory: true });
            return;
        }

        const lat = parseFloat(currentSlide.story?.lat);
        const lng = parseFloat(currentSlide.story?.lng);
        if (!Number.isFinite(lat) || !Number.isFinite(lng) || (lat === 0 && lng === 0)) {
            setStoryModalItem({ generalTourStory: true, title: tourDetails?.name, openAddStory: true });
            return;
        }
        setStoryModalItem({
            isCustomLocation: true,
            latlng: { lat, lng },
            title: currentSlide.stopTitle || __('A place on the map'),
            openAddStory: true
        });
    };

    const addStoryControl = canPostStory ? (
        <button
            type="button"
            onClick={openAddStoryForCurrentSlide}
            className={`${headerButton} hover:bg-indigo-600/80 pointer-events-auto`}
            title={__('Add story here')}
            aria-label={__('Add story here')}
        >
            <Icon name="plus" />
        </button>
    ) : null;

    const settingsControl = (
        <div className="relative mr-4 shrink-0 pointer-events-auto no-swipe">
            <button
                type="button"
                onClick={(e) => { e.stopPropagation(); setSettingsOpen(prev => !prev); }}
                className={headerButton}
                title={__('Slideshow settings')}
                aria-label={__('Slideshow settings')}
                aria-expanded={settingsOpen}
            >
                <Icon name="gear" />
            </button>
            {settingsOpen && (
                <div onClick={(e) => e.stopPropagation()} className="absolute left-0 top-12 z-[1200] w-72 max-h-[70dvh] overflow-y-auto rounded-2xl border border-white/20 bg-white text-slate-800 shadow-2xl">
                    <div className="border-b border-slate-100 px-4 py-3">
                        <div className="text-base font-bold text-slate-800">{__('What to show')}</div>
                    </div>
                    <div className="p-3">
                        <div className="mb-3 grid grid-cols-2 gap-2">
                            <button type="button" onClick={(e) => { e.stopPropagation(); applySlideshowPreset('all'); }} className="min-h-11 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-bold text-slate-700 hover:bg-indigo-50 hover:text-indigo-700">{__('Everything')}</button>
                            <button type="button" onClick={(e) => { e.stopPropagation(); applySlideshowPreset('highlights'); }} className="min-h-11 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-bold text-slate-700 hover:bg-indigo-50 hover:text-indigo-700">{__('Highlights')}</button>
                        </div>
                        <div className="space-y-1 border-b border-slate-100 pb-3">
                            <SettingsToggle checked={includeStories} onChange={updateIncludeStories} label={__('Stories')} />
                            <SettingsToggle checked={includeTransfers} onChange={updateIncludeTransfers} label={__('Journeys between stops')} />
                        </div>
                        <div className="pt-3">
                            <div className="mb-1 px-2 text-sm text-slate-600">{__('Types of stop')}</div>
                            <div className="space-y-1">
                                {tourStopTypes.map(type => (
                                    <SettingsToggle
                                        key={type}
                                        checked={!!enabledStopTypes[type]}
                                        onChange={() => toggleStopType(type)}
                                        label={tourDetails?.stop_type_labels?.[type] || STOP_ARCHETYPES[type]?.defaultLabel || type}
                                    />
                                ))}
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );

    const closeButton = (
        <button type="button" onClick={handleClose} className={headerButton} aria-label={__('Close slideshow')}>
            <Icon name="xmark" className="text-xl" />
        </button>
    );

    if (!currentSlide) {
        return (
            <div ref={dialogRef} role="dialog" aria-modal="true" aria-label={__('Slideshow')} tabIndex={-1} className="ct-story-slideshow fixed inset-0 z-[1000005] flex flex-col items-center justify-center gap-4 bg-black p-6 text-center text-white outline-none">
                <div className="absolute left-4 top-4 flex w-[calc(100%-2rem)] items-center justify-between">
                    {settingsControl}
                    {closeButton}
                </div>
                <p className="max-w-sm text-lg font-bold">
                    {allStops.length ? __('Nothing matches these slideshow settings.') : __('There is nothing to show yet.')}
                </p>
                {allStops.length > 0 && (
                    <button type="button" onClick={() => applySlideshowPreset('all')} className="min-h-11 rounded-full bg-indigo-600 px-6 py-2 text-sm font-bold hover:bg-indigo-500">
                        {__('Show everything')}
                    </button>
                )}
            </div>
        );
    }

    const renderHeader = () => {
        if (currentSlide.type === 'cover' || currentSlide.type === 'transit') {
            return (
                <div className="absolute top-0 left-0 right-0 z-50 p-4 sm:p-6 bg-gradient-to-b from-black/60 to-transparent pointer-events-none flex justify-between">
                    <div className="flex gap-1 mb-4 absolute top-6 left-6 right-32 px-4 items-center">
                        {settingsControl}
                        <ProgressBar index={index} total={slides.length} />
                    </div>
                    <div className="absolute top-6 right-6 z-[1000] flex gap-2 pointer-events-auto">
                        {addStoryControl}
                        {closeButton}
                    </div>
                </div>
            );
        }

        return (
            <div className="absolute top-0 left-0 right-0 z-50 p-4 sm:p-6 bg-gradient-to-b from-black/60 to-transparent pointer-events-none">
                {/* Progress Bars */}
                <div className="flex gap-1 mb-4 items-center">
                    {settingsControl}
                    <ProgressBar index={index} total={slides.length} />
                </div>
                
                {/* Author Info */}
                <div className="flex items-center justify-between pointer-events-auto">
                    <div className="flex items-center gap-4">
                        <Avatar src={currentSlide.story.author_avatar} className="h-12 w-12 text-xl shadow-lg md:h-14 md:w-14" />
                        <div className="flex flex-col">
                            <div className="text-white font-extrabold text-lg md:text-xl drop-shadow-lg tracking-tight leading-tight">
                                {currentSlide.story.author_name}
                            </div>
                            <div className="flex items-center gap-2 mt-1 flex-wrap">
                                <span className="bg-white/20 backdrop-blur-md px-2.5 py-0.5 rounded-md text-white font-bold text-xs shadow-sm border border-white/10">
                                    <Icon name="location-dot" className="mr-1.5 opacity-80" />
                                    {currentSlide.stopTitle}
                                </span>
                                <span className="text-white/90 text-xs drop-shadow-md">
                                    {formatDate(currentSlide.story.created_at)}
                                </span>
                            </div>
                        </div>
                    </div>
                    <div className="flex items-center gap-2">
                        {addStoryControl}
                        {manageControls(currentSlide.story)}
                        {closeButton}
                    </div>
                </div>
            </div>
        );
    };

    return (
        <SlideshowViewport
            allTourStories={allTourStories}
            attributions={attributions}
            currentIndex={index}
            currentSlide={currentSlide}
            dialogRef={dialogRef}
            formatTextWithMentions={formatTextWithMentions}
            header={renderHeader()}
            isViewMode={isViewMode}
            nextSlide={nextSlide}
            onEnterPip={onEnterPip}
            onTouchEndHandler={onTouchEndHandler}
            onTouchMove={onTouchMove}
            onTouchStart={onTouchStart}
            prevSlide={prevSlide}
            setActiveStep={setActiveStep}
            setIsSlideshowPip={setIsSlideshowPip}
            setShowStorySlideshow={setShowStorySlideshow}
            setSlideshowStories={setSlideshowStories}
            tourDetails={tourDetails}
        />
    );

}
