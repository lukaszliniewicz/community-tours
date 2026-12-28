import React, { useEffect, useMemo, useRef, useState } from 'react';

import { useToast } from '../../context/ToastContext';
import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import { useSavedCopy } from '../../offline/savedTours';
import { canWorkOffline } from '../../offline/tourWorker';
import { getCalendarOffer } from '../../features/calendar/calendar';
import { useTourStore } from '../../store/tourStore';
import { getLoginUrl, getLogoutUrl } from '../../utils/accountLinks';
import { formatDateTime } from '../../utils/dayDate';
import { buildAccommodationEntries } from '../../utils/tourUtils';
import Icon from '../Icon';
import Avatar from '../ui/Avatar';
import { useDialog } from '../ui/useDialog';
import {
  buildTourDocsUrl,
  getEnabledViews,
  getMapLayerLabel,
  getMapLayerOptions,
  getStopFilterOptions,
  getVisibleDocuments,
} from './appViewModel';
import { enablePush, getPushSubscription, isPushAvailable } from './pushAlerts';
import { useShowToday } from './useShowToday';
import { useTourSharing } from './useTourSharing';

const rowClass = 'flex min-h-12 w-full items-center gap-3 px-5 py-2 text-left text-base font-semibold text-slate-800 transition-colors hover:bg-slate-100 md:min-h-11 md:text-sm';

export function ProfileAvatar({ className = 'h-full w-full' }) {
  const currentUser = useTourStore((state) => state.currentUser);
  return <Avatar src={currentUser?.avatar || window.communityTourData?.userAvatar} className={className} />;
}

const useUserName = () => {
  const currentUser = useTourStore((state) => state.currentUser);
  return currentUser?.name || window.communityTourData?.userName || 'My account';
};

/** One line of the menu: a button, or a link when it has an address. */
function MenuRow({ children, href, icon, isCurrent = false, trailing = null, ...props }) {
  const Tag = href ? 'a' : 'button';
  return (
    <Tag
      {...(href ? { href } : { type: 'button' })}
      {...props}
      aria-current={isCurrent || undefined}
      className={`${rowClass} ${isCurrent ? 'bg-indigo-50 text-indigo-800' : ''}`}
    >
      <Icon name={icon} className="w-6 shrink-0 text-center text-lg text-indigo-600" />
      <span className="min-w-0 flex-1">{children}</span>
      {trailing}
    </Tag>
  );
}

/** A line that shows the present choice and opens the others below itself. */
function MenuChoice({ icon, label, onChoose, options, value }) {
  const [isOpen, setIsOpen] = useState(false);
  const current = options.find((option) => option.id === value);
  return (
    <>
      <MenuRow
        icon={icon}
        aria-expanded={isOpen}
        onClick={() => setIsOpen((open) => !open)}
        trailing={<Icon name={isOpen ? 'chevron-up' : 'chevron-down'} className="shrink-0 text-sm text-slate-600" />}
      >
        <span className="block">{label}</span>
        <span className="block truncate text-sm font-normal text-slate-600 md:text-xs">{current?.label}</span>
      </MenuRow>
      {isOpen && (
        <ul className="border-y border-slate-200 bg-slate-50 py-1">
          {options.map((option) => (
            <li key={option.id}>
              <button
                type="button"
                aria-pressed={option.id === value}
                onClick={() => onChoose(option.id)}
                className={`${rowClass} pl-14 ${option.id === value ? 'text-indigo-800' : ''}`}
              >
                <span className="min-w-0 flex-1">{option.label}</span>
                {option.id === value && <Icon name="check" className="shrink-0 text-indigo-700" />}
              </button>
            </li>
          ))}
        </ul>
      )}
    </>
  );
}

function SaveRow({ device, onClick }) {
  const { copy, done, isSaving, total } = useSavedCopy();
  const progress = total > 0 ? `Saving ${done} of ${total}` : 'Saving...';
  if (!copy && !isSaving) return <MenuRow icon="download" onClick={onClick}>Save on this {device}</MenuRow>;
  return (
    <MenuRow icon="check-circle" onClick={onClick}>
      <span className="block">Saved on this {device}</span>
      <span className="block text-sm font-normal text-slate-600 md:text-xs">{isSaving ? progress : `As of ${formatDateTime(copy.savedAt)}`}</span>
    </MenuRow>
  );
}

const Divider = () => <hr className="my-2 border-slate-200" />;

