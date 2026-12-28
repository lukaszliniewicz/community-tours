import React from 'react';
import { __ } from '../../../i18n';

const MIN_WIDTH = 360;
const STEP = 40;
const getMaxWidth = () => Math.round(window.innerWidth * 0.7);

export const getInitialPanelWidth = () => Math.max(MIN_WIDTH, Math.min(480, Math.round(window.innerWidth * 0.55)));

/** The edge between the map and the panel on its right, for a pointer and for the arrow keys. */
export default function PanelResizer({ onChange, width }) {
    const resize = (nextWidth) => onChange(Math.max(MIN_WIDTH, Math.min(getMaxWidth(), nextWidth)));

    return (
        <div
            role="separator"
            aria-orientation="vertical"
            aria-label={__('Width of the panel')}
            aria-valuemin={MIN_WIDTH}
            aria-valuemax={getMaxWidth()}
            aria-valuenow={width}
            tabIndex={0}
            className="relative z-20 col-start-2 row-span-2 row-start-1 -ml-2 w-4 cursor-col-resize justify-self-start touch-none outline-none after:absolute after:inset-y-0 after:left-1.5 after:w-1 after:transition-colors hover:after:bg-indigo-400 focus-visible:after:bg-indigo-600 active:after:bg-indigo-600"
            onPointerDown={(event) => {
                event.preventDefault();
                event.currentTarget.setPointerCapture(event.pointerId);
            }}
            onPointerMove={(event) => {
                if (event.currentTarget.hasPointerCapture(event.pointerId)) resize(window.innerWidth - event.clientX);
            }}
            onKeyDown={(event) => {
                if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
                event.preventDefault();
                resize(width + (event.key === 'ArrowLeft' ? STEP : -STEP));
            }}
        />
    );
}
