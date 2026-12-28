import { useEffect, useLayoutEffect, useRef } from 'react';

const DRAG_THRESHOLD = 5;
const CLICK_SUPPRESSION_MS = 160;
const PINCH_ZOOM_THRESHOLD = 0.12;
const PINCH_ZOOM_STEP = 0.35;
const loadedZoomImageUrls = new Set();
const failedZoomImageUrls = new Set();

export const clampLightboxRatio = (value, fallback = 0.5) => {
    const numeric = Number(value);
    if (!Number.isFinite(numeric)) return fallback;
    return Math.max(0, Math.min(1, numeric));
};

export const getPointerAnchorRatio = (event, element = event.currentTarget) => {
    const rect = element?.getBoundingClientRect?.();
    if (!rect || rect.width <= 0 || rect.height <= 0) {
        return { anchorX: 0.5, anchorY: 0.5 };
    }

    return {
        anchorX: clampLightboxRatio((event.clientX - rect.left) / rect.width),
        anchorY: clampLightboxRatio((event.clientY - rect.top) / rect.height)
    };
};

export const getImagePointerRatio = (event, image = event.currentTarget) => {
    const rect = image?.getBoundingClientRect?.();
    if (!rect || rect.width <= 0 || rect.height <= 0) {
        return { ratioX: 0.5, ratioY: 0.5 };
    }

    const naturalWidth = image.naturalWidth || rect.width;
    const naturalHeight = image.naturalHeight || rect.height;
    const imageRatio = naturalWidth / naturalHeight;
    const boxRatio = rect.width / rect.height;
    let renderedWidth = rect.width;
    let renderedHeight = rect.height;
    let offsetX = 0;
    let offsetY = 0;

    if (Number.isFinite(imageRatio) && imageRatio > 0) {
        if (imageRatio > boxRatio) {
            renderedHeight = rect.width / imageRatio;
            offsetY = (rect.height - renderedHeight) / 2;
        } else {
            renderedWidth = rect.height * imageRatio;
            offsetX = (rect.width - renderedWidth) / 2;
        }
    }

    return {
        ratioX: clampLightboxRatio((event.clientX - rect.left - offsetX) / renderedWidth),
        ratioY: clampLightboxRatio((event.clientY - rect.top - offsetY) / renderedHeight)
    };
};

export const getScrollViewportCenterRatio = (scrollEl) => {
    if (!scrollEl || scrollEl.scrollWidth <= 0 || scrollEl.scrollHeight <= 0) {
        return { ratioX: 0.5, ratioY: 0.5 };
    }

    return {
        ratioX: clampLightboxRatio((scrollEl.scrollLeft + scrollEl.clientWidth / 2) / scrollEl.scrollWidth),
        ratioY: clampLightboxRatio((scrollEl.scrollTop + scrollEl.clientHeight / 2) / scrollEl.scrollHeight)
    };
};

const getTouchDistance = (touches) => {
    if (!touches || touches.length < 2) return 0;

    const dx = touches[0].clientX - touches[1].clientX;
    const dy = touches[0].clientY - touches[1].clientY;
    return Math.hypot(dx, dy);
};

const getTouchMidpoint = (touches) => ({
    clientX: (touches[0].clientX + touches[1].clientX) / 2,
    clientY: (touches[0].clientY + touches[1].clientY) / 2
});

const getPinchZoomDelta = (scale, maxDelta) => {
    if (!Number.isFinite(scale) || scale <= 0) return 0;

    if (scale >= 1 + PINCH_ZOOM_THRESHOLD) {
        return Math.min(maxDelta, Math.floor((scale - 1) / PINCH_ZOOM_STEP) + 1);
    }

    const inverseScale = 1 / scale;
    if (inverseScale >= 1 + PINCH_ZOOM_THRESHOLD) {
        return -Math.min(maxDelta, Math.floor((inverseScale - 1) / PINCH_ZOOM_STEP) + 1);
    }

    return 0;
};

