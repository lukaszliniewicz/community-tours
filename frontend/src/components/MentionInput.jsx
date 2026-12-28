import React, { useState, useEffect, useId, useRef } from 'react';
import { apiGet } from '../api/client';
import { findMentionQuery, isNumberedHandle } from '../utils/mentions';
import Icon from './Icon';
import { __, _n, sprintf } from '../i18n';

export default function MentionInput({ as = 'input', value, onChange, className, placeholder, rows, autoFocus, onBlur, tourId, ariaLabel }) {
    const [mentionQuery, setMentionQuery] = useState(null);
    const [mentionResults, setMentionResults] = useState([]);
    const [mentionIndex, setMentionIndex] = useState(0);
    const [cursorPosition, setCursorPosition] = useState(0);
    const [busy, setBusy] = useState(false);
    const inputRef = useRef(null);
    const inputId = useId();
    const listboxId = `${inputId}-mention-listbox`;
    const activeOptionId = mentionResults[mentionIndex] ? `${inputId}-mention-${mentionResults[mentionIndex].id}` : undefined;

    const closeSuggestions = () => {
        setMentionQuery(null);
        setMentionResults([]);
        setBusy(false);
    };

    useEffect(() => {
        if (mentionQuery === null) {
            setMentionResults([]);
            return undefined;
        }
        // A reply that arrives after the list was closed must not reopen it.
        let active = true;
        const timer = setTimeout(async () => {
            try {
                const params = new URLSearchParams({ q: mentionQuery });
                if (tourId) params.set('tour_id', tourId);
                const res = await apiGet(`users/search?${params.toString()}`);
                if (!active) return;
                setMentionResults(res || []);
                setMentionIndex(0);
                setBusy(false);
            } catch (error) {
                // Suggestions are optional; typing carries on without them.
                if (active) setBusy(error?.status === 429);
            }
        }, 300);
        return () => {
            active = false;
            clearTimeout(timer);
        };
    }, [mentionQuery, tourId]);

    const handleTextChange = (e) => {
        const val = e.target.value;
        onChange(e);
        
        const cursorPos = e.target.selectionStart;
        const textBeforeCursor = val.slice(0, cursorPos);
        const match = findMentionQuery(textBeforeCursor);
        
        if (match) {
            setMentionQuery(match.query);
            setCursorPosition(cursorPos);
        } else {
            setMentionQuery(null);
            setMentionResults([]);
        }
    };

    const insertMention = (username) => {
        const textBefore = value.slice(0, cursorPosition).replace(/@([\p{Script=Latin}0-9_.-]*)$/u, `@${username} `);
        const textAfter = value.slice(cursorPosition);
        
        onChange({ target: { value: textBefore + textAfter } });
        
        setMentionQuery(null);
        setMentionResults([]);
        if (inputRef.current) inputRef.current.focus();
    };

    const handleKeyDown = (e) => {
        // Enter and Escape belong to the input method while it is composing.
        if (e.nativeEvent.isComposing) return;

        if (mentionResults.length > 0) {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                setMentionIndex(prev => (prev + 1) % mentionResults.length);
                return;
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                setMentionIndex(prev => (prev - 1 + mentionResults.length) % mentionResults.length);
                return;
            } else if (e.key === 'Enter' || e.key === 'Tab') {
                e.preventDefault();
                insertMention(mentionResults[mentionIndex].username);
                return;
            } else if (e.key === 'Escape') {
                e.preventDefault();
                closeSuggestions();
                return;
            }
        }

        // In a one-line field Enter means "done", never "post the story".
        if (e.key === 'Enter' && as !== 'textarea') {
            e.preventDefault();
            e.target.blur();
        }
    };

    const Component = as === 'textarea' ? 'textarea' : 'input';

    return (
        <div className="relative w-full text-left">
            <Component 
                ref={inputRef}
                className={className}
                rows={rows}
                placeholder={placeholder}
                aria-label={ariaLabel || placeholder}
                value={value}
                onChange={handleTextChange}
                onKeyDown={handleKeyDown}
                autoFocus={autoFocus}
                onBlur={(e) => {
                    closeSuggestions();
                    onBlur?.(e);
                }}
                role="combobox"
                aria-autocomplete="list"
                aria-expanded={mentionResults.length > 0}
                aria-controls={mentionResults.length > 0 ? listboxId : undefined}
                aria-activedescendant={mentionResults.length > 0 ? activeOptionId : undefined}
            />
            {mentionResults.length > 0 && (
                <div id={listboxId} role="listbox" className="absolute z-[1000006] bg-white border border-slate-200 rounded-xl shadow-2xl w-64 max-h-48 overflow-y-auto bottom-full mb-2 left-0 pointer-events-auto">
                    {mentionResults.map((u, i) => (
                        <div 
                            key={u.id} 
                            id={`${inputId}-mention-${u.id}`}
                            role="option"
                            aria-selected={i === mentionIndex}
                            className={`min-h-11 px-3 py-2 flex items-center gap-3 cursor-pointer transition-colors ${i === mentionIndex ? 'bg-indigo-50 border-l-2 border-indigo-600' : 'hover:bg-slate-50 border-l-2 border-transparent'}`}
                            onMouseDown={(e) => {
                                e.preventDefault(); // prevent blur
                                insertMention(u.username);
                            }}
                        >
                            {u.special === 'all_participants' || !u.avatar ? (
                                <div className="flex w-7 h-7 shrink-0 items-center justify-center rounded-full border border-indigo-100 bg-indigo-50 text-indigo-600">
                                    <Icon name="users" className="text-xs" />
                                </div>
                            ) : (
                                <img src={u.avatar} className="w-7 h-7 rounded-full border border-slate-200 object-cover shrink-0" alt="" />
                            )}
                            <div className="flex flex-col overflow-hidden">
                                <span className="text-sm font-bold text-slate-800 leading-tight truncate">{u.name}</span>
                                {!isNumberedHandle(u.username) && <span className="text-xs text-slate-600 truncate">@{u.username}</span>}
                            </div>
                        </div>
                    ))}
                </div>
            )}
            {busy && <p role="status" className="mt-1 text-xs font-semibold text-amber-700">{__('Too many name searches. Try again in a minute.')}</p>}
            <div className="sr-only" aria-live="polite">
                {mentionResults.length > 0 ? sprintf(_n('%d mention suggestion available.', '%d mention suggestions available.', mentionResults.length), mentionResults.length) : ''}
            </div>
        </div>
    );
}
