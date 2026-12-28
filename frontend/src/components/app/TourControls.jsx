import React, { useState } from 'react';

import { usePWA } from '../../hooks/usePWA';
import { useTourStore } from '../../store/tourStore';
import { getLoginUrl, returnToThisView } from '../../utils/accountLinks';
import { idsMatch } from '../../utils/idUtils';
import Icon from '../Icon';
import { getStopFilterOptions } from './appViewModel';
import { AccountMenu, DesktopMenu, PhoneMenu, ProfileAvatar, StopFilterMenu } from './TourMenu';
import { __ } from '../../i18n';

const pill = 'flex h-11 shrink-0 items-center rounded-full border px-4 text-sm font-bold shadow-lg transition-colors';
const lightPill = `${pill} border-white/50 bg-white/95 text-slate-800 hover:bg-white`;
const darkPill = `${pill} border-indigo-500 bg-indigo-600 text-white hover:bg-indigo-700`;

export default function TourControls({
  layout,
  onNotificationSettings,
  onOpenCreator,
  onSaveTour,
  onSearch,
  onShare,
  setLayout,
  showLoading,
}) {
  const allStops = useTourStore((state) => state.allStops);
  const activeStep = useTourStore((state) => state.activeStep);
  const canPostStory = useTourStore((state) => state.canPostStory);
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const setStoryModalItem = useTourStore((state) => state.setStoryModalItem);
  const stopTypeFilter = useTourStore((state) => state.stopTypeFilter);
  const tourDetails = useTourStore((state) => state.tourDetails);
  // Here, because the browser offers the installation once, long before the menu is opened.
  const { installPWA, isInstallable } = usePWA();
  const [openMenu, setOpenMenu] = useState(null);

  const close = () => setOpenMenu(null);
  const toggle = (menu) => setOpenMenu((current) => (current === menu ? null : menu));
  const addStory = () => {
    const activeStop = activeStep ? allStops.find((stop) => idsMatch(stop.id, activeStep)) : null;
    setStoryModalItem({
      generalTourStory: true,
      title: tourDetails?.name || '',
      openAddStory: true,
      ...(activeStop ? { defaultStopId: activeStop.id } : {}),
    });
    close();
  };
  const search = () => {
    onSearch();
    close();
  };
  const isFiltered = stopTypeFilter !== 'all';
  const filterLabel = getStopFilterOptions(tourDetails).find((option) => option.id === stopTypeFilter)?.label;
  const menuProps = { close, installPWA, isInstallable, layout, onAddStory: addStory, onNotificationSettings, onOpenCreator, onSaveTour, onShare, setLayout };

  return (
    <div className={`absolute right-4 top-4 z-[100000] flex gap-2 transition-opacity duration-700 pointer-events-none md:right-6 md:top-6 ${showLoading ? 'opacity-0' : 'opacity-100'}`}>
      <div className="hidden gap-2 pointer-events-auto md:flex">
        <button type="button" onClick={search} className={lightPill} aria-label={__('Search')}>
          <Icon name="magnifying-glass" className="xl:mr-2" /> <span className="hidden xl:inline">{__('Search')}</span>
        </button>
        {canPostStory && (
          <button type="button" onClick={addStory} className={darkPill} aria-label={__('Add story')}>
            <Icon name="plus" className="xl:mr-2" /> <span className="hidden xl:inline">{__('Add story')}</span>
          </button>
        )}
        <div className="relative">
          <button type="button" onClick={() => toggle('filter')} aria-expanded={openMenu === 'filter'} className={isFiltered ? darkPill : lightPill}>
            <Icon name="filter" className="mr-2" /> {filterLabel || __('All stops')}
          </button>
          {openMenu === 'filter' && <StopFilterMenu close={close} />}
        </div>
        <div className="relative">
          <button type="button" onClick={() => toggle('menu')} aria-expanded={openMenu === 'menu'} className={lightPill}>
            <Icon name="bars" className="mr-2" /> {__('Menu')}
          </button>
          {openMenu === 'menu' && <DesktopMenu {...menuProps} />}
        </div>
        {isLoggedIn ? (
          <div className="relative">
            <button
              type="button"
              onClick={() => toggle('account')}
              aria-expanded={openMenu === 'account'}
              aria-label={__('My account')}
              className="h-11 w-11 shrink-0 rounded-full border border-white/50 bg-white shadow-lg"
            >
              <ProfileAvatar />
            </button>
            {openMenu === 'account' && <AccountMenu close={close} onNotificationSettings={onNotificationSettings} />}
          </div>
        ) : (
          <a href={getLoginUrl()} onClick={returnToThisView} className={lightPill}>{__('Log in')}</a>
        )}
      </div>

      <button type="button" onClick={search} aria-label={__('Search')} className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-white/50 bg-white/95 text-slate-800 shadow-lg pointer-events-auto md:hidden">
        <Icon name="magnifying-glass" className="text-lg" />
      </button>
      <div className="pointer-events-auto md:hidden">
        <button type="button" onClick={() => toggle('phone')} aria-expanded={openMenu === 'phone'} className={`${isFiltered ? darkPill : lightPill} px-3.5`}>
          <Icon name="bars" className="mr-2 text-lg" /> {__('Menu')}
        </button>
        {openMenu === 'phone' && <PhoneMenu {...menuProps} />}
      </div>
    </div>
  );
}
