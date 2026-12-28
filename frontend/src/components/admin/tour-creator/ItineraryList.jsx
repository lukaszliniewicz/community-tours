import React, { useEffect, useRef, useState } from 'react';
import { formatDayDate } from '../../../utils/dayDate';
import { getStopTextClass } from '../../../utils/stopColor';
import { TRANSIT_MODES, formatStopTime } from '../../../utils/tourUtils';
import { safeStopColorClass } from '../../../utils/htmlSafety';
import Icon from '../../Icon';
import { ChoiceField, iconButton, primaryButton, secondaryButton } from './fields';
import RouteErrors from './RouteErrors';
import { getLegKey, isDrawnLine, needsGeneration } from './tourCreatorModel';

const describeLine = (leg) => {
    if (needsGeneration(leg)) return 'line not calculated yet';
    if (isDrawnLine(leg)) return 'line drawn by hand';
    return leg?.geometry ? 'calculated line' : 'straight line';
};

const describeTravel = ({ duration, enabled, mode } = {}) => (
    enabled ? [TRANSIT_MODES[mode]?.label || 'Other', duration].filter(Boolean).join(', ') : 'Add how to travel'
);

const countStops = (stops) => `${stops.length} ${stops.length === 1 ? 'stop' : 'stops'}`;
const getDayName = ({ title }, index) => {
    const number = `Day ${index + 1}`;
    if (!title) return number;
    return new RegExp(`^${number}\\b`, 'i').test(title) ? title : `${number}, ${title}`;
};

const readDragged = (event) => event.dataTransfer.types.includes('application/json');

/** Lets a mouse drag something here. Fingers and keys have the buttons of "Change order". */
const dropTarget = (highlight, onDrop) => {
    const mark = (event, isOver) => highlight.split(' ').forEach(name => event.currentTarget.classList.toggle(name, isOver));
    return {
        onDragOver: (event) => {
            if (!readDragged(event)) return;
            event.preventDefault();
            mark(event, true);
        },
        onDragLeave: (event) => mark(event, false),
        onDrop: (event) => {
            if (!readDragged(event)) return;
            event.preventDefault();
            event.stopPropagation();
            mark(event, false);
            onDrop(event);
        }
    };
};

const dragSource = (dragged) => ({
    draggable: true,
    onDragStart: (event) => {
        event.stopPropagation();
        event.dataTransfer.setData('application/json', JSON.stringify(dragged));
        event.currentTarget.classList.add('opacity-50');
    },
    onDragEnd: (event) => event.currentTarget.classList.remove('opacity-50')
});

const StopNumber = ({ stop }) => (
    <span className={`flex h-8 min-w-8 shrink-0 items-center justify-center rounded-full px-1.5 text-xs font-bold ${safeStopColorClass(stop.color)} ${getStopTextClass(stop.color)}`}>
        {stop.marker_label}
    </span>
);

const MoveButtons = ({ id, isFirst, isLast, name, onMove }) => (
    <div className="flex shrink-0">
        {[[-1, 'up', isFirst], [1, 'down', isLast]].map(([step, direction, isAtEdge]) => (
            <button
                type="button"
                key={direction}
                data-move={`${id}:${step}`}
                disabled={isAtEdge}
                onClick={() => onMove(step)}
                className={`${iconButton} scroll-mb-24 scroll-mt-20`}
                aria-label={`Move ${name} ${direction}`}
                title={`Move ${direction}`}
            >
                <Icon name={`chevron-${direction}`} className="text-lg" />
            </button>
        ))}
    </div>
);