function AccountRows({ close, onNotificationSettings }) {
  const savedAt = useTourStore((state) => state.savedAt);
  const setShowProfileView = useTourStore((state) => state.setShowProfileView);
  const { addToast } = useToast();
  const [pushAvailable] = useState(isPushAvailable);
  // Unknown counts as subscribed, so that the button does not flash up.
  const [isSubscribed, setIsSubscribed] = useState(true);
  useEffect(() => {
    if (!pushAvailable) return;
    getPushSubscription()
      .then((subscription) => setIsSubscribed(Boolean(subscription)))
      .catch(() => setIsSubscribed(false));
  }, [pushAvailable]);
  const act = (action) => () => {
    action();
    close();
  };

  return (
    <>
      <MenuRow icon="bookmark" onClick={act(() => setShowProfileView(true))}>My stories and bookmarks</MenuRow>
      {!savedAt && <MenuRow icon="bell" onClick={act(onNotificationSettings)}>Notifications</MenuRow>}
      {pushAvailable && !savedAt && !isSubscribed && (
        <MenuRow
          icon="bell"
          onClick={act(() => enablePush()
            .then(() => addToast('Alerts are on for this device.', 'success'))
            .catch((error) => addToast(`Alerts could not be turned on. ${error?.message || ''}`.trim(), 'error')))}
        >
          Turn on alerts on this device
        </MenuRow>
      )}
    </>
  );
}

function LogoutRow() {
  const logoutUrl = getLogoutUrl();
  return logoutUrl ? <MenuRow icon="arrow-right-from-bracket" href={logoutUrl}>Log out</MenuRow> : null;
}