const getLightboxTouchTargetRatio = (scrollEl, midpoint) => {
    const rect = scrollEl?.getBoundingClientRect?.();
    if (!scrollEl || !rect || rect.width <= 0 || rect.height <= 0) {
        return getLightboxCenterRatio();
    }

    const anchorX = clampLightboxRatio((midpoint.clientX - rect.left) / rect.width);
    const anchorY = clampLightboxRatio((midpoint.clientY - rect.top) / rect.height);

    return {
        anchorX,
        anchorY,
        ratioX: clampLightboxRatio((scrollEl.scrollLeft + midpoint.clientX - rect.left) / scrollEl.scrollWidth, anchorX),
        ratioY: clampLightboxRatio((scrollEl.scrollTop + midpoint.clientY - rect.top) / scrollEl.scrollHeight, anchorY)
    };
};

export const scrollLightboxToRatio = (scrollEl, ratioX = 0.5, ratioY = 0.5, anchorX = 0.5, anchorY = 0.5) => {
    if (!scrollEl) return;

    const maxLeft = Math.max(0, scrollEl.scrollWidth - scrollEl.clientWidth);
    const maxTop = Math.max(0, scrollEl.scrollHeight - scrollEl.clientHeight);
    const nextLeft = (scrollEl.scrollWidth * clampLightboxRatio(ratioX)) - (scrollEl.clientWidth * clampLightboxRatio(anchorX));
    const nextTop = (scrollEl.scrollHeight * clampLightboxRatio(ratioY)) - (scrollEl.clientHeight * clampLightboxRatio(anchorY));

    scrollEl.scrollLeft = Math.max(0, Math.min(maxLeft, nextLeft));
    scrollEl.scrollTop = Math.max(0, Math.min(maxTop, nextTop));
};

export const scheduleLightboxScrollToRatio = (scrollEl, ratioX = 0.5, ratioY = 0.5, anchorX = 0.5, anchorY = 0.5) => {
    const run = () => scrollLightboxToRatio(scrollEl, ratioX, ratioY, anchorX, anchorY);

    if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
        window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
            run();
            window.setTimeout(run, 320);
        }));
    } else if (typeof window !== 'undefined') {
        window.setTimeout(run, 16);
    }
};

export const getLightboxCenterRatio = () => ({
    ratioX: 0.5,
    ratioY: 0.5,
    anchorX: 0.5,
    anchorY: 0.5
});

export const isLightboxZoomUrlReady = (url) => loadedZoomImageUrls.has(String(url || ''));

export const preloadLightboxZoomUrl = (url) => {
    const source = String(url || '').trim();
    if (!source) return Promise.resolve(false);
    if (loadedZoomImageUrls.has(source)) return Promise.resolve(true);
    if (failedZoomImageUrls.has(source)) return Promise.resolve(false);
    if (typeof window === 'undefined' || typeof window.Image !== 'function') return Promise.resolve(false);

    return new Promise((resolve) => {
        const img = new window.Image();
        const finish = (loaded) => {
            if (loaded) {
                loadedZoomImageUrls.add(source);
            } else {
                failedZoomImageUrls.add(source);
            }
            resolve(loaded);
        };

        img.onload = () => {
            if (typeof img.decode === 'function') {
                img.decode().then(() => finish(true)).catch(() => finish(true));
            } else {
                finish(true);
            }
        };
        img.onerror = () => finish(false);
        img.src = source;
    });
};

const useLightboxLayoutEffect = typeof window !== 'undefined' ? useLayoutEffect : useEffect;

