import React, { useState, useEffect, useRef } from 'react';
import { apiGet, apiPost, apiDelete } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import CopyTourDialog from './CopyTourDialog';
import DocsEditor from './DocsEditor';
import Icon from '../Icon';
import { createTour, getEditUrl } from '../../utils/createTour';
import { copyTextToClipboard } from '../../utils/shareLink';

const MAX_IMPORT_BYTES = 16 * 1024 * 1024;

const readExportFile = (text) => {
    try {
        return JSON.parse(text);
    } catch (err) {
        throw new Error('This file is not an exported tour.');
    }
};

export default function TourManager() {
    const { addToast, confirmAction } = useToast();
    const [tours, setTours] = useState([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState('');
    const [creating, setCreating] = useState(false);
    const [newTourName, setNewTourName] = useState('');
    const [docsTour, setDocsTour] = useState(null);
    const [openLinkTourId, setOpenLinkTourId] = useState(null);
    const [importNotes, setImportNotes] = useState(null);
    const [tourToCopy, setTourToCopy] = useState(null);
    const fileInputRef = useRef(null);

    const fetchTours = async () => {
        setLoading(true);
        setLoadError('');
        try {
            const data = await apiGet('tours');
            setTours(data);
        } catch (err) {
            console.error("Failed to fetch tours", err);
            setLoadError(err.message);
        }
        setLoading(false);
    };

    useEffect(() => {
        fetchTours();
    }, []);

    const handleDeleteTour = async (tourId) => {
        if (!(await confirmAction('Are you sure you want to delete this tour and all its stops? This cannot be undone.', 'Delete Tour', 'Delete tour'))) return;
        try {
            await apiDelete(`tours/${tourId}`);
            fetchTours();
            addToast('Tour deleted successfully.', 'success');
        } catch (err) {
            console.error("Failed to delete", err);
            addToast(`The tour was not deleted. ${err.message}`, 'error');
        }
    };

    const handleCreateTour = async (e) => {
        e.preventDefault();
        if (!newTourName.trim()) return;
        setCreating(true);
        try {
            await createTour(newTourName);
        } catch (err) {
            addToast(`The tour was not created. ${err.message}`, 'error');
            setCreating(false);
        }
    }

    const handleExportTour = async (tourId, tourName) => {
        try {
            addToast('Preparing export...', 'info');
            const data = await apiGet(`tours/${tourId}/export`);
            
            const blob = new Blob([JSON.stringify(data)], { type: 'application/json' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `tour-export-${tourName.replace(/\s+/g, '-').toLowerCase()}-${Date.now()}.json`;
            a.click();
            window.URL.revokeObjectURL(url);
            
            addToast('Export downloaded successfully.', 'success');
        } catch (err) {
            console.error("Export failed", err);
            addToast(`The tour was not exported. ${err.message}`, 'error');
        }
    }

    const copyTourLink = async (tour, tourLink, type = 'regular') => {
        const url = new URL(tourLink);
        if (type === 'access' && tour.share_token) {
            url.searchParams.set('token', tour.share_token);
        } else {
            url.searchParams.delete('token');
        }
        setOpenLinkTourId(null);
        try {
            await copyTextToClipboard(url.toString());
            addToast(type === 'access' ? 'Access link copied!' : 'Link copied!', 'success');
        } catch (error) {
            addToast(error.message, 'error');
        }
    };

    const addExampleTour = async () => {
        setCreating(true);
        try {
            const { tour_id: tourId } = await apiPost('tours/import', { example: true });
            const added = (await apiGet('tours')).find(tour => Number(tour.id) === tourId);
            window.location.assign(added.url);
        } catch (err) {
            addToast(`The example tour was not added. ${err.message}`, 'error');
            setCreating(false);
        }
    };

    const handleCopied = ({ name, url }) => {
        setTourToCopy(null);
        if (url) {
            window.location.assign(getEditUrl(url));
            return;
        }
        fetchTours();
        addToast(`${name} is in the list, with the date of today in its name.`, 'success');
    };

    const handleImportTour = (e) => {
        const file = e.target.files[0];
        if (!file) return;
        if (file.size > MAX_IMPORT_BYTES) {
            addToast('Import files must be 16 MiB or smaller.', 'error');
            e.target.value = '';
            return;
        }

        const reader = new FileReader();
        reader.onload = async (event) => {
            try {
                setCreating(true);
                addToast('Importing tour... this may take a moment.', 'info');
                setImportNotes(null);
                const { notes } = await apiPost('tours/import', readExportFile(event.target.result));

                fetchTours();
                setImportNotes(notes);
                addToast('The tour was imported.', 'success');
            } catch (err) {
                console.error("Import failed", err);
                addToast(`The tour was not imported. ${err.message}`, 'error');
            } finally {
                setCreating(false);
                if (fileInputRef.current) fileInputRef.current.value = null; // reset input
            }
        };
        reader.onerror = () => {
            setCreating(false);
            addToast('The import file could not be read.', 'error');
            if (fileInputRef.current) fileInputRef.current.value = null;
        };
        reader.readAsText(file);
    }

    if (docsTour) {
        return (
            <div className="p-6 max-w-7xl mx-auto">
                <DocsEditor
                    scope="tour"
                    tourId={docsTour.id}
                    title={`${docsTour.name} Help`}
                    onBack={() => setDocsTour(null)}
                />
            </div>
        );
    }

    return (
        <div className="p-6 max-w-6xl mx-auto">
            <div className="flex justify-between items-center mb-6">
                <h1 className="text-3xl font-bold text-slate-800">Community Tours Dashboard</h1>
            </div>
            
            <div className="bg-white shadow rounded-lg p-6 mb-8 border border-slate-200">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-3">
                    <h2 className="text-lg font-bold text-slate-800">Create New Tour</h2>
                    <div className="flex items-center gap-2">
                        <input 
                            type="file" 
                            accept=".json" 
                            className="hidden" 
                            ref={fileInputRef} 
                            onChange={handleImportTour} 
                        />
                        <button 
                            onClick={() => fileInputRef.current?.click()}
                            disabled={creating}
                            className="text-sm font-bold text-indigo-600 bg-indigo-50 hover:bg-indigo-100 px-4 py-2 rounded-lg transition-colors flex items-center"
                        >
                            <Icon name="file-import" className="mr-2" /> Import JSON
                        </button>
                    </div>
                </div>
                
                <form onSubmit={handleCreateTour} className="flex gap-3">
                    <input 
                        type="text" 
                        placeholder="Name of the tour"
                        className="flex-1 border border-slate-300 rounded-lg px-4 py-2.5 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"
                        value={newTourName}
                        onChange={e => setNewTourName(e.target.value)}
                        required
                    />
                    <button 
                        type="submit"
                        disabled={creating}
                        className="bg-indigo-600 hover:bg-indigo-700 text-white px-6 py-2.5 rounded-lg text-sm font-bold transition-colors disabled:opacity-50 whitespace-nowrap shadow-sm"
                    >
                        {creating ? 'Processing...' : '+ Create & Edit'}
                    </button>
                </form>
                {importNotes?.length > 0 && (
                    <div role="status" className="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                        <p className="font-bold">Please check the imported tour</p>
                        <ul className="mt-1 list-disc pl-5">
                            {importNotes.map(note => <li key={note}>{note}</li>)}
                        </ul>
                    </div>
                )}
            </div>

            <div className="bg-white shadow rounded-lg p-6">
                <h2 className="text-xl font-semibold mb-4">Existing Tours</h2>
                {loading ? (
                    <div className="flex items-center text-gray-500">
                        <Icon name="circle-notch" className="animate-spin mr-2" /> Loading tours...
                    </div>
                ) : loadError ? (
                    <div role="alert" className="text-sm text-slate-700">
                        <p>The list of tours could not be loaded. {loadError}</p>
                        <button type="button" onClick={fetchTours} className="mt-3 rounded-lg bg-indigo-600 px-4 py-2 font-bold text-white hover:bg-indigo-700">Try again</button>
                    </div>
                ) : tours.length > 0 ? (
                    <div className="space-y-4">
                        {tours.map(tour => {
                            const tourLink = tour.url;

                            return (
                            <div key={tour.id} className="border border-gray-200 rounded-xl p-5 flex flex-col md:flex-row md:items-center justify-between gap-4 transition-colors hover:border-indigo-200 hover:shadow-sm">
                                <div>
                                    <h3 className="font-bold text-lg text-slate-800 flex items-center">
                                        {tour.name} {tour.year ? <span className="text-indigo-600 ml-2 text-sm px-2 py-0.5 bg-indigo-50 rounded-md">({tour.year})</span> : ''}
                                    </h3>
                                    <div className="mt-3 text-xs text-gray-500 flex flex-col gap-1.5">
                                        <div>Shortcode: <code className="bg-slate-100 px-1.5 py-0.5 rounded font-mono text-indigo-700 border border-slate-200">[community_tour id="{tour.id}"]</code></div>
                                        <div className="flex items-center">
                                            Direct Link: <a href={tourLink} target="_blank" rel="noreferrer" className="text-indigo-500 hover:underline ml-1">{new URL(tourLink).pathname}</a>
                                            <span className="relative ml-2 inline-flex">
                                                <button
                                                    onClick={() => {
                                                        const canAccess = (tour.token_links_enabled === undefined || tour.token_links_enabled == 1) && !!tour.share_token;
                                                        if (canAccess) setOpenLinkTourId(openLinkTourId === tour.id ? null : tour.id);
                                                        else copyTourLink(tour, tourLink, 'regular');
                                                    }}
                                                    className="text-slate-400 hover:text-slate-700 flex items-center bg-slate-50 border border-slate-200 p-1 rounded"
                                                    title="Copy to clipboard"
                                                >
                                                    <i className="dashicons dashicons-admin-page text-sm"></i>
                                                </button>
                                                {openLinkTourId === tour.id && (
                                                    <div className="absolute left-0 top-full z-20 mt-1 w-40 overflow-hidden rounded-lg border border-slate-200 bg-white py-1 shadow-xl">
                                                        <button type="button" onClick={() => copyTourLink(tour, tourLink, 'regular')} className="block w-full px-3 py-2 text-left text-xs font-bold text-slate-700 hover:bg-slate-50">Regular link</button>
                                                        <button type="button" onClick={() => copyTourLink(tour, tourLink, 'access')} className="block w-full px-3 py-2 text-left text-xs font-bold text-amber-700 hover:bg-amber-50">Access link</button>
                                                    </div>
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <div className="flex gap-2">
                                    <a 
                                        href={tour.docs_url}
                                        target="_blank" 
                                        rel="noreferrer"
                                        className="bg-emerald-50 text-emerald-700 border border-emerald-100 px-3 py-2 rounded-lg text-sm font-bold hover:bg-emerald-100 transition-colors flex items-center justify-center"
                                        title="View Help"
                                    >
                                        <Icon name="book-open" />
                                    </a>
                                    <button 
                                        onClick={() => setDocsTour(tour)}
                                        className="bg-amber-50 text-amber-700 border border-amber-100 px-3 py-2 rounded-lg text-sm font-bold hover:bg-amber-100 transition-colors flex items-center justify-center"
                                        title="Edit Help"
                                    >
                                        <Icon name="pen-to-square" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setTourToCopy(tour)}
                                        className="bg-slate-50 text-slate-700 border border-slate-200 px-3 py-2 rounded-lg text-sm font-bold hover:bg-slate-100 transition-colors flex items-center justify-center"
                                        title="Make a new tour from this one"
                                    >
                                        Copy
                                    </button>
                                    <button 
                                        onClick={() => handleExportTour(tour.id, tour.name)}
                                        className="bg-slate-50 text-slate-600 border border-slate-200 px-3 py-2 rounded-lg text-sm font-bold hover:bg-slate-100 transition-colors flex items-center justify-center"
                                        title="Export Tour (JSON)"
                                    >
                                        <Icon name="download" />
                                    </button>
                                    <a 
                                        href={getEditUrl(tourLink)}
                                        target="_blank" 
                                        rel="noreferrer"
                                        className="bg-indigo-50 text-indigo-700 border border-indigo-100 px-4 py-2 rounded-lg text-sm font-bold hover:bg-indigo-100 transition-colors flex items-center justify-center shadow-sm"
                                    >
                                        <i className="dashicons dashicons-admin-customizer mr-1"></i> Open Creator
                                    </a>
                                    <button 
                                        onClick={() => handleDeleteTour(tour.id)} 
                                        className="bg-red-50 text-red-600 border border-red-100 px-3 py-2 rounded-lg text-sm font-bold hover:bg-red-100 transition-colors flex items-center justify-center"
                                        title="Delete Tour"
                                    >
                                        <i className="dashicons dashicons-trash"></i>
                                    </button>
                                </div>
                            </div>
                            );
                        })}
                    </div>
                ) : (
                    <div className="text-center py-10 border-2 border-dashed border-slate-200 rounded-xl bg-slate-50">
                        <Icon name="map" className="text-4xl text-slate-300 mb-3" />
                        <p className="font-medium text-slate-700">There are no tours yet.</p>
                        <p className="mx-auto mt-2 max-w-md text-sm text-slate-600">Create one above, or look around in an example first: three days on Lake Lucerne, with a map, pictures and a few stories. Only administrators can see it, and you can delete it at any time.</p>
                        <button type="button" onClick={addExampleTour} disabled={creating} className="mt-4 rounded-lg border border-indigo-200 bg-white px-5 py-2.5 text-sm font-bold text-indigo-700 transition-colors hover:bg-indigo-50 disabled:opacity-50">
                            {creating ? 'Adding…' : 'Add the example tour'}
                        </button>
                    </div>
                )}
            </div>
            {tourToCopy && <CopyTourDialog tour={tourToCopy} onClose={() => setTourToCopy(null)} onCopied={handleCopied} />}
        </div>
    );
}
