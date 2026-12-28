import React from 'react';

import Icon from '../Icon';
import { __ } from '../../i18n';

export default function PhotoLocationBanner({
  photoLocationTarget,
  onBack,
  onHide,
  onRecenter,
}) {
  if (!photoLocationTarget) return null;

  return (
    <div className="fixed bottom-24 left-4 right-4 z-[1000002] mx-auto flex max-w-sm items-center gap-3 rounded-2xl border border-white/70 bg-white/95 p-3 shadow-2xl backdrop-blur-xl md:bottom-8 md:left-auto md:right-8 md:mx-0 md:w-96">
      {photoLocationTarget.thumbUrl ? (
        <img
          src={photoLocationTarget.thumbUrl}
          alt=""
          className="h-14 w-14 shrink-0 rounded-xl object-cover"
        />
      ) : (
        <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-600">
          <Icon name="camera" className="text-xl" />
        </div>
      )}
      <div className="min-w-0 flex-1">
        <div className="text-sm text-slate-600">{__('Photo taken here')}</div>
        <div className="truncate text-sm font-bold text-slate-800">
          {photoLocationTarget.title || __('Story photo')}
        </div>
        <button
          type="button"
          onClick={onBack}
          className="min-h-11 text-sm font-bold text-indigo-700 hover:text-indigo-900"
        >
          {__('Back to photo')}
        </button>
      </div>
      <button
        type="button"
        onClick={onRecenter}
        className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-700 transition-colors hover:bg-slate-200"
        title={__('Centre the map on the photo')}
        aria-label={__('Centre the map on the photo')}
      >
        <Icon name="location-crosshairs" />
      </button>
      <button
        type="button"
        onClick={onHide}
        className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-700 transition-colors hover:bg-slate-200"
        title={__('Close')}
        aria-label={__('Close')}
      >
        <Icon name="xmark" />
      </button>
    </div>
  );
}

