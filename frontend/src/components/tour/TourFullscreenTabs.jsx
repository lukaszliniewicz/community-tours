import React from 'react';
import { __ } from '../../i18n';

const TABS = [
  ['overview', __('Overview')],
  ['itinerary', __('Itinerary')],
  ['accommodation', __('Accommodation')],
  ['stories', __('Stories')],
];

export default function TourFullscreenTabs({ activeTab, hiddenTabs = [], onChange }) {
  return (
    <div role="tablist" aria-label={__('Tour details')} className="flex border-b border-slate-200 bg-white shrink-0 sticky top-14 z-20 gap-1 overflow-x-auto custom-scrollbar px-3 sm:px-6 lg:top-0 lg:px-9 lg:pt-3">
      {TABS.filter(([id]) => id === activeTab || !hiddenTabs.includes(id)).map(([id, label]) => (
        <button
          type="button"
          role="tab"
          id={`ct-tour-tab-${id}`}
          aria-selected={activeTab === id}
          aria-controls="ct-tour-tab-panel"
          key={id}
          onClick={() => onChange(id)}
          className={`min-h-12 px-3 font-bold text-sm whitespace-nowrap transition-colors border-b-2 ${activeTab === id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-600 hover:text-slate-800'}`}
        >
          {label}
        </button>
      ))}
    </div>
  );
}
