import React, {
  useEffect,
  useRef,
  useState,
} from 'react';

import { iconSvg } from '../../utils/iconSvg';
import MapLibreCanvas, {
  hasValidMapCoordinates,
  toMapLibreCoordinates,
} from './MapLibreCanvas';
import { __ } from '../../i18n';

export default function MapLibrePointPicker({
  coordinates,
  onChange,
}) {
  const [mapRuntime, setMapRuntime] = useState(null);
  const markerRef = useRef(null);

  useEffect(() => {
    if (!mapRuntime) return undefined;
    const { map, maplibregl } = mapRuntime;
    const element = document.createElement('div');
    element.className = [
      'flex h-8 w-8 items-center justify-center rounded-full border-2',
      'border-white bg-indigo-600 text-sm text-white shadow-2xl',
    ].join(' ');
    element.innerHTML = iconSvg('location-dot');
    const marker = new maplibregl.Marker({
      element,
      anchor: 'bottom',
      draggable: true,
    })
      .setLngLat(map.getCenter())
      .addTo(map);
    markerRef.current = marker;
    marker.on('dragend', () => {
      const next = marker.getLngLat();
      onChange([next.lat, next.lng]);
    });
    return () => {
      marker.remove();
      markerRef.current = null;
    };
  }, [mapRuntime, onChange]);

  useEffect(() => {
    if (!markerRef.current || !hasValidMapCoordinates(coordinates)) return;
    markerRef.current.setLngLat(toMapLibreCoordinates(coordinates));
  }, [coordinates]);

  const moveToMiddle = () => {
    const middle = mapRuntime.map.getCenter();
    onChange([middle.lat, middle.lng]);
  };

  return (
    <>
      <MapLibreCanvas
        center={coordinates}
        className="absolute inset-0"
        dataMapSurface="point-picker"
        mapOptions={{ maxZoom: 19 }}
        onMapClick={({ latlng }) => onChange([latlng.lat, latlng.lng])}
        onReady={setMapRuntime}
        zoom={14}
      />
      {mapRuntime && (
        // The arrow keys move the map, so this sets the place without a pointer.
        <button
          type="button"
          onClick={moveToMiddle}
          className="absolute bottom-10 left-1/2 z-10 min-h-11 -translate-x-1/2 whitespace-nowrap rounded-full bg-white px-4 text-sm font-bold text-slate-800 shadow-lg hover:bg-slate-100"
        >
          {__('Put the pin in the middle')}
        </button>
      )}
    </>
  );
}
