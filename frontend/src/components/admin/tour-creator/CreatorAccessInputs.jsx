import React, { useEffect, useId, useRef, useState } from 'react';
import { apiGet } from '../../../api/client';
import { isNumberedHandle } from '../../../utils/mentions';
import Icon from '../../Icon';
import { inputClass, secondaryButton } from './fields';
import { __, _n, sprintf, withElements } from '../../../i18n';

const MIN_LETTERS = 2;

/**
 * A field that searches the server and lists what it finds. The arrow keys go through the list and
 * Enter takes one.
 */
function SearchField({ hint, inputRef, label, noneFound, onSelect, placeholder, renderResult, search }) {
    const id = useId();
    const [query, setQuery] = useState('');
    const [isOpen, setIsOpen] = useState(false);
    const [activeIndex, setActiveIndex] = useState(0);
    // What was found for which words: null while nothing has arrived yet.
    const [found, setFound] = useState(null);
    const searchRef = useRef(search);
    searchRef.current = search;
    const words = query.trim();

    useEffect(() => {
        if (words.length < MIN_LETTERS) return undefined;
        let isCurrent = true;
        const timer = setTimeout(async () => {
            let next;
            try {
                next = { words, results: await searchRef.current(words) || [], error: '' };
            } catch (error) {
                next = { words, results: [], error: error?.message || __('The search did not work. Please try again.') };
            }
            if (!isCurrent) return;
            setFound(next);
            setActiveIndex(0);
        }, 300);
        return () => {
            isCurrent = false;
            clearTimeout(timer);
        };
    }, [words]);

    const isSearching = words.length >= MIN_LETTERS && found?.words !== words;
    const results = words.length >= MIN_LETTERS && found ? found.results : [];
    const isListShown = isOpen && results.length > 0;
    const message = isOpen && words.length >= MIN_LETTERS && !isSearching && !results.length ? (found.error || noneFound) : '';

    const listRef = useRef(null);
    // The list opens below the field, which may be at the bottom of the screen.
    useEffect(() => {
        if (isListShown) listRef.current.scrollIntoView({ block: 'nearest' });
    }, [found, isListShown]);

    const select = (result) => {
        onSelect(result);
        setQuery('');
        setFound(null);
        setIsOpen(false);
    };

    const handleKeyDown = (event) => {
        if (event.nativeEvent.isComposing) return;
        if (event.key === 'Enter') {
            event.preventDefault();
            if (isListShown && results[activeIndex]) select(results[activeIndex]);
        } else if (event.key === 'Escape' && isOpen) {
            event.preventDefault();
            setIsOpen(false);
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setIsOpen(true);
            const step = event.key === 'ArrowDown' ? 1 : -1;
            setActiveIndex(index => (index + step + results.length) % (results.length || 1));
        }
    };

    return (
        <div onBlur={(event) => { if (!event.currentTarget.contains(event.relatedTarget)) setIsOpen(false); }}>
            <label htmlFor={id} className="mb-1 block text-sm font-bold text-slate-700">{label}</label>
            <input
                ref={inputRef}
                id={id}
                type="text"
                role="combobox"
                autoComplete="off"
                aria-autocomplete="list"
                aria-expanded={isListShown}
                aria-controls={isListShown ? `${id}-list` : undefined}
                aria-activedescendant={isListShown ? `${id}-${activeIndex}` : undefined}
                aria-describedby={hint ? `${id}-hint` : undefined}
                className={inputClass}
                placeholder={placeholder}
                value={query}
                onChange={(event) => {
                    setQuery(event.target.value);
                    setIsOpen(true);
                }}
                onFocus={() => setIsOpen(true)}
                onKeyDown={handleKeyDown}
            />
            {isListShown && (
                <div ref={listRef} id={`${id}-list`} role="listbox" aria-label={label} className="mt-1 max-h-64 scroll-mb-4 overflow-y-auto rounded-lg border border-slate-300 bg-white py-1">
                    {results.map((result, index) => (
                        <button
                            type="button"
                            role="option"
                            key={result.id}
                            id={`${id}-${index}`}
                            aria-selected={index === activeIndex}
                            tabIndex={-1}
                            // Keeps the focus in the field.
                            onMouseDown={event => event.preventDefault()}
                            onClick={() => select(result)}
                            className={`flex min-h-11 w-full items-center gap-3 px-3 py-1.5 text-left text-sm text-slate-900 hover:bg-indigo-50 ${index === activeIndex ? 'bg-indigo-50' : ''}`}
                        >
                            {renderResult(result)}
                        </button>
                    ))}
                </div>
            )}
            <p role="status" className={message || (isOpen && isSearching) ? 'mt-1 text-sm text-slate-700' : 'sr-only'}>
                {message || (isOpen && isSearching ? __('Searching…') : (isListShown ? sprintf(_n('%d found', '%d found', results.length), results.length) : ''))}
            </p>
            {hint && <p id={`${id}-hint`} className="mt-1 text-xs leading-5 text-slate-600">{hint}</p>}
        </div>
    );
}