export function useLightboxZoomCentering(scrollRef, zoomLevel, targetRef) {
    useLightboxLayoutEffect(() => {
        if (zoomLevel <= 0) return undefined;

        const target = targetRef?.current || getLightboxCenterRatio();
        const run = () => {
            scrollLightboxToRatio(
                scrollRef.current,
                target.ratioX,
                target.ratioY,
                target.anchorX,
                target.anchorY
            );
        };

        run();

        let frame = null;
        let timer = null;
        if (typeof window !== 'undefined') {
            if (typeof window.requestAnimationFrame === 'function') {
                frame = window.requestAnimationFrame(run);
            }
            timer = window.setTimeout(run, 120);
        }

        return () => {
            if (frame !== null && typeof window !== 'undefined' && typeof window.cancelAnimationFrame === 'function') {
                window.cancelAnimationFrame(frame);
            }
            if (timer !== null && typeof window !== 'undefined') {
                window.clearTimeout(timer);
            }
        };
    }, [scrollRef, zoomLevel, targetRef]);
}

export function useLightboxPinchZoom(scrollRef, enabled, zoomLevel, maxZoomLevel, zoomChangeRef, dragRef) {
    const zoomLevelRef = useRef(zoomLevel);

    useEffect(() => {
        zoomLevelRef.current = zoomLevel;
    }, [zoomLevel]);

    useEffect(() => {
        const el = scrollRef.current;
        if (!el || !enabled) return undefined;

        let pinch = null;
        const previousTouchAction = el.style.touchAction;

        const stopTouchEvent = (event) => {
            if (event.cancelable) {
                event.preventDefault();
            }
            event.stopPropagation();
            event.stopImmediatePropagation?.();
        };

        const startPinch = (event) => {
            if (event.touches.length < 2) return;
            if (event.target?.closest?.('button,a,input,textarea,select,video,iframe,[role="button"]')) return;

            const distance = getTouchDistance(event.touches);
            if (distance <= 0) return;

            stopTouchEvent(event);
            dragRef.current = false;
            pinch = {
                startDistance: distance,
                startZoomLevel: zoomLevelRef.current,
                lastZoomLevel: zoomLevelRef.current,
                hasPinched: false
            };
        };

        const movePinch = (event) => {
            if (event.touches.length < 2) return;

            if (!pinch) {
                startPinch(event);
                return;
            }

            const distance = getTouchDistance(event.touches);
            if (distance <= 0 || pinch.startDistance <= 0) return;

            stopTouchEvent(event);

            const levelDelta = getPinchZoomDelta(distance / pinch.startDistance, maxZoomLevel);
            const nextLevel = Math.max(0, Math.min(maxZoomLevel, pinch.startZoomLevel + levelDelta));
            if (nextLevel === pinch.lastZoomLevel) return;

            const { ratioX, ratioY, anchorX, anchorY } = getLightboxTouchTargetRatio(el, getTouchMidpoint(event.touches));
            pinch.hasPinched = true;
            pinch.lastZoomLevel = nextLevel;
            zoomLevelRef.current = nextLevel;
            zoomChangeRef.current?.(nextLevel, ratioX, ratioY, anchorX, anchorY);
            dragRef.current = true;
        };

        const endPinch = (event) => {
            if (!pinch) return;
            if (event.touches.length >= 2) {
                const distance = getTouchDistance(event.touches);
                if (distance > 0) {
                    pinch.startDistance = distance;
                    pinch.startZoomLevel = pinch.lastZoomLevel;
                }
                return;
            }

            if (pinch.hasPinched) {
                stopTouchEvent(event);
                dragRef.current = true;
            }
            pinch = null;
        };

        el.addEventListener('touchstart', startPinch, { passive: false });
        el.addEventListener('touchmove', movePinch, { passive: false });
        el.addEventListener('touchend', endPinch, { passive: false });
        el.addEventListener('touchcancel', endPinch, { passive: false });
        el.style.touchAction = 'none';

        return () => {
            el.removeEventListener('touchstart', startPinch);
            el.removeEventListener('touchmove', movePinch);
            el.removeEventListener('touchend', endPinch);
            el.removeEventListener('touchcancel', endPinch);
            el.style.touchAction = previousTouchAction;
        };
    }, [scrollRef, enabled, maxZoomLevel, zoomChangeRef, dragRef]);
}

export const consumeLightboxDragClick = (event, dragRef) => {
    if (!dragRef?.current) return false;

    event.preventDefault?.();
    event.stopPropagation?.();
    dragRef.current = false;
    return true;
};

