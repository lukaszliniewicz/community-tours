import React, { useId } from 'react';
import Icon from '../../Icon';
import ResponsiveSelect from '../../ResponsiveSelect';
import RichTextEditor from '../../RichTextEditor';
import { __, sprintf } from '../../../i18n';

// 16 px on a phone, because iOS zooms into any smaller field.
export const inputClass = 'min-h-11 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-base text-slate-900 outline-none transition-colors focus:border-indigo-500 focus:ring-2 focus:ring-indigo-200 disabled:bg-slate-100 disabled:text-slate-600 md:text-sm';

const button = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-bold transition-colors disabled:cursor-not-allowed disabled:opacity-50 aria-disabled:opacity-60';
export const primaryButton = `${button} bg-indigo-600 text-white hover:bg-indigo-700`;
export const secondaryButton = `${button} border border-slate-300 bg-white text-slate-800 hover:bg-slate-100`;
export const dangerButton = `${button} border border-red-300 bg-white text-red-700 hover:bg-red-50`;
export const iconButton = 'flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-700 transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-35 aria-disabled:opacity-60';

const labelClass = 'mb-1 block text-sm font-bold text-slate-700';

const Hint = ({ children, id }) => (
    children ? <p id={id} className="mt-1 text-xs leading-5 text-slate-600">{children}</p> : null
);

export function TextField({ className = '', hint, label, onChange, rows, value, ...props }) {
    const id = useId();
    const Control = rows ? 'textarea' : 'input';
    return (
        <div className={className}>
            <label htmlFor={id} className={labelClass}>{label}</label>
            <Control
                type={rows ? undefined : 'text'}
                rows={rows}
                {...props}
                id={id}
                aria-describedby={hint ? `${id}-hint` : undefined}
                className={inputClass}
                value={value ?? ''}
                onChange={event => onChange(event.target.value)}
            />
            <Hint id={`${id}-hint`}>{hint}</Hint>
        </div>
    );
}

/**
 * A choice that takes effect only in the form. For one that does something at once use ChoiceField,
 * because the arrow keys run through every option of a select.
 */
export function SelectField({ children, className = '', hint, label, onChange, value, ...props }) {
    const id = useId();
    return (
        <div className={className}>
            <label htmlFor={id} className={labelClass}>{label}</label>
            <select
                {...props}
                id={id}
                aria-describedby={hint ? `${id}-hint` : undefined}
                className={inputClass}
                value={value}
                onChange={event => onChange(event.target.value)}
            >
                {children}
            </select>
            <Hint id={`${id}-hint`}>{hint}</Hint>
        </div>
    );
}

export function ChoiceField({ className = '', hint, label, ...props }) {
    return (
        <div className={className}>
            <span className={labelClass} aria-hidden="true">{label}</span>
            <ResponsiveSelect label={label} title={label} {...props} />
            <Hint>{hint}</Hint>
        </div>
    );
}

export function CheckField({ checked, disabled, hint, label, name, onChange, type = 'checkbox' }) {
    const id = useId();
    return (
        <div>
            <label className={`flex min-h-11 items-center gap-3 py-1 text-sm font-bold text-slate-800 ${disabled ? 'cursor-not-allowed' : 'cursor-pointer'}`}>
                <input
                    type={type}
                    name={name}
                    className="h-5 w-5 shrink-0 accent-indigo-600"
                    aria-describedby={hint ? `${id}-hint` : undefined}
                    checked={Boolean(checked)}
                    disabled={disabled}
                    onChange={event => onChange(event.target.checked)}
                />
                <span>{label}</span>
            </label>
            {hint && <div className="-mt-1 pl-8"><Hint id={`${id}-hint`}>{hint}</Hint></div>}
        </div>
    );
}

export function RichTextField({ className = '', hint, label, ...props }) {
    return (
        <div className={className}>
            <span className={labelClass} aria-hidden="true">{label}</span>
            <RichTextEditor label={label} {...props} />
            <Hint>{hint}</Hint>
        </div>
    );
}

/**
 * Texts with a title of their own, which participants open one by one.
 */
export function SectionsField({ hint, name, onAdd, onChange, onRemove, sections, tourId }) {
    return (
        <fieldset>
            <legend className={labelClass}>{__('Extra sections')}</legend>
            <Hint>{hint}</Hint>
            {sections.map((section, index) => (
                <div key={index} className="mt-3 space-y-3 border-l-4 border-slate-200 pl-3">
                    <div className="flex items-end gap-1">
                        <TextField
                            className="min-w-0 flex-1"
                            label={sprintf(__('Title of section %s'), index + 1)}
                            placeholder={__('For example, History')}
                            value={section.title}
                            onChange={title => onChange(index, 'title', title)}
                        />
                        <button type="button" onClick={() => onRemove(index)} className={iconButton} aria-label={sprintf(__('Remove section %s'), index + 1)} title={__('Remove this section')}>
                            <Icon name="trash" />
                        </button>
                    </div>
                    <RichTextEditor
                        key={`${name}-${index}-${sections.length}`}
                        label={sprintf(__('Text of section %s'), index + 1)}
                        value={section.content || ''}
                        onChange={content => onChange(index, 'content', content)}
                        minHeight="100px"
                        tourId={tourId}
                    />
                </div>
            ))}
            <button type="button" onClick={onAdd} className={`${secondaryButton} mt-3`}>
                <Icon name="plus" /> {__('Add a section')}
            </button>
        </fieldset>
    );
}

/** The title of an editor, with the way back to the list. */
export function EditorHeader({ children, onBack }) {
    return (
        <div className="sticky -top-4 z-10 -mx-4 -mt-4 mb-4 flex items-center gap-1 border-b border-slate-200 bg-white py-1.5 pl-1 pr-4 md:-top-5 md:-mx-5 md:-mt-5">
            <button type="button" onClick={onBack} className="flex min-h-11 shrink-0 items-center rounded-lg px-3 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100">
                <Icon name="arrow-left" className="mr-2" /> {__('Back')}
            </button>
            <h2 data-view-heading tabIndex={-1} className="min-w-0 text-base font-bold leading-snug text-slate-900 outline-none">{children}</h2>
        </div>
    );
}
