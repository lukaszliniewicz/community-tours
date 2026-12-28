import React, { useState } from 'react';

import FeedStatus from '../../features/stories/FeedStatus';
import { StoryBadges, StoryByline } from '../../features/stories/StoryByline';
import { StoryButtons, StoryReports } from '../../features/stories/StoryReports';
import { toLightboxData } from '../../features/stories/storyContent';
import { useStopStories } from '../../features/stories/useStoryFeeds';
import { useStoryActions } from '../../features/stories/useStoryActions';
import { useTourStore } from '../../store/tourStore';
import { findById } from '../../utils/idUtils';
import { pressable } from '../../utils/keyboard';
import { findAttribution, getLargeUrl, getOriginalUrl, getStoryMedia, getThumbUrl } from '../../utils/mediaUtils';
import { formatDistance, formatStopTime, getStopAddress, getStopLocationDetail, TRANSIT_MODES } from '../../utils/tourUtils';
import Attribution from '../Attribution';
import RichTextEditor from '../DeferredRichTextEditor';
import Icon from '../Icon';
import InlineEditActions from '../InlineEditActions';
import { __, sprintf, withElements } from '../../i18n';

// A missing small version falls back to a larger one.
const showLargerImage = (event, media) => {
    const image = event.currentTarget;
    const nextUrl = [getLargeUrl(media), getOriginalUrl(media)]
        .slice(Number(image.dataset.attempt || 0))
        .find(url => url && url !== image.getAttribute('src'));
    image.dataset.attempt = String(Number(image.dataset.attempt || 0) + 1);
    if (nextUrl) image.src = nextUrl;
};

const onTo = (title) => withElements(
    /* translators: %s: name of the next stop */
    sprintf(__('On to <strong>%s</strong>'), title),
    { strong: <strong className="text-slate-800" /> },
);

function TransitToNextStop({ nextStop, stop }) {
    const transit = stop.transit_to_next;
    if (transit?.enabled) {
        return (
            <div className="border-t border-slate-100 bg-slate-50/80 p-4">
                <div className="mb-3 text-sm text-slate-600">{onTo(nextStop.title)}</div>
                <div className="flex items-center gap-3">
                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-600 shadow-sm">
                        <Icon name={TRANSIT_MODES[transit.mode]?.icon || 'arrow-right'} className="text-lg" />
                    </div>
                    <div className="flex-1">
                        <div className="font-bold leading-tight text-slate-700">{TRANSIT_MODES[transit.mode]?.label || __('Transit')}</div>
                        <div className="mt-0.5 text-sm text-slate-600">
                            {[transit.duration, [transit.provider, transit.identifier].filter(Boolean).join(' ')].filter(Boolean).join(', ')}
                        </div>
                    </div>
                </div>
                {transit.notes && <div className="mt-3 rounded-lg border border-slate-200 bg-white p-3 text-sm text-slate-700">{transit.notes}</div>}
            </div>
        );
    }
    if (!(stop.distanceToNext > 0.05)) return null;
    return (
        <div className="flex items-center justify-between gap-3 border-t border-slate-100 bg-slate-50 p-3 px-4">
            <span className="text-sm text-slate-600">{onTo(nextStop.title)}</span>
            <span className="flex shrink-0 items-center text-sm font-bold text-slate-700">
                <Icon name="route" className="mr-1.5 opacity-50" /> {formatDistance(stop.distanceToNext, stop.isDistanceEstimate)}
            </span>
        </div>
    );
}

