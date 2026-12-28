import React, { useMemo, useState } from 'react';

import LocationPickerModal from '../../components/admin/LocationPickerModal';
import ResponsiveSelect from '../../components/ResponsiveSelect';
import { useTourStore } from '../../store/tourStore';
import { resolveMapProviderCatalog } from '../map/providerRegistry';
import { getStopCoordinates } from '../media/mediaCoordinates';
import { buildStopSelectOptions, describePlacement } from './storyLocation';

/** The place of a story that was not started from a stop: `value` is { mode, stopId, point }. */
export default function StoryPlacementField({ auto, hasPhotos, onChange, value }) {
  const allStops = useTourStore((state) => state.allStops);
  const activeMapLayer = useTourStore((state) => state.activeMapLayer);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const [isPickerOpen, setIsPickerOpen] = useState(false);
  const { mode, point, stopId } = value;

  const mapProvider = useMemo(() => {
    const runtimeData = window.communityTourData || {};
    const catalog = resolveMapProviderCatalog(tourDetails, activeMapLayer, {
      googleMapsApiKey: runtimeData.googleMapsApiKey || '',
      googleMapId: runtimeData.googleMapId || '',
      stadiaApiKey: runtimeData.stadiaApiKey || '',
    });
    return catalog.activeProvider.renderer === 'google' ? 'google' : 'osm';
  }, [activeMapLayer, tourDetails]);
  const startPoint = point
    || (auto.type === 'map' ? auto : null)
    || allStops.map(getStopCoordinates).find(Boolean);

  const options = [
    { value: 'auto', label: 'Where the photos were taken', description: 'The nearest stop, or the time if a photo has no location.', icon: 'camera' },
    { value: 'tour', label: 'The whole tour', description: 'The story belongs to no stop.', icon: 'route' },
    { value: 'map', label: 'Choose on the map', description: 'Search for an address or put a pin.', icon: 'map-location-dot' },
    { label: 'Stops', options: buildStopSelectOptions(allStops) },
  ];
  const choose = (choice) => {
    if (choice === 'map') setIsPickerOpen(true);
    else if (choice === 'auto' || choice === 'tour') onChange({ ...value, mode: choice });
    else onChange({ ...value, mode: 'stop', stopId: choice });
  };

  return (
    <div>
      <span className="mb-1 block text-sm font-bold text-slate-700">Place</span>
      <ResponsiveSelect
        value={mode === 'stop' ? stopId : mode}
        options={options}
        title="Where does the story belong?"
        searchPlaceholder="Search stops"
        buttonLabel={describePlacement({ allStops, auto, hasPhotos, placement: value })}
        onChange={choose}
      />
      {mode === 'auto' && (
        <p className="mt-1 text-sm text-slate-600">
          {hasPhotos ? auto.reason : 'Without photos, the story belongs to the whole tour.'}
        </p>
      )}

      {isPickerOpen && (
        <LocationPickerModal
          tourId={tourDetails?.id}
          initialCoords={startPoint ? [startPoint.lat, startPoint.lng] : null}
          initialSearch={point?.name || ''}
          title="Choose a place on the map"
          confirmLabel="Use this place"
          zIndexClass="z-[1000012]"
          preferredProvider={mapProvider}
          onConfirm={(coordinates, name) => {
            onChange({ ...value, mode: 'map', point: { lat: Number(coordinates[0]), lng: Number(coordinates[1]), name: name || '' } });
            setIsPickerOpen(false);
          }}
          onCancel={() => setIsPickerOpen(false)}
        />
      )}
    </div>
  );
}
