import React, { useMemo, useState } from 'react';

import Icon from '../../components/Icon';
import { useToast } from '../../context/ToastContext';
import { useTourStore } from '../../store/tourStore';
import { isTourDateActive } from '../../utils/tourUtils';
import { __ } from '../../i18n';

const getGeolocationErrorMessage = (error) => {
  if (!error) return __('Unable to get your GPS position.');
  if (error.code === 1) return __('Location permission was denied.');
  if (error.code === 2) return __('Your GPS position is currently unavailable.');
  if (error.code === 3) return __('Timed out while getting your GPS position.');
  return error.message || __('Unable to get your GPS position.');
};

export default function NativeGpsPositionControl({
  itinerary,
  tourDetails,
  layout,
  onPosition,
}) {
  const isParticipant = useTourStore((state) => state.isParticipant);
  const setMapClickLocation = useTourStore((state) => state.setMapClickLocation);
  const setMapPanTarget = useTourStore((state) => state.setMapPanTarget);
  const { addToast } = useToast();
  const [isLocating, setIsLocating] = useState(false);
  const canRequestLocation = (
    typeof navigator !== 'undefined'
    && Boolean(navigator.geolocation)
    && (typeof window === 'undefined' || window.isSecureContext !== false)
  );
  const canShow = (
    isParticipant
    && canRequestLocation
    && isTourDateActive(itinerary, tourDetails)
  );
  const positionClasses = layout === 'timeline'
    ? 'bottom-[calc(55vh+44px)] md:bottom-[calc(40vh+12px)] 2xl:bottom-[420px] right-4 lg:right-6'
    : 'bottom-[154px] md:bottom-6 right-4 lg:right-6';
  const options = useMemo(() => ({
    enableHighAccuracy: true,
    timeout: 10000,
    maximumAge: 30000,
  }), []);

  if (!canShow) return null;

  const handleLocate = (event) => {
    event.stopPropagation();
    if (!canRequestLocation) {
      addToast(__('This browser cannot tell where you are.'), 'info');
      return;
    }
    setMapClickLocation(null);
    setIsLocating(true);
    navigator.geolocation.getCurrentPosition(
      (result) => {
        const position = {
          lat: result.coords.latitude,
          lng: result.coords.longitude,
          accuracy: result.coords.accuracy,
        };
        onPosition(position);
        setMapPanTarget({ lat: position.lat, lng: position.lng, zoom: 16, reason: 'gps' });
        setIsLocating(false);
        addToast(__('The map shows where you are.'), 'success');
      },
      (error) => {
        setIsLocating(false);
        addToast(getGeolocationErrorMessage(error), 'error');
      },
      options,
    );
  };

  return (
    <div className={`fixed z-[10000] pointer-events-none transition-all duration-500 ${positionClasses}`}>
      <button
        type="button"
        onPointerDown={(event) => event.stopPropagation()}
        onClick={handleLocate}
        disabled={isLocating}
        className="pointer-events-auto flex h-12 min-w-12 items-center justify-center gap-2 rounded-full border border-indigo-100 bg-white/95 px-4 text-sm font-bold text-indigo-700 shadow-xl backdrop-blur-md transition-all hover:bg-indigo-50 active:scale-95 disabled:cursor-wait disabled:opacity-70"
        aria-label={__('Show where I am')}
        title={__('Show where I am')}
      >
        <Icon
          name={isLocating ? 'circle-notch' : 'location-crosshairs'}
          className={`text-base ${isLocating ? 'animate-spin' : ''}`}
        />
        <span className="hidden sm:inline">{__('Where am I?')}</span>
      </button>
    </div>
  );
}
