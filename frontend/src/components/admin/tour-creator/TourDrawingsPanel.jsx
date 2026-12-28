import React from 'react';
import Icon from '../../Icon';
import { describeDrawing, getDrawingPlaces, getShapeKind, isTextDrawing } from './drawingModel';
import { dangerButton, iconButton, primaryButton, secondaryButton } from './fields';
import { __, sprintf } from '../../../i18n';

const DELETE_SHAPE = {
    line: __('Delete line %d'),
    area: __('Delete area %d'),
    circle: __('Delete circle %d'),
    point: __('Delete point %d'),
    shape: __('Delete shape %d')
};

export default function TourDrawingsPanel({
    activeTab,
    drawings,
    isWide,
    removeAllDrawings,
    removeDrawing,
    setEditedText,
    showMap,
    showPlaces
}) {
    if (activeTab !== 'annotations') return null;

    return (
        <div>
            <h2 data-view-heading tabIndex={-1} className="mb-2 text-lg font-bold text-slate-900 outline-none">{__('Drawings')}</h2>
            <p className="mb-4 text-sm leading-6 text-slate-600">
                {__('Texts, lines and areas over the map, for example a meeting point or the edge of a park. The travel between stops is not drawn here: open the row between two stops in the itinerary.')}
            </p>
            <div className="flex flex-wrap gap-2">
                {!isWide && (
                    <button type="button" onClick={showMap} className={primaryButton}><Icon name="pen" /> {__('Draw on the map')}</button>
                )}
                <button type="button" onClick={() => setEditedText({})} className={secondaryButton}><Icon name="plus" /> {__('Add a text')}</button>
            </div>
            {isWide && <p className="mt-2 text-sm text-slate-600">{__('The tools for lines and areas are on the map.')}</p>}

            {drawings.length > 0 && (
                <>
                    <ul className="mt-5 border-t border-slate-200">
                        {drawings.map((drawing, index) => {
                            const name = describeDrawing(drawing);
                            const isText = isTextDrawing(drawing);
                            return (
                                <li key={index} className="flex items-center border-b border-slate-200">
                                    <button type="button" onClick={() => showPlaces(getDrawingPlaces(drawing))} className="flex min-h-12 min-w-0 flex-1 items-center py-1 pr-2 text-left text-sm text-slate-900 hover:underline">
                                        <span className="sr-only">{__('Show on the map:')} </span>
                                        <span className="min-w-0 truncate">{isText ? `“${name}”` : name}</span>
                                    </button>
                                    {isText && (
                                        <button type="button" onClick={() => setEditedText({ index })} className={iconButton} aria-label={sprintf(__('Change the text “%s”'), name)} title={__('Change the text')}>
                                            <Icon name="pen" />
                                        </button>
                                    )}
                                    <button type="button" onClick={() => removeDrawing(index)} className={iconButton} aria-label={sprintf(isText ? __('Delete “%s”') : DELETE_SHAPE[getShapeKind(drawing)], isText ? name : index + 1)} title={__('Delete')}>
                                        <Icon name="trash" />
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                    <button type="button" onClick={removeAllDrawings} className={`${dangerButton} mt-4`}><Icon name="trash" /> {__('Delete all drawings')}</button>
                </>
            )}
        </div>
    );
}
