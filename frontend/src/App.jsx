import React, { useCallback, useEffect, useState } from 'react';
import { flushSync } from 'react-dom';

import AppLoadingScreen from './components/app/AppLoadingScreen';
import {
  AccessErrorOverlay,
  EmptyTourOverlay,
} from './components/app/AppStateOverlays';
import MapBottomNavigation from './components/app/MapBottomNavigation';
import MapContextMenu from './components/app/MapContextMenu';
import PhotoLocationBanner from './components/app/PhotoLocationBanner';
import SavedCopyPanel from './components/app/SavedCopyPanel';
import TourAcknowledgementModal from './components/app/TourAcknowledgementModal';
import TourControls from './components/app/TourControls';
import TourDocumentsModal from './components/app/TourDocumentsModal';
import TourHeader from './components/app/TourHeader';
import TourShareModal from './components/app/TourShareModal';
import { getEnabledViews } from './components/app/appViewModel';
import MapLegend from './components/MapLegend';
import Timeline from './components/Timeline';
import TourMap from './components/TourMap';
import ViewBoundary from './components/ViewBoundary';
import { useFreshAnnouncements } from './features/announcements/useFreshAnnouncements';
import { getMapView, useAppShellState } from './hooks/useAppShellState';
import { useModalBackNavigation } from './hooks/useModalBackNavigation';
import { useNavigationSync } from './hooks/useNavigationSync';
import { useTourStore } from './store/tourStore';
import { whenHistoryIsSettled } from './utils/historyLayers';
import { idsMatch } from './utils/idUtils';

const AnnouncementDialog = React.lazy(() => import('./features/announcements/AnnouncementDialog'));
const CalendarDialog = React.lazy(() => import('./features/calendar/CalendarDialog'));
const SaveTourDialog = React.lazy(() => import('./components/app/SaveTourDialog'));
const StoryModal = React.lazy(() => import('./components/StoryModal'));
const StopFullscreenView = React.lazy(() => import('./components/StopFullscreenView'));
const TourFullscreenView = React.lazy(() => import('./components/TourFullscreenView'));
const ProfileFullscreenView = React.lazy(() => import('./components/ProfileFullscreenView'));
const StorySlideshow = React.lazy(() => import('./components/StorySlideshow'));
const SearchModal = React.lazy(() => import('./components/SearchModal'));
const BatchUploadWizard = React.lazy(() => import('./components/BatchUploadWizard'));
const TourCreatorMode = React.lazy(() => import('./components/admin/TourCreatorMode'));
const NotificationSettingsModal = React.lazy(
  () => import('./components/NotificationSettingsModal'),
);

