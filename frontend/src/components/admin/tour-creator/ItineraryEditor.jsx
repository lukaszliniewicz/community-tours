import React from 'react';
import DayEditor from './DayEditor';
import ItineraryList from './ItineraryList';
import RouteEditor from './RouteEditor';
import StopEditor from './StopEditor';

export default function ItineraryEditor(props) {
    const { activeTab, flatStops, selectedDay, selectedStop, selection } = props;
    if (activeTab !== 'stops') return null;

    if (selection?.type === 'day' && selectedDay) return <DayEditor {...props} />;
    if (selection?.type === 'stop' && selectedStop) return <StopEditor {...props} />;
    if (selection?.type === 'leg') {
        const [from, to] = [selection.stopId, selection.nextStopId].map(id => flatStops.find(stop => stop.id === id));
        if (from && to) return <RouteEditor {...props} from={from} to={to} />;
    }

    return <ItineraryList {...props} />;
}
