import React from 'react';
import { TRANSIT_MODES } from '../../../utils/tourUtils';
import { CheckField, ChoiceField, EditorHeader, SelectField, TextField, primaryButton, secondaryButton } from './fields';
import RouteErrors from './RouteErrors';
import { isDrawnLine, isGeneratedRouteMode, needsGeneration } from './tourCreatorModel';
import { __, sprintf } from '../../../i18n';

const describeEnds = (from, to) => {
    if (from) return to ? sprintf(__('%1$s to %2$s'), from, to) : sprintf(__('%s to the next stop'), from);
    return to ? sprintf(__('Stop to %s'), to) : __('Stop to the next stop');
};

export default function RouteEditor({
    activeDrawingLeg,
    closeEditor,
    from,
    generatingRoute,
    getBestRouteMode,
    getRouteModes,
    routeErrors,
    routeLegs,
    saving,
    selection,
    setRouteMode,
    showList,
    startDrawingLine,
    to,
    updateStop
}) {
    const travel = from.transit_to_next || {};
    const updateTravel = (changes) => updateStop(from.id, 'transit_to_next', { ...travel, ...changes });
    const leg = routeLegs[selection.legKey];
    const lineMode = leg?.mode || 'straight';
    const isDrawing = activeDrawingLeg === selection.legKey;
    // Another line may still be on its way.
    const isCalculating = generatingRoute && isGeneratedRouteMode(lineMode);

    const changeTransport = (mode) => {
        updateTravel({ mode });
        // The line follows the means of transport until somebody has chosen another kind of line.
        const suitedMode = getBestRouteMode(mode);
        if (suitedMode !== lineMode && (lineMode === 'straight' || lineMode === getBestRouteMode(travel.mode))) {
            setRouteMode(from, to, suitedMode);
        }
    };

    return (
        <div>
            <EditorHeader onBack={closeEditor}>{describeEnds(from.title, to.title)}</EditorHeader>

            <CheckField
                label={__('Tell participants how to travel')}
                checked={travel.enabled}
                onChange={enabled => updateTravel({ enabled, mode: travel.mode || 'other' })}
            />
            {travel.enabled && (
                <div className="mt-3 space-y-5">
                    <div className="grid gap-5 sm:grid-cols-2">
                        {/* A dialog, because a change can have the line calculated again. */}
                        <ChoiceField
                            label={__('By')}
                            options={Object.entries(TRANSIT_MODES).map(([value, { icon, label }]) => ({ value, label, icon }))}
                            showSearch={false}
                            value={travel.mode || 'other'}
                            onChange={changeTransport}
                        />
                        <TextField label={__('How long it takes')} placeholder={__('For example, 2 h 15 min')} value={travel.duration} onChange={duration => updateTravel({ duration })} />
                        <TextField label={__('Company')} placeholder={__('For example, the airline')} value={travel.provider} onChange={provider => updateTravel({ provider })} />
                        <TextField label={__('Flight or line number')} value={travel.identifier} onChange={identifier => updateTravel({ identifier })} />
                    </div>
                    <TextField label={__('Notes')} rows={3} placeholder={__('For example, meet in the lobby 15 minutes before')} value={travel.notes} onChange={notes => updateTravel({ notes })} />
                </div>
            )}

            <section className="mt-6 border-t border-slate-200 pt-5">
                <h3 className="mb-3 text-base font-bold text-slate-900">{__('Line on the map')}</h3>
                <ChoiceField
                    label={__('Kind of line')}
                    options={getRouteModes(lineMode)}
                    showSearch={false}
                    value={lineMode}
                    onChange={mode => mode !== lineMode && setRouteMode(from, to, mode)}
                />
                <p role="status" className="mt-2 text-sm text-slate-600">
                    {isCalculating && __('Calculating…')}
                    {!isCalculating && needsGeneration(leg) && __('Not calculated yet. Until then the map shows a straight line.')}
                    {lineMode === 'custom_draw' && !isDrawnLine(leg) && !isDrawing && __('Nothing drawn yet. Until then the map shows a straight line.')}
                    {isDrawing && __('You are drawing on the map.')}
                </p>
                {isGeneratedRouteMode(lineMode) && (
                    <button type="button" onClick={() => !generatingRoute && setRouteMode(from, to, lineMode)} aria-disabled={generatingRoute} className={`${secondaryButton} mt-2`}>
                        {leg.geometry ? __('Calculate again') : __('Calculate')}
                    </button>
                )}
                {lineMode === 'custom_draw' && (
                    <button type="button" onClick={() => (isDrawing ? showList() : startDrawingLine(selection.legKey))} disabled={saving} className={`${primaryButton} mt-2`}>
                        {isDrawing ? __('Finish drawing') : (isDrawnLine(leg) ? __('Change the drawn line') : __('Draw the line'))}
                    </button>
                )}
                <RouteErrors errors={routeErrors} />
            </section>
        </div>
    );
}
