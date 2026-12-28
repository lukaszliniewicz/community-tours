import React, { useEffect, useRef, useState } from 'react';

import AnnotationOverlay, {
  hasAnnotations,
} from '../../components/AnnotationOverlay';
import Attribution from '../../components/Attribution';
import Icon from '../../components/Icon';
import LinkCopyMenu from '../../components/LinkCopyMenu';
import MentionInput from '../../components/MentionInput';
import { useDialog } from '../../components/ui/useDialog';
import { useToast } from '../../context/ToastContext';
import { getOriginalUrl } from '../../utils/mediaUtils';
import { createCaptionDraft } from './captionDraft';
import { LIGHTBOX_ZOOM_SIZES } from './useMediaLightbox';
import { __, sprintf } from '../../i18n';

const SWIPE_DISTANCE = 50;

function LightboxToolbar({
  canRotate,
  controller,
  onRotate,
  onShowPhotoLocation,
  showPhotoLocation,
}) {
  const { handleZoomControl, zoomLevel } = controller;
  // On a small screen there is room for one group: the photo as it is, or the zoom.
  const onlyUnzoomed = zoomLevel > 0 ? 'hidden lg:flex' : 'flex';
  const onlyZoomed = zoomLevel === 0 ? 'hidden lg:flex' : 'flex';
  const button = 'h-11 w-11 items-center justify-center rounded-full text-white/80 transition-colors hover:bg-white/15 hover:text-white';

  return (
    <div
      className="absolute left-4 top-5 z-50 flex items-center gap-1 rounded-full border border-white/10 bg-black/45 p-1 text-white shadow-lg backdrop-blur-md lg:left-1/2 lg:top-6 lg:-translate-x-1/2"
      onClick={(event) => event.stopPropagation()}
    >
      {showPhotoLocation && (
        <button
          type="button"
          onClick={onShowPhotoLocation}
          className={`${onlyUnzoomed} ${button}`}
          title={__('Show where the photo was taken')}
          aria-label={__('Show exact photo location')}
        >
          <Icon name="map-location-dot" />
        </button>
      )}
      <button
        type="button"
        onClick={(event) => handleZoomControl(event, zoomLevel + 1)}
        disabled={zoomLevel >= LIGHTBOX_ZOOM_SIZES.length - 1}
        className={`flex ${button} disabled:opacity-35`}
        title={__('Zoom in')}
        aria-label={__('Zoom in')}
      >
        <Icon name="magnifying-glass-plus" />
      </button>
      <button
        type="button"
        onClick={(event) => handleZoomControl(event, zoomLevel - 1)}
        disabled={zoomLevel === 0}
        className={`${onlyZoomed} ${button} disabled:opacity-35`}
        title={__('Zoom out')}
        aria-label={__('Zoom out')}
      >
        <Icon name="magnifying-glass-minus" />
      </button>
      <button
        type="button"
        onClick={(event) => handleZoomControl(event, 0)}
        className={`${onlyZoomed} ${button}`}
        title={__('Fit image')}
        aria-label={__('Fit image')}
      >
        <Icon name="compress" />
      </button>
      {canRotate && (
        <>
          <button
            type="button"
            onClick={(event) => onRotate(event, 270)}
            className={`${onlyUnzoomed} ${button}`}
            title={__('Rotate left')}
            aria-label={__('Rotate left')}
          >
            <Icon name="rotate-left" />
          </button>
          <button
            type="button"
            onClick={(event) => onRotate(event, 90)}
            className={`${onlyUnzoomed} ${button}`}
            title={__('Rotate right')}
            aria-label={__('Rotate right')}
          >
            <Icon name="rotate-right" />
          </button>
        </>
      )}
    </div>
  );
}

