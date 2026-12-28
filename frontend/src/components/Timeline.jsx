import React, { useState, useRef, useEffect } from 'react';
import { useTourStore } from '../store/tourStore';
import { STOP_ARCHETYPES, TRANSIT_MODES, formatDistance, formatStopTime, getStopAddress, getStopLocationDetail } from '../utils/tourUtils';
import { getStopPrimaryImageUrl } from '../utils/mediaUtils';
import LinkCopyMenu from './LinkCopyMenu';
import { formatDayDate } from '../utils/dayDate';
import { hasShareSheet } from '../utils/shareLink';
import { shareBaseUrl } from '../utils/shareUrl';
import { idsMatch } from '../utils/idUtils';
import Icon from './Icon';
import { getStopTextClass } from '../utils/stopColor';
import { __, sprintf } from '../i18n';

const buildStopLink = (item) => {
    const url = shareBaseUrl();
    url.searchParams.set('stop', item.id);
    return url;
};

const getStopPlaceSummary = (item) => [getStopLocationDetail(item), getStopAddress(item)].filter(Boolean).join(' · ');

const ActionButtons = ({ item, canOpenStories, setStoryModalItem, loadingStories, storyCount }) => (
    <div className="hidden lg:flex absolute bottom-3 left-3 right-3 flex-wrap justify-center xl:justify-start gap-2 z-10 pointer-events-auto">
        <LinkCopyMenu buildUrl={() => buildStopLink(item)} buttonClassName="flex items-center justify-center w-11 h-11 bg-slate-900/60 hover:bg-slate-900/80 text-white rounded-lg border border-white/40 transition-colors shadow-sm" what="this stop" name={item.title} />
        {canOpenStories && (
            <button onClick={(e) => { e.stopPropagation(); setStoryModalItem(item); }} title={sprintf(__('Stories (%s)'), loadingStories ? '...' : storyCount)} aria-label={sprintf(__('Stories (%s)'), loadingStories ? '...' : storyCount)} className="flex items-center justify-center w-11 h-11 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg border border-white/40 transition-colors shadow-sm relative">
                <Icon name="comments" />
                {storyCount > 0 && <span className="absolute -top-1.5 -right-1.5 bg-rose-700 text-white text-xs font-bold h-5 min-w-5 px-1 rounded-full flex items-center justify-center shadow-sm border border-white/50">{storyCount}</span>}
            </button>
        )}
        {item.gmaps && (
            <a href={item.gmaps} target="_blank" rel="noreferrer" onClick={(e) => e.stopPropagation()} title={__('Open in Google Maps')} aria-label={__('Open in Google Maps')} className="flex items-center justify-center w-11 h-11 bg-slate-900/60 hover:bg-slate-900/80 text-white rounded-lg border border-white/40 transition-colors shadow-sm">
                <Icon name="map-location-dot" />
            </a>
        )}
        {item.wiki && (
            <a href={item.wiki} target="_blank" rel="noreferrer" onClick={(e) => e.stopPropagation()} title={__('Open in Wikipedia')} aria-label={__('Open in Wikipedia')} className="flex items-center justify-center w-11 h-11 bg-slate-900/60 hover:bg-slate-900/80 text-white rounded-lg border border-white/40 transition-colors shadow-sm">
                <Icon name="wikipedia-w" />
            </a>
        )}
    </div>
);

// The keyboard way into a stop; a span so that the heading can still be clamped.
const StopTitle = ({ title, onOpen }) => (
    <span
        role="button"
        tabIndex={0}
        className="pointer-events-auto"
        onClick={(e) => { e.stopPropagation(); onOpen(); }}
        onKeyDown={(e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                onOpen();
            }
        }}
    >
        {title}
    </span>
);

