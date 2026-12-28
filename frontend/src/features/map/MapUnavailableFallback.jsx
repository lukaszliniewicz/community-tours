import React from 'react';

import Icon from '../../components/Icon';
import { __, sprintf } from '../../i18n';

export default function MapUnavailableFallback({
  error,
  onRetry,
  provider,
  setActiveStep,
  stops,
}) {
  return (
    <div
      className="absolute inset-0 overflow-y-auto bg-slate-100 px-4 pb-56 pt-32 sm:px-8"
      data-map-engine="unavailable"
      data-map-provider={provider?.id || 'unknown'}
      role="region"
      aria-label={__('Map unavailable')}
    >
      <div className="mx-auto flex min-h-full max-w-xl items-center justify-center">
        <div className="w-full rounded-3xl border border-amber-200 bg-white p-5 shadow-xl sm:p-7">
          <div className="flex items-start gap-4">
            <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-amber-50 text-amber-700">
              <Icon name="triangle-exclamation" />
            </div>
            <div className="min-w-0 flex-1">
              <h2 className="text-lg font-bold text-slate-800">{__('The map cannot be shown')}</h2>
              <p className="mt-1 text-sm leading-relaxed text-slate-600">
                {__('It could not start on this device. You can still open every stop below.')}
              </p>
              {error && (
                <p className="mt-2 break-words rounded-xl bg-slate-50 px-3 py-2 text-sm text-slate-600">
                  {error.message || String(error)}
                </p>
              )}
              <button
                type="button"
                onClick={onRetry}
                className="mt-4 min-h-11 rounded-xl bg-indigo-600 px-4 text-sm font-bold text-white shadow-sm transition-colors hover:bg-indigo-700"
              >
                <Icon name="rotate-right" className="mr-2" />
                {__('Try again')}
              </button>
            </div>
          </div>

          {stops.length > 0 && (
            <div className="mt-6 border-t border-slate-100 pt-5">
              <h3 className="mb-2 text-base font-bold text-slate-800">{__('Stops')}</h3>
              <div className="grid gap-2">
                {stops.map((stop, index) => (
                  <button
                    key={stop.id || index}
                    type="button"
                    onClick={() => setActiveStep(stop.id)}
                    className="flex min-h-11 items-center gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-left text-sm font-bold text-slate-700 transition-colors hover:border-indigo-300 hover:bg-indigo-50 hover:text-indigo-800"
                  >
                    <span className="flex h-7 min-w-7 items-center justify-center rounded-full bg-indigo-600 px-1 text-xs font-bold text-white">
                      {stop.marker_label || index + 1}
                    </span>
                    <span className="min-w-0 flex-1">{stop.title || sprintf(__('Stop %s'), index + 1)}</span>
                  </button>
                ))}
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
