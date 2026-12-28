import React, { useEffect, useId, useRef, useState } from 'react';
import { inputClass } from './fields';
import { __, sprintf } from '../../../i18n';

/**
 * Keeps what is being typed until the field is left, because "-" and "-0." are not numbers yet.
 */
export default function CoordinateInput({ label, limit, onChange, value }) {
    const id = useId();
    const [text, setText] = useState(null);
    const typed = text === null ? value : Number(text.trim().replace(',', '.') || NaN);
    const isValid = text === null || Math.abs(typed) <= limit;

    const commit = () => {
        if (text === null || !isValid) return;
        onChange(typed);
        setText(null);
    };

    // "Back" can take the field away while it still has the focus.
    const commitRef = useRef(commit);
    commitRef.current = commit;
    useEffect(() => () => commitRef.current(), []);

    return (
        <div>
            <label htmlFor={id} className="mb-1 block text-sm font-bold text-slate-700">{label}</label>
            <input
                id={id}
                type="text"
                inputMode="text"
                className={inputClass}
                value={text ?? String(value ?? '')}
                aria-invalid={!isValid}
                aria-describedby={isValid ? undefined : `${id}-error`}
                onChange={e => setText(e.target.value)}
                onBlur={commit}
                onKeyDown={e => { if (e.key === 'Enter') commit(); }}
            />
            {!isValid && <p id={`${id}-error`} className="mt-1 text-xs text-red-700">{sprintf(__('Not used yet. Please enter a number between -%1$d and %1$d.'), limit)}</p>}
        </div>
    );
}
