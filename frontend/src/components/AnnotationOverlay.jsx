import React from 'react';
import { wrapText } from '../features/annotator/annotationModel';

export function getAnnotationElements(annotations) {
    if (!annotations) return [];
    const elements = Array.isArray(annotations.elements) ? annotations.elements.filter(Boolean) : [];
    const legacyPaths = Array.isArray(annotations.paths) ? annotations.paths.filter(Boolean).map(p => ({ type: 'path', ...p })) : [];
    return elements.length ? elements : legacyPaths;
}

export function hasAnnotations(annotations) {
    return getAnnotationElements(annotations).length > 0;
}

function annotationHasShadow(el) {
    return el?.shadow !== false;
}

function annotationShadowStyle(el, strength = 'medium') {
    if (!annotationHasShadow(el)) return undefined;
    return {
        filter: strength === 'strong'
            ? 'drop-shadow(0px 2px 4px rgba(0,0,0,0.65))'
            : 'drop-shadow(0px 1.5px 2.5px rgba(0,0,0,0.55))'
    };
}

function textShadowStyle(el) {
    return annotationHasShadow(el) ? { textShadow: '0px 2px 4px rgba(0,0,0,0.65)' } : undefined;
}

function getArrowGeometry(strokeWidth = 6) {
    const stemWidth = Math.max(2, Number(strokeWidth || 6) * 0.8);
    return {
        stemWidth,
        headLength: Math.min(34, Math.max(12, stemWidth * 4)),
        headWidth: Math.min(26, Math.max(9, stemWidth * 3))
    };
}

function getFittedTextLines(text = '', width = 200, height = 80, fontSize = 36, padding = 12) {
    if (!String(text || '').trim()) return { lines: [], fontSize };

    const maxWidth = Math.max(20, width - padding * 2);
    const maxHeight = Math.max(20, height - padding * 2);
    let size = Math.max(10, fontSize || 36);
    let lines = wrapText(text, maxWidth / size);
    while (size > 10 && lines.length * size * 1.2 > maxHeight) {
        size -= 2;
        lines = wrapText(text, maxWidth / size);
    }

    return { lines, fontSize: size };
}

function renderTextboxElement(el, key) {
    const stroke = el.color || '#ef4444';
    const strokeWidth = Number(el.strokeWidth) || 6;
    const padding = Number(el.padding) || 12;
    const { lines, fontSize } = getFittedTextLines(el.text, Number(el.w) || 240, Number(el.h) || 100, Number(el.fontSize) || 38, padding);
    const lineHeight = fontSize * 1.18;
    const startY = Number(el.y) + padding + fontSize;

    return (
        <g key={key} style={annotationShadowStyle(el, 'strong')}>
            <rect
                x={el.x}
                y={el.y}
                width={el.w}
                height={el.h}
                rx={Math.min(16, Math.max(4, Number(el.h) * 0.08))}
                fill={el.backgroundColor || 'rgba(15, 23, 42, 0.72)'}
                stroke={stroke}
                strokeWidth={Math.max(2, strokeWidth * 0.45)}
            />
            <text x={Number(el.x) + padding} y={startY} fill={stroke} fontSize={fontSize} fontWeight="800" style={textShadowStyle(el)}>
                {lines.map((line, lineIndex) => (
                    <tspan key={lineIndex} x={Number(el.x) + padding} dy={lineIndex === 0 ? 0 : lineHeight}>{line}</tspan>
                ))}
            </text>
        </g>
    );
}

function renderArrowElement(el, key, options = {}) {
    const arrowId = `${options.markerPrefix || 'ct-annotation'}-arrow-${String(key).replace(/[^a-zA-Z0-9_-]/g, '-')}`;
    const stroke = el.color || '#ef4444';
    const { stemWidth, headLength, headWidth } = getArrowGeometry(el.strokeWidth);

    return (
        <g key={key} style={annotationShadowStyle(el)}>
            <defs>
                <marker
                    id={arrowId}
                    markerWidth={headLength}
                    markerHeight={headWidth}
                    refX={headLength}
                    refY={headWidth / 2}
                    orient="auto"
                    markerUnits="userSpaceOnUse"
                >
                    <path d={`M 0 0 L ${headLength} ${headWidth / 2} L 0 ${headWidth} z`} fill={stroke} />
                </marker>
            </defs>
            <line x1={el.x1} y1={el.y1} x2={el.x2} y2={el.y2} stroke={stroke} strokeWidth={stemWidth} strokeLinecap="round" markerEnd={`url(#${arrowId})`} />
        </g>
    );
}

export function renderAnnotationElement(el, key, options = {}) {
    if (!el) return null;
    const stroke = el.color || '#ef4444';
    const strokeWidth = Number(el.strokeWidth) || 6;

    if (el.type === 'path') {
        return <path key={key} d={el.d} stroke={stroke} strokeWidth={strokeWidth} fill="none" strokeLinecap="round" strokeLinejoin="round" style={annotationShadowStyle(el)} />;
    }

    if (el.type === 'rect') {
        return <rect key={key} x={el.x} y={el.y} width={el.w} height={el.h} stroke={stroke} strokeWidth={strokeWidth} fill="none" style={annotationShadowStyle(el)} />;
    }

    if (el.type === 'circle') {
        return <circle key={key} cx={el.cx} cy={el.cy} r={el.r} stroke={stroke} strokeWidth={strokeWidth} fill="none" style={annotationShadowStyle(el)} />;
    }

    if (el.type === 'arrow') {
        return renderArrowElement(el, key, options);
    }

    if (el.type === 'arrowText') {
        const box = {
            ...el,
            type: 'textbox',
            x: Number(el.boxX ?? el.x ?? el.x2 ?? 0),
            y: Number(el.boxY ?? el.y ?? el.y2 ?? 0),
            w: Number(el.boxW ?? el.w ?? 260),
            h: Number(el.boxH ?? el.h ?? 110)
        };
        return (
            <g key={key}>
                {renderArrowElement(el, `${key}-arrow`, options)}
                {renderTextboxElement(box, `${key}-textbox`)}
            </g>
        );
    }

    if (el.type === 'textbox') {
        return renderTextboxElement(el, key);
    }

    if (el.type === 'text') {
        return <text key={key} x={el.x} y={Number(el.y) + Number(el.fontSize || 36) * 0.3} fill={stroke} fontSize={el.fontSize} fontWeight="bold" style={textShadowStyle(el)}>{el.text}</text>;
    }

    return null;
}

export default function AnnotationOverlay({ annotations, className = '', markerPrefix = 'ct-annotation', preserveAspectRatio = 'xMidYMid meet' }) {
    const elements = getAnnotationElements(annotations);
    if (!annotations || elements.length === 0) return null;

    return (
        <svg
            viewBox={annotations.viewBox}
            preserveAspectRatio={preserveAspectRatio}
            className={className || 'absolute inset-0 pointer-events-none object-contain w-full h-full'}
        >
            {elements.map((el, i) => renderAnnotationElement(el, el.id || i, { markerPrefix }))}
        </svg>
    );
}
