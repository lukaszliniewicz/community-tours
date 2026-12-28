import { useState, useEffect } from 'react';
import { syncPushSubscription } from '../components/app/pushAlerts';
import { hasSavedTours } from '../offline/savedTours';
import { startTourWorker, stopTourWorkers } from '../offline/tourWorker';

/** The worker runs for the installed app and for tours that are saved on this device. */
const arrangeTourWorker = async (pwaEnabled) => {
  const keepsTours = await hasSavedTours();
  if (!pwaEnabled && !keepsTours) {
    await stopTourWorkers();
    return;
  }
  const registration = await startTourWorker({ hasSavedTours: keepsTours });
  if (pwaEnabled) await syncPushSubscription(registration, Number(window.communityTourData?.userId) || 0);
};

export function usePWA() {
  const [deferredPrompt, setDeferredPrompt] = useState(null);
  const pwaEnabled = Number(window.communityTourData?.pwaEnabled || 0) === 1;

  useEffect(() => {
    if (!pwaEnabled) return undefined;

    const handleBeforeInstallPrompt = (e) => {
      e.preventDefault();
      setDeferredPrompt(e);
    };

    window.addEventListener('beforeinstallprompt', handleBeforeInstallPrompt);
    return () => window.removeEventListener('beforeinstallprompt', handleBeforeInstallPrompt);
  }, [pwaEnabled]);

  useEffect(() => {
    if (!('serviceWorker' in navigator) || window.communityTourData?.isSavedCopy) return;
    arrangeTourWorker(pwaEnabled).catch((error) => console.error('Community Tour service worker setup failed:', error));
  }, [pwaEnabled]);

  const installPWA = async () => {
    if (!deferredPrompt) return;
    deferredPrompt.prompt();
    await deferredPrompt.userChoice;
    // The browser allows each prompt to be used once.
    setDeferredPrompt(null);
  };

  return {
    isInstallable: deferredPrompt !== null,
    installPWA,
  };
}
