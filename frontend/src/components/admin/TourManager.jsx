import React, { useState, useEffect, useRef } from 'react';
import { apiGet, apiPost, apiDelete } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import CopyTourDialog from './CopyTourDialog';
import DocsEditor from './DocsEditor';
import FirstSteps from './FirstSteps';
import TourCard from './TourCard';
import Icon from '../Icon';
import { createTour, getEditUrl } from '../../utils/createTour';
import { __, sprintf } from '../../i18n';

const MAX_IMPORT_BYTES = 16 * 1024 * 1024;

const readExportFile = (text) => {
    try {
        return JSON.parse(text);
    } catch (err) {
        throw new Error(__('This file is not an exported tour.'));
    }
};

export default function TourManager({ onSettingsSaved }) {
    const { addToast, confirmAction } = useToast();
    const [tours, setTours] = useState([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState('');
    const [creating, setCreating] = useState(false);
    const [newTourName, setNewTourName] = useState('');
    const [docsTour, setDocsTour] = useState(null);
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
        if (!(await confirmAction(__('The tour goes with its stops, stories and photos. This cannot be undone.'), __('Delete this tour?'), __('Delete tour')))) return;
        try {
            await apiDelete(`tours/${tourId}`);
            fetchTours();
            addToast(__('The tour was deleted.'), 'success');
        } catch (err) {
            console.error("Failed to delete", err);
            addToast(sprintf(__('The tour was not deleted. %s'), err.message), 'error');
        }
    };

    const handleCreateTour = async (e) => {
        e.preventDefault();
        if (!newTourName.trim()) return;
        setCreating(true);
        try {
            await createTour(newTourName);
        } catch (err) {
            addToast(sprintf(__('The tour was not created. %s'), err.message), 'error');
            setCreating(false);
        }
    }

    const handleExportTour = async (tourId, tourName) => {
        try {
            addToast(__('One moment, the file is being made.'), 'info');
            const data = await apiGet(`tours/${tourId}/export`);
            
            const blob = new Blob([JSON.stringify(data)], { type: 'application/json' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `tour-export-${tourName.replace(/\s+/g, '-').toLowerCase()}-${Date.now()}.json`;
            a.click();
            window.URL.revokeObjectURL(url);
            
            addToast(__('The file was saved.'), 'success');
        } catch (err) {
            console.error("Export failed", err);
            addToast(sprintf(__('The tour was not exported. %s'), err.message), 'error');
        }
    }

    const addExampleTour = async () => {
        setCreating(true);
        try {
            const { url } = await apiPost('tours/import', { example: true });
            window.location.assign(url);
        } catch (err) {
            addToast(sprintf(__('The example tour was not added. %s'), err.message), 'error');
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
        addToast(sprintf(__('%s is in the list, with the date of today in its name.'), name), 'success');
    };

    const handleImportTour = (e) => {
        const file = e.target.files[0];
        if (!file) return;
        if (file.size > MAX_IMPORT_BYTES) {
            addToast(__('Import files must be 16 MiB or smaller.'), 'error');
            e.target.value = '';
            return;
        }

        const reader = new FileReader();
        reader.onload = async (event) => {
            try {
                setCreating(true);
                addToast(__('Importing tour... this may take a moment.'), 'info');
                setImportNotes(null);
                const { notes } = await apiPost('tours/import', readExportFile(event.target.result));

                fetchTours();
                setImportNotes(notes);
                addToast(__('The tour was imported.'), 'success');
            } catch (err) {
                console.error("Import failed", err);
                addToast(sprintf(__('The tour was not imported. %s'), err.message), 'error');
            } finally {
                setCreating(false);
                if (fileInputRef.current) fileInputRef.current.value = null; // reset input
            }
        };
        reader.onerror = () => {
            setCreating(false);
            addToast(__('The import file could not be read.'), 'error');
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
                    title={sprintf(__('%s Help'), docsTour.name)}
                    onBack={() => setDocsTour(null)}
                />
            </div>
        );
    }

    return (
        <div className="mx-auto max-w-6xl p-3 sm:p-6">
            <div className="flex justify-between items-center mb-6">
                <h1 className="text-3xl font-bold text-slate-800">{__('Community Tours')}</h1>
            </div>
            {!loading && !loadError && <FirstSteps hasTours={tours.length > 0} isBusy={creating} onAddExample={addExampleTour} onSettingsSaved={onSettingsSaved} />}
            
            <div className="bg-white shadow rounded-lg p-6 mb-8 border border-slate-200">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-3">
                    <h2 className="text-lg font-bold text-slate-800">{__('New tour')}</h2>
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
                            <Icon name="file-import" className="mr-2" /> {__('Import a tour')}
                        </button>
                    </div>
                </div>
                
                <form onSubmit={handleCreateTour} className="flex flex-col gap-3 sm:flex-row">
                    <input 
                        type="text" 
                        placeholder={__('Name of the tour')}
                        aria-label={__('Name of the tour')}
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
                        {creating ? __('One moment…') : __('Create')}
                    </button>
                </form>
                {importNotes?.length > 0 && (
                    <div role="status" className="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                        <p className="font-bold">{__('Please check the imported tour')}</p>
                        <ul className="mt-1 list-disc pl-5">
                            {importNotes.map(note => <li key={note}>{note}</li>)}
                        </ul>
                    </div>
                )}
            </div>

            <div className="bg-white shadow rounded-lg p-6">
                <h2 className="text-xl font-semibold mb-4">{__('Your tours')}</h2>
                {loading ? (
                    <div className="flex items-center text-gray-500">
                        <Icon name="circle-notch" className="animate-spin mr-2" /> {__('Loading tours...')}
                    </div>
                ) : loadError ? (
                    <div role="alert" className="text-sm text-slate-700">
                        <p>{sprintf(__('The list of tours could not be loaded. %s'), loadError)}</p>
                        <button type="button" onClick={fetchTours} className="mt-3 rounded-lg bg-indigo-600 px-4 py-2 font-bold text-white hover:bg-indigo-700">{__('Try again')}</button>
                    </div>
                ) : tours.length > 0 ? (
                    <ul className="space-y-4">
                        {tours.map(tour => (
                            <TourCard
                                key={tour.id}
                                tour={tour}
                                onDelete={() => handleDeleteTour(tour.id)}
                                onEditHelp={() => setDocsTour(tour)}
                                onExport={() => handleExportTour(tour.id, tour.name)}
                                onMakeCopy={() => setTourToCopy(tour)}
                            />
                        ))}
                    </ul>
                ) : (
                    <div className="text-center py-10 border-2 border-dashed border-slate-200 rounded-xl bg-slate-50">
                        <Icon name="map" className="text-4xl text-slate-300 mb-3" />
                        <p className="font-medium text-slate-700">{__('There are no tours yet.')}</p>
                    </div>
                )}
            </div>
            {tourToCopy && <CopyTourDialog tour={tourToCopy} onClose={() => setTourToCopy(null)} onCopied={handleCopied} />}
        </div>
    );
}