/** Everything the tour offers, in plain words. The phone also finds its account and the stop filter here. */
function MenuItems({ close, installPWA, isInstallable, isPhone, layout, onAddStory, onNotificationSettings, onOpenCreator, onSaveTour, onShare, setLayout }) {
  const accessLinkToken = useTourStore((state) => state.accessLinkToken);
  const activeMapLayer = useTourStore((state) => state.activeMapLayer);
  const calendarOffer = useTourStore(getCalendarOffer);
  const canEdit = useTourStore((state) => state.canEdit);
  const canPostStory = useTourStore((state) => state.canPostStory);
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const itinerary = useTourStore((state) => state.itinerary);
  const savedAt = useTourStore((state) => state.savedAt);
  const setActiveMapLayer = useTourStore((state) => state.setActiveMapLayer);
  const setActiveStep = useTourStore((state) => state.setActiveStep);
  const setFullscreenTour = useTourStore((state) => state.setFullscreenTour);
  const setMapClickLocation = useTourStore((state) => state.setMapClickLocation);
  const setShowAnnouncementDialog = useTourStore((state) => state.setShowAnnouncementDialog);
  const setShowCalendarDialog = useTourStore((state) => state.setShowCalendarDialog);
  const setShowBatchWizard = useTourStore((state) => state.setShowBatchWizard);
  const setShowTourDocs = useTourStore((state) => state.setShowTourDocs);
  const setStopTypeFilter = useTourStore((state) => state.setStopTypeFilter);
  const setTourFullscreenTab = useTourStore((state) => state.setTourFullscreenTab);
  const stopTypeFilter = useTourStore((state) => state.stopTypeFilter);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const { canShareTour } = useTourSharing();
  const showToday = useShowToday();
  const userName = useUserName();
  const { addToast } = useToast();
  const [startView, setStartView] = useState(() => localStorage.getItem('ct_pref_layout') || '');

  const enabledViews = getEnabledViews(tourDetails);
  const { availableLayers, options: mapLayers } = getMapLayerOptions(tourDetails);
  const mapLayerChoices = mapLayers.some((layer) => layer.id === activeMapLayer)
    ? mapLayers
    : [...mapLayers, { id: activeMapLayer, label: getMapLayerLabel(activeMapLayer, mapLayers) }];
  const hasAccommodation = useMemo(
    () => canEdit || buildAccommodationEntries(itinerary).length > 0,
    [canEdit, itinerary],
  );
  const { baseSlug = 'tour', docsPageUrl } = window.communityTourData || {};
  const helpUrl = buildTourDocsUrl({
    tourDetails,
    accessLinkToken,
    helpPageUrl: docsPageUrl || `${window.location.origin}/${baseSlug}/help/`,
    currentUrl: window.location.href,
  });

  const act = (action) => () => {
    action();
    close();
  };
  const openTab = (tab) => act(() => {
    setFullscreenTour(true);
    setTourFullscreenTab(tab);
  });
  const mapViews = [
    ['timeline', isPhone ? 'Day by day' : 'Map and day by day', 'list'],
    ['map-only', isPhone ? 'Map' : 'Map only', 'map'],
  ].filter(([view]) => !savedAt && enabledViews.includes(view));
  const saveStartView = (view) => {
    localStorage.setItem('ct_pref_layout', view);
    setStartView(view);
    addToast(`Tours will open with ${view === 'timeline' ? 'the days' : 'the map'} on this device.`, 'success');
  };

  return (
    <>
      {isPhone && (
        <div className="px-5 pb-1 pt-4">
          {isLoggedIn ? (
            <p className="mb-3 flex items-center gap-3 text-base font-bold text-slate-800">
              <ProfileAvatar className="h-10 w-10" />
              <span className="min-w-0 truncate">{userName}</span>
            </p>
          ) : (
            <>
              <a href={getLoginUrl()} className="flex min-h-12 items-center justify-center rounded-xl bg-indigo-600 px-4 text-base font-bold text-white hover:bg-indigo-700">
                <Icon name="arrow-right-to-bracket" className="mr-2" /> Log in
              </a>
              <p className="mt-2 text-sm text-slate-600">Travellers log in to add stories and save bookmarks. You come back to this tour.</p>
            </>
          )}
          {canPostStory && (
            <div className="grid grid-cols-2 gap-2">
              <button type="button" onClick={act(onAddStory)} className="flex min-h-12 items-center justify-center rounded-xl bg-indigo-600 px-3 text-base font-bold text-white hover:bg-indigo-700">
                <Icon name="plus" className="mr-2" /> Add story
              </button>
              <button type="button" onClick={act(() => setShowBatchWizard(true))} className="flex min-h-12 items-center justify-center rounded-xl bg-indigo-100 px-3 text-base font-bold text-indigo-800 hover:bg-indigo-200">
                <Icon name="images" className="mr-2" /> Many photos
              </button>
            </div>
          )}
        </div>
      )}
      {isPhone && <Divider />}

      {isPhone && showToday && <MenuRow icon="calendar-day" onClick={act(showToday)}>Today</MenuRow>}
      <MenuRow icon="circle-info" onClick={openTab('overview')}>About this tour</MenuRow>
      <MenuRow icon="calendar" onClick={openTab('itinerary')}>Itinerary</MenuRow>
      {hasAccommodation && <MenuRow icon="bed" onClick={openTab('accommodation')}>Accommodation</MenuRow>}
      {enabledViews.includes('stories') && <MenuRow icon="comments" onClick={openTab('stories')}>Stories</MenuRow>}
      {getVisibleDocuments(tourDetails, isLoggedIn).length > 0 && (
        <MenuRow icon="folder-open" onClick={act(() => setShowTourDocs(true))}>Documents</MenuRow>
      )}
      {enabledViews.includes('slideshow') && (
        <MenuRow icon="play" isCurrent={layout === 'slideshow'} onClick={act(() => setLayout('slideshow'))}>Slideshow</MenuRow>
      )}
      {isPhone && canShareTour && <MenuRow icon="share-nodes" onClick={act(onShare)}>Share this tour</MenuRow>}
      {canEdit && <MenuRow icon="bullhorn" onClick={act(() => setShowAnnouncementDialog(true))}>Write an announcement</MenuRow>}
      {isPhone && canEdit && <MenuRow icon="pen-to-square" onClick={act(onOpenCreator)}>Edit this tour</MenuRow>}
      {calendarOffer && <MenuRow icon="calendar-plus" onClick={act(() => setShowCalendarDialog(true))}>Add to my calendar</MenuRow>}
      {!savedAt && canWorkOffline() && <SaveRow device={isPhone ? 'phone' : 'device'} onClick={act(onSaveTour)} />}

      {(isPhone || !savedAt) && <Divider />}
      {mapViews.length > 1 && mapViews.map(([view, label, icon]) => (
        <MenuRow key={view} icon={icon} isCurrent={layout === view} onClick={act(() => setLayout(view))}>{label}</MenuRow>
      ))}
      {!savedAt && (
        <MenuRow
          icon="expand"
          onClick={act(() => {
            setActiveStep(null);
            setMapClickLocation(null);
          })}
        >
          Show the whole route
        </MenuRow>
      )}
      {isPhone && (
        <MenuChoice
          icon="filter"
          label="Stops shown"
          options={getStopFilterOptions(tourDetails)}
          value={stopTypeFilter}
          onChoose={(filter) => act(() => setStopTypeFilter(filter))()}
        />
      )}
      {!savedAt && availableLayers.length > 0 && (
        <MenuChoice
          icon="layer-group"
          label="Map style"
          options={mapLayerChoices}
          value={activeMapLayer}
          onChoose={(layer) => act(() => setActiveMapLayer(layer))()}
        />
      )}

      {(!savedAt || (isPhone && isLoggedIn)) && <Divider />}
      {isPhone && isLoggedIn && <AccountRows close={close} onNotificationSettings={onNotificationSettings} />}
      {mapViews.length > 1 && (
        <MenuChoice
          icon="flag"
          label="Open tours with"
          options={[
            ...(startView ? [] : [{ id: '', label: "The organiser's choice" }]),
            { id: 'map-only', label: 'The map' },
            { id: 'timeline', label: 'The days' },
          ]}
          value={startView}
          onChoose={(view) => view && saveStartView(view)}
        />
      )}
      {isInstallable && <MenuRow icon="download" onClick={act(installPWA)}>Install as an app</MenuRow>}
      {!savedAt && <MenuRow icon="circle-question" href={helpUrl} target="_blank" rel="noreferrer">Help</MenuRow>}
      {isPhone && isLoggedIn && <LogoutRow />}
    </>
  );
}