function StopStory({ actions, onEdit, onOpenPhoto, onOpenReplies, replyCount, story }) {
    const formatTextWithMentions = useTourStore(state => state.formatTextWithMentions);
    const canComment = useTourStore(state => state.canComment);
    const media = getStoryMedia(story);

    return (
        <article className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div className="mb-4 flex items-center justify-between gap-2">
                <StoryByline story={story} />
                <StoryButtons actions={actions} onEdit={onEdit} story={story} />
            </div>
            <StoryReports actions={actions} story={story} />
            <StoryBadges story={story} />
            <div className="rich-text-content mb-4 text-sm leading-relaxed text-slate-700" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(story.content, story.mentions) }} />
            {media.length > 0 && (
                <div className="custom-scrollbar no-swipe flex snap-x gap-2 overflow-x-auto pb-2">
                    {media.map((photo, index) => (
                        <button
                            key={photo.media_id || photo.url}
                            type="button"
                            onClick={() => onOpenPhoto(toLightboxData(story, index))}
                            aria-label={photo.caption || sprintf(__('Open photo %1$d of %2$d'), index + 1, media.length)}
                            className="relative h-24 w-24 shrink-0 snap-start overflow-hidden rounded-lg border border-slate-200 bg-slate-100"
                        >
                            {photo.type === 'video' ? (
                                <span className="flex h-full w-full items-center justify-center bg-slate-800 text-white"><Icon name="play" className="text-xl" /></span>
                            ) : (
                                <img src={getThumbUrl(photo)} alt="" loading="lazy" decoding="async" onError={(event) => showLargerImage(event, photo)} className="h-full w-full object-cover" />
                            )}
                        </button>
                    ))}
                </div>
            )}
            {(replyCount > 0 || canComment) && (
                <button type="button" onClick={onOpenReplies} className="mt-3 flex min-h-11 items-center text-sm font-bold text-indigo-700 hover:text-indigo-900">
                    <Icon name="comment" className="mr-1.5" /> {replyCount > 0 ? sprintf(__('Replies (%d)'), replyCount) : __('Reply')}
                </button>
            )}
        </article>
    );
}