function lightboxSteps(controller, data, setData) {
  const { setShowAnnotations, setZoomLevel, showAnnotations } = controller;
  const currentHasAnnotations = hasAnnotations(data.media[data.index].annotations);

  const goPrevious = () => {
    setZoomLevel(0);
    if (showAnnotations && currentHasAnnotations) {
      setShowAnnotations(false);
      return;
    }

    const previousIndex = (
      data.index - 1 + data.media.length
    ) % data.media.length;
    setData((current) => ({ ...current, index: previousIndex }));
    setShowAnnotations(hasAnnotations(data.media[previousIndex].annotations));
  };

  const goNext = () => {
    setZoomLevel(0);
    if (currentHasAnnotations && !showAnnotations) {
      setShowAnnotations(true);
      return;
    }

    setData((current) => ({
      ...current,
      index: (current.index + 1) % current.media.length,
    }));
    setShowAnnotations(false);
  };

  return {
    canNavigate: data.media.length > 1 || currentHasAnnotations,
    goNext,
    goPrevious,
  };
}

function LightboxNavigation({ steps, zoomLevel }) {
  if (!steps.canNavigate || zoomLevel > 0) return null;

  return (
    <>
      <button
        type="button"
        aria-label={__('Previous photo')}
        className="absolute left-2 sm:left-8 top-1/2 -translate-y-1/2 flex h-12 w-12 items-center justify-center rounded-full bg-black/60 text-white hover:bg-black/80 text-2xl transition-colors z-50"
        onClick={(event) => { event.stopPropagation(); steps.goPrevious(); }}
      >
        <Icon name="chevron-left" />
      </button>
      <button
        type="button"
        aria-label={__('Next photo')}
        className="absolute right-2 sm:right-8 top-1/2 -translate-y-1/2 flex h-12 w-12 items-center justify-center rounded-full bg-black/60 text-white hover:bg-black/80 text-2xl transition-colors z-50"
        onClick={(event) => { event.stopPropagation(); steps.goNext(); }}
      >
        <Icon name="chevron-right" />
      </button>
    </>
  );
}

function LightboxCaption({
  canEdit,
  data,
  formatCaption,
  onSave,
  setData,
  tourId,
  zoomLevel,
}) {
  const currentItem = data.media[data.index];
  const { addToast } = useToast();
  const [draft] = useState(createCaptionDraft);
  const saveRef = useRef(onSave);
  useEffect(() => { saveRef.current = onSave; });

  const save = () => draft.flush(saveRef.current).catch((error) => {
    addToast(sprintf(__('The caption was not saved. %s'), error?.message || __('Please try again.')), 'error');
  });

  // Closing or moving on removes the field without a blur event.
  const fieldKey = `${data.storyId}:${data.index}:${zoomLevel > 0}`;
  useEffect(() => () => { save(); }, [fieldKey]); // eslint-disable-line react-hooks/exhaustive-deps

  if (zoomLevel > 0) return null;

  if (canEdit && data.userId) {
    return (
      <div className="absolute bottom-8 left-1/2 z-50 w-full max-w-2xl -translate-x-1/2 px-4">
        <MentionInput
          as="input"
          placeholder={__('Add a caption...')}
          ariaLabel={__('Photo caption')}
          className="w-full rounded-full border border-white/20 bg-black/70 px-6 py-3 text-center text-sm text-white shadow-lg outline-none backdrop-blur-md transition-all placeholder:text-white/50 focus:border-white/50 focus:bg-black/90"
          value={currentItem.caption || ''}
          onChange={(event) => {
            const media = data.media.map((item, index) => (
              index === data.index
                ? { ...item, caption: event.target.value }
                : item
            ));
            draft.edit(currentItem.caption, { ...data, media });
            setData((current) => ({ ...current, media }));
          }}
          tourId={tourId}
          onBlur={save}
        />
      </div>
    );
  }

  if (!currentItem.caption) return null;
  return (
    <div className="absolute bottom-8 left-1/2 max-h-[30dvh] max-w-2xl -translate-x-1/2 overflow-y-auto rounded-3xl bg-black/70 px-6 py-3 text-center text-sm text-white shadow-lg backdrop-blur-md">
      <span
        dangerouslySetInnerHTML={{
          __html: formatCaption(currentItem.caption, data.mentions),
        }}
      />
    </div>
  );
}

