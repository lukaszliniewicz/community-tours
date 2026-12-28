import React from 'react';
import { TRANSIT_MODES, STOP_ARCHETYPES } from '../../utils/tourUtils';
import MapLibreStaticMap from '../../features/map/MapLibreStaticMap';
import Attribution from '../Attribution';
import {
    getLargeUrl,
    getStopPrimaryImageUrl
} from '../../utils/mediaUtils';
import AnnotationOverlay from '../AnnotationOverlay';
import Icon from '../Icon';
import { getStopPlaceSummary } from '../../features/slideshow/slideshowModel';
import { __, sprintf } from '../../i18n';

export default function SlideshowViewport({
    allTourStories,
    attributions,
    currentIndex,
    currentSlide,
    dialogRef,
    formatTextWithMentions,
    header,
    isViewMode,
    nextSlide,
    onEnterPip,
    onTouchEndHandler,
    onTouchMove,
    onTouchStart,
    prevSlide,
    setActiveStep,
    setIsSlideshowPip,
    setShowStorySlideshow,
    setSlideshowStories,
    tourDetails
}) {
return (
    <div 
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-label={__('Slideshow')}
        tabIndex={-1}
        className="ct-story-slideshow fixed inset-0 z-[1000005] bg-black text-white flex items-center justify-center overflow-hidden outline-none"
        onTouchStart={onTouchStart}
        onTouchMove={onTouchMove}
        onTouchEnd={onTouchEndHandler}
    >
        {/* Blurred background for media slides to fill gaps */}
        {currentSlide.type === 'media' && currentSlide.media.type === 'image' && (
            <div className="absolute inset-0 opacity-60 blur-2xl scale-110 pointer-events-none">
                <img src={getLargeUrl(currentSlide.media)} className="w-full h-full object-cover" alt="" />
            </div>
        )}

        {header}

        {/* Touch/Click Zones */}
        <>
            <button type="button" aria-label={__('Previous slide')} className="absolute inset-y-0 left-0 w-1/3 z-10 cursor-pointer" onClick={prevSlide}></button>
            <button type="button" aria-label={__('Next slide')} className="absolute inset-y-0 right-0 w-2/3 z-10 cursor-pointer" onClick={nextSlide}></button>
        </>

        {/* Content Area */}
        <div className="relative z-20 w-full h-full flex items-center justify-center pb-safe pointer-events-none">
            {currentSlide.type === 'cover' ? (
                <div className="w-full h-full relative flex items-center justify-center bg-slate-900 overflow-hidden custom-fade-in pointer-events-none">
                    {getStopPrimaryImageUrl(currentSlide.stop, 'hero') ? (
                        <>
                            <div className="absolute inset-0">
                                <img src={getStopPrimaryImageUrl(currentSlide.stop, 'hero')} className="w-full h-full object-cover opacity-60 animate-kenburns" alt={__('Cover')} />
                            </div>
                            <div className="absolute inset-0 bg-gradient-to-t from-slate-900 via-slate-900/40 to-transparent"></div>
                        </>
                    ) : (
                        <div className="absolute inset-0 flex items-center justify-center">
                            <Icon name={STOP_ARCHETYPES[currentSlide.stop.type]?.icon || 'image'} className="text-[150px] text-slate-800 opacity-50" />
                        </div>
                    )}
                    <div className="relative z-10 w-full max-w-5xl px-8 flex flex-col items-center text-center gap-8 custom-fade-in">
                        <div className="flex flex-wrap items-center justify-center gap-3">
                            <span className="text-indigo-200 font-bold text-sm drop-shadow-md flex items-center bg-indigo-900/40 px-3 py-1 rounded-full border border-indigo-500/30">
                                <Icon name="location-dot" className="mr-2" /> {sprintf(__('Stop %s'), currentSlide.stop.marker_label || '')}
                            </span>
                            <span className="text-white font-bold text-sm drop-shadow-md flex items-center bg-white/20 backdrop-blur-md px-3 py-1 rounded-full border border-white/30">
                                <Icon name={STOP_ARCHETYPES[currentSlide.stop.type]?.icon || STOP_ARCHETYPES.landmark.icon} className="mr-2" />
                                {tourDetails?.stop_type_labels?.[currentSlide.stop.type] || STOP_ARCHETYPES[currentSlide.stop.type]?.defaultLabel || STOP_ARCHETYPES.landmark.defaultLabel}
                            </span>
                        </div>
                        <h2 className="text-3xl sm:text-5xl md:text-7xl font-black text-white leading-tight drop-shadow-2xl">
                            {currentSlide.stop.title}
                        </h2>
                        {currentSlide.stop.desc && (
                            <div className="max-h-[30dvh] overflow-y-auto custom-scrollbar w-full max-w-3xl pointer-events-auto no-swipe">
                                <div className="text-sm sm:text-lg md:text-xl text-white/80 leading-relaxed font-medium drop-shadow-md rich-text-content" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(currentSlide.stop.desc, currentSlide.stop.mentions) }} />
                            </div>
                        )}
                        {getStopPlaceSummary(currentSlide.stop) && (
                            <div className="text-indigo-300 font-bold text-sm flex items-center mt-2">
                                <Icon name="map-pin" className="mr-2" /> {getStopPlaceSummary(currentSlide.stop)}
                            </div>
                        )}
                    </div>

                    {/* Map Snapshot */}
                    {currentSlide.stop.coords && currentSlide.stop.coords[0] !== 0 && (
                        <div 
                            key={`minimap-${currentSlide.stop.id}`} 
                            className="absolute bottom-8 right-8 md:bottom-12 md:right-12 w-32 h-32 md:w-48 md:h-48 lg:w-56 lg:h-56 rounded-full border-4 border-white/20 shadow-[0_0_40px_rgba(0,0,0,0.5)] overflow-hidden hidden sm:block animate-in zoom-in duration-1000 delay-300 cursor-pointer group z-50 pointer-events-auto"
                            role="button"
                            tabIndex={0}
                            aria-label={__('Explore map')}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' || e.key === ' ') {
                                    e.preventDefault();
                                    e.currentTarget.click();
                                }
                            }}
                            onClick={(e) => {
                                e.stopPropagation();
                                if (currentSlide.stop?.id) {
                                    setActiveStep(currentSlide.stop.id);
                                }
                                // If we launched organically via the view dropdown, transition to manual active state
                                if (isViewMode) {
                                    setSlideshowStories(allTourStories);
                                    setShowStorySlideshow(true);
                                }
                                setIsSlideshowPip(true);
                                if (onEnterPip) onEnterPip();
                            }}
                        >
                            <MapLibreStaticMap
                                center={currentSlide.stop.coords} 
                                color={currentSlide.stop.color}
                                zoom={13} 
                            />

                            {/* Hover Overlay */}
                            <div className="absolute inset-0 bg-black/40 flex flex-col items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity z-[1000]">
                                <Icon name="expand" className="text-3xl text-white mb-2" />
                                <span className="text-white text-sm font-bold">{__('Explore the map')}</span>
                            </div>

                            {/* Badge */}
                            <div className="absolute top-6 left-1/2 -translate-x-1/2 bg-indigo-600/90 backdrop-blur-sm text-white text-xs font-bold px-3 py-1 rounded-full shadow-lg opacity-100 group-hover:opacity-0 transition-opacity whitespace-nowrap z-[1000] animate-pulse">
                                <Icon name="map-location-dot" className="mr-1" /> {__('View Map')}
                            </div>
                        </div>
                    )}
                </div>
            ) : currentSlide.type === 'transit' ? (
                <div className="w-full h-full relative flex flex-col items-center justify-center bg-slate-900 overflow-hidden custom-fade-in pointer-events-none p-8 text-center">
                    <div className="absolute inset-0 bg-gradient-to-br from-slate-700/20 to-slate-900 z-0"></div>
                    
                    <div className="relative z-10 w-24 h-24 rounded-full bg-slate-700 text-white flex items-center justify-center shadow-[0_0_40px_rgba(0,0,0,0.4)] mb-8">
                        <Icon name={TRANSIT_MODES[currentSlide.transit.mode]?.icon || 'arrow-right'} className="text-4xl" />
                    </div>

                    <h3 className="text-slate-300 font-bold text-sm mb-4 drop-shadow-md">
                        {__('Travel Logistics')}
                    </h3>
                    
                    <div className="flex flex-col items-center justify-center gap-4 text-xl md:text-2xl text-white/90 font-medium mb-8">
                        <div className="flex items-center gap-3">
                            <span className="font-black text-3xl">{TRANSIT_MODES[currentSlide.transit.mode]?.label || __('Transit')}</span>
                        </div>
                        
                        {(currentSlide.transit.duration || currentSlide.transit.provider || currentSlide.transit.identifier) && (
                            <div className="flex flex-wrap items-center justify-center gap-3 mt-2 text-lg">
                                {currentSlide.transit.duration && (
                                    <span className="bg-white/10 backdrop-blur-md px-4 py-2 rounded-xl border border-white/20">
                                        <Icon name="clock" className="mr-2 text-slate-300" /> {currentSlide.transit.duration}
                                    </span>
                                )}
                                {(currentSlide.transit.provider || currentSlide.transit.identifier) && (
                                    <span className="bg-white/10 backdrop-blur-md px-4 py-2 rounded-xl border border-white/20">
                                        <Icon name="ticket" className="mr-2 text-slate-300" />
                                        {currentSlide.transit.provider} {currentSlide.transit.identifier}
                                    </span>
                                )}
                            </div>
                        )}
                    </div>

                    {currentSlide.transit.notes && (
                        <p className="text-lg text-white/70 max-w-2xl italic bg-black/40 p-6 rounded-2xl border border-white/10 shadow-lg">
                            "{currentSlide.transit.notes}"
                        </p>
                    )}
                </div>
            ) : currentSlide.type === 'text' ? (
                <div className="w-full h-full relative flex items-center justify-center bg-black overflow-hidden custom-fade-in pointer-events-none">
                    {getStopPrimaryImageUrl(currentSlide.stop, 'hero') ? (
                        <div className="absolute inset-0 opacity-60 blur-[2px] scale-[1.03] pointer-events-none">
                            <img src={getStopPrimaryImageUrl(currentSlide.stop, 'hero')} className="w-full h-full object-cover" alt={__('Background')} />
                        </div>
                    ) : (
                        <div className="absolute inset-0 flex items-center justify-center">
                            <Icon name={currentSlide.stop ? (STOP_ARCHETYPES[currentSlide.stop.type]?.icon || 'image') : 'image'} className="text-[150px] text-slate-800 opacity-30" />
                        </div>
                    )}
                    <div className={`absolute inset-0 ${currentSlide.stop?.color || 'bg-slate-900'} opacity-20 pointer-events-none mix-blend-color`}></div>
                    <div className="absolute inset-0 bg-black/5 pointer-events-none"></div>

                    <div className="relative z-10 w-full max-w-5xl px-6 md:px-16 text-center custom-fade-in">
                        {currentSlide.story.rating > 0 && (
                            <div className="mb-6 text-yellow-400 text-xl md:text-2xl drop-shadow-lg">
                                {[...Array(5)].map((_, i) => (
                                    <Icon key={i} name="star" className={`mr-1 ${i < currentSlide.story.rating ? 'fill-current' : ''}`} />
                                ))}
                            </div>
                        )}
                        <div
                            className="text-xl sm:text-2xl md:text-4xl lg:text-5xl font-medium leading-relaxed md:leading-tight drop-shadow-xl text-white/95 rich-text-content max-h-[70vh] overflow-y-auto custom-scrollbar pointer-events-auto no-swipe"
                            dangerouslySetInnerHTML={{ __html: formatTextWithMentions(currentSlide.story.content, currentSlide.story.mentions) }}
                        />
                    </div>
                </div>
            ) : (
                <div className="w-full h-full relative flex items-center justify-center bg-black custom-fade-in pointer-events-none">
                    {currentSlide.media.type === 'video' ? (
                        <>
                            {/* The player covers the tap zones, so it gets buttons of its own. */}
                            <video
                                key={currentIndex}
                                src={currentSlide.media.url}
                                className="w-full h-full object-contain pointer-events-auto relative z-30 no-swipe"
                                controls
                                autoPlay
                                playsInline
                                onEnded={nextSlide}
                            />
                            <button type="button" aria-label={__('Previous slide')} onClick={prevSlide} className="pointer-events-auto absolute left-2 top-1/2 z-40 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full bg-black/50 text-white">
                                <Icon name="chevron-left" />
                            </button>
                            <button type="button" aria-label={__('Next slide')} onClick={nextSlide} className="pointer-events-auto absolute right-2 top-1/2 z-40 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full bg-black/50 text-white">
                                <Icon name="chevron-right" />
                            </button>
                        </>
                    ) : (
                        <div className="relative w-full h-full flex justify-center items-center pointer-events-none">
                            <img src={getLargeUrl(currentSlide.media)} alt={__('Story')} className="w-full h-full object-contain" />
                            
                            {/* The Annotation Sequence Fade-In Overlay */}
                            {currentSlide.showAnnotations && currentSlide.media.annotations && (
                                <AnnotationOverlay annotations={currentSlide.media.annotations} markerPrefix={`story-slideshow-${currentIndex}`} className="absolute inset-0 w-full h-full object-contain pointer-events-none drop-shadow-[0_2px_4px_rgba(0,0,0,0.8)] animate-in fade-in duration-700 zoom-in-[0.98]" />
                            )}
                            <Attribution url={currentSlide.media.url} attributions={attributions} />
                        </div>
                    )}

                    {currentSlide.showStoryText && currentSlide.story.content && (
                        <div className="absolute left-1/2 top-24 z-30 w-[min(90vw,44rem)] -translate-x-1/2 rounded-2xl border border-white/15 bg-black/45 p-5 text-white/95 shadow-2xl backdrop-blur-sm pointer-events-auto animate-in fade-in duration-500 max-h-[46vh] overflow-y-auto custom-scrollbar no-swipe md:top-auto md:bottom-24 md:p-6">
                            <div className="text-base leading-relaxed md:text-lg rich-text-content" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(currentSlide.story.content, currentSlide.story.mentions) }} />
                        </div>
                    )}

                    {currentSlide.media.caption && (
                        <div className="absolute bottom-10 left-1/2 -translate-x-1/2 z-30 bg-black/60 backdrop-blur-md px-6 py-3 rounded-full text-sm max-w-[80vw] text-center shadow-lg border border-white/10 pointer-events-none [&_a]:pointer-events-auto">
                            <span dangerouslySetInnerHTML={{ __html: formatTextWithMentions(currentSlide.media.caption, currentSlide.story.mentions) }} />
                        </div>
                    )}
                    {/* Ensure images allow clicks to pass through to touch zones */}
                    <style dangerouslySetInnerHTML={{ __html: `
                        .pointer-events-none img { pointer-events: none; }
                        .pointer-events-auto { pointer-events: auto !important; }
                    `}} />
                </div>
            )}
        </div>

    </div>
);
}
