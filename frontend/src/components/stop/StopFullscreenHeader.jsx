import React, { useMemo } from 'react';

import { useTourStore } from '../../store/tourStore';
import { getHeroImages } from '../../utils/mediaUtils';
import { shareBaseUrl } from '../../utils/shareUrl';
import { STOP_ARCHETYPES } from '../../utils/tourUtils';
import Icon from '../Icon';
import InlineTitle from '../InlineTitle';
import LinkCopyMenu from '../LinkCopyMenu';
import ViewBar, { viewBarButton } from '../ui/ViewBar';
import HeroImages from './HeroImages';
import { getStopTextClass } from '../../utils/stopColor';
import { __ } from '../../i18n';


function CoverControls({ editing, hasCover }) {
    const { copyCoverTo, matchingStops, setMediaModalMode } = editing;
    const targets = [
        [__('Same name'), matchingStops.name],
        [__('Same address'), matchingStops.address],
    ].filter(([, stops]) => stops.length > 0);

    return (
        <div className="absolute left-1/2 top-20 z-50 flex w-full -translate-x-1/2 flex-col items-center gap-2 px-4 transition-opacity focus-within:opacity-100 group-hover/hero:opacity-100 [@media(hover:hover)]:opacity-0">
            <div className="flex flex-wrap items-center justify-center gap-2">
                <button type="button" onClick={() => setMediaModalMode('cover')} className="flex min-h-11 items-center rounded-full border border-white/20 bg-black/60 px-4 text-sm font-bold text-white shadow-lg backdrop-blur-md hover:bg-black/80">
                    <Icon name="camera" className="mr-2" /> {__('Change cover')}
                </button>
                <button type="button" onClick={() => setMediaModalMode('append')} className="flex min-h-11 items-center rounded-full border border-white/30 bg-white/90 px-4 text-sm font-bold text-slate-900 shadow-lg backdrop-blur-md hover:bg-white">
                    <Icon name="images" className="mr-2" /> {__('Add photos')}
                </button>
            </div>
            {hasCover && targets.length > 0 && (
                <div className="flex flex-col items-center gap-2 rounded-xl border border-white/20 bg-black/60 p-2.5 shadow-xl backdrop-blur-md">
                    <span className="text-xs font-bold text-white/90">{__('Use this cover for other stops')}</span>
                    <div className="flex gap-2">
                        {targets.map(([label, stops]) => (
                            <button key={label} type="button" onClick={() => copyCoverTo(stops)} className="min-h-11 rounded-lg border border-white/10 bg-white/20 px-3 text-sm font-bold text-white transition-colors hover:bg-white/30">
                                {label} ({stops.length})
                            </button>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}

export default function StopFullscreenHeader({
    editing,
    inlineEdit,
    isBookmarked,
    item,
    nextStop,
    onClose,
    onGoToStop,
    previousStop,
    returnsToTour,
    toggleBookmark,
}) {
    const attributions = useTourStore(state => state.attributions);
    const canEdit = useTourStore(state => state.canEdit);
    const canPostStory = useTourStore(state => state.canPostStory);
    const canBookmark = useTourStore(state => state.isLoggedIn && !state.savedAt);
    const setStoryModalItem = useTourStore(state => state.setStoryModalItem);
    const typeLabels = useTourStore(state => state.tourDetails?.stop_type_labels);
    const images = useMemo(() => getHeroImages([item], attributions), [attributions, item]);
    const archetype = STOP_ARCHETYPES[item.type] || STOP_ARCHETYPES.landmark;

    return (
        <>
            {[[previousStop, __('Previous stop'), 'left-6', 'chevron-left'], [nextStop, __('Next stop'), 'right-6', 'chevron-right']].map(([stop, label, side, icon]) => stop && (
                <button
                    key={label}
                    type="button"
                    onClick={() => onGoToStop(stop)}
                    className={`absolute top-1/2 z-[1000002] hidden h-14 w-14 -translate-y-1/2 items-center justify-center rounded-full border border-white/20 bg-slate-900/60 text-white shadow-xl transition-colors hover:bg-slate-900/80 lg:flex ${side}`}
                    title={label}
                    aria-label={`${label}: ${stop.title}`}
                >
                    <Icon name={icon} className="text-xl" />
                </button>
            ))}

            <ViewBar onBack={onClose} backLabel={returnsToTour ? __('Back to the tour') : __('Back to the map')}>
                <LinkCopyMenu
                    buttonClassName={viewBarButton}
                    iconClassName="text-lg"
                    what="this stop"
                    name={item.title}
                    menuAlign="right"
                    buildUrl={() => {
                        const url = shareBaseUrl();
                        url.searchParams.set('stop', item.id);
                        return url;
                    }}
                />
                {canBookmark && (
                    <button
                        type="button"
                        onClick={toggleBookmark}
                        aria-pressed={isBookmarked}
                        aria-label={__('Bookmark this stop')}
                        className={`${viewBarButton} ${isBookmarked ? 'text-indigo-700 lg:bg-indigo-600 lg:hover:bg-indigo-700' : ''}`}
                        title={isBookmarked ? __('Remove bookmark') : __('Bookmark this stop')}
                    >
                        <Icon name="bookmark" className={`text-lg ${isBookmarked ? 'fill-current' : ''}`} />
                    </button>
                )}
                {canPostStory && (
                    <button
                        type="button"
                        onClick={() => setStoryModalItem({ ...item, openAddStory: true })}
                        className="flex h-11 shrink-0 items-center rounded-full bg-indigo-600 px-4 text-sm font-bold text-white transition-colors hover:bg-indigo-700 lg:shadow-xl"
                    >
                        <Icon name="plus" className="mr-2" /> {__('Add story')}
                    </button>
                )}
            </ViewBar>

            <div className="w-full lg:w-2/5 min-h-[45vh] lg:min-h-0 lg:h-full relative flex flex-col shrink-0 shadow-2xl z-10 group/hero">
                <HeroImages images={images} alt={item.title} fallbackIcon={archetype.icon} />
                {canEdit && <CoverControls editing={editing} hasCover={Boolean(item.image)} />}
                <div className="pointer-events-none absolute inset-0 bg-gradient-to-t from-slate-900 via-slate-900/40 to-transparent" />

                <div className="relative z-10 mt-auto pt-24 p-6 lg:p-10 flex flex-col">
                    <div className="flex items-center gap-4 mb-4">
                        <div className={`w-12 h-12 rounded-full ${item.color} ${getStopTextClass(item.color)} flex items-center justify-center text-xl tracking-tight leading-none font-bold shadow-lg border-2 border-white/20 shrink-0`}>
                            {item.marker_label || item.sort_order}
                        </div>
                        <span className="flex items-center rounded-full border border-white/40 bg-slate-900/60 px-3 py-1.5 text-sm font-bold text-white">
                            <Icon name={archetype.icon} className="mr-2" />
                            {typeLabels?.[item.type] || archetype.defaultLabel}
                        </span>
                    </div>
                    <InlineTitle canEdit={canEdit} edit={inlineEdit} name={__('Stop title')} editLabel={__('Edit stop title')} title={item.title} />
                </div>
            </div>
        </>
    );
}
