import React, { useEffect, useId, useState } from 'react';
import { apiGet } from '../api/client';
import Icon from './Icon';
import { isNumberedHandle } from '../utils/mentions';
import { __, sprintf } from '../i18n';

export default function ParticipantAuthorSelect({ tourId, selectedUser, onChange, className = '' }) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const [isOpen, setIsOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const [activeIndex, setActiveIndex] = useState(0);
    const listboxId = useId();
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (!isOpen || !tourId) {
            setResults([]);
            return undefined;
        }

        const timer = setTimeout(async () => {
            setLoading(true);
            try {
                const params = new URLSearchParams({
                    tour_id: tourId,
                    scope: 'participants',
                    q: query
                });
                const res = await apiGet(`users/search?${params.toString()}`);
                setResults((res || []).filter(user => String(user.id) !== String(selectedUser?.id || '')));
                setActiveIndex(0);
                setBusy(false);
            } catch (e) {
                setBusy(e?.status === 429);
                setResults([]);
            } finally {
                setLoading(false);
            }
        }, 250);

        return () => clearTimeout(timer);
    }, [isOpen, query, selectedUser?.id, tourId]);

    const handleSelect = (user) => {
        onChange(user);
        setQuery('');
        setIsOpen(false);
    };
    const showList = isOpen && results.length > 0;

    const handleKeyDown = (event) => {
        if (event.nativeEvent.isComposing) return;
        if (event.key === 'Enter') {
            // The field sits inside the composer form: never submit it.
            event.preventDefault();
            if (showList && results[activeIndex]) handleSelect(results[activeIndex]);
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
        <div className={className}>
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <div className="text-sm font-bold text-slate-700">{selectedUser ? sprintf(__('Post as %s'), selectedUser.name) : __('Post as yourself')}</div>
                    <p className="text-sm text-slate-600">{__('As an organiser you can also post for a participant.')}</p>
                </div>
                {selectedUser && (
                    <button type="button" onClick={() => onChange(null)} className="min-h-11 rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100">
                        {__('Post as myself')}
                    </button>
                )}
            </div>

            <div
                className="relative"
                onBlur={(e) => {
                    if (!e.currentTarget.contains(e.relatedTarget)) setIsOpen(false);
                }}
            >
                <input
                    type="text"
                    value={query}
                    onChange={(e) => { setQuery(e.target.value); setIsOpen(true); }}
                    onFocus={() => setIsOpen(true)}
                    onKeyDown={handleKeyDown}
                    role="combobox"
                    aria-label={__('Find a participant to post for')}
                    aria-autocomplete="list"
                    aria-expanded={showList}
                    aria-controls={showList ? listboxId : undefined}
                    aria-activedescendant={showList ? `${listboxId}-${activeIndex}` : undefined}
                    placeholder={selectedUser ? __('Find another participant') : __('Find a participant')}
                    className="min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 pr-9 text-base text-slate-800 outline-none transition-colors focus:border-indigo-400"
                />
                {busy && <p role="status" className="mt-1 text-xs font-semibold text-amber-700">{__('Too many searches. Try again in a minute.')}</p>}
                {loading && <Icon name="circle-notch" className="animate-spin absolute right-3 top-2.5 text-indigo-500" />}
                {showList && (
                    <div id={listboxId} role="listbox" className="absolute z-[1000006] mt-1 max-h-56 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white py-1 shadow-2xl">
                        {results.map((user, index) => (
                            <button
                                key={user.id}
                                id={`${listboxId}-${index}`}
                                type="button"
                                role="option"
                                aria-selected={index === activeIndex}
                                className={`flex min-h-11 w-full items-center gap-2 px-3 py-2 text-left transition-colors hover:bg-indigo-50 ${index === activeIndex ? 'bg-indigo-50' : ''}`}
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={() => handleSelect(user)}
                            >
                                {user.avatar ? (
                                    <img src={user.avatar} className="h-7 w-7 rounded-full object-cover" alt="" />
                                ) : (
                                    <div className="flex h-7 w-7 items-center justify-center rounded-full bg-indigo-100 text-indigo-600"><Icon name="user" className="text-xs" /></div>
                                )}
                                <span className="min-w-0">
                                    <span className="block truncate text-sm font-bold text-slate-800">{user.name}</span>
                                    {!isNumberedHandle(user.username) && <span className="block truncate text-xs text-slate-600">@{user.username}</span>}
                                </span>
                            </button>
                        ))}
                    </div>
                )}
            </div>
        </div>
    );
}
