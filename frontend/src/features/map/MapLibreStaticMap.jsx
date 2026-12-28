import React, {
  useEffect,
  useRef,
  useState,
} from 'react';

import { safeStopColorClass } from '../../utils/htmlSafety';
import MapLibreCanvas, {
  hasValidMapCoordinates,
  toMapLibreCoordinates,
} from './MapLibreCanvas';
import { __ } from '../../i18n';

export default function MapLibreStaticMap({
  center,
  color,
  zoom = 13,
}) {
  const containerRef = useRef(null);
  const [visible, setVisible] = useState(false);
  const [mapRuntime, setMapRuntime] = useState(null);

  // The slideshow hides this map on phones, where the map engine is not worth downloading.
  useEffect(() => {
    if (!containerRef.current) return undefined;
    const observer = new IntersectionObserver(([entry]) => {
      if (entry.isIntersecting) setVisible(true);
    });
    observer.observe(containerRef.current);
    return () => observer.disconnect();
  }, []);

  useEffect(() => {
    if (!mapRuntime || !hasValidMapCoordinates(center)) return undefined;
    const { map, maplibregl } = mapRuntime;
    const element = document.createElement('div');
    element.className = [
      safeStopColorClass(color),
      'h-5 w-5 rounded-full border-2 border-white shadow-lg',
    ].join(' ');
    const marker = new maplibregl.Marker({ element, anchor: 'center' })
      .setLngLat(toMapLibreCoordinates(center))
      .addTo(map);
    return () => marker.remove();
  }, [center, color, mapRuntime]);

  if (!hasValidMapCoordinates(center)) return null;
  return (
    <div ref={containerRef} className="absolute inset-0 pointer-events-none">
      {visible && (
        <MapLibreCanvas
          attributionControl={false}
          center={center}
          dataMapSurface="slideshow-minimap"
          interactive={false}
          mapOptions={{
            fadeDuration: 0,
            maxTileCacheZoomLevels: 2,
          }}
          onReady={setMapRuntime}
          zoom={zoom}
          zoomControl={false}
        />
      )}
      {/* The usual control sits in a corner, which this round map cuts off. */}
      <span className="absolute inset-x-0 bottom-4 text-center text-xs font-semibold leading-none text-slate-700">
        {__('© OpenStreetMap')}
      </span>
    </div>
  );
}
