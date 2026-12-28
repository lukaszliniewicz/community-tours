import React from 'react';

import Icon from '../Icon';
import { __ } from '../../i18n';

/** The title of a dialog with its Close button. */
export default function DialogHeader({ children, id, onClose }) {
  return (
    <div className="flex shrink-0 items-center justify-between gap-3 border-b border-slate-200 bg-white py-2 pl-5 pr-2">
      <h2 id={id} className="min-w-0 text-lg font-bold leading-snug text-slate-800">{children}</h2>
      <button
        type="button"
        onClick={onClose}
        aria-label={__('Close')}
        title={__('Close')}
        className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-slate-700 transition-colors hover:bg-slate-100"
      >
        <Icon name="xmark" className="text-lg" />
      </button>
    </div>
  );
}
