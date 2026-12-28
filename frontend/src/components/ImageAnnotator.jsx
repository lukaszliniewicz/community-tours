import React, { useEffect, useRef, useState } from 'react';
import { useToast } from '../context/ToastContext';
import { useModalBackNavigation } from '../hooks/useModalBackNavigation';
import {
    MAX_ELEMENTS,
    commit,
    createHistory,
    limitBytes,
    prepareForSave,
    preview,
    simplifyPath,
    translatePath,
    undo,
} from '../features/annotator/annotationModel';
import { useDialog } from './ui/useDialog';
import { getAnnotationElements, renderAnnotationElement } from './AnnotationOverlay';
import Icon from './Icon';
import { __, sprintf } from '../i18n';

const createElementId = () => `ann_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;

function getViewBoxParts(viewBox) {
    const parts = String(viewBox || '0 0 1000 1000').split(/\s+/).map(Number);
    return { x: parts[0] || 0, y: parts[1] || 0, w: parts[2] || 1000, h: parts[3] || 1000 };
}

function moveElement(el, dx, dy) {
    if (el.type === 'path') return { ...el, d: translatePath(el.d, dx, dy) };
    if (el.type === 'rect' || el.type === 'textbox') return { ...el, x: Number(el.x) + dx, y: Number(el.y) + dy };
    if (el.type === 'circle') return { ...el, cx: Number(el.cx) + dx, cy: Number(el.cy) + dy };
    if (el.type === 'arrow') return { ...el, x1: Number(el.x1) + dx, y1: Number(el.y1) + dy, x2: Number(el.x2) + dx, y2: Number(el.y2) + dy };
    if (el.type === 'arrowText') {
        return {
            ...el,
            x1: Number(el.x1) + dx,
            y1: Number(el.y1) + dy,
            x2: Number(el.x2) + dx,
            y2: Number(el.y2) + dy,
            boxX: Number(el.boxX ?? el.x ?? el.x2) + dx,
            boxY: Number(el.boxY ?? el.y ?? el.y2) + dy
        };
    }
    if (el.type === 'text') return { ...el, x: Number(el.x) + dx, y: Number(el.y) + dy };
    return el;
}

function resizeRectLike(el, pt, handle) {
    const minSize = 28;
    let x = Number(el.x);
    let y = Number(el.y);
    let w = Number(el.w);
    let h = Number(el.h);
    const right = x + w;
    const bottom = y + h;

    if (handle.includes('n')) {
        y = Math.min(pt.y, bottom - minSize);
        h = bottom - y;
    }
    if (handle.includes('s')) h = Math.max(minSize, pt.y - y);
    if (handle.includes('w')) {
        x = Math.min(pt.x, right - minSize);
        w = right - x;
    }
    if (handle.includes('e')) w = Math.max(minSize, pt.x - x);

    return { ...el, x, y, w, h };
}

function resizeTextBox(el, pt, handle) {
    const resized = resizeRectLike(el, pt, handle);
    const oldArea = Math.max(1, Number(el.w || 1) * Number(el.h || 1));
    const newArea = Math.max(1, Number(resized.w || 1) * Number(resized.h || 1));
    const oldSize = Number(el.fontSize) || 36;
    const scale = Math.sqrt(newArea / oldArea);
    return {
        ...resized,
        fontSize: Math.max(10, Math.min(96, Math.round(oldSize * scale)))
    };
}

function resizeElement(el, pt, handle) {
    if (el.type === 'rect') return resizeRectLike(el, pt, handle);
    if (el.type === 'textbox') return resizeTextBox(el, pt, handle);
    if (el.type === 'circle') return { ...el, r: Math.max(8, Math.hypot(pt.x - Number(el.cx), pt.y - Number(el.cy))) };
    if (el.type === 'arrow') {
        if (handle === 'start') return { ...el, x1: pt.x, y1: pt.y };
        if (handle === 'end') return { ...el, x2: pt.x, y2: pt.y };
    }
    if (el.type === 'arrowText') {
        if (handle === 'start') return { ...el, x1: pt.x, y1: pt.y };
        if (handle === 'end') return { ...el, x2: pt.x, y2: pt.y };
        if (['nw', 'ne', 'sw', 'se'].includes(handle)) {
            const box = resizeTextBox({
                ...el,
                x: Number(el.boxX ?? el.x ?? el.x2),
                y: Number(el.boxY ?? el.y ?? el.y2),
                w: Number(el.boxW ?? el.w ?? 260),
                h: Number(el.boxH ?? el.h ?? 110)
            }, pt, handle);
            return {
                ...el,
                boxX: box.x,
                boxY: box.y,
                boxW: box.w,
                boxH: box.h,
                fontSize: box.fontSize
            };
        }
    }
    return el;
}

function pathBounds(d = '') {
    const points = [...String(d).matchAll(/(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)/g)].map(match => ({ x: Number(match[1]), y: Number(match[2]) }));
    if (!points.length) return null;
    const xs = points.map(p => p.x);
    const ys = points.map(p => p.y);
    return { x: Math.min(...xs), y: Math.min(...ys), w: Math.max(...xs) - Math.min(...xs), h: Math.max(...ys) - Math.min(...ys) };
}

function elementBounds(el) {
    if (el.type === 'rect' || el.type === 'textbox') return { x: Number(el.x), y: Number(el.y), w: Number(el.w), h: Number(el.h) };
    if (el.type === 'circle') return { x: Number(el.cx) - Number(el.r), y: Number(el.cy) - Number(el.r), w: Number(el.r) * 2, h: Number(el.r) * 2 };
    if (el.type === 'arrow' || el.type === 'arrowText') {
        const x = Math.min(Number(el.x1), Number(el.x2));
        const y = Math.min(Number(el.y1), Number(el.y2));
        const lineBounds = { x, y, w: Math.abs(Number(el.x2) - Number(el.x1)), h: Math.abs(Number(el.y2) - Number(el.y1)) };
        if (el.type === 'arrow') return lineBounds;
        const box = getTextBoxMetrics(el);
        const left = Math.min(lineBounds.x, box.x);
        const top = Math.min(lineBounds.y, box.y);
        const right = Math.max(lineBounds.x + lineBounds.w, box.x + box.w);
        const bottom = Math.max(lineBounds.y + lineBounds.h, box.y + box.h);
        return { x: left, y: top, w: right - left, h: bottom - top };
    }
    if (el.type === 'path') return pathBounds(el.d);
    if (el.type === 'text') return { x: Number(el.x), y: Number(el.y) - Number(el.fontSize || 36), w: String(el.text || '').length * Number(el.fontSize || 36) * 0.55, h: Number(el.fontSize || 36) * 1.25 };
    return null;
}

function getTextBoxMetrics(el) {
    if (el?.type === 'arrowText') {
        return {
            x: Number(el.boxX ?? el.x ?? el.x2 ?? 0),
            y: Number(el.boxY ?? el.y ?? el.y2 ?? 0),
            w: Number(el.boxW ?? el.w ?? 260),
            h: Number(el.boxH ?? el.h ?? 110)
        };
    }
    return {
        x: Number(el?.x ?? 0),
        y: Number(el?.y ?? 0),
        w: Number(el?.w ?? 260),
        h: Number(el?.h ?? 110)
    };
}

const COLOURS = [
    ['#ef4444', __('Red')], ['#f59e0b', __('Amber')], ['#10b981', __('Green')],
    ['#3b82f6', __('Blue')], ['#ffffff', __('White')], ['#000000', __('Black')],
];
const SIZES = [
    { w: 3, label: __('Thin'), lineLabel: __('Thin line') },
    { w: 6, label: __('Medium'), lineLabel: __('Medium line') },
    { w: 12, label: __('Thick'), lineLabel: __('Thick line') },
];
const TOOLS = [
    ['select', 'arrow-pointer', __('Select and move')],
    ['draw', 'pen', __('Freehand')],
    ['arrow', 'arrow-right-long', __('Arrow')],
    ['arrowText', 'comment-dots', __('Arrow with text')],
    ['rect', 'square', __('Rectangle')],
    ['circle', 'circle', __('Circle')],
    ['text', 'font', __('Text box')],
];
// Pointer travel, in screen pixels, below which a press is a tap and not a drag.
const TAP_SLOP = 6;

const isTextElement = (el) => el?.type === 'textbox' || el?.type === 'arrowText';
const barButton = 'flex h-11 w-11 shrink-0 items-center justify-center rounded-full transition-colors sm:h-9 sm:w-9';
const toolClass = (active) => `${barButton} ${active ? 'bg-indigo-600 text-white' : 'text-white/70 hover:bg-slate-700 hover:text-white'}`;

export default function ImageAnnotator({ imageUrl, initialAnnotations, onSave, onCancel }) {
    const rootRef = useRef(null);
    const svgRef = useRef(null);
    const interactionRef = useRef(null);
    const askingRef = useRef(false);
    const { addToast, confirmAction } = useToast();
    const [viewBox, setViewBox] = useState(initialAnnotations?.viewBox || '0 0 1000 1000');
    const [imageState, setImageState] = useState('loading');
    const [history, setHistory] = useState(() => createHistory(getAnnotationElements(initialAnnotations).map(el => ({ id: el.id || createElementId(), ...el, shadow: el.shadow !== false }))));
    const [initialElements] = useState(() => JSON.stringify(history.present));
    const [currentElement, setCurrentElement] = useState(null);
    const [selectedId, setSelectedId] = useState(null);
    const [editing, setEditing] = useState(null);
    const [tool, setTool] = useState('draw');
    const [color, setColor] = useState('#ef4444');
    const [strokeWidth, setStrokeWidth] = useState(6);
    const [shadow, setShadow] = useState(true);
    // viewBox units per screen pixel, so that handles stay finger-sized.
    const [unit, setUnit] = useState(1);
    const [backArmed, setBackArmed] = useState(true);

    const elements = history.present;
    const selected = elements.find(el => el.id === selectedId) || null;
    const viewBoxParts = getViewBoxParts(viewBox);
    const canDraw = imageState === 'ready' || Boolean(initialAnnotations?.viewBox);

    useEffect(() => {
        const svg = svgRef.current;
        if (!svg) return undefined;
        const measure = () => {
            const scale = svg.getScreenCTM()?.a;
            if (scale) setUnit(1 / scale);
        };
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(svg);
        return () => observer.disconnect();
    }, [viewBox]);

    const requestClose = async () => {
        if (JSON.stringify(elements) === initialElements) {
            onCancel();
            return;
        }
        if (askingRef.current) return;
        askingRef.current = true;
        const discard = await confirmAction(__('Your changes to this drawing have not been saved. Discard them?'), __('Discard changes'), __('Discard'), __('Keep drawing'));
        askingRef.current = false;
        if (discard) onCancel();
    };

    // Back uses up the history entry, so take a new one while still open.
    useModalBackNavigation(backArmed, () => {
        setBackArmed(false);
        requestClose();
    });
    useEffect(() => {
        if (!backArmed) setBackArmed(true);
    }, [backArmed]);

    const change = (next) => setHistory(h => commit(h, next(h.present)));
    const changeSelected = (patch) => {
        if (!selected) return;
        change(list => list.map(el => (el.id === selectedId ? { ...el, ...patch(el) } : el)));
    };

    const deleteSelected = () => {
        change(list => list.filter(el => el.id !== selectedId));
        setSelectedId(null);
    };
    const clearAll = () => {
        change(() => []);
        setSelectedId(null);
    };
    const undoLast = () => {
        setHistory(undo);
        setSelectedId(null);
    };

    useDialog(rootRef, requestClose, {
        onKeyDown: (event, target) => {
            if (target.closest?.('textarea, input') || editing) return;
            if ((event.key === 'Delete' || event.key === 'Backspace') && selected) {
                event.preventDefault();
                deleteSelected();
            } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'z') {
                event.preventDefault();
                undoLast();
            }
        },
    });

    const handleImageLoad = (e) => {
        setImageState('ready');
        if (!initialAnnotations?.viewBox) {
            setViewBox(`0 0 ${e.target.naturalWidth} ${e.target.naturalHeight}`);
        }
    };

    const getSVGPoint = (e) => {
        const svg = svgRef.current;
        if (!svg) return { x: 0, y: 0 };
        const pt = svg.createSVGPoint();
        pt.x = e.clientX;
        pt.y = e.clientY;
        return pt.matrixTransform(svg.getScreenCTM().inverse());
    };

    const startDrawing = (e) => {
        if (editing || !canDraw || !e.isPrimary || (e.button !== undefined && e.button !== 0)) return;
        e.preventDefault();

        if (tool === 'select') {
            setSelectedId(null);
            return;
        }
        if (elements.length >= MAX_ELEMENTS) {
            addToast(sprintf(__('A photo can hold %s annotations. Delete some to add more.'), MAX_ELEMENTS), 'error');
            return;
        }

        svgRef.current?.setPointerCapture?.(e.pointerId);
        const pt = getSVGPoint(e);
        const baseElement = { id: createElementId(), color, strokeWidth, shadow };

        if (tool === 'draw') {
            setCurrentElement({ ...baseElement, type: 'path', d: `M ${pt.x} ${pt.y}` });
        } else if (tool === 'rect') {
            setCurrentElement({ ...baseElement, type: 'rect', x: pt.x, y: pt.y, w: 0, h: 0, startX: pt.x, startY: pt.y });
        } else if (tool === 'circle') {
            setCurrentElement({ ...baseElement, type: 'circle', cx: pt.x, cy: pt.y, r: 0 });
        } else if (tool === 'arrow') {
            setCurrentElement({ ...baseElement, type: 'arrow', x1: pt.x, y1: pt.y, x2: pt.x, y2: pt.y });
        } else if (tool === 'arrowText') {
            setCurrentElement({ ...baseElement, type: 'arrowText', x1: pt.x, y1: pt.y, x2: pt.x, y2: pt.y, text: '', fontSize: strokeWidth * 7, backgroundColor: 'rgba(15, 23, 42, 0.72)', padding: 12 });
        } else if (tool === 'text') {
            setCurrentElement({ ...baseElement, type: 'textbox', x: pt.x, y: pt.y, w: 0, h: 0, startX: pt.x, startY: pt.y, text: '', fontSize: strokeWidth * 8, backgroundColor: 'rgba(15, 23, 42, 0.72)', padding: 12 });
        }
    };

    const draw = (e) => {
        if (editing || !e.isPrimary) return;
        const interaction = interactionRef.current;

        if (interaction) {
            e.preventDefault();
            const { screen, start, original, before, mode, handle } = interaction;
            if (!interaction.moved && Math.hypot(e.clientX - screen.x, e.clientY - screen.y) < TAP_SLOP) return;
            interaction.moved = true;
            const pt = getSVGPoint(e);
            const next = mode === 'move'
                ? moveElement(original, pt.x - start.x, pt.y - start.y)
                : resizeElement(original, pt, handle);
            setHistory(h => preview(h, before.map(el => (el.id === original.id ? next : el))));
            return;
        }

        if (!currentElement) return;
        e.preventDefault();
        const pt = getSVGPoint(e);

        if (currentElement.type === 'path') {
            const parts = currentElement.d.split(' ');
            const lastX = parseFloat(parts[parts.length - 2]);
            const lastY = parseFloat(parts[parts.length - 1]);
            if (Math.hypot(pt.x - lastX, pt.y - lastY) > 2 * unit) {
                setCurrentElement(prev => ({ ...prev, d: `${prev.d} L ${pt.x} ${pt.y}` }));
            }
        } else if (currentElement.type === 'rect' || currentElement.type === 'textbox') {
            const x = Math.min(pt.x, currentElement.startX);
            const y = Math.min(pt.y, currentElement.startY);
            const w = Math.abs(pt.x - currentElement.startX);
            const h = Math.abs(pt.y - currentElement.startY);
            setCurrentElement(prev => ({ ...prev, x, y, w, h }));
        } else if (currentElement.type === 'circle') {
            setCurrentElement(prev => ({ ...prev, r: Math.hypot(pt.x - prev.cx, pt.y - prev.cy) }));
        } else if (currentElement.type === 'arrow' || currentElement.type === 'arrowText') {
            setCurrentElement(prev => ({ ...prev, x2: pt.x, y2: pt.y }));
        }
    };

    // One undo step per edit, so remember what was there when it began.
    const startEditing = (id, before, isNew = false) => {
        setSelectedId(id);
        setEditing({ id, before, isNew });
    };

    const endDrawing = (e) => {
        if (e?.isPrimary === false) return;
        svgRef.current?.releasePointerCapture?.(e?.pointerId);

        const interaction = interactionRef.current;
        if (interaction) {
            interactionRef.current = null;
            if (interaction.moved) {
                setHistory(h => commit(h, h.present, interaction.before));
            } else if (interaction.wasSelected && interaction.mode === 'move' && isTextElement(interaction.original)) {
                startEditing(interaction.original.id, interaction.before);
            }
            return;
        }

        if (!currentElement) return;
        const nextElement = { ...currentElement };
        delete nextElement.startX;
        delete nextElement.startY;
        setCurrentElement(null);

        if (nextElement.type === 'path') {
            if (!nextElement.d.includes(' L ')) return;
            nextElement.d = simplifyPath(nextElement.d, unit);
        }
        if (nextElement.type === 'circle' && nextElement.r < 8) return;
        if ((nextElement.type === 'arrow' || nextElement.type === 'arrowText') && Math.hypot(nextElement.x2 - nextElement.x1, nextElement.y2 - nextElement.y1) < 12) return;
        if (nextElement.type === 'rect' && (nextElement.w < 8 || nextElement.h < 8)) return;

        if (nextElement.type === 'textbox') {
            if (nextElement.w < 32) nextElement.w = 280;
            if (nextElement.h < 32) nextElement.h = 120;
        }

        if (nextElement.type === 'arrowText') {
            const boxW = Math.min(340, Math.max(220, viewBoxParts.w * 0.28));
            const boxH = Math.min(140, Math.max(90, viewBoxParts.h * 0.12));
            const offset = Math.max(16, strokeWidth * 5);
            const rightSide = Number(nextElement.x2) >= Number(nextElement.x1);
            const rawX = rightSide ? Number(nextElement.x2) + offset : Number(nextElement.x2) - boxW - offset;
            const rawY = Number(nextElement.y2) - (boxH / 2);
            nextElement.boxX = Math.min(viewBoxParts.x + viewBoxParts.w - boxW, Math.max(viewBoxParts.x, rawX));
            nextElement.boxY = Math.min(viewBoxParts.y + viewBoxParts.h - boxH, Math.max(viewBoxParts.y, rawY));
            nextElement.boxW = boxW;
            nextElement.boxH = boxH;
        }

        change(list => [...list, nextElement]);
        setSelectedId(nextElement.id);
        setTool('select');

        if (isTextElement(nextElement)) {
            setTimeout(() => startEditing(nextElement.id, null, true), 0);
        }
    };

    const startInteraction = (e, el, mode, handle) => {
        if ((mode === 'move' && tool !== 'select') || editing || !e.isPrimary) return;
        e.preventDefault();
        e.stopPropagation();
        svgRef.current?.setPointerCapture?.(e.pointerId);
        interactionRef.current = {
            mode,
            handle,
            moved: false,
            wasSelected: selectedId === el.id,
            screen: { x: e.clientX, y: e.clientY },
            start: getSVGPoint(e),
            original: el,
            before: elements,
        };
        setSelectedId(el.id);
        setColor(el.color || color);
        setStrokeWidth(Number(el.strokeWidth) || strokeWidth);
        setShadow(el.shadow !== false);
    };

    const applyColor = (next) => {
        setColor(next);
        changeSelected(() => ({ color: next }));
    };
    const applyStrokeWidth = (next) => {
        setStrokeWidth(next);
        changeSelected(el => ({
            strokeWidth: next,
            ...(isTextElement(el) ? { fontSize: next * (el.type === 'textbox' ? 8 : 7) } : {}),
        }));
    };
    const applyShadow = (next) => {
        setShadow(next);
        changeSelected(() => ({ shadow: next }));
    };

    const editingElement = editing ? elements.find(el => el.id === editing.id) : null;

    const updateEditingText = (value) => {
        setHistory(h => preview(h, h.present.map(el => (el.id === editing.id ? { ...el, text: limitBytes(value) } : el))));
    };

    const finishEditingText = () => {
        if (!editing) return;
        const { id, before, isNew } = editing;
        setEditing(null);
        setHistory((h) => {
            const next = h.present.filter(el => el.id !== id || String(el.text || '').trim());
            // A new box left empty was never there.
            if (isNew && next.length < h.present.length) return undo(h);
            if (!before || JSON.stringify(next) === JSON.stringify(before)) return preview(h, next);
            return commit(h, next, before);
        });
    };

    const save = () => {
        const annotations = prepareForSave(viewBox, elements.filter(el => el.type !== 'textbox' || String(el.text || '').trim()));
        if (!annotations) {
            addToast(__('This drawing is too large to save. Delete part of it and save again.'), 'error');
            return;
        }
        onSave(annotations);
    };

    const renderHandle = (el, handle, x, y, round = false) => {
        const size = 14 * unit;
        const look = { className: 'fill-white stroke-indigo-600 drop-shadow-sm', strokeWidth: 2.5 * unit };
        return (
            <g key={handle} className="cursor-pointer" onPointerDown={(e) => startInteraction(e, el, 'resize', handle)}>
                <circle cx={x} cy={y} r={22 * unit} fill="transparent" />
                {round
                    ? <circle cx={x} cy={y} r={size * 0.65} {...look} />
                    : <rect x={x - size / 2} y={y - size / 2} width={size} height={size} rx={size * 0.2} {...look} />}
            </g>
        );
    };

    const renderSelection = (el) => {
        const bounds = elementBounds(el);
        if (!bounds) return null;
        const outline = {
            fill: 'none',
            stroke: '#6366f1',
            strokeWidth: 2 * unit,
            strokeDasharray: `${8 * unit} ${5 * unit}`,
            pointerEvents: 'none',
        };
        const corners = ({ x, y, w, h }) => [['nw', x, y], ['ne', x + w, y], ['sw', x, y + h], ['se', x + w, y + h]];

        if (el.type === 'arrow' || el.type === 'arrowText') {
            const box = getTextBoxMetrics(el);
            return (
                <g>
                    {el.type === 'arrowText' && <rect x={box.x} y={box.y} width={box.w} height={box.h} {...outline} />}
                    {renderHandle(el, 'start', Number(el.x1), Number(el.y1), true)}
                    {renderHandle(el, 'end', Number(el.x2), Number(el.y2), true)}
                    {el.type === 'arrowText' && corners(box).map(([handle, x, y]) => renderHandle(el, handle, x, y))}
                </g>
            );
        }

        if (el.type === 'circle') {
            return (
                <g>
                    <circle cx={el.cx} cy={el.cy} r={el.r} {...outline} />
                    {renderHandle(el, 'radius', Number(el.cx) + Number(el.r), Number(el.cy), true)}
                </g>
            );
        }

        return (
            <g>
                <rect x={bounds.x} y={bounds.y} width={bounds.w} height={bounds.h} {...outline} />
                {(el.type === 'rect' || el.type === 'textbox') && corners(bounds).map(([handle, x, y]) => renderHandle(el, handle, x, y))}
            </g>
        );
    };

    // Thin lines are hard to hit, so select mode adds a wide invisible stroke.
    const renderHitArea = (el) => {
        const hit = { fill: 'none', stroke: 'transparent', strokeWidth: 24 * unit, pointerEvents: 'stroke' };
        if (el.type === 'path') return <path d={el.d} {...hit} />;
        if (el.type === 'circle') return <circle cx={el.cx} cy={el.cy} r={el.r} {...hit} />;
        if (el.type === 'rect') return <rect x={el.x} y={el.y} width={el.w} height={el.h} {...hit} />;
        if (el.type === 'arrow' || el.type === 'arrowText') return <line x1={el.x1} y1={el.y1} x2={el.x2} y2={el.y2} {...hit} />;
        return null;
    };

    const editingBox = editingElement ? getTextBoxMetrics(editingElement) : null;
    let hint = __('Draw on the photo. Switch to Select to adjust what you have drawn.');
    if (imageState === 'failed') hint = __('The photo could not be loaded. Close and try again.');
    else if (!canDraw) hint = __('Loading photo...');
    else if (tool === 'select') hint = isTextElement(selected) ? __('Drag to move. Tap the text again to edit it.') : __('Tap a shape to select it, then drag to move or resize.');
    else if (tool === 'text') hint = __('Drag to draw a text box, then type.');
    else if (tool === 'arrowText') hint = __('Drag an arrow, then type in the attached text box.');

    return (
        <div ref={rootRef} role="dialog" aria-modal="true" aria-label={__('Draw on the photo')} tabIndex={-1} className="fixed inset-0 z-[1000020] bg-black flex flex-col touch-none select-none outline-none">
            <div className="bg-slate-900 text-white p-2 sm:p-3 flex flex-wrap justify-between items-center z-10 shrink-0 gap-2">
                <button type="button" onClick={requestClose} className={`${barButton} text-white/70 hover:text-white`} aria-label={__('Close without saving')} title={__('Close')}><Icon name="xmark" className="text-2xl" /></button>

                <div className="order-3 flex w-full flex-wrap items-center justify-center gap-x-3 gap-y-1 rounded-3xl bg-slate-800 px-2 py-1 xl:order-2 xl:w-auto xl:px-4">
                    <div className="flex">
                        {TOOLS.map(([value, icon, label]) => (
                            <button type="button" key={value} onClick={() => setTool(value)} className={toolClass(tool === value)} title={label} aria-label={label} aria-pressed={tool === value}><Icon name={icon} /></button>
                        ))}
                        {isTextElement(selected) && (
                            <button type="button" onClick={() => startEditing(selected.id, elements)} className={toolClass(false)} title={__('Edit text')} aria-label={__('Edit text')}><Icon name="pen-to-square" /></button>
                        )}
                    </div>
                    <div className="flex">
                        {COLOURS.map(([value, name]) => (
                            <button type="button" key={value} onClick={() => applyColor(value)} className={barButton} title={name} aria-label={name} aria-pressed={color === value}>
                                <span className={`h-6 w-6 rounded-full border-2 transition-transform ${color === value ? 'scale-125 border-white shadow-[0_0_10px_rgba(255,255,255,0.5)]' : 'border-transparent'}`} style={{ backgroundColor: value }} />
                            </button>
                        ))}
                    </div>
                    <div className="flex">
                        {SIZES.map(size => (
                            <button type="button" key={size.w} onClick={() => applyStrokeWidth(size.w)} className={`${barButton} ${strokeWidth === size.w ? 'bg-slate-700' : 'hover:bg-slate-700/60'}`} title={size.label} aria-label={size.lineLabel} aria-pressed={strokeWidth === size.w}>
                                <span className="bg-white rounded-full" style={{ width: size.w, height: size.w }} />
                            </button>
                        ))}
                        <button type="button" onClick={() => applyShadow(!shadow)} className={toolClass(shadow)} title={__('Shadow')} aria-label={__('Shadow')} aria-pressed={shadow}><Icon name="layer-group" /></button>
                    </div>
                </div>

                <div className="order-2 flex items-center gap-1 sm:gap-2 xl:order-3">
                    <button type="button" onClick={undoLast} disabled={!history.past.length} className={`${barButton} text-white/70 hover:text-white disabled:opacity-30`} title={__('Undo')} aria-label={__('Undo')}><Icon name="rotate-left" /></button>
                    <button type="button" onClick={selected ? deleteSelected : clearAll} disabled={!elements.length} className={`${barButton} text-white/70 hover:text-white disabled:opacity-30`} title={selected ? __('Delete selected') : __('Clear all')} aria-label={selected ? __('Delete selected') : __('Clear all')}><Icon name="trash" /></button>
                    <button type="button" onClick={save} className="min-h-11 bg-indigo-600 hover:bg-indigo-500 text-white px-4 py-1.5 rounded-full font-bold transition-colors">{__('Save')}</button>
                </div>
            </div>

            <div className="flex-1 relative flex items-center justify-center bg-black overflow-hidden">
                <img
                    src={imageUrl}
                    onLoad={handleImageLoad}
                    onError={() => setImageState('failed')}
                    className="absolute inset-0 w-full h-full object-contain pointer-events-none"
                    alt={__('The photo you are drawing on')}
                />

                <svg
                    ref={svgRef}
                    viewBox={viewBox}
                    preserveAspectRatio="xMidYMid meet"
                    className={`absolute inset-0 w-full h-full ${tool === 'select' ? 'cursor-default' : 'cursor-crosshair'}`}
                    onPointerDown={startDrawing}
                    onPointerMove={draw}
                    onPointerUp={endDrawing}
                    onPointerCancel={endDrawing}
                    onPointerLeave={endDrawing}
                >
                    {elements.map((el, i) => (
                        <g key={el.id || i} onPointerDown={(e) => startInteraction(e, el, 'move')} style={{ cursor: tool === 'select' ? 'move' : 'crosshair' }}>
                            {renderAnnotationElement(el, el.id || i, { markerPrefix: 'ct-editor' })}
                            {tool === 'select' && renderHitArea(el)}
                        </g>
                    ))}
                    {selected && !editing && renderSelection(selected)}
                    {currentElement && renderAnnotationElement(currentElement.type === 'arrowText' ? { ...currentElement, type: 'arrow' } : currentElement, 'current', { markerPrefix: 'ct-editor-current' })}
                    {isTextElement(editingElement) && (
                        <foreignObject x={editingBox.x} y={editingBox.y} width={editingBox.w} height={editingBox.h} style={{ overflow: 'visible' }}>
                            <textarea
                                autoFocus
                                aria-label={__('Text on the photo')}
                                value={editingElement.text || ''}
                                placeholder={__('Type here...')}
                                onPointerDown={(e) => e.stopPropagation()}
                                onClick={(e) => e.stopPropagation()}
                                onChange={(e) => updateEditingText(e.target.value)}
                                onBlur={finishEditingText}
                                onKeyDown={(e) => {
                                    if (e.key === 'Escape' || (e.key === 'Enter' && (e.metaKey || e.ctrlKey))) {
                                        e.preventDefault();
                                        e.currentTarget.blur();
                                    }
                                }}
                                style={{
                                    width: '100%',
                                    height: '100%',
                                    boxSizing: 'border-box',
                                    resize: 'none',
                                    color: editingElement.color || color,
                                    fontSize: `${editingElement.fontSize || strokeWidth * 8}px`,
                                    lineHeight: 1.2,
                                    fontWeight: 800,
                                    padding: `${editingElement.padding || 12}px`,
                                    border: `3px solid ${editingElement.color || color}`,
                                    borderRadius: '12px',
                                    background: editingElement.backgroundColor || 'rgba(15, 23, 42, 0.72)',
                                    outline: 'none',
                                    textShadow: editingElement.shadow === false ? 'none' : '0px 2px 4px rgba(0,0,0,0.65)',
                                }}
                            />
                        </foreignObject>
                    )}
                </svg>
            </div>
            <div className="absolute bottom-6 left-1/2 -translate-x-1/2 w-max max-w-[90vw] bg-black/75 text-white px-4 py-2 rounded-2xl text-sm font-bold pointer-events-none text-center">
                {hint}
            </div>
        </div>
    );
}