export default function Timeline({ onCollapse }) {
    const itinerary = useTourStore(state => state.itinerary);
    const filteredStops = useTourStore(state => state.filteredStops);
    const activeStep = useTourStore(state => state.activeStep);
    const setActiveStep = useTourStore(state => state.setActiveStep);
    const setStoryModalItem = useTourStore(state => state.setStoryModalItem);
    const stories = useTourStore(state => state.stories);
    const loadingStories = useTourStore(state => state.loadingStories);
    const canPostStory = useTourStore(state => state.canPostStory);
    const canComment = useTourStore(state => state.canComment);
    const setFullscreenStop = useTourStore(state => state.setFullscreenStop);
    const tourDetails = useTourStore(state => state.tourDetails);
    const setStopTypeFilter = useTourStore(state => state.setStopTypeFilter);
    const formatTextWithMentions = useTourStore(state => state.formatTextWithMentions);

    const mobileNavRef = useRef(null);
    const sidebarRef = useRef(null);
    const ultraNavRef = useRef(null);
    const touchStartRef = useRef(null);
    const touchEndRef = useRef(null);

    useEffect(() => {
        const scrollActive = (containerRef) => {
            if (containerRef.current) {
                const activeEl = containerRef.current.querySelector('.active-day-tab');
                if (activeEl) {
                    activeEl.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
                }
            }
        };
        const timer = setTimeout(() => {
            scrollActive(mobileNavRef);
            scrollActive(sidebarRef);
            scrollActive(ultraNavRef);
        }, 50);
        return () => clearTimeout(timer);
    }, [activeStep]);

    if (filteredStops.length === 0) return (
        <div className="absolute bottom-6 left-1/2 flex w-max max-w-[90vw] -translate-x-1/2 items-center gap-3 rounded-full bg-white/90 py-2 pl-6 pr-2 font-bold shadow-lg">
            {__('No stops match this filter.')}
            <button type="button" onClick={() => setStopTypeFilter('all')} className="min-h-11 shrink-0 rounded-full bg-indigo-600 px-4 text-sm text-white hover:bg-indigo-700">{__('Show all')}</button>
        </div>
    );

    let currentIndex = filteredStops.findIndex(item => idsMatch(item.id, activeStep));
    if (currentIndex === -1) currentIndex = 0;

    const getFirstVisibleStopId = (day) => {
        const dayStops = day?.stops || [];
        const visibleStop = dayStops.find(stop => filteredStops.some(filteredStop => idsMatch(filteredStop.id, stop.id)));
        return visibleStop?.id || null;
    };

    const isDayCurrent = (day) => (day?.stops || []).some(stop => idsMatch(stop.id, activeStep));

    const selectDay = (day) => {
        const firstStopId = getFirstVisibleStopId(day);
        if (firstStopId) setActiveStep(firstStopId);
    };

    const getTransitTooltip = (stop) => {
        if (!stop?.transit_to_next?.enabled) return '';
        const t = stop.transit_to_next;
        const modeLabel = TRANSIT_MODES[t.mode]?.label || __('Transit');
        return [modeLabel, t.provider, t.identifier, t.notes].filter(Boolean).join(' | ');
    };
    
    const item = filteredStops[currentIndex];
    const prevItem = currentIndex > 0 ? filteredStops[currentIndex - 1] : null;
    const nextItem = currentIndex < filteredStops.length - 1 ? filteredStops[currentIndex + 1] : null;

    const storyCount = stories[item.id]?.length || 0;
    const canOpenStories = canPostStory || canComment;

    // Swipe Navigation State
    const minSwipeDistance = 50;

    const onTouchStart = (e) => {
        touchEndRef.current = null;
        touchStartRef.current = { x: e.targetTouches[0].clientX, y: e.targetTouches[0].clientY };
    };

    const onTouchMove = (e) => {
        touchEndRef.current = { x: e.targetTouches[0].clientX, y: e.targetTouches[0].clientY };
    };

    const onTouchEndHandler = (e) => {
        if (!touchStartRef.current || !touchEndRef.current) return;
        
        // Prevent swipe if interacting with horizontally scrollable elements or elements marked as no-swipe
        if (e.target.closest('.custom-scrollbar') || e.target.closest('.overflow-x-auto') || e.target.closest('.no-swipe')) return;

        const distanceX = touchStartRef.current.x - touchEndRef.current.x;
        const distanceY = touchStartRef.current.y - touchEndRef.current.y;
        
        if (Math.abs(distanceX) > minSwipeDistance && Math.abs(distanceX) > Math.abs(distanceY) * 1.5) {
            if (distanceX > 0 && nextItem) setActiveStep(nextItem.id);
            if (distanceX < 0 && prevItem) setActiveStep(prevItem.id);
        }
    };

    return (
        <div 
            className="absolute bottom-0 left-0 w-full bg-white/95 backdrop-blur-2xl border-t border-slate-200 shadow-[0_-8px_32px_0_rgba(0,0,0,0.1)] z-[1000] transition-all duration-500"
            data-ct-timeline-panel="true"
            onTouchStart={onTouchStart}
            onTouchMove={onTouchMove}
            onTouchEnd={onTouchEndHandler}
        >
            
            {/* ======================================================================= */}
            {/* LAYOUT A: MOBILE & LAPTOP (Hidden on 2xl screens: >= 1536px)             */}
            {/* ======================================================================= */}
            <div className="flex flex-col lg:flex-row w-full max-h-[55dvh] lg:max-h-[40dvh] min-h-[200px] 2xl:hidden">
                
                {/* Phone and upright tablet: days in a row (< 1024px) */}
                <div className="w-full lg:hidden bg-slate-50 border-b border-slate-200 flex items-stretch justify-between shrink-0 shadow-sm relative z-10">
                    <div className="flex overflow-x-auto custom-scrollbar flex-1 min-w-0" ref={mobileNavRef}>
                        <div className="flex px-2 w-max">
                            {itinerary.map((day, dIdx) => {
                                const isCurrent = isDayCurrent(day);
                                const firstStopId = getFirstVisibleStopId(day);
                                const dayName = sprintf(__('Day %s'), day.day_number || (dIdx + 1));
                                 
                                return (
                                    <button 
                                        key={`mob-${day.id}`} 
                                        onClick={() => selectDay(day)}
                                        disabled={!firstStopId}
                                        className={`px-5 py-2 min-w-[80px] border-b-[3px] transition-colors flex flex-col items-center justify-center disabled:opacity-40 ${isCurrent ? 'active-day-tab border-indigo-600 text-indigo-700 bg-white' : 'border-transparent text-slate-600 hover:text-slate-800 hover:bg-slate-100/50'}`}
                                    >
                                        <span className="text-sm font-bold whitespace-nowrap">{dayName}</span>
                                        {formatDayDate(day, dayName) && <span className="text-xs font-medium leading-none mt-1 whitespace-nowrap">{formatDayDate(day, dayName)}</span>}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                    {onCollapse && (
                        <button 
                            onClick={onCollapse} 
                            className="shrink-0 bg-white border-l border-slate-200 px-4 text-sm font-bold text-indigo-700 flex items-center justify-center hover:bg-indigo-50 transition-colors"
                        >
                            <Icon name="map" className="mr-2" /> {__('Map')}
                        </button>
                    )}
                </div>

                {/* Laptop: days in a column (1024px - 1535px) */}
                <div className="hidden lg:block w-48 shrink-0 bg-slate-50/80 border-r border-slate-200 relative z-10">
                    <div className="absolute inset-0 overflow-y-auto custom-scrollbar py-2" ref={sidebarRef}>
                        {itinerary.map((day, dIdx) => {
                            const isCurrent = isDayCurrent(day);
                            const firstStopId = getFirstVisibleStopId(day);
                            const dayName = sprintf(__('Day %s'), day.day_number || (dIdx + 1));
                             
                            return (
                                <button 
                                    key={`lap-${day.id}`} 
                                    onClick={() => selectDay(day)}
                                    disabled={!firstStopId}
                                    className={`w-full px-4 py-4 text-sm font-bold text-center transition-colors border-l-4 group flex flex-col items-center justify-center ${
                                        isCurrent 
                                            ? 'active-day-tab bg-white text-indigo-700 border-indigo-600 shadow-sm' 
                                            : 'text-slate-600 hover:bg-white border-transparent'
                                    }`}
                                >
                                    {formatDayDate(day, dayName) ? (
                                        <>
                                            <span className="text-xs mb-1 leading-tight">{formatDayDate(day, dayName)}</span>
                                            <span className="line-clamp-3 leading-snug">{day.title || dayName}</span>
                                        </>
                                    ) : (
                                        <span className="line-clamp-3 leading-snug">{day.title || dayName}</span>
                                    )}
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* Content Area */}
                <div className="flex-1 min-h-0 flex flex-col lg:flex-row p-4 md:p-6 gap-6 overflow-y-auto lg:overflow-hidden relative">
                    
                    {/* Left: Image */}
                    <div className="w-full lg:w-64 xl:w-72 h-56 sm:h-64 lg:h-full lg:min-h-0 rounded-xl overflow-hidden shrink-0 shadow-md relative group cursor-pointer flex flex-col bg-slate-200" onClick={(e) => { e.stopPropagation(); setFullscreenStop(item); }}>
                        {getStopPrimaryImageUrl(item, 'card') ? (
                            <img src={getStopPrimaryImageUrl(item, 'card')} alt={item.title} loading="lazy" decoding="async" className="absolute inset-0 w-full h-full object-cover group-hover:scale-105 transition-transform duration-500" />
                        ) : (
                            <div className="absolute inset-0 flex items-center justify-center group-hover:scale-105 transition-transform duration-500">
                                <Icon name={STOP_ARCHETYPES[item.type]?.icon || 'image'} className="text-6xl text-slate-600 opacity-50" />
                            </div>
                        )}
    
                        {/* Gradient overlays adjusted to ensure text/buttons remain legible */}
                        <div className="absolute inset-0 bg-gradient-to-t from-slate-900/90 via-slate-900/20 to-transparent lg:from-slate-900/80 lg:via-slate-900/10 pointer-events-none"></div>
                        <div className="absolute inset-0 bg-black/0 group-hover:bg-black/10 transition-colors hidden lg:block pointer-events-none"></div>
                        
                        <div className={`absolute top-3 right-3 lg:right-auto lg:left-3 ${item.color} ${getStopTextClass(item.color)} text-xs tracking-tight leading-none font-bold w-8 h-8 rounded-full flex items-center justify-center shadow-md z-10`}>
                            {item.marker_label || item.sort_order}
                        </div>

                        {/* Mobile Header Overlay */}
                        <div className="absolute bottom-4 left-4 right-4 lg:hidden text-white pointer-events-none z-10">
                            <div className="flex flex-wrap items-center gap-2 mb-1.5">
                                <span className="text-xs font-bold px-2 py-0.5 rounded border border-white/40 bg-black/50 flex items-center">
                                    <Icon name={STOP_ARCHETYPES[item.type]?.icon || STOP_ARCHETYPES.landmark.icon} className="mr-1" /> 
                                    {tourDetails?.stop_type_labels?.[item.type] || STOP_ARCHETYPES[item.type]?.defaultLabel || STOP_ARCHETYPES.landmark.defaultLabel}
                                </span>
                                {formatStopTime(item.start_time, item.end_time, item.time_string) && (
                                    <span className="text-xs font-bold text-white/90 drop-shadow-md">
                                        <Icon name="clock" className="mr-1" />{formatStopTime(item.start_time, item.end_time, item.time_string)}
                                    </span>
                                )}
                                {getStopPlaceSummary(item) && (
                                    <span className="text-xs font-bold text-white/90 drop-shadow-md">
                                        {formatStopTime(item.start_time, item.end_time, item.time_string) ? '• ' : ''}{getStopPlaceSummary(item)}
                                    </span>
                                )}
                            </div>
                            <h2 className="text-xl sm:text-2xl font-extrabold text-white leading-snug pb-1 drop-shadow-lg line-clamp-2"><StopTitle title={item.title} onOpen={() => setFullscreenStop(item)} /></h2>
                        </div>

                        {/* Desktop Header Overlay Buttons */}
                        <ActionButtons 
                            item={item} 
                            canOpenStories={canOpenStories} 
                            setStoryModalItem={setStoryModalItem} 
                            loadingStories={loadingStories} 
                            storyCount={storyCount} 
                        />
                    </div>

                    {/* Middle: Content */}
                    <div 
                        className="flex-1 flex flex-col min-w-0 min-h-0 justify-start mt-2 lg:mt-0 cursor-pointer group"
                        onClick={(e) => { e.stopPropagation(); setFullscreenStop(item); }}
                    >
                        {/* Desktop Header */}
                        <div className="hidden lg:flex flex-wrap items-center gap-2 mb-2">
                            <span className={`text-xs font-extrabold px-2 py-1 rounded border ${STOP_ARCHETYPES[item.type]?.color || STOP_ARCHETYPES.landmark.color} flex items-center`}>
                                <Icon name={STOP_ARCHETYPES[item.type]?.icon || STOP_ARCHETYPES.landmark.icon} className="mr-1.5" /> 
                                {tourDetails?.stop_type_labels?.[item.type] || STOP_ARCHETYPES[item.type]?.defaultLabel || STOP_ARCHETYPES.landmark.defaultLabel}
                            </span>
                            {formatStopTime(item.start_time, item.end_time, item.time_string) && (
                                <span className="text-xs font-bold text-slate-600">
                                    <Icon name="clock" className="mr-1" />{formatStopTime(item.start_time, item.end_time, item.time_string)}
                                </span>
                            )}
                            {getStopPlaceSummary(item) && (
                                <span className="text-xs font-bold text-slate-600">
                                    {formatStopTime(item.start_time, item.end_time, item.time_string) ? '• ' : ''}{getStopPlaceSummary(item)}
                                </span>
                            )}
                        </div>
                        
                        <h2 className="hidden lg:block text-2xl font-extrabold text-slate-800 mb-2 leading-snug pb-1 group-hover:text-indigo-600 transition-colors">
                            <StopTitle title={item.title} onOpen={() => setFullscreenStop(item)} />
                        </h2>
                        
                        {/* Dynamically Truncated Description */}
                        {item.desc && (
                            <div className="flex-1 min-h-0 relative overflow-hidden w-full hidden lg:block [-webkit-mask-image:linear-gradient(to_bottom,black_85%,transparent_100%)] [mask-image:linear-gradient(to_bottom,black_85%,transparent_100%)]">
                                <div 
                                    className="text-sm text-slate-600 leading-relaxed rich-text-content line-clamp-3 xl:line-clamp-4 group-hover:text-slate-800 transition-colors" 
                                    dangerouslySetInnerHTML={{ __html: formatTextWithMentions(item.desc, item.mentions) }}
                                    onClick={(e) => { if (e.target.tagName === 'A') e.stopPropagation(); }}
                                />
                            </div>
                        )}
                        
                        {/* Mobile Description (Native Flow) */}
                        {item.desc && (
                            <div className="lg:hidden text-sm text-slate-600 leading-relaxed rich-text-content mb-2" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(item.desc, item.mentions) }} onClick={(e) => { if (e.target.tagName === 'A') e.stopPropagation(); }} />
                        )}

                        {/* Kept for Mobile only */}
                        <div className="flex lg:hidden flex-wrap items-center gap-2 mt-auto pt-2">
                            <button type="button" onClick={(e) => { e.stopPropagation(); setFullscreenStop(item); }} className="flex min-h-11 items-center rounded-full bg-indigo-600 px-5 text-sm font-bold text-white transition-colors hover:bg-indigo-700">{__('Open stop')}</button>
                            {canOpenStories && (
                                <button onClick={(e) => { e.stopPropagation(); setStoryModalItem(item); }} className="flex min-h-11 items-center rounded-full border border-indigo-200 bg-indigo-50 px-4 text-sm font-bold text-indigo-800 transition-colors hover:bg-indigo-100">
                                    <Icon name="comments" className="mr-2" /> {sprintf(__('Stories (%s)'), loadingStories ? '...' : storyCount)}
                                </button>
                            )}
                            <LinkCopyMenu buildUrl={() => buildStopLink(item)} buttonClassName="flex min-h-11 items-center rounded-full border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100" iconClassName="mr-2" what="this stop" name={item.title} buttonLabel={hasShareSheet() ? __('Share') : __('Copy link')} />
                        </div>
                    </div>

                    {/* Right: Next/Prev Cards (Desktop Only) */}
                    <div className="hidden lg:flex flex-col w-56 shrink-0 gap-3 border-l border-slate-100 pl-6 justify-center">
                        {nextItem && (
                            <button onClick={() => setActiveStep(nextItem.id)} className="bg-white border border-slate-200 rounded-xl p-3.5 text-left hover:border-indigo-300 hover:shadow-md transition-all group flex flex-col justify-center flex-1 max-h-[110px] relative overflow-hidden">
                                {item.transit_to_next?.enabled && item.nextStopId === nextItem.id && item.dynamicDistanceToNext > 0.05 && (
                                    <div className="absolute top-0 left-0 w-1 h-full bg-slate-300"></div>
                                )}
                                <div className="text-xs font-bold flex justify-between items-center mb-1.5 gap-2 min-w-0">
                                    {item.transit_to_next?.enabled && item.nextStopId === nextItem.id && item.dynamicDistanceToNext > 0.05 ? (
                                        <span className="text-slate-600 flex items-center min-w-0 truncate" title={getTransitTooltip(item)}>
                                            <Icon name={TRANSIT_MODES[item.transit_to_next.mode]?.icon || 'arrow-right'} className="mr-1.5 text-xs shrink-0" />
                                            <span className="truncate">{item.transit_to_next.duration || TRANSIT_MODES[item.transit_to_next.mode]?.label || __('Transit')}</span>
                                        </span>
                                    ) : (
                                        <span className="text-indigo-700 truncate min-w-0">
                                            {item.dynamicDistanceToNext > 0.05 && <span className="mr-1.5 shrink-0 font-normal text-slate-600">{formatDistance(item.dynamicDistanceToNext, item.isDistanceEstimate)}</span>}
                                            {__('Next')}
                                        </span>
                                    )}
                                    <div className="w-6 h-6 rounded-full text-white flex items-center justify-center transition-colors shrink-0 ml-auto shadow-sm bg-indigo-600 group-hover:bg-indigo-700">
                                        <Icon name="chevron-right" className="text-xs" />
                                    </div>
                                </div>
                                <div className="text-xs font-bold text-slate-800 truncate leading-snug" title={nextItem.title}>{nextItem.title}</div>
                            </button>
                        )}
                        {prevItem && (
                            <button onClick={() => setActiveStep(prevItem.id)} className="bg-white border border-slate-200 rounded-xl p-3.5 text-left hover:border-indigo-300 hover:shadow-md transition-all group flex flex-col justify-center flex-1 max-h-[110px] overflow-hidden">
                                <div className="text-xs font-bold text-slate-600 flex justify-between items-center mb-1.5 gap-2 min-w-0">
                                    <div className="w-6 h-6 rounded-full bg-indigo-600 text-white flex items-center justify-center group-hover:bg-indigo-700 transition-colors shrink-0 shadow-sm">
                                        <Icon name="chevron-left" className="text-xs" />
                                    </div>
                                    <span className="truncate ml-auto">{__('Previous')}</span>
                                </div>
                                <div className="text-xs font-bold text-slate-700 text-right truncate leading-snug" title={prevItem.title}>{prevItem.title}</div>
                            </button>
                        )}
                    </div>
                </div>

                {/* Mobile Prev/Next Nav */}
                <div className="flex lg:hidden w-full justify-between border-t border-slate-200 px-2 pt-1 pb-[calc(env(safe-area-inset-bottom)+0.25rem)] bg-slate-50 shrink-0">
                    <button onClick={() => prevItem && setActiveStep(prevItem.id)} disabled={!prevItem} className="min-h-12 px-4 text-sm font-bold text-indigo-700 disabled:text-slate-400 flex items-center">
                        <Icon name="chevron-left" className="mr-2" /> {__('Previous')}
                    </button>
                    <button onClick={() => nextItem && setActiveStep(nextItem.id)} disabled={!nextItem} className="min-h-12 px-4 text-sm font-bold text-indigo-700 disabled:text-slate-400 flex items-center">
                        {__('Next')} <Icon name="chevron-right" className="ml-2" />
                    </button>
                </div>
            </div>

            {/* ======================================================================= */}
            {/* LAYOUT B: ULTRAWIDE SCREENS (Visible only on 2xl screens: >= 1536px)     */}
            {/* ======================================================================= */}
            <div className="hidden 2xl:flex flex-col w-full">
                
                {/* Horizontal Centered Days Tab */}
                <div className="w-full bg-slate-50 border-b border-slate-200 relative z-10 overflow-x-auto custom-scrollbar" ref={ultraNavRef}>
                    <div className="flex px-4 mx-auto w-max py-0">
                        {itinerary.map((day, dIdx) => {
                            const isCurrent = isDayCurrent(day);
                            const firstStopId = getFirstVisibleStopId(day);
                            const dayName = sprintf(__('Day %s'), day.day_number || (dIdx + 1));
                             
                            return (
                                <button 
                                    key={`ultra-${day.id}`} 
                                    onClick={() => selectDay(day)}
                                    disabled={!firstStopId}
                                    className={`px-6 py-2 min-w-[120px] transition-colors border-b-[3px] flex flex-col justify-center items-center ${
                                        isCurrent 
                                            ? 'active-day-tab border-indigo-600 text-indigo-700 bg-white' 
                                            : 'text-slate-600 hover:bg-white hover:text-slate-800 border-transparent'
                                    }`}
                                >
                                    <span className="text-sm font-bold whitespace-nowrap">{dayName}</span>
                                    {formatDayDate(day, dayName) && <span className="text-xs font-medium leading-none mt-1.5 whitespace-nowrap">{formatDayDate(day, dayName)}</span>}
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* Main Centered Content */}
                <div className="max-w-[1600px] mx-auto w-full p-6 flex flex-row items-center gap-8 min-h-[16rem]">
                    
                    {/* Prev Button Block */}
                    <div className="w-64 shrink-0 flex items-center">
                        {prevItem && (
                            <button onClick={() => setActiveStep(prevItem.id)} className="flex items-center text-slate-600 hover:text-indigo-700 transition-colors group text-left w-full p-2 rounded-xl hover:bg-slate-50 border border-transparent hover:border-slate-200 min-w-0">
                                <div className="w-12 h-12 rounded-full bg-indigo-600 text-white shadow-md flex items-center justify-center mr-4 group-hover:bg-indigo-700 group-hover:scale-105 transition-all shrink-0">
                                    <Icon name="chevron-left" />
                                </div>
                                <div className="overflow-hidden min-w-0 flex-1">
                                    <div className="text-xs font-bold text-slate-600 truncate mb-1">{__('Previous')}</div>
                                    <div className="text-sm font-bold truncate leading-tight" title={prevItem.title}>{prevItem.title}</div>
                                </div>
                            </button>
                        )}
                    </div>

                    {/* Active Item Center Block */}
                    <div 
                        className="flex-1 flex flex-row items-stretch gap-6 cursor-pointer group hover:bg-slate-50 p-3 -m-3 rounded-2xl transition-colors border border-transparent hover:border-slate-200 min-w-0 h-full"
                        onClick={(e) => { e.stopPropagation(); setFullscreenStop(item); }}
                    >
                        {/* FIX: Swapped h-full for aspect-[4/3] to guarantee image height when text is short */}
                        <div className="w-72 xl:w-80 aspect-[4/3] rounded-xl overflow-hidden shrink-0 shadow-md relative bg-slate-200">
                            {getStopPrimaryImageUrl(item, 'card') ? (
                                <img src={getStopPrimaryImageUrl(item, 'card')} alt={item.title} loading="lazy" decoding="async" className="absolute inset-0 w-full h-full object-cover group-hover:scale-105 transition-transform duration-500" />
                            ) : (
                                <div className="absolute inset-0 flex items-center justify-center group-hover:scale-105 transition-transform duration-500">
                                    <Icon name={STOP_ARCHETYPES[item.type]?.icon || 'image'} className="text-6xl text-slate-600 opacity-50" />
                                </div>
                            )}
                            <div className="absolute inset-0 bg-black/0 group-hover:bg-black/10 transition-colors"></div>
                            <div className={`absolute top-3 left-3 ${item.color} ${getStopTextClass(item.color)} text-xs tracking-tight leading-none font-bold w-9 h-9 rounded-full flex items-center justify-center shadow-md`}>
                                {item.marker_label || item.sort_order}
                            </div>
                            <ActionButtons 
                                item={item} 
                                canOpenStories={canOpenStories} 
                                setStoryModalItem={setStoryModalItem} 
                                loadingStories={loadingStories} 
                                storyCount={storyCount} 
                            />
                        </div>

                        <div className="flex-1 flex flex-col justify-start min-w-0 py-2 h-full overflow-hidden">
                            <div className="flex flex-wrap items-center gap-2 mb-2 shrink-0">
                                <span className={`text-xs font-extrabold px-2 py-0.5 rounded border ${STOP_ARCHETYPES[item.type]?.color || STOP_ARCHETYPES.landmark.color} flex items-center`}>
                                    <Icon name={STOP_ARCHETYPES[item.type]?.icon || STOP_ARCHETYPES.landmark.icon} className="mr-1" /> 
                                    {tourDetails?.stop_type_labels?.[item.type] || STOP_ARCHETYPES[item.type]?.defaultLabel || STOP_ARCHETYPES.landmark.defaultLabel}
                                </span>
                                {formatStopTime(item.start_time, item.end_time, item.time_string) && (
                                    <span className="text-xs font-bold text-slate-600">
                                        <Icon name="clock" className="mr-1" />{formatStopTime(item.start_time, item.end_time, item.time_string)}
                                    </span>
                                )}
                                {getStopPlaceSummary(item) && (
                                    <span className="text-xs font-bold text-slate-600">
                                        {formatStopTime(item.start_time, item.end_time, item.time_string) ? '• ' : ''}{getStopPlaceSummary(item)}
                                    </span>
                                )}
                            </div>
                            
                            <h2 className="text-3xl font-extrabold text-slate-800 mb-2 leading-snug pb-1 group-hover:text-indigo-600 transition-colors truncate shrink-0">
                                <StopTitle title={item.title} onOpen={() => setFullscreenStop(item)} />
                            </h2>
                            
                            {item.desc && (
                                <div className="flex-1 min-h-0 relative overflow-hidden w-full [-webkit-mask-image:linear-gradient(to_bottom,black_85%,transparent_100%)] [mask-image:linear-gradient(to_bottom,black_85%,transparent_100%)]">
                                    <div 
                                        className="text-base text-slate-600 leading-relaxed font-medium rich-text-content line-clamp-4 2xl:line-clamp-5 group-hover:text-slate-800 transition-colors" 
                                        dangerouslySetInnerHTML={{ __html: formatTextWithMentions(item.desc, item.mentions) }}
                                        onClick={(e) => { if (e.target.tagName === 'A') e.stopPropagation(); }}
                                    />
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Next Button Block */}
                    <div className="w-64 shrink-0 flex items-center justify-end">
                        {nextItem && (
                            <button onClick={() => setActiveStep(nextItem.id)} className="flex items-center justify-end text-slate-600 hover:text-indigo-700 transition-colors group text-right w-full p-2 rounded-xl hover:bg-slate-50 border border-transparent hover:border-slate-200 min-w-0">
                                <div className="overflow-hidden min-w-0 flex-1">
                                    <div className="text-xs font-bold text-slate-600 flex justify-end items-center mb-1 truncate min-w-0">
                                        {item.transit_to_next?.enabled && item.nextStopId === nextItem.id && item.dynamicDistanceToNext > 0.05 ? (
                                            <span className="text-slate-600 truncate flex items-center ml-auto" title={getTransitTooltip(item)}>
                                                <Icon name={TRANSIT_MODES[item.transit_to_next.mode]?.icon || 'arrow-right'} className="mr-1.5" />
                                                {item.transit_to_next.duration || TRANSIT_MODES[item.transit_to_next.mode]?.label || __('Transit')}
                                            </span>
                                        ) : (
                                            <>
                                                {item.dynamicDistanceToNext > 0.05 && (
                                                    <span className="mr-2 shrink-0 font-normal text-slate-600">
                                                        {formatDistance(item.dynamicDistanceToNext, item.isDistanceEstimate)}
                                                    </span>
                                                )}
                                                <span className="truncate">{__('Next')}</span>
                                            </>
                                        )}
                                    </div>
                                    <div className="text-sm font-bold truncate leading-tight" title={nextItem.title}>{nextItem.title}</div>
                                </div>
                                <div className={`w-12 h-12 rounded-full text-white shadow-md flex items-center justify-center ml-4 group-hover:scale-105 transition-all shrink-0 ${item.transit_to_next?.enabled && item.nextStopId === nextItem.id ? 'bg-amber-500 group-hover:bg-amber-600' : 'bg-indigo-600 group-hover:bg-indigo-700'}`}>
                                    <Icon name="chevron-right" />
                                </div>
                            </button>
                        )}
                    </div>

                </div>
            </div>
        </div>
    );
}
