import React, { useState } from 'react';

import Icon from '../../components/Icon';
import { __ } from '../../i18n';

/** Settings few people need. What has been set stays readable while they are folded away. */
export default function MoreOptions({ children, className = '', set = [] }) {
  const [isOpen, setIsOpen] = useState(false);
  const summary = set.filter(Boolean).join(', ');

  return (
    <div className={`rounded-xl border border-slate-200 bg-white ${className}`}>
      <button
        type="button"
        aria-expanded={isOpen}
        onClick={() => setIsOpen(!isOpen)}
        className="flex min-h-12 w-full items-center gap-3 px-4 py-2 text-left text-sm font-bold text-slate-800"
      >
        <span className="min-w-0 flex-1">
          {__('More options')}
          {summary && !isOpen && <span className="block font-normal text-slate-600">{summary}</span>}
        </span>
        <Icon name="chevron-down" className={`shrink-0 text-slate-600 ${isOpen ? 'rotate-180' : ''}`} />
      </button>
      {isOpen && <div className="space-y-4 border-t border-slate-200 p-4">{children}</div>}
    </div>
  );
}
