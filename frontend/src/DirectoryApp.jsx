import React, { useState, useEffect, useMemo } from 'react';
import { apiClient } from './api/client';
import Icon from './components/Icon';
import NewTourButton from './components/NewTourButton';
import { getLoginUrl } from './utils/accountLinks';
import { __, _n, sprintf } from './i18n';

const normalizeDirectoryTours = (value) => (
    Array.isArray(value)
        ? value.filter(tour => (
            tour
            && typeof tour === 'object'
            && typeof tour.name === 'string'
            && (typeof tour.url === 'string' || typeof tour.slug === 'string')
        ))
        : []
);

// --- NEW COMPONENT: Dynamic Collage ---
const TourCoverCollage = ({ images, name }) => {
    // Helper to keep hover zooms contained inside their specific grid cell
    const GridImg = ({ src }) => (
        <div className="relative w-full h-full overflow-hidden bg-slate-100">
            <img src={src} alt={name} loading="lazy" decoding="async" className="absolute inset-0 w-full h-full object-cover group-hover:scale-110 transition-transform duration-700" />
        </div>
    );

    if (!images || images.length === 0) {
        return (
            <div className="w-full h-full flex items-center justify-center text-slate-300 bg-slate-50">
                <Icon name="map" className="text-4xl" />
            </div>
        );
    }

    if (images.length === 1) {
        return <GridImg src={images[0]} />;
    }

    if (images.length === 2) {
        return (
            <div className="w-full h-full grid grid-cols-2 gap-1 bg-white">
                <GridImg src={images[0]} />
                <GridImg src={images[1]} />
            </div>
        );
    }

    if (images.length === 3) {
        return (
            <div className="w-full h-full grid grid-cols-2 gap-1 bg-white">
                <GridImg src={images[0]} />
                <div className="grid grid-rows-2 gap-1">
                    <GridImg src={images[1]} />
                    <GridImg src={images[2]} />
                </div>
            </div>
        );
    }

    // 4 images
    return (
        <div className="w-full h-full grid grid-cols-2 grid-rows-2 gap-1 bg-white">
            <GridImg src={images[0]} />
            <GridImg src={images[1]} />
            <GridImg src={images[2]} />
            <GridImg src={images[3]} />
        </div>
    );
};

