import React from 'react';

import Icon from '../../components/Icon';
import { __, sprintf } from '../../i18n';

/** Zero to five stars. Pressing the chosen star again takes the rating away. */
export default function RatingField({ onChange, value }) {
  return (
    <div role="group" aria-label={__('Rating')} className="flex flex-wrap items-center">
      <span className="mr-2 text-sm font-bold text-slate-700">{__('Rating')}</span>
      {[1, 2, 3, 4, 5].map((star) => (
        <button
          key={star}
          type="button"
          onClick={() => onChange(value === star ? 0 : star)}
          aria-label={sprintf(__('%s out of 5'), star)}
          aria-pressed={value === star}
          className={`flex h-11 w-11 items-center justify-center text-xl ${value >= star ? 'text-amber-500' : 'text-slate-500 hover:text-amber-600'}`}
        >
          <Icon name="star" className={value >= star ? 'fill-current' : ''} />
        </button>
      ))}
    </div>
  );
}