export function useLightboxDragPan(scrollRef, enabled, dragRef) {
    useEffect(() => {
        const el = scrollRef.current;
        if (!el || !enabled) return undefined;

        let isDown = false;
        let pointerId = null;
        let startX = 0;
        let startY = 0;
        let scrollLeft = 0;
        let scrollTop = 0;
        let suppressTimer = null;
        const activeTouchPointers = new Set();

        const clearSuppressTimer = () => {
            if (suppressTimer) {
                window.clearTimeout(suppressTimer);
                suppressTimer = null;
            }
        };

        const pointerDown = (event) => {
            if (event.button !== undefined && event.button !== 0) return;
            if (event.target?.closest?.('button,a,input,textarea,select,video,iframe,[role="button"]')) return;

            if (event.pointerType === 'touch') {
                activeTouchPointers.add(event.pointerId);
                if (activeTouchPointers.size > 1) {
                    isDown = false;
                    if (pointerId !== null) {
                        el.releasePointerCapture?.(pointerId);
                    }
                    pointerId = null;
                    return;
                }
            }

            isDown = true;
            pointerId = event.pointerId;
            dragRef.current = false;
            clearSuppressTimer();
            startX = event.clientX;
            startY = event.clientY;
            scrollLeft = el.scrollLeft;
            scrollTop = el.scrollTop;
            el.style.cursor = 'grabbing';
            el.setPointerCapture?.(event.pointerId);
        };

        const finishPointer = (event) => {
            if (event?.pointerType === 'touch' && event.pointerId !== undefined) {
                activeTouchPointers.delete(event.pointerId);
            }
            if (!isDown || (pointerId !== null && event?.pointerId !== undefined && event.pointerId !== pointerId)) return;

            isDown = false;
            el.style.cursor = 'grab';
            if (pointerId !== null) {
                el.releasePointerCapture?.(pointerId);
            }
            pointerId = null;

            if (dragRef.current) {
                clearSuppressTimer();
                suppressTimer = window.setTimeout(() => {
                    dragRef.current = false;
                    suppressTimer = null;
                }, CLICK_SUPPRESSION_MS);
            }
        };

        const pointerMove = (event) => {
            if (!isDown || (pointerId !== null && event.pointerId !== pointerId)) return;
            if (event.pointerType === 'touch' && activeTouchPointers.size > 1) return;

            const walkX = event.clientX - startX;
            const walkY = event.clientY - startY;
            if (Math.abs(walkX) > DRAG_THRESHOLD || Math.abs(walkY) > DRAG_THRESHOLD) {
                dragRef.current = true;
            }

            if (dragRef.current) {
                event.preventDefault();
                el.scrollLeft = scrollLeft - walkX;
                el.scrollTop = scrollTop - walkY;
            }
        };

        const swallowDragClick = (event) => {
            if (!dragRef.current) return;

            event.preventDefault();
            event.stopPropagation();
            event.stopImmediatePropagation?.();
            dragRef.current = false;
            clearSuppressTimer();
        };

        el.addEventListener('pointerdown', pointerDown);
        el.addEventListener('pointermove', pointerMove);
        el.addEventListener('pointerup', finishPointer);
        el.addEventListener('pointercancel', finishPointer);
        el.addEventListener('pointerleave', finishPointer);
        el.addEventListener('click', swallowDragClick, true);
        el.style.cursor = 'grab';
        el.style.touchAction = 'none';

        return () => {
            clearSuppressTimer();
            activeTouchPointers.clear();
            el.removeEventListener('pointerdown', pointerDown);
            el.removeEventListener('pointermove', pointerMove);
            el.removeEventListener('pointerup', finishPointer);
            el.removeEventListener('pointercancel', finishPointer);
            el.removeEventListener('pointerleave', finishPointer);
            el.removeEventListener('click', swallowDragClick, true);
            el.style.cursor = '';
            el.style.touchAction = '';
        };
    }, [scrollRef, enabled, dragRef]);
}
