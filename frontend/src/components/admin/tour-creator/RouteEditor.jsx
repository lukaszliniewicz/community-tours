import React from 'react';
import { TRANSIT_MODES } from '../../../utils/tourUtils';
import { CheckField, ChoiceField, EditorHeader, SelectField, TextField, primaryButton, secondaryButton } from './fields';
import RouteErrors from './RouteErrors';
import { isDrawnLine, isGeneratedRouteMode, needsGeneration } from './tourCreatorModel';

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
            <EditorHeader onBack={closeEditor}>{from.title || 'Stop'} to {to.title || 'the next stop'}</EditorHeader>

            <CheckField
                label="Tell participants how to travel"
                checked={travel.enabled}
                onChange={enabled => updateTravel({ enabled, mode: travel.mode || 'other' })}
            />
            {travel.enabled && (
                <div className="mt-3 space-y-5">
                    <div className="grid gap-5 sm:grid-cols-2">
                        {/* A dialog, because a change can have the line calculated again. */}
                        <ChoiceField
                            label="By"
                            options={Object.entries(TRANSIT_MODES).map(([value, { icon, label }]) => ({ value, label, icon }))}
                            showSearch={false}
                            value={travel.mode || 'other'}
                            onChange={changeTransport}
                        />
                        <TextField label="How long it takes" placeholder="For example, 2 h 15 min" value={travel.duration} onChange={duration => updateTravel({ duration })} />
                        <TextField label="Company" placeholder="For example, the airline" value={travel.provider} onChange={provider => updateTravel({ provider })} />
                        <TextField label="Flight or line number" value={travel.identifier} onChange={identifier => updateTravel({ identifier })} />
                    </div>
                    <TextField label="Notes" rows={3} placeholder="For example, meet in the lobby 15 minutes before" value={travel.notes} onChange={notes => updateTravel({ notes })} />
                </div>
            )}

            <section className="mt-6 border-t border-slate-200 pt-5">
                <h3 className="mb-3 text-base font-bold text-slate-900">Line on the map</h3>
                <ChoiceField
                    label="Kind of line"
                    options={getRouteModes(lineMode)}
                    showSearch={false}
                    value={lineMode}
                    onChange={mode => mode !== lineMode && setRouteMode(from, to, mode)}
                />
                <p role="status" className="mt-2 text-sm text-slate-600">
                    {isCalculating && 'Calculating…'}
                    {!isCalculating && needsGeneration(leg) && 'Not calculated yet. Until then the map shows a straight line.'}
                    {lineMode === 'custom_draw' && !isDrawnLine(leg) && !isDrawing && 'Nothing drawn yet. Until then the map shows a straight line.'}
                    {isDrawing && 'You are drawing on the map.'}
                </p>
                {isGeneratedRouteMode(lineMode) && (
                    <button type="button" onClick={() => !generatingRoute && setRouteMode(from, to, lineMode)} aria-disabled={generatingRoute} className={`${secondaryButton} mt-2`}>
                        {leg.geometry ? 'Calculate again' : 'Calculate'}
                    </button>
                )}
                {lineMode === 'custom_draw' && (
                    <button type="button" onClick={() => (isDrawing ? showList() : startDrawingLine(selection.legKey))} disabled={saving} className={`${primaryButton} mt-2`}>
                        {isDrawing ? 'Finish drawing' : (isDrawnLine(leg) ? 'Change the drawn line' : 'Draw the line')}
                    </button>
                )}
                <RouteErrors errors={routeErrors} />
            </section>
        </div>
    );
}