export function GroupField({ groupId, groupName, onChange }) {
    const inputRef = useRef(null);
    const isLinked = Number(groupId) > 0;

    return (
        <div>
            {isLinked && (
                <div className="mb-3 flex flex-wrap items-center gap-3">
                    <p className="min-w-0 flex-1 text-sm text-slate-800">{withElements(
                        groupName ? sprintf(__('This tour belongs to <strong>%s</strong>.'), groupName) : __('This tour belongs to <strong>a group</strong>.'),
                        { strong: <strong /> }
                    )}</p>
                    <button type="button" className={secondaryButton} onClick={() => { onChange('', ''); inputRef.current?.focus(); }}>{__('Take it out of the group')}</button>
                </div>
            )}
            <SearchField
                inputRef={inputRef}
                label={isLinked ? __('Move it to another group') : __('Group')}
                hint={isLinked ? '' : __('The tour then appears on the page of the group. You can leave this empty.')}
                placeholder={__('Type part of its name')}
                noneFound={__('No group has this name.')}
                search={words => apiGet(`bp-groups?search=${encodeURIComponent(words)}`)}
                renderResult={group => <span className="font-bold">{group.name}</span>}
                onSelect={group => onChange(group.id, group.name)}
            />
        </div>
    );
}

const Avatar = ({ person }) => (
    person.avatar
        ? <img src={person.avatar} className="h-7 w-7 shrink-0 rounded-full object-cover" alt="" />
        : <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-indigo-700"><Icon name="user" className="text-xs" /></span>
);

export function PeopleField({ hint, label, onChange, people }) {
    const inputRef = useRef(null);
    const remove = (id) => {
        onChange(people.filter(person => person.id !== id));
        inputRef.current?.focus();
    };

    return (
        <div>
            <SearchField
                inputRef={inputRef}
                label={label}
                hint={hint}
                placeholder={__('Type part of a name')}
                noneFound={__('Nobody else with this name has an account here.')}
                search={async (words) => {
                    const found = await apiGet(`users/search?q=${encodeURIComponent(words)}`);
                    return (found || []).filter(user => !people.some(person => person.id === user.id));
                }}
                renderResult={person => (
                    <>
                        <Avatar person={person} />
                        <span className="min-w-0">
                            <span className="block truncate font-bold">{person.name}</span>
                            {!isNumberedHandle(person.username) && <span className="block truncate text-xs text-slate-600">@{person.username}</span>}
                        </span>
                    </>
                )}
                onSelect={person => onChange([...people, person])}
            />
            {people.length > 0 && (
                <ul className="mt-2" aria-label={label}>
                    {people.map(person => (
                        <li key={person.id} className="flex items-center gap-3 border-b border-slate-200 text-sm text-slate-900">
                            <Avatar person={person} />
                            <span className="min-w-0 flex-1 truncate">{person.name}</span>
                            <button type="button" onClick={() => remove(person.id)} className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-700 transition-colors hover:bg-slate-100" aria-label={sprintf(__('Remove %s'), person.name)} title={__('Remove')}>
                                <Icon name="xmark" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
