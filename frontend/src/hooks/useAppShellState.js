import { useEffect, useRef, useState } from 'react';

import { chooseInitialView, getEnabledViews, normalizeViewName } from '../components/app/appViewModel';
import { useToast } from '../context/ToastContext';
import { fetchProfile } from '../store/fetchProfile';
import { useTourStore } from '../store/tourStore';
import { hasOpenDialog } from '../utils/historyLayers';
import { idsMatch } from '../utils/idUtils';
import { isNavigationKey } from '../utils/keyboard';
import { hasControlledNavigationTarget } from '../utils/navigationState';
import { __, sprintf } from '../i18n';

/** The view with the map: what is left when the slideshow or the stories are closed. */
export const getMapView = (tourDetails) => {
  const enabledViews = getEnabledViews(tourDetails);
  return [normalizeViewName(tourDetails?.default_view || ''), 'timeline', 'map-only']
    .find((view) => !['slideshow', 'stories'].includes(view) && enabledViews.includes(view)) || 'timeline';
};

export function useAppShellState({
  activeStep,
  defaultFocusedStep,
  filteredStops,
  isLoggedIn,
  isMapCovered,
  loading,
  photoLocationTarget,
  setActiveStep,
  showStorySlideshow,
  tourDetails,
}) {
  const { addToast } = useToast();
  const [layout, setLayout] = useState('timeline');
  const [showLoading, setShowLoading] = useState(true);
  const [fadeLoading, setFadeLoading] = useState(false);
  const [isMobile, setIsMobile] = useState(window.innerWidth < 1024);
  const [showNotificationSettings, setShowNotificationSettings] = useState(false);
  const processedProfileToken = useRef(false);
  const arrangedTourId = useRef(null);

  useEffect(() => {
    if (photoLocationTarget) setLayout('map-only');
  }, [photoLocationTarget]);

  useEffect(() => {
    if (!tourDetails || processedProfileToken.current) return;

    processedProfileToken.current = true;
    const profileToken = new URLSearchParams(window.location.search)
      .get('profile_token');
    if (!profileToken) return;

    fetchProfile(`tours/${tourDetails.id}/shared-profile`, { profile_token: profileToken })
      .then((data) => {
        if (!data?.user) return;

        useTourStore.setState({ sharedProfileData: data, showProfileView: true });
        addToast(sprintf(__("Viewing %s's profile."), data.user.name), 'info');
      })
      .catch((requestError) => {
        addToast(sprintf(__('The shared profile could not be opened. %s'), requestError.message), 'error');
      });
  }, [tourDetails, addToast]);

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    if (!isLoggedIn || params.get('notification_settings') !== '1') return;

    setShowNotificationSettings(true);
    params.delete('notification_settings');
    const nextSearch = params.toString();
    window.history.replaceState(
      { ...window.history.state },
      document.title,
      window.location.pathname + (nextSearch ? `?${nextSearch}` : ''),
    );
  }, [isLoggedIn]);

  useEffect(() => {
    const handleResize = () => setIsMobile(window.innerWidth < 1024);
    window.addEventListener('resize', handleResize);
    return () => window.removeEventListener('resize', handleResize);
  }, []);

  useEffect(() => {
    const handleKeyDown = (event) => {
      if (!isNavigationKey(event) || isMapCovered || hasOpenDialog()) return;
      if (layout === 'slideshow' || showStorySlideshow) return;

      const activeIndex = filteredStops.findIndex(
        (stop) => idsMatch(stop.id, activeStep),
      );
      const defaultIndex = activeIndex === -1
        ? filteredStops.findIndex(
          (stop) => idsMatch(stop.id, defaultFocusedStep),
        )
        : -1;
      const currentIndex = activeIndex !== -1 ? activeIndex : defaultIndex;

      if (currentIndex === -1) {
        if (event.key === 'ArrowRight' && filteredStops.length > 0) {
          setActiveStep(filteredStops[0].id);
        }
        return;
      }
      if (
        event.key === 'ArrowRight'
        && currentIndex < filteredStops.length - 1
      ) {
        setActiveStep(filteredStops[currentIndex + 1].id);
      } else if (event.key === 'ArrowLeft' && currentIndex > 0) {
        setActiveStep(filteredStops[currentIndex - 1].id);
      }
    };

    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [
    activeStep,
    defaultFocusedStep,
    filteredStops,
    isMapCovered,
    layout,
    setActiveStep,
    showStorySlideshow,
  ]);

  useEffect(() => {
    // Once: an edited title or a turned phone must not undo the visitor's choice.
    if (!tourDetails || idsMatch(arrangedTourId.current, tourDetails.id)) return;
    arrangedTourId.current = tourDetails.id;

    const view = chooseInitialView({
      tourDetails,
      isMobile,
      savedPreference: localStorage.getItem('ct_pref_layout') || '',
    });
    if (view !== 'stories') {
      setLayout(view);
      return;
    }

    // The stories are a tab over the map, not a layout of their own.
    setLayout(getMapView(tourDetails));
    if (!hasControlledNavigationTarget(window.location.search)) {
      useTourStore.setState({ fullscreenTour: true, tourFullscreenTab: 'stories' });
    }
  }, [tourDetails, isMobile]);

  useEffect(() => {
    if (
      tourDetails?.disable_loading_screen === true
      || Number(tourDetails?.disable_loading_screen) === 1
    ) {
      setShowLoading(false);
      setFadeLoading(true);
      return undefined;
    }
    if (loading) {
      setShowLoading(true);
      setFadeLoading(false);
      return undefined;
    }

    setFadeLoading(true);
    const timer = window.setTimeout(() => setShowLoading(false), 700);
    return () => window.clearTimeout(timer);
  }, [loading, tourDetails]);

  useEffect(() => {
    document.body.classList.add('community-tour-active');
    const adminBar = document.getElementById('wpadminbar');
    const originalMargin = document.documentElement.style.marginTop;
    if (adminBar) adminBar.style.display = 'none';
    document.documentElement.style.marginTop = '0px';

    return () => {
      document.body.classList.remove('community-tour-active');
      if (adminBar) adminBar.style.display = '';
      document.documentElement.style.marginTop = originalMargin;
    };
  }, []);

  return {
    fadeLoading,
    isMobile,
    layout,
    setLayout,
    setShowNotificationSettings,
    showLoading,
    showNotificationSettings,
  };
}