export default function App() {
  const error = useTourStore((state) => state.error);
  const errorStatus = useTourStore((state) => state.errorStatus);
  const itineraryLoaded = useTourStore((state) => state.itineraryLoaded);
  const loading = useTourStore((state) => state.loading);
  const savedAt = useTourStore((state) => state.savedAt);
  const allStops = useTourStore((state) => state.allStops);
  const filteredStops = useTourStore((state) => state.filteredStops);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const activeStep = useTourStore((state) => state.activeStep);
  const defaultFocusedStep = useTourStore((state) => state.defaultFocusedStep);
  const setActiveStep = useTourStore((state) => state.setActiveStep);
  const setFullscreenTour = useTourStore((state) => state.setFullscreenTour);
  const setTourFullscreenTab = useTourStore((state) => state.setTourFullscreenTab);
  const setStoryModalItem = useTourStore((state) => state.setStoryModalItem);
  const canEdit = useTourStore((state) => state.canEdit);
  const canInteract = useTourStore((state) => state.canInteract);
  const setFullscreenStop = useTourStore((state) => state.setFullscreenStop);
  const showStorySlideshow = useTourStore((state) => state.showStorySlideshow);
  const setShowStorySlideshow = useTourStore((state) => state.setShowStorySlideshow);
  const isSlideshowPip = useTourStore((state) => state.isSlideshowPip);
  const setIsSlideshowPip = useTourStore((state) => state.setIsSlideshowPip);
  const storyModalItem = useTourStore((state) => state.storyModalItem);
  const fullscreenStop = useTourStore((state) => state.fullscreenStop);
  const fullscreenTour = useTourStore((state) => state.fullscreenTour);
  const setMapClickLocation = useTourStore((state) => state.setMapClickLocation);
  const showProfileView = useTourStore((state) => state.showProfileView);
  const setShowProfileView = useTourStore((state) => state.setShowProfileView);
  const sharedProfileData = useTourStore((state) => state.sharedProfileData);
  const showAnnouncementDialog = useTourStore((state) => state.showAnnouncementDialog);
  const setShowAnnouncementDialog = useTourStore((state) => state.setShowAnnouncementDialog);
  const showCalendarDialog = useTourStore((state) => state.showCalendarDialog);
  const setShowCalendarDialog = useTourStore((state) => state.setShowCalendarDialog);
  const showBatchWizard = useTourStore((state) => state.showBatchWizard);
  const setShowBatchWizard = useTourStore((state) => state.setShowBatchWizard);
  const photoLocationTarget = useTourStore((state) => state.photoLocationTarget);
  const setPhotoLocationTarget = useTourStore((state) => state.setPhotoLocationTarget);
  const setMapPanTarget = useTourStore((state) => state.setMapPanTarget);
  const setAutoOpenLightbox = useTourStore((state) => state.setAutoOpenLightbox);
  const setActiveGlobalStoryId = useTourStore((state) => state.setActiveGlobalStoryId);

  const [showCreator, setShowCreator] = useState(false);
  const [showShareModal, setShowShareModal] = useState(false);
  const [showSearchModal, setShowSearchModal] = useState(false);
  const [showSaveDialog, setShowSaveDialog] = useState(false);
  const {
    fadeLoading,
    isMobile,
    layout: chosenLayout,
    setLayout,
    setShowNotificationSettings,
    showLoading,
    showNotificationSettings,
  } = useAppShellState({
    activeStep,
    defaultFocusedStep,
    filteredStops,
    isLoggedIn,
    isMapCovered: Boolean(
      storyModalItem || fullscreenStop || fullscreenTour || showProfileView
      || showBatchWizard || showCreator || showShareModal || showSaveDialog || showAnnouncementDialog || showCalendarDialog,
    ),
    loading,
    photoLocationTarget,
    setActiveStep,
    showStorySlideshow,
    tourDetails,
  });

  // A saved copy has no map, so the days stay on the screen.
  const layout = savedAt && chosenLayout !== 'slideshow' ? 'timeline' : chosenLayout;

  useNavigationSync();
  useFreshAnnouncements();

  const enabledViews = getEnabledViews(tourDetails);
  const mapView = getMapView(tourDetails);
  const closeSlideshowView = useCallback(() => setLayout(mapView), [mapView, setLayout]);
  // A tour that starts as a slideshow has nothing below it for Back to return to.
  const isSlideshowOpened = showStorySlideshow
    || (layout === 'slideshow' && tourDetails?.default_view !== 'slideshow');
  useModalBackNavigation(isSlideshowOpened && !isSlideshowPip, () => {
    setIsSlideshowPip(false);
    setShowStorySlideshow(false);
    if (layout === 'slideshow') closeSlideshowView();
  });

  const setCreatorMode = (show) => {
    React.startTransition(() => setShowCreator(show));
  };
  // "Open Creator" in the admin area links here with ?action=edit.
  useEffect(() => {
    const url = new URL(window.location.href);
    if (!canEdit || url.searchParams.get('action') !== 'edit') return;
    // Leaving Creator reloads the page, which must not open it again.
    url.searchParams.delete('action');
    window.history.replaceState(window.history.state, '', url);
    React.startTransition(() => setShowCreator(true));
  }, [canEdit]);

  const restorePhotoLocationTarget = () => {
    const context = photoLocationTarget?.returnContext || {};
    setPhotoLocationTarget(null);
    setMapClickLocation(null);

    if (context.source === 'story-modal' && context.storyModalItem) {
      setStoryModalItem(context.storyModalItem);
      setAutoOpenLightbox({
        storyId: context.storyId,
        mediaIndex: context.mediaIndex || 0,
      });
      return;
    }
    if (context.source === 'stop-fullscreen' && context.stopId) {
      const stop = allStops.find((item) => idsMatch(item.id, context.stopId));
      if (stop) {
        setActiveStep(stop.id);
        setFullscreenStop(stop);
      }
      setAutoOpenLightbox({
        storyId: context.storyId,
        mediaIndex: context.mediaIndex || 0,
      });
      return;
    }

    setFullscreenTour(true);
    setTourFullscreenTab('stories');
    setActiveGlobalStoryId(
      context.activeGlobalStoryId || context.storyId || null,
    );
    if (context.storyId) {
      setAutoOpenLightbox({
        storyId: context.storyId,
        mediaIndex: context.mediaIndex || 0,
      });
    }
  };

  const isTourEmpty = allStops.length === 0;
  const showTourContent = !error && !showCreator && !isTourEmpty;

  return (
    <div className="fixed inset-0 z-[99999] w-full h-dvh bg-slate-50 text-slate-800 overflow-hidden">
      {/* The editor covers the page, so nothing behind it can be reached with Tab. */}
      {!error && !showCreator && (
        <TourHeader
          layout={layout}
          onShare={() => setShowShareModal(true)}
          onOpenCreator={() => setCreatorMode(true)}
          showLoading={showLoading}
        />
      )}
      {!error && !showCreator && (
        <TourControls
          layout={layout}
          onNotificationSettings={() => setShowNotificationSettings(true)}
          onOpenCreator={() => setCreatorMode(true)}
          onSaveTour={() => setShowSaveDialog(true)}
          onSearch={() => setShowSearchModal(true)}
          onShare={() => setShowShareModal(true)}
          setLayout={setLayout}
          showLoading={showLoading}
        />
      )}
      <AppLoadingScreen
        showLoading={showLoading}
        fadeLoading={fadeLoading}
      />

      <div className="absolute inset-0 pointer-events-none shadow-[inset_0_0_150px_rgba(0,0,0,0.15)] z-[400]" />
      <AccessErrorOverlay
        error={error}
        isLoggedIn={isLoggedIn || ![401, 403].includes(errorStatus)}
      />
      {!error && (
        <EmptyTourOverlay
          canEdit={canEdit}
          isEmpty={itineraryLoaded && isTourEmpty}
          onOpenCreator={() => setCreatorMode(true)}
          showCreator={showCreator}
        />
      )}

      {showTourContent && (savedAt ? <SavedCopyPanel layout={layout} /> : <TourMap layout={layout} />)}
      {showTourContent && !savedAt && (
        <MapLegend layout={layout} showLoading={showLoading} />
      )}
      {showTourContent && canInteract && (
        <MapContextMenu isMobile={isMobile} />
      )}
      {showTourContent && layout === 'map-only' && (
        <MapBottomNavigation layout={layout} setLayout={setLayout} />
      )}
      <PhotoLocationBanner
        photoLocationTarget={photoLocationTarget}
        onBack={restorePhotoLocationTarget}
        onHide={() => setPhotoLocationTarget(null)}
        onRecenter={() => setMapPanTarget({
          lat: photoLocationTarget?.lat,
          lng: photoLocationTarget?.lng,
          zoom: 18,
        })}
      />
      {showTourContent && layout === 'timeline' && (
        <Timeline
          onCollapse={!savedAt && enabledViews.includes('map-only')
            ? () => setLayout('map-only')
            : null}
        />
      )}

      {showTourContent && (
        <>
          {storyModalItem && (
            <ViewBoundary onClose={() => setStoryModalItem(null)}>
              <StoryModal />
            </ViewBoundary>
          )}
          {fullscreenStop && (
            <ViewBoundary onClose={() => setFullscreenStop(null)}>
              <StopFullscreenView key={fullscreenStop.id} />
            </ViewBoundary>
          )}
          {fullscreenTour && (
            <ViewBoundary onClose={() => setFullscreenTour(false)}>
              <TourFullscreenView />
            </ViewBoundary>
          )}
          {showProfileView && (
            <ViewBoundary onClose={() => setShowProfileView(false)}>
              <ProfileFullscreenView
                sharedData={sharedProfileData}
                onClose={() => setShowProfileView(false)}
              />
            </ViewBoundary>
          )}
          {(showStorySlideshow || layout === 'slideshow' || isSlideshowPip) && (
            <ViewBoundary
              onClose={() => {
                setIsSlideshowPip(false);
                setShowStorySlideshow(false);
                closeSlideshowView();
              }}
            >
              <StorySlideshow
                isViewMode={layout === 'slideshow'}
                onCloseViewMode={closeSlideshowView}
                onEnterPip={() => {
                  setLayout('map-only');
                  setFullscreenTour(false);
                  setFullscreenStop(null);
                }}
              />
            </ViewBoundary>
          )}
          {showBatchWizard && (
            <ViewBoundary onClose={() => setShowBatchWizard(false)}>
              <BatchUploadWizard />
            </ViewBoundary>
          )}
          {showSearchModal && (
            <ViewBoundary onClose={() => setShowSearchModal(false)}>
              <SearchModal onClose={() => setShowSearchModal(false)} />
            </ViewBoundary>
          )}
        </>
      )}

      <TourShareModal
        open={showShareModal}
        onClose={() => setShowShareModal(false)}
      />
      {showAnnouncementDialog && canEdit && (
        <ViewBoundary onClose={() => setShowAnnouncementDialog(false)}>
          <AnnouncementDialog onClose={() => setShowAnnouncementDialog(false)} />
        </ViewBoundary>
      )}
      {showCalendarDialog && (
        <ViewBoundary onClose={() => setShowCalendarDialog(false)}>
          <CalendarDialog onClose={() => setShowCalendarDialog(false)} onOpenCreator={() => setCreatorMode(true)} />
        </ViewBoundary>
      )}
      {showSaveDialog && (
        <ViewBoundary onClose={() => setShowSaveDialog(false)}>
          <SaveTourDialog device={window.innerWidth < 768 ? 'phone' : 'device'} onClose={() => setShowSaveDialog(false)} />
        </ViewBoundary>
      )}
      {showCreator && (
        <div className="fixed inset-0 z-[1000000] bg-slate-50 flex flex-col overflow-hidden">
          <link
            rel="stylesheet"
            href={window.communityTourData?.dashiconsUrl
              || '/wp-includes/css/dashicons.min.css'}
          />
          <ViewBoundary onClose={() => setShowCreator(false)}>
            <TourCreatorMode
              tour={tourDetails}
              onExit={() => {
                flushSync(() => setShowCreator(false));
                // The entries of the editor leave the history first.
                whenHistoryIsSettled(() => window.location.reload());
              }}
            />
          </ViewBoundary>
        </div>
      )}

      <TourDocumentsModal />
      <TourAcknowledgementModal showLoading={showLoading} />
      {showNotificationSettings && (
        <ViewBoundary onClose={() => setShowNotificationSettings(false)}>
          <NotificationSettingsModal
            onClose={() => setShowNotificationSettings(false)}
          />
        </ViewBoundary>
      )}
    </div>
  );
}
