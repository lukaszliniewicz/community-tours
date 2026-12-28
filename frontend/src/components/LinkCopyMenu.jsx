import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useTourStore } from '../store/tourStore';
import { useToast } from '../context/ToastContext';
import { apiPost } from '../api/client';
import { hasShareSheet, shareLink } from '../utils/shareLink';
import Icon from './Icon';
import { useDialog } from './ui/useDialog';
import { __ } from '../i18n';

export const isEnabled = (value) => value === true || value === 1 || value === '1';

/** Whole sentences for each `what`, to share and to copy. */
const TITLES = {
    'this tour': [__('Share this tour'), __('Copy link to this tour')],
    'this stop': [__('Share this stop'), __('Copy link to this stop')],
    'this story': [__('Share this story'), __('Copy link to this story')],
    'this photo': [__('Share this photo'), __('Copy link to this photo')],
};

/**
 * Shares or copies a link. A tour that everybody may open has one link; any other
 * offers a second one that opens without logging in, to those who may give it.
 */
export default function LinkCopyMenu({
    buildUrl,
    className = '',
    buttonClassName = '',
    iconClassName = '',
    buttonLabel = '',
    what = 'this tour',
    name = '',
    menuAlign = 'left',
    accessOnly = false
}) {
    const { addToast } = useToast();
    const tourDetails = useTourStore(state => state.tourDetails);
    const accessLinkToken = useTourStore(state => state.accessLinkToken);
    const [open, setOpen] = useState(false);
    const [loadingAccess, setLoadingAccess] = useState(false);
    const [menuPosition, setMenuPosition] = useState(null);
    const wrapperRef = useRef(null);
    const buttonRef = useRef(null);
    const menuRef = useRef(null);

    const winData = window.communityTourData || window.communityTourAdminData || {};
    const sheet = hasShareSheet();
    const title = TITLES[what][sheet ? 0 : 1];
    const isOpenToAll = tourDetails?.visibility === 'public';
    const tokenLinksEnabled = !isOpenToAll && isEnabled(tourDetails?.token_links_enabled);
    const cachedAccessToken = accessLinkToken || winData.shareToken || tourDetails?.share_token || '';
    const canGenerateAccessLink = isEnabled(tourDetails?.can_generate_access_link);
    const canUseAccessLink = tokenLinksEnabled && (canGenerateAccessLink || !!cachedAccessToken);

    const closeMenu = () => setOpen(false);
    useDialog(menuRef, closeMenu, { open: open && Boolean(menuPosition) });

    const updateMenuPosition = useCallback(() => {
        const rect = buttonRef.current?.getBoundingClientRect();
        if (!rect) return;

        const menuWidth = Math.min(288, window.innerWidth - 16);
        const margin = 8;
        const menuHeight = menuRef.current?.offsetHeight || 96;
        const left = menuAlign === 'right'
            ? rect.right - menuWidth
            : rect.left;
        const below = rect.bottom + margin;
        setMenuPosition({
            top: below + menuHeight <= window.innerHeight - margin
                ? below
                : Math.max(margin, rect.top - margin - menuHeight),
            left: Math.min(window.innerWidth - menuWidth - margin, Math.max(margin, left)),
            width: menuWidth
        });
    }, [menuAlign]);

    useLayoutEffect(() => {
        if (open) updateMenuPosition();
    }, [open, updateMenuPosition]);

    useEffect(() => {
        if (!open) return undefined;
        const onPointerDown = (event) => {
            // composedPath() sees through the shortcode's shadow root.
            const path = event.composedPath();
            if (!path.includes(wrapperRef.current) && !path.includes(menuRef.current)) {
                setOpen(false);
            }
        };
        const onReposition = () => updateMenuPosition();
        document.addEventListener('mousedown', onPointerDown);
        window.addEventListener('resize', onReposition);
        window.addEventListener('scroll', onReposition, true);
        return () => {
            document.removeEventListener('mousedown', onPointerDown);
            window.removeEventListener('resize', onReposition);
            window.removeEventListener('scroll', onReposition, true);
        };
    }, [open, updateMenuPosition]);

    const getAccessToken = async () => {
        if (cachedAccessToken) return cachedAccessToken;
        if (!tourDetails?.id) return '';

        setLoadingAccess(true);
        try {
            const response = await apiPost(`tours/${tourDetails.id}/access-token`, {});
            const token = response?.share_token || '';
            if (token) {
                useTourStore.setState({ accessLinkToken: token });
            }
            return token;
        } finally {
            setLoadingAccess(false);
        }
    };

    const linkFor = async (type) => {
        const rawUrl = typeof buildUrl === 'function' ? buildUrl() : window.location.href;
        const url = rawUrl instanceof URL ? rawUrl : new URL(rawUrl, window.location.origin);

        if (type === 'access') {
            const token = await getAccessToken();
            if (!token) throw new Error(__('Access links are not available for this tour.'));
            url.searchParams.set('token', token);
        } else {
            url.searchParams.delete('token');
        }
        return url.toString();
    };

    const share = async (type) => {
        try {
            const result = await shareLink(linkFor(type), [name, tourDetails?.name].filter(Boolean).join(', '));
            if (result === 'copied') {
                addToast(type === 'access' ? __('Link copied. It opens without logging in.') : __('Link copied.'), 'success');
            }
            setOpen(false);
        } catch (error) {
            addToast(error?.message || __('The link was not copied.'), 'error');
        }
    };

    const handleMainClick = (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (accessOnly) {
            share(canUseAccessLink ? 'access' : 'regular');
        } else if (canUseAccessLink) {
            updateMenuPosition();
            if (!open && !cachedAccessToken && canGenerateAccessLink && !loadingAccess) {
                getAccessToken().catch(() => {});
            }
            setOpen(current => !current);
        } else {
            share('regular');
        }
    };

    // Inside the tour, where its stylesheet, fonts and colours are.
    const portalTarget = () => wrapperRef.current?.closest('.community-tour-root') || document.body;

    const menu = !accessOnly && canUseAccessLink && open && menuPosition ? (
        <div
            ref={menuRef}
            className="fixed z-[1000007] overflow-hidden rounded-xl border border-slate-200 bg-white py-1 text-left shadow-2xl"
            style={{ top: `${menuPosition.top}px`, left: `${menuPosition.left}px`, width: `${menuPosition.width}px` }}
            role="menu"
            aria-label={title}
            tabIndex={-1}
            onClick={event => event.stopPropagation()}
        >
            <button type="button" onClick={(event) => { event.preventDefault(); event.stopPropagation(); share('regular'); }} className="flex min-h-12 w-full items-center px-4 py-2 text-left text-sm font-bold text-slate-800 hover:bg-slate-100" role="menuitem">
                <Icon name="link" className="mr-3 shrink-0 text-slate-600" /> {sheet ? __('Share the ordinary link') : __('Copy the ordinary link')}
            </button>
            <button type="button" onClick={(event) => { event.preventDefault(); event.stopPropagation(); share('access'); }} disabled={loadingAccess} className="flex min-h-12 w-full items-center px-4 py-2 text-left text-sm font-bold text-slate-800 hover:bg-slate-100 disabled:opacity-60" role="menuitem">
                <Icon name={loadingAccess ? 'circle-notch' : 'key'} className={`mr-3 shrink-0 text-slate-600 ${loadingAccess ? 'animate-spin' : ''}`} /> {sheet ? __('Share a link that opens without logging in') : __('Copy a link that opens without logging in')}
            </button>
        </div>
    ) : null;

    return (
        <span ref={wrapperRef} className={`inline-flex ${className}`} onClick={event => event.stopPropagation()}>
            <button ref={buttonRef} type="button" onClick={handleMainClick} className={buttonClassName} title={title} aria-label={buttonLabel ? undefined : title} aria-haspopup={!accessOnly && canUseAccessLink ? 'menu' : undefined} aria-expanded={!accessOnly && canUseAccessLink ? open : undefined}>
                <Icon name={sheet ? 'share-nodes' : 'link'} className={iconClassName} />{buttonLabel}
            </button>
            {menu ? createPortal(menu, portalTarget()) : null}
        </span>
    );
}
