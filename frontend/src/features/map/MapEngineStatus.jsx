import React from 'react';
import Icon from '../../components/Icon';
import { __ } from '../../i18n';

export default function MapEngineStatus({
  loading,
  error,
  onRetry,
}) {
  if (!loading && !error) return null;
  return (
    <div className="pointer-events-none absolute inset-0 z-[800] flex items-center justify-center">
      <div
        className={`pointer-events-auto max-w-sm rounded-2xl border px-4 py-3 text-sm font-bold shadow-xl backdrop-blur-xl ${
          error
            ? 'border-rose-200 bg-white/95 text-rose-700'
            : 'border-white/60 bg-white/85 text-slate-700'
        }`}
        role={error ? 'alert' : 'status'}
      >
        <div className="flex items-center gap-3">
          <Icon
            name={error ? 'triangle-exclamation' : 'circle-notch'}
            className={error ? 'text-rose-500' : 'animate-spin text-indigo-600'}
          />
          <span>
            {error
              ? __('The map could not be loaded.')
              : __('Loading the map...')}
          </span>
          {error && onRetry && (
            <button
              type="button"
              onClick={onRetry}
              className="min-h-11 shrink-0 rounded-full bg-rose-50 px-4 text-sm font-bold text-rose-700 hover:bg-rose-100"
            >
              {__('Try again')}
            </button>
          )}
        </div>
        {error && (
          <div className="mt-1 max-w-xs text-sm text-slate-600">
            {error.message || String(error)}
          </div>
        )}
      </div>
    </div>
  );
}
