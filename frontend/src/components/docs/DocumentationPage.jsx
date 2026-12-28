import React, { useEffect, useMemo, useRef, useState } from 'react';
import { apiGet } from '../../api/client';
import { consumeLightboxDragClick, getLightboxCenterRatio, scheduleLightboxScrollToRatio, useLightboxDragPan } from '../../hooks/useLightboxPanZoom';
import { getDocsTracks, mediaArrayToMap, parseDocsMarkdown } from '../../utils/docsMarkdown';
import AnnotationOverlay, { hasAnnotations } from '../AnnotationOverlay';
import Icon from '../Icon';
import { useDialog } from '../ui/useDialog';
import { __, sprintf } from '../../i18n';

const DOCS_ZOOM_SIZES = [100, 150, 250, 400];

const isVideoUrl = (item) => {
    const mime = item?.mime_type || '';
    const url = item?.file_url || '';
    return mime.startsWith('video/') || /\.(mp4|webm|mov|m4v)$/i.test(url);
};

// The card size is too small for a tall picture, such as a phone screen.
const getDocsImageUrl = (item) => item?.large_url || item?.hero_url || item?.file_url || '';
const getDocsVideoPosterUrl = (item, placeholder) => item?.poster_url || placeholder?.poster_url || item?.thumb_url || item?.card_url || '';

const CALLOUTS = {
    note: {
        label: __('Note'),
        icon: 'circle-info',
        className: 'border-sky-200 bg-sky-50 text-sky-950',
        iconClassName: 'text-sky-600'
    },
    tip: {
        label: __('Tip'),
        icon: 'lightbulb',
        className: 'border-emerald-200 bg-emerald-50 text-emerald-950',
        iconClassName: 'text-emerald-600'
    },
    important: {
        label: __('Important'),
        icon: 'diamond',
        className: 'border-violet-200 bg-violet-50 text-violet-950',
        iconClassName: 'text-violet-600'
    },
    warning: {
        label: __('Warning'),
        icon: 'triangle-exclamation',
        className: 'border-amber-200 bg-amber-50 text-amber-950',
        iconClassName: 'text-amber-600'
    },
    caution: {
        label: __('Caution'),
        icon: 'circle-exclamation',
        className: 'border-rose-200 bg-rose-50 text-rose-950',
        iconClassName: 'text-rose-600'
    }
};

