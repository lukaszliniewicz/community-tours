import React, { useRef, useState } from 'react';
import { useTimelineHeight } from '../features/map/useTimelineHeight';
import { useTourStore } from '../store/tourStore';
import Icon from './Icon';
import { hasValidCoordinates } from './map/mapModel';
import { __ } from '../i18n';

export default function MapLegend(props) {
    const hasRoute = useTourStore(state => (
        Number(state.tourDetails?.show_connecting_lines ?? 1) === 1
        && state.filteredStops.filter(stop => hasValidCoordinates(stop.coords)).length > 1
    ));

    return hasRoute ? <Legend {...props} /> : null;
}

function Legend({ layout, showLoading }) {
    const [isOpen, setIsOpen] = useState(false);
    const containerRef = useRef(null);
    const timelineHeight = useTimelineHeight(containerRef, layout);
    const hasActiveStop = useTourStore(state => state.activeStep !== null && state.activeStep !== undefined);

    // Our classes are all !important, so a class for the bottom would win over the measured height.
    const isAboveDays = layout === 'timeline' && timelineHeight > 0;
    const style = isAboveDays ? { bottom: `calc(${timelineHeight}px + env(safe-area-inset-bottom) + 10px)` } : undefined;

    return (
        <div ref={containerRef} className={`fixed z-[10000] pointer-events-none transition-all duration-500 left-4 lg:left-6 ${isAboveDays ? '' : 'bottom-[154px] md:bottom-6'} ${showLoading ? 'opacity-0' : 'opacity-100'}`} style={style}>
            <div className="flex flex-col items-start gap-2 pointer-events-auto">
                {isOpen && (
                    <div className="bg-white/95 backdrop-blur-md border border-slate-200 shadow-xl rounded-2xl p-4 animate-in fade-in zoom-in-95 duration-200 origin-bottom-left w-60">
                                                <div className="flex flex-col gap-3">
                            {hasActiveStop ? (
                                <>
                                    <div className="flex items-center gap-3">
                                        <div className="w-6 h-1 bg-amber-500 rounded-full"></div>
                                        <span className="text-sm text-slate-800 leading-tight">{__('From this stop')}</span>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <div className="w-6 h-1 bg-indigo-600 rounded-full"></div>
                                        <span className="text-sm text-slate-800 leading-tight">{__('To this stop')}</span>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <div className="w-6 h-1 bg-slate-300 rounded-full"></div>
                                        <span className="text-sm text-slate-800 leading-tight">{__('Rest of the route')}</span>
                                    </div>
                                </>
                            ) : (
                                <div className="flex items-center gap-3">
                                    <div className="w-6 h-1 bg-indigo-600 rounded-full"></div>
                                    <span className="text-sm text-slate-800 leading-tight">{__('Route')}</span>
                                </div>
                            )}
                            <div className="flex items-center gap-3">
                                <div className="w-6 border-b-2 border-dashed border-indigo-500"></div>
                                <span className="text-sm text-slate-800 leading-tight">{__('Walk or public transport')}</span>
                            </div>
                        </div>
                    </div>
                )}

                <button
                    type="button"
                    aria-expanded={isOpen}
                    onClick={(e) => { e.stopPropagation(); setIsOpen(!isOpen); }}
                    className="flex min-h-11 items-center rounded-full border border-slate-200 bg-white px-4 text-sm font-bold text-slate-800 shadow-md transition-colors hover:bg-slate-100"
                >
                    <Icon name="route" className="mr-2" />
                    {__('Map key')}
                </button>
            </div>
        </div>
    );
}