/** Covers the screen of a phone. Back closes it, like any other page. */
export function PhoneMenu(props) {
  const { close } = props;
  const ref = useRef(null);
  useModalBackNavigation(true, close);
  useDialog(ref, close);
  return (
    <div className="fixed inset-0 z-10 flex justify-end bg-slate-900/50" onClick={close}>
      <div
        ref={ref}
        role="dialog"
        aria-modal="true"
        aria-label="Menu"
        tabIndex={-1}
        onClick={(event) => event.stopPropagation()}
        className="flex h-full w-full flex-col bg-white shadow-2xl outline-none sm:max-w-sm"
      >
        <div className="flex shrink-0 items-center justify-between border-b border-slate-200 py-2 pl-5 pr-2">
          <h2 className="text-lg font-bold text-slate-800">Menu</h2>
          <button type="button" onClick={close} aria-label="Close menu" className="flex h-11 w-11 items-center justify-center rounded-full text-slate-700 hover:bg-slate-100">
            <Icon name="xmark" className="text-xl" />
          </button>
        </div>
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain pb-6">
          <MenuItems {...props} isPhone />
        </div>
      </div>
    </div>
  );
}

function DesktopPanel({ children, close, label }) {
  const ref = useRef(null);
  useDialog(ref, close);
  return (
    <>
      <div className="fixed inset-0 z-[-1]" onClick={close} />
      <div
        ref={ref}
        role="dialog"
        aria-label={label}
        tabIndex={-1}
        className="custom-scrollbar absolute right-0 top-13 max-h-[calc(100dvh-7rem)] w-72 overflow-y-auto rounded-2xl border border-slate-200 bg-white py-2 shadow-2xl outline-none"
      >
        {children}
      </div>
    </>
  );
}

export function DesktopMenu(props) {
  return (
    <DesktopPanel close={props.close} label="Menu">
      <MenuItems {...props} isPhone={false} />
    </DesktopPanel>
  );
}

export function StopFilterMenu({ close }) {
  const setStopTypeFilter = useTourStore((state) => state.setStopTypeFilter);
  const stopTypeFilter = useTourStore((state) => state.stopTypeFilter);
  const tourDetails = useTourStore((state) => state.tourDetails);
  return (
    <DesktopPanel close={close} label="Stops shown">
      {getStopFilterOptions(tourDetails).map((option) => (
        <MenuRow
          key={option.id}
          icon={option.icon}
          isCurrent={option.id === stopTypeFilter}
          onClick={() => {
            setStopTypeFilter(option.id);
            close();
          }}
          trailing={option.id === stopTypeFilter && <Icon name="check" className="text-indigo-700" />}
        >
          {option.label}
        </MenuRow>
      ))}
    </DesktopPanel>
  );
}

export function AccountMenu({ close, onNotificationSettings }) {
  return (
    <DesktopPanel close={close} label="My account">
      <p className="truncate px-5 pb-2 pt-1 text-sm font-bold text-slate-800">{useUserName()}</p>
      <AccountRows close={close} onNotificationSettings={onNotificationSettings} />
      <Divider />
      <LogoutRow />
    </DesktopPanel>
  );
}
