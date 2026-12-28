import React from 'react';

import Icon from '../../components/Icon';
import { __ } from '../../i18n';

/** Below a list of stories: what is still loading, what failed, what there is more of. */
export default function FeedStatus({ children, error, hasMore, isEmpty, isLoading, loadMore }) {
  if (error) {
    return (
      <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-center text-sm">
        <p className="font-semibold text-red-700">
          {isEmpty ? __('The stories could not be loaded.') : __('More stories could not be loaded.')} {error}
        </p>
        <button
          type="button"
          onClick={loadMore}
          disabled={isLoading}
          className="mt-3 rounded-lg bg-indigo-600 px-4 py-2 font-bold text-white hover:bg-indigo-700 disabled:opacity-50"
        >
          {__('Try again')}
        </button>
      </div>
    );
  }
  if (isLoading) {
    return (
      <div role="status" aria-label={__('Loading stories')} className="flex justify-center py-8">
        <Icon name="circle-notch" className="animate-spin text-3xl text-indigo-500" />
      </div>
    );
  }
  if (hasMore) {
    return (
      <div className="flex justify-center pt-2">
        <button
          type="button"
          onClick={loadMore}
          className="rounded-full border border-indigo-200 bg-white px-5 py-2.5 text-sm font-bold text-indigo-700 shadow-sm transition-colors hover:bg-indigo-50"
        >
          {__('Load older stories')}
        </button>
      </div>
    );
  }
  return isEmpty ? children : null;
}