function LightboxStatus({ controller, data, hasActions }) {
  const { showAnnotations, zoomLevel } = controller;
  const currentItem = data.media[data.index];
  const currentHasAnnotations = hasAnnotations(currentItem.annotations);
  const position = hasActions ? 'top-[8.5rem] lg:top-20' : 'top-20';

  if (zoomLevel > 0) {
    return (
      <div className={`absolute ${position} left-1/2 z-50 flex -translate-x-1/2 items-center gap-2 rounded-full bg-black/50 px-4 py-1.5 text-xs font-bold text-white/90 shadow-lg pointer-events-none`}>
        <span>
          <Icon name="magnifying-glass-plus" className="mr-1" />
          {zoomLevel === 1 ? '1.5x' : zoomLevel === 2 ? '2.5x' : '4.0x'}
        </span>
      </div>
    );
  }

  if (data.media.length <= 1 && !currentHasAnnotations) return null;
  return (
    <div className={`absolute ${position} left-1/2 z-50 flex -translate-x-1/2 items-center gap-2 rounded-full bg-black/50 px-4 py-1.5 text-xs font-bold text-white/90 pointer-events-none`}>
      {data.media.length > 1 && (
        <span>{data.index + 1} / {data.media.length}</span>
      )}
      {currentHasAnnotations && (
        <span className="rounded-md bg-white/20 px-1.5 py-0.5 text-xs">
          {showAnnotations ? __('Notes') : __('Original')}
        </span>
      )}
    </div>
  );
}

