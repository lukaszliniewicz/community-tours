import {
  useCallback,
  useEffect,
  useRef,
  useState,
} from 'react';

import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import {
  consumeLightboxDragClick,
  getLightboxCenterRatio,
  isLightboxZoomUrlReady,
  preloadLightboxZoomUrl,
  useLightboxDragPan,
  useLightboxPinchZoom,
  useLightboxZoomCentering,
} from '../../hooks/useLightboxPanZoom';
import { getLargeUrl, getOriginalUrl } from '../../utils/mediaUtils';

export const LIGHTBOX_ZOOM_SIZES = [100, 150, 250, 400];

export function useMediaLightbox({
  enabled,
  lightboxData,
  setLightboxData,
}) {
  const [zoomLevel, setZoomLevel] = useState(0);
  const [isPreloadingZoom, setIsPreloadingZoom] = useState(false);
  const [zoomFallbackUrls, setZoomFallbackUrls] = useState({});
  const [showAnnotations, setShowAnnotations] = useState(true);
  const lightboxScrollRef = useRef(null);
  const dragRef = useRef(false);
  const applyLightboxZoomRef = useRef(null);
  const zoomCenterRef = useRef(getLightboxCenterRatio());
  const preloadGenerationRef = useRef(0);

  const closeLightbox = useCallback(() => {
    setLightboxData(null);
  }, [setLightboxData]);

  const centerLightboxZoom = useCallback((
    nextLevel,
    ratioX = 0.5,
    ratioY = 0.5,
    anchorX = 0.5,
    anchorY = 0.5,
  ) => {
    zoomCenterRef.current = {
      ratioX,
      ratioY,
      anchorX,
      anchorY,
    };
    setZoomLevel(nextLevel);
    dragRef.current = false;
  }, []);

  const applyLightboxZoom = useCallback((
    level,
    ratioX = 0.5,
    ratioY = 0.5,
    anchorX = 0.5,
    anchorY = 0.5,
  ) => {
    if (!lightboxData) return;

    const nextLevel = Math.max(
      0,
      Math.min(LIGHTBOX_ZOOM_SIZES.length - 1, level),
    );
    if (nextLevel === 0) {
      preloadGenerationRef.current += 1;
      setIsPreloadingZoom(false);
      centerLightboxZoom(0);
      return;
    }

    const currentItem = lightboxData.media?.[lightboxData.index];
    if (!currentItem) return;

    const originalUrl = getOriginalUrl(currentItem);
    const largeUrl = getLargeUrl(currentItem);
    const shouldPreloadOriginal = zoomLevel === 0
      && originalUrl
      && originalUrl !== largeUrl
      && !zoomFallbackUrls[originalUrl]
      && !isLightboxZoomUrlReady(originalUrl);

    if (!shouldPreloadOriginal) {
      centerLightboxZoom(
        nextLevel,
        ratioX,
        ratioY,
        anchorX,
        anchorY,
      );
      return;
    }

    const generation = preloadGenerationRef.current + 1;
    preloadGenerationRef.current = generation;
    setIsPreloadingZoom(true);
    preloadLightboxZoomUrl(originalUrl).then((loaded) => {
      if (preloadGenerationRef.current !== generation) return;

      setIsPreloadingZoom(false);
      if (!loaded) {
        setZoomFallbackUrls((current) => ({
          ...current,
          [originalUrl]: true,
        }));
      }
      centerLightboxZoom(
        nextLevel,
        ratioX,
        ratioY,
        anchorX,
        anchorY,
      );
    });
  }, [
    centerLightboxZoom,
    lightboxData,
    zoomFallbackUrls,
    zoomLevel,
  ]);

  const getLightboxImageSrc = useCallback((media) => {
    const largeUrl = getLargeUrl(media);
    if (zoomLevel <= 0) return largeUrl;

    const originalUrl = getOriginalUrl(media);
    return originalUrl && !zoomFallbackUrls[originalUrl]
      ? originalUrl
      : largeUrl;
  }, [zoomFallbackUrls, zoomLevel]);

  const handleZoomClick = useCallback((event) => {
    event.stopPropagation();
    if (dragRef.current) {
      dragRef.current = false;
      return;
    }

    if (zoomLevel > 0) {
      applyLightboxZoom(0);
      return;
    }

    const {
      ratioX,
      ratioY,
      anchorX,
      anchorY,
    } = getLightboxCenterRatio();
    applyLightboxZoom(1, ratioX, ratioY, anchorX, anchorY);
  }, [applyLightboxZoom, zoomLevel]);

  const handleZoomControl = useCallback((event, level) => {
    event.stopPropagation();
    applyLightboxZoom(level);
  }, [applyLightboxZoom]);

  const handleLightboxBackdropClick = useCallback((event) => {
    event.stopPropagation();
    if (consumeLightboxDragClick(event, dragRef)) return;
    if (event.target !== event.currentTarget) return;

    if (zoomLevel > 0) {
      applyLightboxZoom(0);
      return;
    }
    closeLightbox();
  }, [applyLightboxZoom, closeLightbox, zoomLevel]);

  useModalBackNavigation(Boolean(lightboxData), closeLightbox);
  useLightboxDragPan(
    lightboxScrollRef,
    Boolean(lightboxData) && zoomLevel > 0,
    dragRef,
  );
  useLightboxZoomCentering(
    lightboxScrollRef,
    zoomLevel,
    zoomCenterRef,
  );
  applyLightboxZoomRef.current = applyLightboxZoom;
  useLightboxPinchZoom(
    lightboxScrollRef,
    Boolean(
      enabled
      && lightboxData
      && lightboxData.media?.[lightboxData.index]?.type !== 'video',
    ),
    zoomLevel,
    LIGHTBOX_ZOOM_SIZES.length - 1,
    applyLightboxZoomRef,
    dragRef,
  );

  // A zoom still loading belongs to the photo it was asked for.
  const currentMedia = lightboxData?.media?.[lightboxData.index];
  const mediaUrl = currentMedia ? getOriginalUrl(currentMedia) : '';
  useEffect(() => {
    setIsPreloadingZoom(false);
    setZoomLevel(0);
    return () => {
      preloadGenerationRef.current += 1;
    };
  }, [mediaUrl]);

  return {
    applyLightboxZoom,
    closeLightbox,
    dragRef,
    getLightboxImageSrc,
    handleLightboxBackdropClick,
    handleZoomClick,
    handleZoomControl,
    isPreloadingZoom,
    lightboxScrollRef,
    setShowAnnotations,
    setZoomFallbackUrls,
    setZoomLevel,
    showAnnotations,
    zoomLevel,
  };
}