const getSafeLink = (href = '') => {
    const value = String(href || '').trim();
    if (!value) return '';
    if (/^(https?:|mailto:|tel:|#|\/|\?|\.\.?\/)/i.test(value)) return value;
    return '';
};

const extractLinkHref = (body = '') => {
    const value = String(body || '').trim();
    if (!value) return '';

    const angleWrapped = value.match(/^<([^>]+)>/);
    if (angleWrapped) return angleWrapped[1].trim();

    const destination = value.match(/^(\S+)(?:\s+["'][\s\S]*["'])?$/);
    return destination ? destination[1].trim() : value;
};

const parseLinkToken = (text, start) => {
    if (text[start] !== '[') return null;

    const labelEnd = text.indexOf(']', start + 1);
    if (labelEnd === -1) return null;

    let cursor = labelEnd + 1;
    while (cursor < text.length && /\s/.test(text[cursor])) cursor += 1;
    if (text[cursor] !== '(') return null;

    let end = cursor + 1;
    let nestedParens = 0;
    let quote = '';
    while (end < text.length) {
        const char = text[end];
        if (quote) {
            if (char === quote) quote = '';
            end += 1;
            continue;
        }

        if (char === '"' || char === "'") {
            quote = char;
            end += 1;
            continue;
        }

        if (char === '(') {
            nestedParens += 1;
        } else if (char === ')') {
            if (nestedParens === 0) break;
            nestedParens -= 1;
        }
        end += 1;
    }

    if (end >= text.length) return null;

    return {
        label: text.slice(start + 1, labelEnd),
        href: extractLinkHref(text.slice(cursor + 1, end)),
        end: end + 1
    };
};

const findNextInlineToken = (text, start) => {
    const indexes = ['`', '[', '**', '*']
        .map(token => text.indexOf(token, start))
        .filter(index => index >= 0);
    return indexes.length ? Math.min(...indexes) : -1;
};

const renderInline = (text = '', keyPrefix = 'inline', options = {}) => {
    const value = String(text || '');
    const parts = [];
    let index = 0;

    while (index < value.length) {
        const tokenIndex = findNextInlineToken(value, index);
        if (tokenIndex === -1) {
            parts.push(value.slice(index));
            break;
        }

        if (tokenIndex > index) {
            parts.push(value.slice(index, tokenIndex));
            index = tokenIndex;
        }

        if (value[index] === '`') {
            const end = value.indexOf('`', index + 1);
            if (end > index + 1) {
                parts.push(<code key={`${keyPrefix}-code-${index}`} className="rounded bg-slate-100 px-1.5 py-0.5 text-[0.9em] text-slate-800">{value.slice(index + 1, end)}</code>);
                index = end + 1;
                continue;
            }
        }

        if (value[index] === '[') {
            const link = parseLinkToken(value, index);
            if (link?.href) {
                const href = getSafeLink(link.href);
                if (href) {
                    const external = /^https?:\/\//i.test(href);
                    parts.push(
                        <a
                            key={`${keyPrefix}-link-${index}`}
                            href={href}
                            {...(external ? { target: '_blank', rel: 'noreferrer' } : {})}
                            className="text-indigo-700 font-semibold underline decoration-indigo-200 underline-offset-4 hover:text-indigo-900"
                        >
                            {renderInline(link.label, `${keyPrefix}-link-label-${index}`, { ...options, inLink: true })}
                        </a>
                    );
                } else {
                    parts.push(...renderInline(link.label, `${keyPrefix}-link-label-${index}`, options));
                }
                index = link.end;
                continue;
            }
        }

        if (value.startsWith('**', index)) {
            const end = value.indexOf('**', index + 2);
            if (end > index + 2) {
                parts.push(
                    <strong key={`${keyPrefix}-bold-${index}`} className={`font-extrabold ${options.inLink ? 'text-current' : 'text-slate-950'}`}>
                        {renderInline(value.slice(index + 2, end), `${keyPrefix}-bold-inner-${index}`, options)}
                    </strong>
                );
                index = end + 2;
                continue;
            }
        }

        if (value[index] === '*' && value[index + 1] !== '*' && /\S/.test(value[index + 1] || '')) {
            let end = value.indexOf('*', index + 1);
            while (end !== -1 && !/\S/.test(value[end - 1] || '')) {
                end = value.indexOf('*', end + 1);
            }

            if (end > index + 1) {
                parts.push(
                    <em key={`${keyPrefix}-em-${index}`} className="italic">
                        {renderInline(value.slice(index + 1, end), `${keyPrefix}-em-inner-${index}`, options)}
                    </em>
                );
                index = end + 1;
                continue;
            }
        }

        parts.push(value[index]);
        index += 1;
    }

    return parts;
};

const parseCompactMarkdownBlocks = (text = '') => {
    const blocks = [];
    const lines = String(text || '').replace(/\r\n/g, '\n').split('\n');
    let paragraph = [];
    let list = null;

    const pushParagraph = () => {
        if (paragraph.length) {
            blocks.push({ type: 'paragraph', text: paragraph.join(' ') });
            paragraph = [];
        }
    };

    const pushList = () => {
        if (list?.items?.length) blocks.push(list);
        list = null;
    };

    lines.forEach(rawLine => {
        const line = rawLine.trim();
        if (!line) {
            pushParagraph();
            pushList();
            return;
        }

        if (/^(-{3,}|\*{3,})$/.test(line)) {
            pushParagraph();
            pushList();
            blocks.push({ type: 'rule' });
            return;
        }

        const unordered = line.match(/^[-*]\s+(.+)$/);
        if (unordered) {
            pushParagraph();
            if (!list || list.ordered) {
                pushList();
                list = { type: 'list', ordered: false, items: [] };
            }
            list.items.push(unordered[1]);
            return;
        }

        const ordered = line.match(/^(\d+)\.\s+(.+)$/);
        if (ordered) {
            pushParagraph();
            if (!list || !list.ordered) {
                pushList();
                list = { type: 'list', ordered: true, start: Number(ordered[1]), items: [] };
            }
            list.items.push(ordered[2]);
            return;
        }

        pushList();
        paragraph.push(line);
    });

    pushParagraph();
    pushList();
    return blocks;
};

const CalloutBody = ({ text = '' }) => {
    const blocks = parseCompactMarkdownBlocks(text);
    if (!blocks.length) return null;

    return (
        <div className="space-y-3">
            {blocks.map((block, index) => {
                if (block.type === 'paragraph') {
                    return <p key={index} className="m-0 text-lg leading-8">{renderInline(block.text, `callout-p-${index}`)}</p>;
                }

                if (block.type === 'list') {
                    const Tag = block.ordered ? 'ol' : 'ul';
                    return (
                        <Tag key={index} start={block.start} className={`m-0 space-y-1 pl-5 text-lg leading-8 ${block.ordered ? 'list-decimal' : 'list-disc'}`}>
                            {block.items.map((item, itemIndex) => (
                                <li key={itemIndex}>{renderInline(item, `callout-li-${index}-${itemIndex}`)}</li>
                            ))}
                        </Tag>
                    );
                }

                if (block.type === 'rule') {
                    return <hr key={index} className="my-3 border-current opacity-20" />;
                }

                return null;
            })}
        </div>
    );
};

const MediaBlock = ({ media, placeholder, placeholderId, preview = false, onImageOpen = null }) => {
    const item = media?.[placeholderId];
    const hasMedia = item?.file_url;
    const canOpenImage = Boolean(onImageOpen);
    const caption = item?.caption || placeholder?.caption || '';
    const altText = item?.alt_text || placeholder?.alt_text || caption || placeholderId;
    const posterUrl = getDocsVideoPosterUrl(item, placeholder);
    const imageUrl = getDocsImageUrl(item);

    if (!hasMedia) {
        // Readers are not shown unfinished slots.
        if (!preview) return null;
        return (
            <div className="my-8 rounded-2xl border-2 border-dashed border-slate-300 bg-white p-8 text-center text-slate-500">
                <div className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-400">
                    <Icon name="image" className="text-xl" />
                </div>
                <div className="font-bold text-slate-700">{__('Media slot waiting for upload')}</div>
                <div className="mt-1 font-mono text-xs text-slate-400">{sprintf(__('{{media:%s}}'), placeholderId)}</div>
                {caption && <div className="mx-auto mt-3 max-w-xl text-sm leading-6 text-slate-500">{caption}</div>}
            </div>
        );
    }

    return (
        <figure className="my-8 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            {isVideoUrl(item) ? (
                <div className="aspect-video bg-slate-950">
                    <video
                        src={item.file_url}
                        poster={posterUrl || undefined}
                        controls
                        playsInline
                        preload="metadata"
                        aria-label={altText}
                        className="h-full w-full object-contain"
                    />
                </div>
            ) : (
                // A picture keeps its own shape: a phone screen is tall, and cropping would hide its buttons.
                <button
                    type="button"
                    onClick={() => canOpenImage && onImageOpen({ ...item, file_url: imageUrl, caption, alt_text: altText, poster_url: posterUrl, annotations: item.annotations || null })}
                    className={`group relative flex min-h-48 w-full items-center justify-center bg-slate-100 ${canOpenImage ? 'cursor-zoom-in' : 'cursor-default'}`}
                >
                    <span className="relative block">
                        <img className="block h-auto max-h-[36rem] w-auto max-w-full" src={imageUrl} alt={altText} loading="lazy" />
                        {hasAnnotations(item.annotations) && (
                            <AnnotationOverlay annotations={item.annotations} markerPrefix={`docs-media-${placeholderId}`} />
                        )}
                    </span>
                    {canOpenImage && (
                        <span className="absolute bottom-3 right-3 rounded-full bg-slate-950/80 px-3 py-1.5 text-xs font-bold text-white opacity-0 shadow-lg transition-opacity group-hover:opacity-100">
                            <Icon name="up-right-and-down-left-from-center" className="mr-1.5" /> {__('Open')}
                        </span>
                    )}
                </button>
            )}
            {(caption || preview) && (
                <figcaption className="border-t border-slate-100 px-5 py-3 text-sm text-slate-600">
                    {caption || <span className="font-mono text-xs text-slate-400">{sprintf(__('{{media:%s}}'), placeholderId)}</span>}
                </figcaption>
            )}
        </figure>
    );
};

export const DocsMarkdownView = ({ markdown = '', media = {}, activeTrack = 'viewer', preview = false, idPrefix = '', onImageOpen = null }) => {
    const parsed = useMemo(() => parseDocsMarkdown(markdown, { idPrefix }), [markdown, idPrefix]);
    const visibleBlocks = parsed.blocks.filter(block => block.track === 'all' || block.track === activeTrack);

    if (!visibleBlocks.length) {
        return (
            <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center text-slate-500">
                {__('No help content has been written for this track yet.')}
            </div>
        );
    }

    return (
        <div className="ct-docs-prose">
            {visibleBlocks.map((block, index) => {
                if (block.type === 'heading') {
                    // The page's own title is the h1.
                    const Tag = `h${Math.min(block.level + 1, 6)}`;
                    const classes = block.level === 1
                        ? 'font-heading mt-2 mb-5 text-3xl font-semibold tracking-normal text-slate-950 sm:text-4xl'
                        : block.level === 2
                            ? 'font-heading mt-10 mb-4 text-2xl font-semibold tracking-normal text-slate-900 sm:text-3xl'
                            : 'font-heading mt-8 mb-3 text-xl font-medium tracking-normal text-slate-900';
                    return <Tag key={`${block.id}-${index}`} id={block.id} className={`${classes} scroll-mt-28`}>{renderInline(block.text)}</Tag>;
                }

                if (block.type === 'paragraph') {
                    return <p key={index} className="mb-5 text-lg leading-8 text-slate-700">{renderInline(block.text)}</p>;
                }

                if (block.type === 'media') {
                    return <MediaBlock key={`${block.id}-${index}`} media={media} placeholder={block} placeholderId={block.id} preview={preview} onImageOpen={onImageOpen} />;
                }

                if (block.type === 'list') {
                    const Tag = block.ordered ? 'ol' : 'ul';
                    return (
                        <Tag key={index} start={block.start} className={`mb-6 space-y-2 pl-6 text-lg leading-8 text-slate-700 ${block.ordered ? 'list-decimal' : 'list-disc'}`}>
                            {block.items.map((item, itemIndex) => <li key={itemIndex}>{renderInline(item)}</li>)}
                        </Tag>
                    );
                }

                if (block.type === 'quote') {
                    return <blockquote key={index} className="my-6 border-l-4 border-emerald-400 bg-emerald-50 px-5 py-4 text-lg font-medium leading-8 text-emerald-950">{renderInline(block.text)}</blockquote>;
                }

                if (block.type === 'callout') {
                    const callout = CALLOUTS[block.variant] || CALLOUTS.note;
                    return (
                        <aside key={index} className={`my-6 rounded-2xl border px-5 py-4 shadow-sm ${callout.className}`}>
                            <div className="mb-2 flex items-center gap-2 text-sm font-bold">
                                <Icon name={callout.icon} className={`${callout.iconClassName}`} />
                                {callout.label}
                            </div>
                            <CalloutBody text={block.text} />
                        </aside>
                    );
                }

                if (block.type === 'code') {
                    return <pre key={index} className="my-6 overflow-x-auto rounded-2xl bg-slate-950 p-5 text-sm leading-6 text-slate-100"><code>{block.text}</code></pre>;
                }

                if (block.type === 'rule') {
                    return <hr key={index} className="my-10 border-slate-200" />;
                }

                return null;
            })}
        </div>
    );
};

const DocsToc = ({ parts, activeTrack }) => {
    const toc = parts.flatMap(part => {
        const partKey = `${part.scope || 'docs'}-${part.tour_id || 0}`;
        const parsed = parseDocsMarkdown(part.markdown || '', { idPrefix: partKey });
        return parsed.toc
            .filter(item => item.track === 'all' || item.track === activeTrack)
            .filter(item => item.level <= 3)
            .map(item => ({ ...item, partLabel: part.label }));
    });

    if (!toc.length) return null;

    const scrollToSection = (event, id) => {
        event.preventDefault();
        const rootNode = event.currentTarget.getRootNode();
        const selector = `#${window.CSS?.escape ? window.CSS.escape(id) : id}`;
        const target = rootNode.querySelector?.(selector) || rootNode.getElementById?.(id) || document.getElementById(id);
        target?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        if (target && window.history?.replaceState) {
            window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#${id}`);
        }
    };

    return (
        <nav className="docs-sidebar-scrollbar sticky top-8 hidden max-h-[calc(100vh-4rem)] overflow-y-auto pr-2 lg:block">
            <div className="mb-3 text-sm font-bold text-slate-600">{__('On this page')}</div>
            <div className="space-y-1">
                {toc.map((item, index) => (
                    <a
                        key={`${item.id}-${index}`}
                        href={`#${item.id}`}
                        onClick={(event) => scrollToSection(event, item.id)}
                        className={`block rounded-lg px-3 py-2 text-sm transition-colors hover:bg-white hover:text-indigo-700 ${item.level === 1 ? 'font-semibold text-slate-800' : item.level === 3 ? 'ml-4 font-medium text-slate-500' : 'font-medium text-slate-700'}`}
                    >
                        {item.title || item.text}
                    </a>
                ))}
            </div>
        </nav>
    );
};

export default function DocumentationPage({ initialTourId = 0 }) {
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [activeTrack, setActiveTrack] = useState('viewer');
    const [lightboxItem, setLightboxItem] = useState(null);
    const [lightboxZoom, setLightboxZoom] = useState(0);
    const lightboxScrollRef = useRef(null);
    const lightboxDragRef = useRef(false);
    const pressedBackdropRef = useRef(false);
    const lightboxRef = useRef(null);

    useDialog(lightboxRef, () => setLightboxItem(null), { open: Boolean(lightboxItem) });

    const tracks = useMemo(() => getDocsTracks(data?.parts), [data]);
    const tourId = useMemo(() => {
        const params = new URLSearchParams(window.location.search);
        return Number(initialTourId || params.get('tour') || 0);
    }, [initialTourId]);

    useEffect(() => {
        setLoading(true);
        apiGet(`docs/public${tourId ? `?tour_id=${tourId}` : ''}`)
            .then(result => {
                setData(result);
                setError('');
            })
            .catch(err => setError(err.message || __('Help could not be loaded.')))
            .finally(() => setLoading(false));
    }, [tourId]);

    useEffect(() => {
        setLightboxZoom(0);
        lightboxDragRef.current = false;
    }, [lightboxItem]);

    useLightboxDragPan(lightboxScrollRef, !!lightboxItem && lightboxZoom > 0, lightboxDragRef);

    const applyLightboxZoom = (level, ratioX = 0.5, ratioY = 0.5, anchorX = 0.5, anchorY = 0.5) => {
        const nextLevel = Math.max(0, Math.min(DOCS_ZOOM_SIZES.length - 1, level));
        setLightboxZoom(nextLevel);
        lightboxDragRef.current = false;

        if (nextLevel > 0) {
            scheduleLightboxScrollToRatio(lightboxScrollRef.current, ratioX, ratioY, anchorX, anchorY);
        }
    };

    const handleLightboxImageClick = (event) => {
        event.stopPropagation();
        if (lightboxDragRef.current) {
            lightboxDragRef.current = false;
            return;
        }

        const { ratioX, ratioY, anchorX, anchorY } = getLightboxCenterRatio();

        applyLightboxZoom(lightboxZoom >= DOCS_ZOOM_SIZES.length - 1 ? 0 : lightboxZoom + 1, ratioX, ratioY, anchorX, anchorY);
    };

    const handleLightboxZoomControl = (event, level) => {
        event.stopPropagation();
        applyLightboxZoom(level);
    };

    const handleLightboxBackdropClick = (event) => {
        event.stopPropagation();
        if (consumeLightboxDragClick(event, lightboxDragRef)) return;
        // While zoomed, pointer capture reports clicks on the image as clicks on the scroller.
        if (event.target === event.currentTarget && pressedBackdropRef.current) {
            setLightboxItem(null);
        }
    };

    const parts = data?.parts || [];
    const shownTrack = tracks.includes(activeTrack) ? activeTrack : tracks[0];
    const docsHeading = data?.settings?.heading || __('How to use the tours');
    const docsIntro = data?.settings?.intro || __('For the people who travel, and for those who plan it.');

    if (loading) {
        return (
            <div className="flex min-h-[55vh] items-center justify-center bg-transparent text-slate-600">
                <div className="text-center">
                    <Icon name="circle-notch" className="animate-spin mb-4 text-4xl text-indigo-600" />
                    <p className="font-bold">{__('Loading help...')}</p>
                </div>
            </div>
        );
    }

    if (error) {
        return (
            <div className="mx-auto max-w-2xl px-4 py-16 text-center">
                <div className="rounded-2xl border border-rose-200 bg-rose-50 p-8 text-rose-800">
                    <Icon name="triangle-exclamation" className="mb-4 text-3xl" />
                    <p className="font-bold">{error}</p>
                </div>
            </div>
        );
    }

    return (
        <main className="min-h-screen bg-transparent font-sans text-slate-900">
            <section className="border-b border-slate-200 bg-white">
                <div className="mx-auto max-w-7xl px-5 py-8 sm:px-6 sm:py-10 lg:px-8 lg:py-14">
                    <div className="w-full">
                        <h1 className="font-heading w-full text-4xl font-semibold tracking-normal text-slate-950 sm:text-6xl">
                            {docsHeading}
                        </h1>
                        <p className="mt-5 max-w-3xl text-lg leading-8 text-slate-600">
                            {docsIntro}
                        </p>
                        {tracks.length > 1 && (
                            <div className="mt-7 flex flex-wrap gap-3">
                                <button
                                    onClick={() => setActiveTrack('viewer')}
                                    aria-pressed={shownTrack === 'viewer'}
                                    className={`rounded-xl px-5 py-3 text-sm font-bold transition-all ${shownTrack === 'viewer' ? 'bg-slate-950 text-white shadow-lg' : 'bg-slate-100 text-slate-700 hover:bg-white hover:shadow-sm'}`}
                                >
                                    <Icon name="person-walking-luggage" className="mr-2" /> {__('For travellers')}
                                </button>
                                <button
                                    onClick={() => setActiveTrack('creator')}
                                    aria-pressed={shownTrack === 'creator'}
                                    className={`rounded-xl px-5 py-3 text-sm font-bold transition-all ${shownTrack === 'creator' ? 'bg-slate-950 text-white shadow-lg' : 'bg-slate-100 text-slate-700 hover:bg-white hover:shadow-sm'}`}
                                >
                                    <Icon name="pen-ruler" className="mr-2" /> {__('For organisers')}
                                </button>
                            </div>
                        )}
                    </div>
                </div>
            </section>

            <section className="mx-auto grid max-w-7xl gap-8 px-5 py-8 sm:px-6 sm:py-10 lg:grid-cols-[260px_minmax(0,1fr)] lg:gap-10 lg:px-8">
                <DocsToc parts={parts} activeTrack={shownTrack} />
                <div className="min-w-0">
                    <div className="space-y-10">
                        {parts.map((part) => (
                            <article key={`${part.scope}-${part.tour_id}`} className="rounded-2xl border border-slate-200 bg-white px-4 py-6 shadow-sm sm:px-8 sm:py-10">
                                {part.scope === 'tour' && (
                                    <div className="mb-8 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-bold text-amber-900">
                                        <Icon name="route" className="mr-2" /> {__('Extra guidance for this specific tour')}
                                    </div>
                                )}
                                <DocsMarkdownView
                                    markdown={part.markdown}
                                    media={mediaArrayToMap(part.media)}
                                    activeTrack={shownTrack}
                                    idPrefix={`${part.scope || 'docs'}-${part.tour_id || 0}`}
                                    onImageOpen={setLightboxItem}
                                />
                            </article>
                        ))}
                    </div>
                </div>
            </section>
            {lightboxItem && (
                <div
                    ref={lightboxRef}
                    className="fixed inset-0 z-[100000] bg-slate-950/90 outline-none"
                    onClick={handleLightboxBackdropClick}
                    role="dialog"
                    aria-modal="true"
                    aria-label={lightboxItem.caption || lightboxItem.alt_text || __('Picture')}
                    tabIndex={-1}
                >
                    <div className="absolute left-1/2 top-4 z-10 flex -translate-x-1/2 items-center gap-1 rounded-full bg-white/10 p-1 text-white shadow-lg backdrop-blur">
                        <button type="button" onClick={(event) => handleLightboxZoomControl(event, lightboxZoom + 1)} disabled={lightboxZoom >= DOCS_ZOOM_SIZES.length - 1} className="flex h-11 w-11 items-center justify-center rounded-full transition-colors hover:bg-white/15 disabled:opacity-35" aria-label={__('Zoom in')}>
                            <Icon name="magnifying-glass-plus" />
                        </button>
                        <button type="button" onClick={(event) => handleLightboxZoomControl(event, lightboxZoom - 1)} disabled={lightboxZoom === 0} className="flex h-11 w-11 items-center justify-center rounded-full transition-colors hover:bg-white/15 disabled:opacity-35" aria-label={__('Zoom out')}>
                            <Icon name="magnifying-glass-minus" />
                        </button>
                        <button type="button" onClick={(event) => handleLightboxZoomControl(event, 0)} className="flex h-11 w-11 items-center justify-center rounded-full transition-colors hover:bg-white/15" aria-label={__('Fit image')}>
                            <Icon name="compress" />
                        </button>
                    </div>
                    <button
                        type="button"
                        onClick={() => setLightboxItem(null)}
                        className="absolute right-4 top-4 z-10 flex h-11 w-11 items-center justify-center rounded-full bg-white/10 text-sm font-bold text-white backdrop-blur transition-colors hover:bg-white/20"
                        aria-label={__('Close image')}
                    >
                        <Icon name="xmark" />
                    </button>
                    <div
                        ref={lightboxScrollRef}
                        className={`h-full w-full overflow-auto custom-scrollbar ${lightboxZoom === 0 ? 'flex items-center justify-center p-4 pt-20' : 'p-8 pt-20'}`}
                        onPointerDownCapture={event => { pressedBackdropRef.current = event.target === event.currentTarget; }}
                        onClick={handleLightboxBackdropClick}
                    >
                        <figure className={`m-0 overflow-hidden rounded-2xl bg-white shadow-2xl ${lightboxZoom === 0 ? 'max-w-6xl' : 'w-max max-w-none'}`} onClick={event => event.stopPropagation()}>
                            <div className="relative bg-slate-950">
                                <img
                                    src={lightboxItem.file_url}
                                    alt={lightboxItem.alt_text || lightboxItem.caption || __('Help image')}
                                    onClick={handleLightboxImageClick}
                                    draggable={false}
                                    onDragStart={event => event.preventDefault()}
                                    className={`select-none object-contain ${lightboxZoom === 0 ? 'max-h-[82vh] w-full cursor-zoom-in' : 'h-auto max-h-none max-w-none cursor-grab'}`}
                                    style={lightboxZoom > 0 ? { width: `${DOCS_ZOOM_SIZES[lightboxZoom]}vw` } : undefined}
                                />
                                {hasAnnotations(lightboxItem.annotations) && (
                                    <AnnotationOverlay annotations={lightboxItem.annotations} markerPrefix={`docs-lightbox-${lightboxItem.id || lightboxItem.placeholder_id || 'image'}`} />
                                )}
                            </div>
                            {lightboxItem.caption && (
                                <figcaption className="border-t border-slate-200 px-5 py-3 text-sm text-slate-600">
                                    {lightboxItem.caption}
                                </figcaption>
                            )}
                        </figure>
                    </div>
                </div>
            )}
        </main>
    );
}