export default function StopContentPanel({
    galleryMedia,
    inlineEdit,
    item,
    nextInList,
    onEditStory,
    onGoToStop,
    onOpenGalleryPhoto,
    onOpenStoryPhoto,
    onRemoveGalleryMedia,
    onShowOnMap,
    previousStop,
}) {
    const attributions = useTourStore(state => state.attributions);
    const canEdit = useTourStore(state => state.canEdit);
    const canPostStory = useTourStore(state => state.canPostStory);
    const formatTextWithMentions = useTourStore(state => state.formatTextWithMentions);
    const isLoggedIn = useTourStore(state => state.isLoggedIn);
    const setStoryModalItem = useTourStore(state => state.setStoryModalItem);
    const tourId = useTourStore(state => state.tourDetails?.id);
    const hasMap = useTourStore(state => !state.savedAt);
    // The way on is a matter of the whole route, not of the list the stop was opened from.
    const routeStop = useTourStore(state => findById(state.allStops, item.id)) || item;
    const nextStop = useTourStore(state => findById(state.allStops, routeStop.nextStopId));
    const [openAccordion, setOpenAccordion] = useState(null);
    const feed = useStopStories(item.id);
    const actions = useStoryActions();

    const stopAddress = getStopAddress(item);
    const stopLocationDetail = getStopLocationDetail(item);
    const smartGmapsLink = item.gmaps
        || (item.coords && (item.coords[0] !== 0 || item.coords[1] !== 0)
            ? `https://www.google.com/maps/search/?api=1&query=${item.coords[0]},${item.coords[1]}`
            : null);
    const visibleDocs = (item.documents || []).filter(doc => doc.visibility === 'public' || isLoggedIn);

    return (
        <>
            {/* Right Panel: Scrollable Content */}
            <div className="w-full lg:w-3/5 block lg:flex-1 lg:h-full lg:overflow-y-auto bg-slate-50 relative z-0">
                <div className="max-w-3xl mx-auto p-6 lg:px-20 lg:pb-12 lg:pt-24 space-y-10">
                    
                    {/* Logistics Hub & Actions */}
                    <div>
                        <div className="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden mb-4">
                            <div className="p-1">
                                {/* Time */}
                                {formatStopTime(item.start_time, item.end_time, item.time_string) && (
                                    <div className="flex items-start gap-3 p-3">
                                        <div className="w-10 h-10 rounded-full bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
                                            <Icon name="clock" className="text-lg" />
                                        </div>
                                        <div className="flex flex-col justify-center">
                                            <div className="text-sm text-slate-600">{__('Time')}</div>
                                            <div className="font-bold text-slate-800">{formatStopTime(item.start_time, item.end_time, item.time_string)}</div>
                                        </div>
                                    </div>
                                )}

                                {stopLocationDetail && (
                                    <div className="flex items-start gap-3 p-3">
                                        <div className="w-10 h-10 rounded-full bg-amber-50 text-amber-700 flex items-center justify-center shrink-0">
                                            <Icon name="location-dot" className="text-lg" />
                                        </div>
                                        <div className="flex flex-col justify-center">
                                            <div className="text-sm text-slate-600">{__('Where exactly')}</div>
                                            <div className="font-bold text-slate-800">{stopLocationDetail}</div>
                                        </div>
                                    </div>
                                )}
                                
                                {/* Address */}
                                {smartGmapsLink ? (
                                    <a href={smartGmapsLink} target="_blank" rel="noreferrer" className="flex items-start gap-3 p-3 hover:bg-slate-50 transition-colors rounded-xl group no-swipe">
                                        <div className="w-10 h-10 rounded-full bg-emerald-50 text-emerald-700 flex items-center justify-center shrink-0 group-hover:scale-110 transition-transform">
                                            <Icon name="map-location-dot" className="text-lg" />
                                        </div>
                                        <div className="flex flex-col justify-center">
                                            <div className="text-sm text-slate-600">{__('Address')}</div>
                                            <div className="font-bold text-slate-800 group-hover:text-emerald-700 transition-colors">
                                                {stopAddress || __('Open in Google Maps')}
                                            </div>
                                        </div>
                                    </a>
                                ) : (
                                    stopAddress && (
                                        <div className="flex items-start gap-3 p-3">
                                            <div className="w-10 h-10 rounded-full bg-emerald-50 text-emerald-700 flex items-center justify-center shrink-0">
                                                <Icon name="location-dot" className="text-lg" />
                                            </div>
                                            <div className="flex flex-col justify-center">
                                                <div className="text-sm text-slate-600">{__('Address')}</div>
                                                <div className="font-bold text-slate-800">{stopAddress}</div>
                                            </div>
                                        </div>
                                    )
                                )}
                            </div>

                            {nextStop && <TransitToNextStop nextStop={nextStop} stop={routeStop} />}
                        </div>

                        {/* Action Buttons Row */}
                        <div className="flex flex-wrap gap-3">
                            {hasMap && (
                                <button type="button" onClick={onShowOnMap} className="bg-indigo-50 hover:bg-indigo-100 text-indigo-700 px-4 py-3 rounded-xl font-bold transition-all flex items-center text-sm shadow-sm flex-1 justify-center min-h-12 min-w-[120px]">
                                    <Icon name="map" className="mr-2" /> {__('Show on map')}
                                </button>
                            )}
                            {item.wiki && (
                                <a href={item.wiki} target="_blank" rel="noreferrer" className="no-swipe bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 px-4 py-3 rounded-xl font-bold transition-all flex items-center text-sm shadow-sm flex-1 justify-center min-h-12 min-w-[120px]">
                                    <Icon name="wikipedia-w" className="mr-2 text-slate-600" /> {__('Wikipedia')}
                                </a>
                            )}
                            {item.website && (
                                <a href={item.website} target="_blank" rel="noreferrer" className="no-swipe bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 px-4 py-3 rounded-xl font-bold transition-all flex items-center text-sm shadow-sm flex-1 justify-center min-h-12 min-w-[120px]">
                                    <Icon name="globe" className="mr-2 text-slate-600" /> {__('Website')}
                                </a>
                            )}
                        </div>
                    </div>

                    {/* Description Section */}
                    <section>
                        <h2 className="mb-3 text-xl font-bold text-slate-800">{__('About this stop')}</h2>
                        
                        {/* IN-PLACE EDIT: Description */}
                        {inlineEdit.field === 'desc' ? (
                            <div className="w-full bg-white rounded-xl shadow-lg border border-indigo-200 mb-6">
                                <RichTextEditor value={inlineEdit.value} onChange={inlineEdit.change} minHeight="200px" tourId={tourId} />
                                <InlineEditActions edit={inlineEdit} />
                            </div>
                        ) : (
                            <div className="mb-2">
                                <div className="text-base lg:text-lg text-slate-700 leading-relaxed mb-2 rich-text-content" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(item.desc, item.mentions) }} />
                                {canEdit && (
                                    <button
                                        type="button"
                                        onClick={() => inlineEdit.start('desc', item.desc)}
                                        className="flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 shadow-sm transition-colors hover:text-indigo-600"
                                    >
                                        <Icon name="pen" className="mr-1.5" /> {__('Edit')}
                                    </button>
                                )}
                            </div>
                        )}
                        
                        {/* Accordion Sections */}
                        {item.content_sections && item.content_sections.length > 0 && (
                            <div className="space-y-3 mt-6">
                                {item.content_sections.map((section, idx) => (
                                    <div key={idx} className="border border-slate-200 rounded-xl overflow-hidden bg-white">
                                        <button
                                            type="button"
                                            aria-expanded={openAccordion === idx}
                                            onClick={() => setOpenAccordion(openAccordion === idx ? null : idx)}
                                            className="w-full px-5 py-4 flex justify-between items-center bg-slate-50 hover:bg-slate-100 transition-colors text-left"
                                        >
                                            <span className="font-bold text-slate-800">{section.title}</span>
                                            <Icon name="chevron-down" className={`text-slate-600 transition-transform ${openAccordion === idx ? 'rotate-180' : ''}`} />
                                        </button>
                                        {openAccordion === idx && (
                                            <div className="p-5 border-t border-slate-100 text-slate-700 leading-relaxed rich-text-content" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(section.content, item.mentions) }} />
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </section>

                    {/* Media Gallery Section */}
                    {galleryMedia.length > 0 && (
                        <section>
                            <h2 className="mb-3 text-xl font-bold text-slate-800">{__('Photos')}</h2>
                            <div className="flex gap-4 overflow-x-auto pb-4 custom-scrollbar no-swipe snap-x">
                                {galleryMedia.map((mediaItem, idx) => (
                                    <div
                                        key={mediaItem.media_id || mediaItem.url}
                                        className="relative w-40 sm:w-48 shrink-0 flex flex-col gap-2 snap-start"
                                    >
                                        {canEdit && (
                                            <button
                                                type="button"
                                                onClick={() => onRemoveGalleryMedia(mediaItem)}
                                                className="absolute right-1 top-1 z-20 flex h-11 w-11 items-center justify-center rounded-full bg-black/55 text-white shadow-lg transition-colors hover:bg-red-600"
                                                title={__('Remove from this stop')}
                                                aria-label={sprintf(__('Remove photo %s from this stop'), idx + 1)}
                                            >
                                                <Icon name="trash" />
                                            </button>
                                        )}
                                        <div
                                            {...pressable(() => onOpenGalleryPhoto(idx), sprintf(__('Open photo %1$d of %2$d'), idx + 1, galleryMedia.length))}
                                            className="aspect-square rounded-2xl overflow-hidden bg-slate-200 cursor-pointer group relative shadow-sm border border-slate-200"
                                        >
                                            {mediaItem.type === 'video' ? (
                                                <div className="w-full h-full relative bg-slate-900">
                                                    <video src={mediaItem.url} preload="metadata" className="w-full h-full object-cover opacity-80 group-hover:opacity-100 transition-opacity" />
                                                    <div className="absolute inset-0 flex items-center justify-center">
                                                        <Icon name="play" className="text-white text-3xl drop-shadow-md group-hover:scale-110 transition-transform" />
                                                    </div>
                                                </div>
                                            ) : (
                                                <>
                                                    <img src={getThumbUrl(mediaItem)} alt={mediaItem.caption || __('Gallery image')} loading="lazy" decoding="async" onError={(e) => showLargerImage(e, mediaItem)} className="w-full h-full object-cover group-hover:scale-110 transition-transform duration-500" />
                                                    <Attribution url={getOriginalUrl(mediaItem)} attribution={findAttribution(attributions, mediaItem)} />
                                                </>
                                            )}
                                        </div>
                                        {mediaItem.caption && (
                                            <p className="text-sm text-slate-600 leading-snug line-clamp-2 px-1" dangerouslySetInnerHTML={{ __html: formatTextWithMentions(mediaItem.caption, item.mentions) }} />
                                        )}
                                    </div>
                                ))}
                            </div>
                        </section>
                    )}

                    {/* Documents Section */}
                    {visibleDocs.length > 0 && (
                        <section>
                            <h2 className="mb-3 text-xl font-bold text-slate-800">{__('Documents')}</h2>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                {visibleDocs.map((doc, idx) => (
                                    <a key={idx} href={doc.url} target="_blank" rel="noreferrer" className="bg-white border border-slate-200 p-4 rounded-xl flex items-center transition-all hover:border-indigo-300 hover:shadow-md group">
                                        <div className="w-10 h-10 rounded-full bg-rose-50 flex items-center justify-center text-rose-500 mr-4 group-hover:scale-110 transition-transform">
                                            <Icon name="file-pdf" />
                                        </div>
                                        <div className="flex-1 overflow-hidden">
                                            <div className="text-slate-800 font-bold text-base leading-snug group-hover:text-indigo-700 transition-colors">{doc.title}</div>
                                            <div className="text-slate-600 text-sm">{__('Open document')}</div>
                                        </div>
                                    </a>
                                ))}
                            </div>
                        </section>
                    )}

                    {/* Community Stories Section */}
                    <section className="pt-6 border-t border-slate-200">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
                            <div>
                                <h2 className="text-xl font-bold text-slate-800">
                                    {__('Stories')}
                                </h2>
                            </div>
                            {canPostStory && (
                                <button
                                    type="button"
                                    onClick={() => setStoryModalItem({ ...item, openAddStory: true })}
                                    className="bg-indigo-50 hover:bg-indigo-100 text-indigo-700 min-h-12 px-4 rounded-lg font-bold text-sm transition-colors flex items-center justify-center w-full sm:w-auto"
                                >
                                    <Icon name="plus" className="mr-2" /> {__('Add story')}
                                </button>
                            )}
                        </div>

                        <div className="space-y-6">
                            {feed.stories.map(story => (
                                <StopStory
                                    key={story.id}
                                    actions={actions}
                                    onEdit={onEditStory}
                                    onOpenPhoto={onOpenStoryPhoto}
                                    onOpenReplies={() => setStoryModalItem(item)}
                                    replyCount={feed.replies.filter(reply => Number(reply.parent_id) === Number(story.id)).length}
                                    story={story}
                                />
                            ))}
                            <FeedStatus {...feed} isEmpty={feed.stories.length === 0}>
                                <div className="rounded-2xl border border-dashed border-slate-200 bg-white py-10 text-center">
                                    <Icon name="images" className="mb-3 text-3xl text-indigo-500" />
                                    <h3 className="mb-1 font-bold text-slate-700">{__('No stories yet')}</h3>
                                    <p className="text-sm text-slate-600">{__('Be the first to add one from this stop.')}</p>
                                </div>
                            </FeedStatus>
                        </div>
                    </section>

                    {(previousStop || nextInList) && (
                        <nav aria-label={__('Other stops')} className="grid grid-cols-2 gap-3 lg:hidden">
                            {[[previousStop, __('Previous stop'), 'text-left'], [nextInList, __('Next stop'), 'col-start-2 text-right']].map(([stop, label, side]) => stop && (
                                <button key={label} type="button" onClick={() => onGoToStop(stop)} className={`${side} min-h-16 rounded-xl border border-slate-300 bg-white px-4 py-2 hover:bg-slate-100`}>
                                    <span className="block text-sm text-slate-600">{label}</span>
                                    <span className="line-clamp-2 text-sm font-bold leading-snug text-slate-800">{stop.title}</span>
                                </button>
                            ))}
                        </nav>
                    )}
                </div>
            </div>
        </>
    );
}