/** The whole itinerary with buttons that move days and stops. */
function OrderEditor({ draftDays, flatStops, onDone, stepDay, stepStop }) {
    const listRef = useRef(null);
    const headingRef = useRef(null);
    useEffect(() => headingRef.current.focus({ preventScroll: true }), []);
    const movedRef = useRef(null);
    const [movedId, setMovedId] = useState('');
    const [announcement, setAnnouncement] = useState('');

    const move = (id, step, change) => {
        movedRef.current = { id, step };
        setMovedId(id);
        change();
    };

    // The row may have been drawn anew in another day, so the pressed button gets the focus back.
    useEffect(() => {
        if (!movedRef.current) return;
        const { id, step } = movedRef.current;
        movedRef.current = null;
        const find = (direction) => listRef.current.querySelector(`[data-move="${id}:${direction}"]:not([disabled])`);
        const target = find(step) || find(-step);
        target?.focus({ preventScroll: true });
        target?.scrollIntoView({ block: 'nearest' });

        const [type, itemId] = id.split(':');
        if (type === 'day') {
            const index = draftDays.findIndex(day => String(day.id) === itemId);
            setAnnouncement(`${draftDays[index].title || 'The day'} is now day ${index + 1} of ${draftDays.length}.`);
            return;
        }
        const day = draftDays.find(({ stops = [] }) => stops.some(stop => String(stop.id) === itemId));
        const index = day.stops.findIndex(stop => String(stop.id) === itemId);
        setAnnouncement(`${day.stops[index].title || 'The stop'} is now stop ${index + 1} of day ${draftDays.indexOf(day) + 1}.`);
    }, [draftDays]);

    return (
        <div ref={listRef}>
            <div className="sticky -top-4 z-10 -mx-4 -mt-4 mb-3 flex items-center justify-between gap-3 border-b border-slate-200 bg-white py-2 pl-4 pr-3 md:-top-5 md:-mx-5 md:-mt-5 md:pl-5">
                <h2 ref={headingRef} data-view-heading tabIndex={-1} className="text-base font-bold text-slate-900 outline-none">Change the order</h2>
                <button type="button" onClick={onDone} className={primaryButton} data-order-done>Done</button>
            </div>
            <p className="my-3 text-sm leading-6 text-slate-600">
                A day takes its stops and its date with it. Where stops become neighbours, the map joins them with a straight line.
            </p>
            <p role="status" className="sr-only">{announcement}</p>
            <ol className="space-y-4">
                {draftDays.map((day, dayIndex) => (
                    <li key={day.id}>
                        <div className={`flex items-center gap-2 rounded-lg py-1 pl-3 pr-1 ${movedId === `day:${day.id}` ? 'bg-indigo-100' : 'bg-slate-100'}`}>
                            <span className="min-w-0 flex-1 text-sm font-bold text-slate-900">
                                {getDayName(day, dayIndex)}
                                {formatDayDate(day) && <span className="font-normal text-slate-600">{`, ${formatDayDate(day)}`}</span>}
                            </span>
                            <MoveButtons
                                id={`day:${day.id}`}
                                name={getDayName(day, dayIndex)}
                                isFirst={dayIndex === 0}
                                isLast={dayIndex === draftDays.length - 1}
                                onMove={step => move(`day:${day.id}`, step, () => stepDay(day.id, step))}
                            />
                        </div>
                        <ol>
                            {flatStops.filter(({ dayId }) => dayId === day.id).map((stop, stopIndex, stops) => (
                                <li key={stop.id} className={`flex items-center gap-3 border-b border-slate-200 py-1 pl-3 pr-1 ${movedId === `stop:${stop.id}` ? 'bg-indigo-50' : ''}`}>
                                    <StopNumber stop={stop} />
                                    <span className="min-w-0 flex-1 text-sm text-slate-900">{stop.title || 'Stop without a name'}</span>
                                    <MoveButtons
                                        id={`stop:${stop.id}`}
                                        name={stop.title || 'the stop'}
                                        isFirst={dayIndex === 0 && stopIndex === 0}
                                        isLast={dayIndex === draftDays.length - 1 && stopIndex === stops.length - 1}
                                        onMove={step => move(`stop:${stop.id}`, step, () => stepStop(stop.id, step))}
                                    />
                                </li>
                            ))}
                        </ol>
                        {!day.stops?.length && <p className="px-3 py-3 text-sm text-slate-600">No stops</p>}
                    </li>
                ))}
            </ol>
        </div>
    );
}

