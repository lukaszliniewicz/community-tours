import React, { useRef } from 'react';

import { apiPost } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { useTourStore } from '../../store/tourStore';
import Icon from '../Icon';
import { useDialog } from '../ui/useDialog';
import { __ } from '../../i18n';

export default function MapContextMenu({ isMobile }) {
  const mapClickLocation = useTourStore((state) => state.mapClickLocation);
  const setMapClickLocation = useTourStore((state) => state.setMapClickLocation);
  const setStoryModalItem = useTourStore((state) => state.setStoryModalItem);
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const { addToast } = useToast();

  const menuRef = useRef(null);
  useDialog(menuRef, () => setMapClickLocation(null), { open: Boolean(mapClickLocation) });

  if (!mapClickLocation) return null;

  const getMenuStyle = () => {
    if (!mapClickLocation.pixel) return {};

    const menuWidth = isMobile ? 256 : 272;
    const menuHeight = 160;
    const padding = 16;
    const left = Math.min(
      window.innerWidth - (menuWidth / 2) - padding,
      Math.max((menuWidth / 2) + padding, mapClickLocation.pixel.x),
    );
    const top = Math.min(
      window.innerHeight - padding,
      Math.max(menuHeight + padding, mapClickLocation.pixel.y - 12),
    );

    return {
      left: `${left}px`,
      top: `${top}px`,
      transform: 'translate(-50%, -100%)',
    };
  };

  const saveBookmark = async () => {
    const title = prompt(__('Name for this place:'), __('My place'));
    if (title) {
      try {
        const result = await apiPost(`tours/${tourDetails.id}/bookmarks`, {
          lat: mapClickLocation.latlng.lat,
          lng: mapClickLocation.latlng.lng,
          title,
        });
        if (result?.id) {
          useTourStore.setState((state) => ({
            bookmarks: [result, ...state.bookmarks],
          }));
          addToast(__('Saved to your bookmarks.'), 'success');
        }
      } catch (error) {
        addToast(error.message || __('The place was not saved.'), 'error');
      }
    }
    setMapClickLocation(null);
  };

  return (
    <div
      ref={menuRef}
      role="dialog"
      aria-label={__('This place on the map')}
      tabIndex={-1}
      className="outline-none fixed z-[1000001] w-64 rounded-2xl border border-slate-200 bg-white/95 p-2 shadow-2xl backdrop-blur-xl"
      style={getMenuStyle()}
      onClick={(event) => event.stopPropagation()}
    >
      <button
        onClick={() => {
          setStoryModalItem({
            isCustomLocation: true,
            latlng: mapClickLocation.latlng,
            title: __('A place on the map'),
            openAddStory: true,
          });
          setMapClickLocation(null);
        }}
        className="flex min-h-12 w-full items-center gap-3 rounded-xl px-3 text-left text-base font-bold text-slate-800 transition-colors hover:bg-slate-100"
      >
        <Icon name="comments" className="w-4 text-center" />
        {__('Add story here')}
      </button>
      {isLoggedIn && (
        <button
          onClick={saveBookmark}
          className="flex min-h-12 w-full items-center gap-3 rounded-xl px-3 text-left text-base font-bold text-slate-800 transition-colors hover:bg-slate-100"
        >
          <Icon name="bookmark" className="w-4 text-center" />
          {__('Bookmark this place')}
        </button>
      )}
      <button
        onClick={() => {
          window.open(
            `https://www.google.com/maps/search/?api=1&query=${mapClickLocation.latlng.lat},${mapClickLocation.latlng.lng}`,
            '_blank',
            'noopener,noreferrer',
          );
          setMapClickLocation(null);
        }}
        className="flex min-h-12 w-full items-center gap-3 rounded-xl px-3 text-left text-base font-bold text-slate-800 transition-colors hover:bg-slate-100"
      >
        <Icon name="map-location-dot" className="w-4 text-center" />
        {__('Open in Google Maps')}
      </button>
    </div>
  );
}

