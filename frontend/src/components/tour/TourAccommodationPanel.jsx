import React from 'react';

import { useTourStore } from '../../store/tourStore';
import Icon from '../Icon';
import { __ } from '../../i18n';

function getPhoneHref(phone) {
  const cleaned = String(phone || '').replace(/[^\d+]/g, '');
  return cleaned ? `tel:${cleaned}` : '';
}

function getAccommodationMapHref(entry) {
  if (entry.gmaps) return entry.gmaps;
  if (
    Array.isArray(entry.coords)
    && (entry.coords[0] !== 0 || entry.coords[1] !== 0)
  ) {
    return `https://www.google.com/maps/search/?api=1&query=${entry.coords[0]},${entry.coords[1]}`;
  }
  return '';
}

export default function TourAccommodationPanel({
  accommodationEntries,
  onOpenStop,
}) {
  const canEdit = useTourStore((state) => state.canEdit);

  return (
    <div className="max-w-3xl mx-auto space-y-6">
      <div>
        <h2 className="text-2xl font-bold text-slate-800">{__('Accommodation')}</h2>
      </div>

      {accommodationEntries.length > 0 ? (
        <div className="space-y-4">
          {accommodationEntries.map((entry) => {
            const mapHref = getAccommodationMapHref(entry);
            const phoneHref = getPhoneHref(entry.phone);
            return (
              <article
                key={entry.id}
                className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"
              >
                <div className="flex gap-4 p-5">
                  <div className="hidden h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-blue-50 text-blue-700 sm:flex">
                    <Icon name="bed" className="text-xl" />
                  </div>
                  <div className="min-w-0 flex-1">
                    {entry.dateLabel && (
                      <p className="mb-1 text-sm font-bold text-indigo-700">{entry.dateLabel}</p>
                    )}
                    <h3 className="text-xl font-bold leading-tight text-slate-800">
                      {entry.title}
                    </h3>
                    <div className="mt-3 grid gap-3 text-base text-slate-700">
                      {entry.locationDetail && (
                        <div className="flex gap-3">
                          <Icon name="location-dot" className="mt-0.5 w-4 text-slate-600" />
                          <div>
                            <div className="text-sm text-slate-600">{__('Where exactly')}</div>
                            <div className="font-bold text-slate-800">{entry.locationDetail}</div>
                          </div>
                        </div>
                      )}
                      {entry.address && (
                        <div className="flex gap-3">
                          <Icon name="map-location-dot" className="mt-0.5 w-4 text-slate-600" />
                          <div>
                            <div className="text-sm text-slate-600">{__('Address')}</div>
                            <div className="font-bold leading-snug text-slate-800">{entry.address}</div>
                          </div>
                        </div>
                      )}
                      {(entry.phone || entry.email) && (
                        <div className="flex flex-wrap gap-2 pt-1">
                          {entry.phone && (
                            <a
                              href={phoneHref || undefined}
                              className="inline-flex min-h-11 max-w-full items-center break-all rounded-lg border border-blue-200 bg-blue-50 px-4 text-sm font-bold text-blue-800 hover:bg-blue-100"
                            >
                              <Icon name="phone" className="mr-1.5" />{entry.phone}
                            </a>
                          )}
                          {entry.email && (
                            <a
                              href={`mailto:${entry.email}`}
                              className="inline-flex min-h-11 max-w-full items-center break-all rounded-lg border border-blue-200 bg-blue-50 px-4 text-sm font-bold text-blue-800 hover:bg-blue-100"
                            >
                              <Icon name="envelope" className="mr-1.5" />{entry.email}
                            </a>
                          )}
                        </div>
                      )}
                    </div>
                  </div>
                </div>
                <div className="flex flex-wrap gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3">
                  <button
                    type="button"
                    onClick={() => onOpenStop(entry.stop)}
                    className="inline-flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100"
                  >
                    {__('Open stop')}
                  </button>
                  {mapHref && (
                    <a
                      href={mapHref}
                      target="_blank"
                      rel="noreferrer"
                      className="inline-flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100"
                    >
                      <Icon name="map-location-dot" className="mr-1.5" />{__('Google Maps')}
                    </a>
                  )}
                  {entry.website && (
                    <a
                      href={entry.website}
                      target="_blank"
                      rel="noreferrer"
                      className="inline-flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100"
                    >
                      <Icon name="globe" className="mr-1.5" />{__('Website')}
                    </a>
                  )}
                </div>
              </article>
            );
          })}
        </div>
      ) : (
        <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center">
          <div className="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-slate-100 text-slate-600">
            <Icon name="bed" className="text-xl" />
          </div>
          <h3 className="font-black text-slate-800">{__('No accommodation listed')}</h3>
          <p className="mt-1 text-sm text-slate-600">
            {canEdit
              ? __('Stops of the type Accommodation appear here. Travellers see this tab once there is one.')
              : __('The organiser has not added any accommodation to this tour.')}
          </p>
        </div>
      )}
    </div>
  );
}
