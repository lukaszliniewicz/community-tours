import React from 'react';

import { getLoginUrl } from '../../utils/accountLinks';
import Icon from '../Icon';
import { __ } from '../../i18n';

export function AccessErrorOverlay({ error, isLoggedIn }) {
  if (!error) return null;

  return (
    <div className="absolute inset-0 flex flex-col items-center justify-center bg-slate-100 z-[500] backdrop-blur-md p-4">
      <div className="bg-white p-8 rounded-3xl shadow-2xl text-center max-w-md border border-slate-200 w-full animate-in zoom-in-95 duration-300">
        <div className="w-20 h-20 bg-rose-50 text-rose-500 rounded-full flex items-center justify-center mx-auto mb-6 shadow-inner">
          <Icon name="triangle-exclamation" className="text-4xl" />
        </div>
        <h2 className="text-2xl font-black text-slate-800 mb-2">{__('This tour could not be opened')}</h2>
        <p className="text-slate-600 mb-8 font-medium leading-relaxed">{error}</p>
        {!isLoggedIn && (
          <a
            href={getLoginUrl()}
            className="mb-3 min-h-11 bg-indigo-600 hover:bg-indigo-700 text-white px-6 py-3.5 rounded-xl font-bold transition-all shadow-[0_4px_15px_rgba(79,70,229,0.3)] flex items-center justify-center w-full"
          >
            <Icon name="arrow-right-to-bracket" className="mr-2" /> {__('Log in')}
          </a>
        )}
        <button
          type="button"
          onClick={() => window.location.reload()}
          className="min-h-11 w-full rounded-xl border border-slate-200 bg-white px-6 py-3 font-bold text-slate-700 hover:bg-slate-50"
        >
          {__('Try again')}
        </button>
      </div>
    </div>
  );
}

export function EmptyTourOverlay({
  canEdit,
  isEmpty,
  onOpenCreator,
  showCreator,
}) {
  if (!isEmpty || showCreator) return null;

  return (
    <div className="absolute inset-0 flex flex-col items-center justify-center bg-slate-100 z-[450] backdrop-blur-md p-4">
      <div className="bg-white p-8 rounded-3xl shadow-2xl text-center max-w-md border border-slate-200 w-full animate-in zoom-in-95 duration-300">
        <div className="w-20 h-20 bg-indigo-50 text-indigo-500 rounded-full flex items-center justify-center mx-auto mb-6 shadow-inner">
          <Icon name="map-location-dot" className="text-4xl" />
        </div>
        <h2 className="text-2xl font-black text-slate-800 mb-2">{__('This tour is empty')}</h2>
        <p className="text-slate-600 mb-8 font-medium">
          {__('It has no days or stops yet.')}
        </p>
        {canEdit ? (
          <button
            onClick={onOpenCreator}
            className="hidden md:flex bg-indigo-600 hover:bg-indigo-700 text-white px-6 py-3.5 rounded-xl font-bold transition-all shadow-[0_4px_15px_rgba(79,70,229,0.3)] items-center justify-center w-full"
          >
            <Icon name="pen-to-square" className="mr-2" /> {__('Edit this tour')}
          </button>
        ) : (
          <p className="text-sm font-bold text-slate-600 bg-slate-50 py-3 rounded-lg">
            {__('Come back when the organiser has added the first stops.')}
          </p>
        )}
      </div>
    </div>
  );
}

