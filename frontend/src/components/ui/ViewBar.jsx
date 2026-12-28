import React from 'react';

import Icon from '../Icon';
import { __ } from '../../i18n';

const round = 'h-11 items-center justify-center rounded-full transition-colors';
const onPhoto = 'lg:border lg:border-white/20 lg:text-white lg:shadow-xl';

export const viewBarButton = `flex w-11 shrink-0 ${round} text-slate-700 hover:bg-slate-100 ${onPhoto} lg:bg-slate-900/60 lg:hover:bg-slate-900/80`;

/**
 * The buttons of a full-screen view. A phone shows them in a bar of their own,
 * so that they never lie on the text; a wide screen in the corner.
 */
export default function ViewBar({ backLabel, children, onBack }) {
  return (
    <div className="sticky top-0 z-[1000002] flex h-14 items-center gap-1 border-b border-slate-200 bg-white px-2 lg:absolute lg:right-6 lg:top-6 lg:h-auto lg:gap-2 lg:border-0 lg:bg-transparent lg:p-0">
      <button
        type="button"
        onClick={onBack}
        aria-label={backLabel}
        title={backLabel}
        className={`mr-auto flex ${round} pl-3 pr-4 text-sm font-bold text-slate-800 hover:bg-slate-100 ${onPhoto} lg:order-last lg:mr-0 lg:w-11 lg:bg-slate-900/60 lg:p-0 lg:hover:bg-slate-900/80`}
      >
        <Icon name="arrow-left" className="mr-2 text-lg lg:hidden" />
        <span className="lg:hidden">{__('Back')}</span>
        <Icon name="xmark" className="hidden text-lg lg:inline" />
      </button>
      {children}
    </div>
  );
}
