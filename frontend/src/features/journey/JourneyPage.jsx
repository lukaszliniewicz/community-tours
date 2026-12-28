import React from 'react';

import AnnotationOverlay from '../../components/AnnotationOverlay';
import Avatar from '../../components/ui/Avatar';
import { formatDate } from '../../utils/dayDate';
import { getOriginalUrl } from '../../utils/mediaUtils';
import { formatMentionsInHtml, formatPlainTextMentions } from '../../utils/mentions';
import { describePeriod, groupByDate } from './journey';
import { __, sprintf } from '../../i18n';

function Photo({ item, mentions }) {
  return (
    <figure className="mb-4 break-inside-avoid">
      <div className="relative overflow-hidden rounded-xl bg-slate-100">
        {item.type === 'video' ? (
          <video src={item.url} poster={item.thumb_url && item.thumb_url !== item.url ? item.thumb_url : undefined} controls playsInline preload="metadata" className="block w-full" />
        ) : (
          <a href={getOriginalUrl(item)} target="_blank" rel="noopener noreferrer">
            <img src={item.large_url || item.url} alt={item.caption || __('Photo')} loading="lazy" decoding="async" className="block h-auto w-full" />
            <AnnotationOverlay annotations={item.annotations} markerPrefix={`journey-${item.url}`} />
          </a>
        )}
      </div>
      {item.caption && (
        <figcaption className="mt-2 text-sm leading-relaxed text-slate-600" dangerouslySetInnerHTML={{ __html: formatPlainTextMentions(item.caption, mentions) }} />
      )}
    </figure>
  );
}

function Story({ story }) {
  return (
    <article className="mt-6 first:mt-3">
      {story.place && <h3 className="text-lg font-bold leading-snug text-slate-900">{story.place}</h3>}
      {story.content && (
        <div className="rich-text-content mt-1 text-base leading-relaxed text-slate-800" dangerouslySetInnerHTML={{ __html: formatMentionsInHtml(story.content, story.mentions) }} />
      )}
      {story.media.length > 0 && (
        <div className={`mt-4 gap-4 ${story.media.length > 1 ? 'sm:columns-2' : ''}`}>
          {story.media.map((item) => <Photo key={item.url} item={item} mentions={story.mentions} />)}
        </div>
      )}
    </article>
  );
}

/** What somebody sees who was sent a traveller's own stories, without the rest of the tour. */
export default function JourneyPage({ journey }) {
  const { avatar, name, places, stories, tourName, tourUrl } = journey;
  const link = 'font-bold text-indigo-700 underline underline-offset-2 hover:text-indigo-900';

  return (
    <main className="mx-auto max-w-3xl px-5 pb-24 pt-8 sm:px-8 sm:pt-14">
      <header className="flex items-center gap-4 border-b border-slate-300 pb-6">
        <Avatar src={avatar} className="h-16 w-16 text-2xl" />
        <div>
          <h1 className="text-2xl font-bold leading-tight text-slate-900 sm:text-3xl">{name}</h1>
          <p className="mt-1 text-base text-slate-700">{[tourName, describePeriod(stories)].filter(Boolean).join(', ')}</p>
          {tourUrl && <p className="mt-1"><a href={tourUrl} className={`inline-flex min-h-11 items-center ${link}`}>{__('Open the tour')}</a></p>}
        </div>
      </header>

      {stories.length === 0 && <p className="mt-10 text-base text-slate-700">{sprintf(__('%s has no stories here yet.'), name)}</p>}
      {groupByDate(stories).map(({ date, items }) => (
        <section key={date} className="mt-10">
          <h2 className="text-base font-bold text-indigo-800">{formatDate(date)}</h2>
          {items.map((story) => <Story key={story.id} story={story} />)}
        </section>
      ))}

      {places.length > 0 && (
        <section className="mt-12 border-t border-slate-300 pt-6">
          <h2 className="text-lg font-bold text-slate-900">{__('Saved places')}</h2>
          <ul className="mt-2">
            {places.map((place) => (
              <li key={place.id}>
                <a href={`https://www.openstreetmap.org/?mlat=${place.lat}&mlon=${place.lng}#map=16/${place.lat}/${place.lng}`} target="_blank" rel="noopener noreferrer" className={`inline-flex min-h-11 items-center ${link}`}>
                  {place.title || __('A place without a name')}
                </a>
              </li>
            ))}
          </ul>
        </section>
      )}
    </main>
  );
}
