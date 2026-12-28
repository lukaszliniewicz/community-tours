import React, { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import Icon from './Icon';
import { useDialog } from './ui/useDialog';
import { __ } from '../i18n';

const DEFAULT_BUTTON_CLASS = 'min-h-12 w-full rounded-xl border border-slate-300 bg-white px-4 py-2 text-left text-sm font-bold text-slate-800 outline-none transition-colors hover:border-indigo-400 focus:ring-2 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:opacity-50';

const normalizeOption = (option) => {
    if (typeof option === 'string' || typeof option === 'number') {
        return { value: option, label: String(option) };
    }
    return option || { value: '', label: '' };
};

const getValueKey = (value) => {
    if (value === null) return '__ct_null__';
    if (typeof value === 'undefined') return '__ct_undefined__';
    return String(value);
};

const getOptionLabel = (option) => String(option?.label ?? option?.value ?? '');

const normalizeGroups = (options = []) => {
    const groups = [];
    let flatOptions = [];

    const flushFlatOptions = () => {
        if (flatOptions.length > 0) {
            groups.push({ label: '', options: flatOptions });
            flatOptions = [];
        }
    };

    options.forEach(item => {
        if (item && Array.isArray(item.options)) {
            flushFlatOptions();
            groups.push({
                label: item.label || '',
                options: item.options.map(normalizeOption).filter(Boolean)
            });
        } else {
            flatOptions.push(normalizeOption(item));
        }
    });

    flushFlatOptions();
    return groups;
};

export default function ResponsiveSelect({
    value,
    options = [],
    onChange,
    label = '',
    placeholder = __('Select...'),
    title = __('Choose an option'),
    searchPlaceholder = __('Search...'),
    emptyMessage = __('No options found.'),
    disabled = false,
    className = '',
    buttonClassName = '',
    showSearch = 'auto',
    renderOption,
    buttonLabel
}) {
    const triggerRef = useRef(null);
    const panelRef = useRef(null);
    const [isOpen, setIsOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [portalElement, setPortalElement] = useState(null);

    const groups = useMemo(() => normalizeGroups(options), [options]);
    const flatOptions = useMemo(() => groups.flatMap(group => group.options), [groups]);
    const selectedOption = flatOptions.find(option => getValueKey(option.value) === getValueKey(value));
    const selectedLabel = buttonLabel || (selectedOption ? getOptionLabel(selectedOption) : placeholder);
    const shouldShowSearch = showSearch === true || (showSearch === 'auto' && flatOptions.length > 8);

    const filteredGroups = useMemo(() => {
        const normalizedQuery = query.trim().toLowerCase();
        if (!normalizedQuery) return groups;

        return groups
            .map(group => ({
                ...group,
                options: group.options.filter(option => {
                    const text = [
                        getOptionLabel(option),
                        option.description,
                        option.searchText,
                        group.label
                    ].filter(Boolean).join(' ').toLowerCase();
                    return text.includes(normalizedQuery);
                })
            }))
            .filter(group => group.options.length > 0);
    }, [groups, query]);

    useEffect(() => {
        if (!isOpen) {
            setPortalElement(null);
            return undefined;
        }

        const target = triggerRef.current?.closest('.community-tour-root') || document.body;
        const element = document.createElement('div');
        target.appendChild(element);
        setPortalElement(element);

        return () => {
            if (element.parentNode) element.parentNode.removeChild(element);
            setPortalElement(null);
        };
    }, [isOpen]);

    const close = () => {
        setIsOpen(false);
        setQuery('');
    };

    const selectOption = (option) => {
        if (option.disabled) return;
        onChange?.(option.value, option);
        close();
    };

    useDialog(panelRef, close, { open: Boolean(portalElement) });

    const overlay = (
        <div className="fixed inset-0 z-[1000020] flex items-stretch justify-center bg-slate-900/45 p-0 backdrop-blur-sm sm:items-center sm:p-6" onClick={close}>
            <div
                ref={panelRef}
                role="dialog"
                aria-modal="true"
                aria-label={title}
                tabIndex={-1}
                className="flex h-full max-h-none w-full flex-col overflow-hidden rounded-none border border-white/40 bg-white shadow-2xl animate-in fade-in duration-200 sm:h-auto sm:max-h-[82vh] sm:max-w-lg sm:rounded-3xl sm:zoom-in-95"
                onClick={(event) => event.stopPropagation()}
                style={{ paddingBottom: 'env(safe-area-inset-bottom)' }}
            >
                <div className="shrink-0 border-b border-slate-100 bg-white p-4 sm:p-5">
                    <div className="mb-3 flex items-center justify-between gap-3">
                        <div className="min-w-0">
                            <h2 className="truncate text-lg font-bold text-slate-800">{title}</h2>
                        </div>
                        <button type="button" onClick={close} className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-600 transition-colors hover:bg-slate-200 hover:text-slate-800" aria-label={__('Close')} title={__('Close')}>
                            <Icon name="xmark" />
                        </button>
                    </div>
                    {shouldShowSearch && (
                        <div className="relative">
                            <Icon name="magnifying-glass" className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-600" />
                            <input
                                data-autofocus
                                type="search"
                                aria-label={searchPlaceholder}
                                value={query}
                                onChange={(event) => setQuery(event.target.value)}
                                placeholder={searchPlaceholder}
                                className="w-full rounded-2xl border border-slate-200 bg-slate-50 py-3 pl-10 pr-3 text-base text-slate-800 outline-none transition-colors focus:border-indigo-400 focus:bg-white focus:ring-2 focus:ring-indigo-100"
                            />
                        </div>
                    )}
                </div>

                <div className="flex-1 overflow-y-auto bg-slate-50 p-3 custom-scrollbar sm:p-4">
                    {filteredGroups.length > 0 ? filteredGroups.map((group, groupIndex) => (
                        <div key={`${group.label || 'options'}-${groupIndex}`} className={groupIndex > 0 ? 'mt-4' : ''}>
                            {group.label && <div className="mb-2 px-2 text-sm font-bold text-slate-600">{group.label}</div>}
                            <div className="space-y-2">
                                {group.options.map(option => {
                                    const isSelected = getValueKey(option.value) === getValueKey(value);
                                    return (
                                        <button
                                            key={`${group.label}-${getValueKey(option.value)}-${getOptionLabel(option)}`}
                                            type="button"
                                            disabled={option.disabled}
                                            aria-pressed={isSelected}
                                            onClick={() => selectOption(option)}
                                            className={`flex min-h-[3.25rem] w-full items-center gap-3 rounded-2xl border p-3 text-left shadow-sm transition-all disabled:cursor-not-allowed disabled:opacity-45 ${isSelected ? 'border-indigo-500 bg-indigo-50 text-indigo-900 ring-2 ring-indigo-100' : 'border-slate-200 bg-white text-slate-800 hover:border-indigo-200 hover:bg-indigo-50/50'}`}
                                        >
                                            {option.icon && <Icon name={option.icon} className={`w-5 shrink-0 text-center ${isSelected ? 'text-indigo-600' : 'text-slate-600'}`} />}
                                            <span className="min-w-0 flex-1">
                                                {renderOption ? renderOption(option, { isSelected }) : (
                                                    <>
                                                        <span className="block text-sm font-bold leading-snug">{getOptionLabel(option)}</span>
                                                        {option.description && <span className="mt-0.5 block text-sm leading-snug text-slate-600">{option.description}</span>}
                                                    </>
                                                )}
                                            </span>
                                            {isSelected && <Icon name="check" className="shrink-0 text-indigo-600" />}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )) : (
                        <div className="rounded-2xl border border-dashed border-slate-200 bg-white p-6 text-center text-sm font-bold text-slate-600">
                            {emptyMessage}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );

    return (
        <div ref={triggerRef} className={className}>
            <button
                type="button"
                disabled={disabled}
                onPointerDown={(event) => event.stopPropagation()}
                onClick={() => setIsOpen(true)}
                className={buttonClassName || DEFAULT_BUTTON_CLASS}
                aria-label={label ? `${label}: ${selectedLabel}` : undefined}
                aria-haspopup="dialog"
                aria-expanded={isOpen}
            >
                <span className="flex min-w-0 items-center justify-between gap-3">
                    <span className={`truncate ${selectedOption || buttonLabel ? '' : 'text-slate-600'}`}>{selectedLabel}</span>
                    <Icon name="chevron-down" className="shrink-0 text-xs opacity-60" />
                </span>
            </button>
            {isOpen && portalElement ? createPortal(overlay, portalElement) : null}
        </div>
    );
}
