import React from 'react';
import Icon from '../../Icon';
import { __ } from '../../../i18n';

const TOOLS = [
    ['line', __('Line'), 'shape-line'],
    ['area', __('Area'), 'shape-area'],
    ['rectangle', __('Rectangle'), 'shape-rectangle'],
    ['circle', __('Circle'), 'circle']
];
const SHAPE_TOOLS = [
    ['move', __('Move'), 'shape-move'],
    ['reshape', __('Reshape'), 'shape-points'],
    ['delete', __('Delete'), 'trash']
];

const INSTRUCTIONS = {
    line: __('Tap along the line, point by point.'),
    area: __('Tap the corners of the area, one by one.'),
    rectangle: __('Tap two opposite corners.'),
    circle: __('Tap the middle of the circle, then its edge.'),
    move: __('Drag a shape to its new place.'),
    reshape: __('Drag the points of a shape.'),
    delete: __('Tap a shape to delete it.')
};

const barButton = 'flex min-h-11 items-center justify-center rounded-lg px-3 text-sm font-bold transition-colors';
const plain = `${barButton} border border-slate-300 bg-white text-slate-800 hover:bg-slate-100`;
const main = `${barButton} bg-indigo-600 text-white hover:bg-indigo-700`;

const Bar = ({ children, text }) => (
    <div data-map-bar className="absolute inset-x-3 bottom-10 z-20 mx-auto w-fit max-w-[calc(100%-1.5rem)] rounded-xl bg-white p-2 shadow-xl">
        {text && <p role="status" className="px-1 py-1 text-sm font-bold text-slate-900">{text}</p>}
        {children && <div className={`flex flex-wrap gap-2 ${text ? 'mt-1' : ''}`}>{children}</div>}
    </div>
);

const ToolButton = ({ icon, label, onClick }) => (
    <button type="button" onClick={onClick} className="flex min-h-13 min-w-0 flex-col items-center justify-center gap-1 rounded-lg text-xs tracking-tight font-bold text-slate-800 transition-colors hover:bg-slate-100">
        <Icon name={icon} className="text-lg" />
        {label}
    </button>
);

/** Everything that can be done on the map, in one place and in words. */
export default function CreatorMapBar({
    activeDrawingLeg,
    activeTab,
    drawingRef,
    drawingStatus,
    hasShapes,
    isPlacingStop,
    isWide,
    onAddText,
    onPressMiddle,
    onRetry,
    selection,
    setIsPlacingStop,
    showList,
    tool
}) {
    const startTool = (nextTool) => drawingRef.current?.startTool(nextTool);
    const undo = <button type="button" onClick={() => drawingRef.current?.undoLastPoint()} className={plain}>{__('Undo last point')}</button>;
    const middle = <button type="button" onClick={onPressMiddle} className={plain}>{__('Point in the middle of the map')}</button>;

    if (drawingStatus === 'failed') {
        return (
            <Bar text={__('The drawing tools could not be loaded. What you have drawn before is still there.')}>
                <button type="button" onClick={onRetry} className={main}>{__('Try again')}</button>
                {activeDrawingLeg && <button type="button" onClick={showList} className={plain}>{__('Cancel')}</button>}
            </Bar>
        );
    }

    if (activeDrawingLeg) {
        const isLine = tool === 'line';
        return (
            <Bar text={tool ? (isLine ? __('Tap along the route, point by point.') : __('Drag the points of the line.')) : __('The drawing tools are loading…')}>
                {isLine && middle}
                {isLine && undo}
                {tool === 'reshape' && <button type="button" onClick={() => drawingRef.current?.startAgain()} className={plain}>{__('Draw it again')}</button>}
                <button type="button" onClick={showList} className={main}>{__('Finish drawing')}</button>
            </Bar>
        );
    }

    if (activeTab === 'annotations') {
        if (drawingStatus !== 'ready') return <Bar text={__('The drawing tools are loading…')} />;
        if (tool) {
            const hasPoints = tool === 'line' || tool === 'area';
            return (
                <Bar text={INSTRUCTIONS[tool]}>
                    {(hasPoints || tool === 'rectangle' || tool === 'circle') && middle}
                    {hasPoints && undo}
                    <button type="button" onClick={() => startTool(null)} className={main}>{hasPoints ? __('Finish') : __('Done')}</button>
                </Bar>
            );
        }
        return (
            <Bar>
                <div className={`grid w-88 max-w-full ${hasShapes ? 'grid-cols-4' : 'grid-cols-5'}`}>
                    <ToolButton label={__('Text')} icon="shape-text" onClick={onAddText} />
                    {[...TOOLS, ...(hasShapes ? SHAPE_TOOLS : [])].map(([id, label, icon]) => (
                        <ToolButton key={id} label={label} icon={icon} onClick={() => startTool(id)} />
                    ))}
                </div>
            </Bar>
        );
    }

    if (activeTab === 'stops') {
        if (selection) return selection.type === 'stop' ? <Bar text={__('Drag its pin to change the place of the stop.')} /> : null;
        return isPlacingStop ? (
            <Bar text={__('Tap the place of the new stop.')}>
                <button type="button" onClick={onPressMiddle} className={plain}>{__('Put it in the middle of the map')}</button>
                <button type="button" onClick={() => setIsPlacingStop(false)} className={plain}>{__('Cancel')}</button>
            </Bar>
        ) : (
            <Bar>
                <button type="button" onClick={() => setIsPlacingStop(true)} className={main}>
                    <Icon name="plus" className="mr-2" /> {__('Add a stop')}
                </button>
            </Bar>
        );
    }

    return isWide && activeTab === 'media' ? <Bar text={__('Drop photos here.')} /> : null;
}