export default function ItineraryList(props) {
    const {
        addDay,
        addStop,
        collapseAllDays,
        draftDays,
        expandAllDays,
        flatStops,
        generatePendingLines,
        generatingRoute,
        getRouteModes,
        handleDragDrop,
        isDayExpanded,
        openEditor,
        pendingLines,
        routeErrors,
        routeLegs,
        setAllRouteModes,
        toggleDayExpanded
    } = props;
    const [isOrdering, setIsOrdering] = useState(false);
    const orderButtonRef = useRef(null);
    const wasOrderingRef = useRef(false);
    const isAnyDayOpen = draftDays.some(({ id }) => isDayExpanded(id));

    useEffect(() => {
        if (wasOrderingRef.current && !isOrdering) orderButtonRef.current?.focus();
        wasOrderingRef.current = isOrdering;
    }, [isOrdering]);

    if (isOrdering) return <OrderEditor {...props} onDone={() => setIsOrdering(false)} />;

    const renderTravel = (stop, dayId) => {
        const nextStop = flatStops[flatStops.findIndex(({ id }) => id === stop.id) + 1];
        if (!nextStop) return null;
        const legKey = getLegKey(stop, nextStop);
        const leg = routeLegs[legKey];
        const travel = stop.transit_to_next || {};
        const distance = leg?.distance > 0 ? `, ${parseFloat(leg.distance).toFixed(1)} km` : '';

        return (
            <button
                type="button"
                data-row={`leg:${stop.id}`}
                onClick={() => openEditor({ type: 'leg', dayId, stopId: stop.id, nextStopId: nextStop.id, legKey })}
                className="flex min-h-11 w-full items-center gap-3 border-b border-slate-200 bg-slate-50 py-1.5 pl-3 pr-2 text-left transition-colors hover:bg-slate-100"
            >
                <span className="flex w-8 shrink-0 justify-center text-slate-600">
                    <Icon name={travel.enabled ? (TRANSIT_MODES[travel.mode]?.icon || 'arrow-right') : 'plus'} />
                </span>
                <span className="min-w-0 flex-1 text-xs leading-5 text-slate-600">
                    <span className="sr-only">{`Travel to ${nextStop.title || 'the next stop'}: `}</span>
                    <span className="font-bold text-slate-800">{describeTravel(travel)}</span>
                    {dayId !== nextStop.dayId && ` to day ${nextStop.dayNumber}`}
                    <span className="block">
                        {needsGeneration(leg) && <Icon name="triangle-exclamation" className="mr-1 text-amber-700" />}
                        On the map: {describeLine(leg)}{distance}
                    </span>
                </span>
                <Icon name="chevron-right" className="shrink-0 text-slate-500" />
            </button>
        );
    };

    return (
        <div>
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                <h2 data-view-heading tabIndex={-1} className="text-lg font-bold text-slate-900 outline-none">Itinerary</h2>
                <div className="flex flex-wrap gap-2">
                    {draftDays.length > 1 && (
                        <button type="button" onClick={isAnyDayOpen ? collapseAllDays : expandAllDays} className={secondaryButton}>
                            {isAnyDayOpen ? 'Close all days' : 'Open all days'}
                        </button>
                    )}
                    {(draftDays.length > 1 || flatStops.length > 1) && (
                        <button ref={orderButtonRef} type="button" onClick={() => setIsOrdering(true)} className={secondaryButton}>Change order</button>
                    )}
                </div>
            </div>

            {pendingLines.length > 0 && (
                <div className="mb-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
                    <p>{pendingLines.length === 1 ? 'One line on the map is' : `${pendingLines.length} lines on the map are`} not calculated yet. Until then participants see a straight line.</p>
                    <button type="button" onClick={() => !generatingRoute && generatePendingLines()} aria-disabled={generatingRoute} className={`${secondaryButton} mt-2`}>
                        {generatingRoute ? 'Calculating…' : 'Calculate now'}
                    </button>
                </div>
            )}
            <RouteErrors errors={routeErrors} />

            {draftDays.length === 0 && (
                <p className="mb-4 text-sm leading-6 text-slate-600">This tour has no days yet. Add the first day, then its stops.</p>
            )}

            <ol className="space-y-3">
                {draftDays.map((day, dayIndex) => {
                    const isOpen = isDayExpanded(day.id);
                    const stops = flatStops.filter(({ dayId }) => dayId === day.id);
                    const details = [formatDayDate(day), countStops(stops)].filter(Boolean).join(', ');
                    return (
                        <li key={day.id} className="overflow-hidden rounded-xl border border-slate-300 bg-white">
                            <div
                                className="group flex items-center"
                                {...dragSource({ type: 'day', dayId: day.id })}
                                {...dropTarget('bg-indigo-100', event => handleDragDrop(event, day.id, 'start'))}
                            >
                                <button
                                    type="button"
                                    aria-expanded={isOpen}
                                    onClick={() => toggleDayExpanded(day.id)}
                                    className="flex min-h-14 min-w-0 flex-1 items-center gap-3 py-2 pl-3 pr-1 text-left"
                                >
                                    <Icon name={isOpen ? 'chevron-down' : 'chevron-right'} className="shrink-0 text-slate-600" />
                                    <span className="min-w-0">
                                        <span className="block text-sm font-bold leading-snug text-slate-900">{getDayName(day, dayIndex)}</span>
                                        <span className="block text-xs leading-5 text-slate-600">{details}</span>
                                    </span>
                                </button>
                                <Icon name="grip-vertical" className="hidden shrink-0 cursor-grab text-slate-400 opacity-0 group-hover:opacity-100 pointer-fine:block" />
                                <button
                                    type="button"
                                    data-row={`day:${day.id}`}
                                    onClick={() => openEditor({ type: 'day', dayId: day.id })}
                                    className="mr-1 flex min-h-11 shrink-0 items-center rounded-lg px-3 text-sm font-bold text-indigo-700 transition-colors hover:bg-indigo-50"
                                    aria-label={`Edit ${getDayName(day, dayIndex)}`}
                                >
                                    Edit
                                </button>
                            </div>
                            {isOpen && (
                                <div className="border-t border-slate-200">
                                    <ol>
                                        {stops.map(stop => (
                                            <li key={stop.id}>
                                                <div
                                                    className="group relative border-b border-slate-200"
                                                    {...dragSource({ type: 'stop', dayId: day.id, stopId: stop.id })}
                                                    {...dropTarget('bg-indigo-100', event => handleDragDrop(event, day.id, stop.id))}
                                                >
                                                    <button
                                                        type="button"
                                                        data-row={`stop:${stop.id}`}
                                                        onClick={() => openEditor({ type: 'stop', dayId: day.id, stopId: stop.id })}
                                                        className="flex min-h-13 w-full items-center gap-3 py-2 pl-3 pr-2 text-left transition-colors hover:bg-indigo-50"
                                                    >
                                                        <StopNumber stop={stop} />
                                                        <span className="min-w-0 flex-1">
                                                            <span className="block text-sm font-bold leading-snug text-slate-900">{stop.title || 'Stop without a name'}</span>
                                                            <span className="block text-xs leading-5 text-slate-600">
                                                                {formatStopTime(stop.start_time, stop.end_time, stop.time_string)}
                                                                {stop.placeNotSet && <span className="font-bold text-amber-800"> Place not set</span>}
                                                            </span>
                                                        </span>
                                                        <Icon name="grip-vertical" className="hidden shrink-0 cursor-grab text-slate-400 opacity-0 group-hover:opacity-100 pointer-fine:block" />
                                                        <Icon name="chevron-right" className="shrink-0 text-slate-500" />
                                                    </button>
                                                </div>
                                                {renderTravel(stop, day.id)}
                                            </li>
                                        ))}
                                    </ol>
                                    <div className="p-2" {...dropTarget('bg-indigo-100', event => handleDragDrop(event, day.id, 'end'))}>
                                        <button type="button" onClick={() => addStop({}, day.id)} className="flex min-h-11 w-full items-center gap-2 rounded-lg px-3 text-sm font-bold text-indigo-700 transition-colors hover:bg-indigo-50" aria-label={`Add a stop to ${getDayName(day, dayIndex)}`}>
                                            <Icon name="plus" /> Add a stop
                                        </button>
                                    </div>
                                </div>
                            )}
                        </li>
                    );
                })}
            </ol>

            <button type="button" onClick={addDay} className={`${draftDays.length ? secondaryButton : primaryButton} mt-3 w-full`}>
                <Icon name="plus" /> Add a day
            </button>

            {flatStops.length > 1 && (
                <ChoiceField
                    className="mt-8 border-t border-slate-200 pt-5"
                    label="Change all lines on the map"
                    hint="To change a single line, open the row between its two stops."
                    placeholder="Choose a kind of line"
                    options={getRouteModes().filter(({ value }) => value !== 'custom_draw')}
                    onChange={setAllRouteModes}
                />
            )}
        </div>
    );
}
