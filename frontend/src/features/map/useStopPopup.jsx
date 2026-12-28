import React, { useCallback, useEffect, useState } from 'react';
import { createPortal } from 'react-dom';

import { hasValidCoordinates } from '../../components/map/mapModel';
import { idsMatch } from '../../utils/idUtils';
import StopMapCard from './StopMapCard';
import { __ } from '../../i18n';

/**
 * The selected stop's card. Each map engine shows `content` in its own popup.
 * Closing the popup leaves the stop selected, so opening makes a new element and
 * the engine shows it again. `hasCloseButton` puts one on the card itself.
 */
export function useStopPopup({ activeStep, hasCloseButton = false, mapOnly, popupProps, stopGroups, stops }) {
  const [content, setContent] = useState(null);
  const open = useCallback(() => {
    const element = document.createElement('div');
    element.className = 'ct-map-card';
    setContent(element);
  }, []);
  const close = useCallback(() => setContent(null), []);

  const item = mapOnly && activeStep !== null && activeStep !== undefined
    ? stops.find((stop) => idsMatch(stop.id, activeStep) && hasValidCoordinates(stop.coords))
    : null;
  const itemId = item?.id ?? null;

  useEffect(() => {
    if (itemId === null) close();
    else open();
  }, [close, itemId, open]);

  const visible = Boolean(item && content);
  const group = visible && stopGroups.find((candidate) => (
    candidate.stops.some((stop) => idsMatch(stop.id, itemId))
  ));
  return {
    card: visible
      ? createPortal(
        <StopMapCard {...popupProps} item={item} groupStops={group?.stops || [item]} onClose={hasCloseButton ? close : undefined} />,
        content,
      )
      : null,
    close,
    content: visible ? content : null,
    lat: visible ? Number(item.coords[0]) : null,
    lng: visible ? Number(item.coords[1]) : null,
    open,
    title: item?.title || __('Tour stop'),
  };
}