export default function DirectoryApp() {
    const [tours, setTours] = useState([]);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [yearFilter, setYearFilter] = useState('all');
    const [showFilters, setShowFilters] = useState(false);
    const [page, setPage] = useState(1);
    const [hasMore, setHasMore] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const [loadError, setLoadError] = useState(false);
    const helpBaseSlug = window.communityTourData?.baseSlug || 'tour';
    const docsPageUrl = window.communityTourData?.docsPageUrl || `${window.location.origin}/${helpBaseSlug}/help/`;

    useEffect(() => {
        const controller = new AbortController();
        apiClient('tours/directory?page=1&per_page=24', { signal: controller.signal })
            .then(async response => {
                const data = await response.json();
                setTours(normalizeDirectoryTours(data));
                setHasMore(response.headers.get('X-Community-Tour-Has-More') === '1');
                setLoading(false);
            })
            .catch(err => {
                if (err?.name === 'AbortError') return;
                const loginRequired = err?.status === 401
                    || err.message.includes('401')
                    || err.message.toLowerCase().includes('log in');
                if (loginRequired) {
                    setTours(null);
                } else {
                    console.error('Failed to load tours:', err);
                    setLoadError(true);
                }
                setLoading(false);
            });
        return () => controller.abort();
    }, []);

    const loadMoreTours = async () => {
        if (loadingMore || !hasMore) return;
        setLoadingMore(true);
        setLoadError(false);
        const nextPage = page + 1;
        try {
            const response = await apiClient(`tours/directory?page=${nextPage}&per_page=24`);
            const data = await response.json();
            setTours(current => {
                const existing = Array.isArray(current) ? current : [];
                const incoming = normalizeDirectoryTours(data);
                const byId = new Map(existing.map(tour => [tour.id, tour]));
                incoming.forEach(tour => byId.set(tour.id, tour));
                return Array.from(byId.values());
            });
            setPage(nextPage);
            setHasMore(response.headers.get('X-Community-Tour-Has-More') === '1');
        } catch (err) {
            console.error('Failed to load more tours:', err);
            setLoadError(true);
        } finally {
            setLoadingMore(false);
        }
    };

    // The server drops tours a visitor may not see after paginating, so a page can
    // be empty; search and the year list also need every page.
    const needsMore = hasMore && !loadingMore && !loadError && Array.isArray(tours)
        && (tours.length === 0 || showFilters || search !== '' || yearFilter !== 'all');
    useEffect(() => {
        if (needsMore) loadMoreTours();
    });

    const availableYears = useMemo(() => {
        const tourList = Array.isArray(tours) ? tours : [];
        const years = new Set(tourList.map(t => t.year).filter(Boolean));
        return Array.from(years).sort((a, b) => b - a); // Descending
    }, [tours]);

    const filteredTours = useMemo(() => {
        const tourList = Array.isArray(tours) ? tours : [];
        return tourList.filter(tour => {
            const matchesSearch = tour.name.toLowerCase().includes(search.toLowerCase()) || 
                                  (tour.description && tour.description.toLowerCase().includes(search.toLowerCase()));
            const matchesYear = yearFilter === 'all' || tour.year === yearFilter;
            return matchesSearch && matchesYear;
        });
    }, [tours, search, yearFilter]);

    const groupedTours = useMemo(() => {
        const groups = {};
        filteredTours.forEach(tour => {
            const y = tour.year || 'Ongoing / Other';
            if (!groups[y]) groups[y] = [];
            groups[y].push(tour);
        });
        return groups;
    }, [filteredTours]);

    if (loading || (hasMore && !loadError && Array.isArray(tours) && tours.length === 0)) {
        return (
            <div className="flex flex-col items-center justify-center py-20 text-slate-600">
                <Icon name="circle-notch" className="animate-spin text-4xl text-indigo-500 mb-4" />
                <p className="font-medium">{__('Loading available tours...')}</p>
            </div>
        );
    }

    if (tours === null) {
        return (
            <div className="py-16 px-4 text-center max-w-lg mx-auto bg-white rounded-2xl shadow-sm border border-slate-200 mt-8">
                <div className="w-16 h-16 bg-indigo-50 rounded-full flex items-center justify-center mx-auto mb-4">
                    <Icon name="lock" className="text-indigo-500 text-2xl" />
                </div>
                <h3 className="text-xl font-bold text-slate-700 mb-2">{__('Please log in')}</h3>
                <p className="text-slate-600 text-sm">{__('You see your tours after logging in.')}</p>
                <a href={getLoginUrl()} className="mt-6 inline-flex min-h-11 items-center bg-indigo-600 hover:bg-indigo-700 text-white px-6 rounded-lg font-bold transition-colors">{__('Log in')}</a>
            </div>
        );
    }

    if (loadError && tours.length === 0) {
        return (
            <div role="alert" className="py-16 px-4 text-center max-w-lg mx-auto bg-white rounded-2xl shadow-sm border border-slate-200 mt-8">
                <h3 className="text-xl font-bold text-slate-700 mb-2">{__('The tours could not be loaded')}</h3>
                <p className="text-slate-600 text-sm">{__('Check your connection and try again.')}</p>
                <button type="button" onClick={() => window.location.reload()} className="mt-6 min-h-11 bg-indigo-600 hover:bg-indigo-700 text-white px-6 py-2.5 rounded-lg font-bold transition-colors">{__('Try again')}</button>
            </div>
        );
    }

    if (Array.isArray(tours) && tours.length === 0) {
        return (
            <div className="py-16 px-4 text-center max-w-lg mx-auto bg-white rounded-2xl shadow-sm border border-slate-200 mt-8">
                <div className="w-16 h-16 bg-slate-50 rounded-full flex items-center justify-center mx-auto mb-4">
                    <Icon name="map-location-dot" className="text-slate-300 text-2xl" />
                </div>
                <h3 className="text-xl font-bold text-slate-700 mb-2">{__('No tours yet')}</h3>
                <p className="text-slate-600 text-sm">{__('There is no tour that you can open at the moment.')}</p>
                <NewTourButton className="mx-auto mt-6" />
            </div>
        );
    }

    return (
        <div className="max-w-7xl mx-auto py-8 px-4 sm:px-6 lg:px-8 text-slate-800">
            {/* Header & Controls */}
            <div className="flex flex-col md:flex-row justify-between items-start md:items-end mb-8 gap-4">
                <div>
                    <h2 className="text-3xl font-extrabold text-slate-900 tracking-tight">{__('Tours')}</h2>
                </div>
                <div className="flex flex-wrap gap-2">
                <a
                    href={docsPageUrl}
                    target="_blank"
                    rel="noreferrer"
                    className="min-h-11 px-4 rounded-lg font-bold text-sm transition-colors flex items-center bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 shadow-sm"
                >
                        <Icon name="circle-question" className="mr-2" /> {__('Help')}
                    </a>
                    <button 
                        onClick={() => setShowFilters(!showFilters)}
                        aria-expanded={showFilters}
                        className={`min-h-11 px-4 rounded-lg font-bold text-sm transition-colors flex items-center ${showFilters ? 'bg-indigo-100 text-indigo-700' : 'bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 shadow-sm'}`}
                    >
                        <Icon name="magnifying-glass" className="mr-2" /> {showFilters ? __('Hide search') : __('Search')}
                    </button>
                    <NewTourButton />
                </div>
            </div>

            {/* Expandable Filter Section */}
            {showFilters && (
                <div className="bg-white p-5 rounded-xl border border-slate-200 shadow-sm mb-10 flex flex-col sm:flex-row gap-4 animate-in fade-in slide-in-from-top-4 duration-300">
                    <div className="flex-1 relative">
                        <Icon name="magnifying-glass" className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-600" />
                        <input 
                            type="search"
                            aria-label={__('Search the tours')}
                            placeholder={__('Name or description')}
                            className="w-full pl-10 pr-4 min-h-11 bg-slate-50 border border-slate-300 rounded-lg text-base focus:ring-2 focus:ring-indigo-500 focus:bg-white outline-none transition-all"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </div>
                    <div className="sm:w-48 shrink-0">
                        <select
                            aria-label={__('Year')}
                            className="w-full px-4 min-h-11 bg-slate-50 border border-slate-300 rounded-lg text-base focus:ring-2 focus:ring-indigo-500 focus:bg-white outline-none transition-all cursor-pointer"
                            value={yearFilter}
                            onChange={(e) => setYearFilter(e.target.value)}
                        >
                            <option value="all">{__('All years')}</option>
                            {availableYears.map(year => (
                                <option key={year} value={year}>{year}</option>
                            ))}
                        </select>
                    </div>
                </div>
            )}

            {/* Tour Grid Grouped by Year */}
            {Object.keys(groupedTours).length === 0 ? (
                <div className="text-center py-12 text-slate-600 bg-white rounded-xl border border-slate-200 border-dashed">
                    <p>{__('No tour matches your search.')}</p>
                    <button onClick={() => { setSearch(''); setYearFilter('all'); }} className="min-h-11 px-3 text-indigo-700 font-bold mt-2 hover:underline">{__('Show all tours')}</button>
                </div>
            ) : (
                Object.entries(groupedTours)
                    .sort((a, b) => (b[0] === 'Ongoing / Other' ? -1 : parseInt(b[0]) - parseInt(a[0]))) // Sort descending
                    .map(([year, yearTours]) => (
                    <div key={year} className="mb-12 last:mb-0">
                        <div className="flex items-center gap-4 mb-6">
                            <h3 className="text-2xl font-bold text-slate-800">{year === 'Ongoing / Other' ? __('Ongoing / Other') : year}</h3>
                            <div className="h-px bg-slate-200 flex-1"></div>
                        </div>
                        <div className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,18rem),1fr))] gap-6">
                            {yearTours.map(tour => (
                                <div 
                                    key={tour.id} 
                                    className="group flex flex-col bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-sm hover:shadow-xl hover:border-indigo-300 transition-all duration-300"
                                >
                                    <div className="aspect-[16/9] bg-slate-100 relative overflow-hidden shrink-0">
                                        <TourCoverCollage images={tour.images} name={tour.name} />
                                        <div className="absolute inset-0 bg-gradient-to-t from-slate-900/60 to-transparent opacity-0 group-hover:opacity-100 transition-opacity pointer-events-none"></div>
                                        {tour.year && (
                                            <div className="absolute top-3 right-3 bg-white/90 backdrop-blur-md text-slate-800 text-xs font-bold px-2.5 py-1 rounded-md shadow-sm pointer-events-none z-10">
                                                {tour.year}
                                            </div>
                                        )}
                                    </div>
                                    <div className="p-5 flex flex-col flex-1">
                                        <h4 className="text-lg font-bold text-slate-900 leading-tight mb-2 group-hover:text-indigo-600 transition-colors">{tour.name}</h4>
                                        <p className="text-sm text-slate-600 line-clamp-3 mb-4 flex-1">
                                            {tour.description || __('No description provided.')}
                                        </p>
                                        <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100 mt-auto">
                                            <div className="flex items-center text-xs font-bold text-slate-600 bg-slate-50 px-2.5 py-1.5 rounded-md border border-slate-100">
                                                <Icon name="calendar" className="text-indigo-500 mr-1.5" /> {sprintf(_n('%d day', '%d days', Number(tour.days_count)), tour.days_count)}
                                            </div>
                                            {tour.distance > 0 && (
                                                <div className="flex items-center text-xs font-bold text-slate-600 bg-slate-50 px-2.5 py-1.5 rounded-md border border-slate-100">
                                                    <Icon name="route" className="text-emerald-500 mr-1.5" /> {sprintf(__('%s km'), tour.distance.toFixed(0))}
                                                </div>
                                            )}
                                        </div>
                                        <div className="mt-4 grid grid-cols-2 gap-2">
                                            <a
                                                href={tour.url}
                                                className="flex min-h-11 items-center justify-center rounded-lg bg-indigo-600 px-3 text-sm font-bold text-white transition-colors hover:bg-indigo-700"
                                            >
                                                {__('Open tour')}
                                            </a>
                                  <a
                                      href={tour.docs_url || `${docsPageUrl}?tour=${tour.id}`}
                                      target="_blank"
                                      rel="noreferrer"
                                      className="flex min-h-11 items-center justify-center rounded-lg bg-slate-100 px-3 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-200"
                                  >
                                                {__('Help')}
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                ))
            )}
            {hasMore && (
                <div className="mt-10 text-center">
                    {loadError && <p role="alert" className="mb-3 text-sm font-bold text-rose-600">{__('More tours could not be loaded. Please try again.')}</p>}
                    <button
                        type="button"
                        onClick={loadMoreTours}
                        disabled={loadingMore}
                        className="rounded-xl border border-indigo-200 bg-white px-6 py-3 text-sm font-bold text-indigo-700 shadow-sm transition hover:bg-indigo-50 disabled:cursor-wait disabled:opacity-60"
                    >
                        {loadingMore ? __('Loading more tours…') : __('Load more tours')}
                    </button>
                </div>
            )}
        </div>
    );
}