/** @param {React.ReactNode} [props.actions] What can be done to the photo, in one row. */
export default function MediaLightbox({
  actions = null,
  annotationMarkerPrefix,
  attributions,
  buildShareUrl,
  canEditCaption = false,
  canRotate = false,
  controller,
  data,
  formatCaption,
  onCaptionSave,
  onRotate,
  onShowPhotoLocation,
  setData,
  showPhotoLocation = false,
  tourId,
  zIndexClass = 'z-[1000005]',
}) {
  const dialogRef = useRef(null);
  const swipeRef = useRef(null);
  const open = Boolean(data?.media?.[data.index]);
  const steps = open ? lightboxSteps(controller, data, setData) : null;

  useDialog(
    dialogRef,
    () => (controller.zoomLevel > 0 ? controller.applyLightboxZoom(0) : controller.closeLightbox()),
    {
      open,
      onKeyDown: (event, target) => {
        if (!steps?.canNavigate || target.closest?.('input, textarea, select, video')) return;
        if (event.key === 'ArrowLeft') {
          event.preventDefault();
          steps.goPrevious();
        } else if (event.key === 'ArrowRight') {
          event.preventDefault();
          steps.goNext();
        }
      },
    },
  );

  if (!open) return null;

  // The views behind the lightbox swipe between stops, so touches stay here.
  const onTouchStart = (event) => {
    event.stopPropagation();
    const swipeable = event.touches.length === 1
      && controller.zoomLevel === 0
      && event.currentTarget.contains(event.target)
      && !event.target.closest('input, textarea, video, [role="listbox"]');
    swipeRef.current = swipeable
      ? { x: event.touches[0].clientX, y: event.touches[0].clientY }
      : null;
  };
  const onTouchEnd = (event) => {
    event.stopPropagation();
    const start = swipeRef.current;
    swipeRef.current = null;
    if (!start || !steps.canNavigate) return;
    const x = event.changedTouches[0].clientX - start.x;
    const y = event.changedTouches[0].clientY - start.y;
    if (Math.abs(x) < SWIPE_DISTANCE || Math.abs(x) < Math.abs(y) * 1.5) return;
    if (x < 0) steps.goNext();
    else steps.goPrevious();
  };

  const currentItem = data.media[data.index];
  const {
    closeLightbox,
    getLightboxImageSrc,
    handleLightboxBackdropClick,
    handleZoomClick,
    isPreloadingZoom,
    lightboxScrollRef,
    showAnnotations,
    zoomLevel,
  } = controller;

  return (
    <div
      ref={dialogRef}
      role="dialog"
      aria-modal="true"
      aria-label={__('Media viewer')}
      tabIndex={-1}
      className={`fixed inset-0 ${zIndexClass} flex items-center justify-center bg-black/95 p-0 backdrop-blur-md outline-none sm:p-4`}
      onClick={handleLightboxBackdropClick}
      onTouchStart={onTouchStart}
      onTouchMove={(event) => event.stopPropagation()}
      onTouchEnd={onTouchEnd}
    >
      <button
        type="button"
        onClick={closeLightbox}
        className="absolute top-5 right-4 z-50 flex h-11 w-11 items-center justify-center text-4xl text-white/70 transition-colors hover:text-white sm:right-6"
        aria-label={__('Close media viewer')}
      >
        <Icon name="xmark" />
      </button>

      {currentItem.type !== 'video' && (
        <LightboxToolbar
          canRotate={canRotate}
          controller={controller}
          onRotate={onRotate}
          onShowPhotoLocation={onShowPhotoLocation}
          showPhotoLocation={showPhotoLocation}
        />
      )}

      {buildShareUrl && (
        <LinkCopyMenu
          className="absolute top-6 right-20 z-50"
          buttonClassName="text-white/70 hover:text-white text-lg transition-colors bg-black/40 hover:bg-black/60 w-11 h-11 rounded-full flex items-center justify-center"
          what="this photo"
          menuAlign="right"
          buildUrl={buildShareUrl}
        />
      )}
      {actions && (
        <div className="absolute left-4 right-4 top-20 z-50 flex gap-2 lg:left-6 lg:right-auto lg:top-6" onClick={(event) => event.stopPropagation()}>
          {actions}
        </div>
      )}

      <LightboxNavigation steps={steps} zoomLevel={zoomLevel} />

      <div
        className={`relative h-full w-full overflow-auto custom-scrollbar ${zoomLevel === 0 ? 'flex flex-col items-center justify-center' : ''}`}
        onClick={handleLightboxBackdropClick}
        ref={lightboxScrollRef}
      >
        {currentItem.type === 'video' ? (
          <div
            className="flex aspect-video w-full max-w-5xl items-center justify-center overflow-hidden bg-black sm:rounded-lg sm:shadow-2xl"
            onClick={(event) => event.stopPropagation()}
          >
            <video
              src={currentItem.url}
              className="h-full w-full object-contain"
              controls
              autoPlay
              playsInline
              onMouseDown={(event) => event.stopPropagation()}
            />
          </div>
        ) : (
          <div
            className={`relative ${zoomLevel === 0 ? 'flex h-full w-full items-center justify-center transition-all duration-300 sm:max-h-[85vh] sm:max-w-7xl' : 'block mx-auto'}`}
            style={zoomLevel > 0
              ? {
                width: `${LIGHTBOX_ZOOM_SIZES[zoomLevel]}vw`,
                height: `${LIGHTBOX_ZOOM_SIZES[zoomLevel]}vh`,
              }
              : {}}
            onClick={(event) => event.stopPropagation()}
          >
            {isPreloadingZoom && (
              <div className="absolute inset-0 z-50 flex items-center justify-center rounded-lg bg-black/50 backdrop-blur-sm">
                <Icon name="circle-notch" className="animate-spin text-4xl text-white" />
              </div>
            )}
            <img
              src={getLightboxImageSrc(currentItem)}
              alt={__('Fullscreen view')}
              onClick={handleZoomClick}
              draggable={false}
              onDragStart={(event) => event.preventDefault()}
              className={`h-full w-full select-none object-contain ${zoomLevel > 0 ? 'cursor-grab active:cursor-grabbing' : 'cursor-zoom-in sm:rounded-lg sm:shadow-2xl'}`}
            />
            {showAnnotations && currentItem.annotations && (
              <AnnotationOverlay
                annotations={currentItem.annotations}
                markerPrefix={`${annotationMarkerPrefix}-${data.storyId || 'media'}-${data.index}`}
              />
            )}
            <Attribution
              url={getOriginalUrl(currentItem)}
              attributions={attributions}
              attribution={currentItem.attribution}
            />
          </div>
        )}

        <LightboxCaption
          canEdit={canEditCaption}
          data={data}
          formatCaption={formatCaption}
          onSave={onCaptionSave}
          setData={setData}
          tourId={tourId}
          zoomLevel={zoomLevel}
        />
        <LightboxStatus
          controller={controller}
          data={data}
          hasActions={Boolean(actions)}
        />
      </div>
    </div>
  );
}
