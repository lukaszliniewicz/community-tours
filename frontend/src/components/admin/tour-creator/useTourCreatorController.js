import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { apiPost } from '../../../api/client';
import {
    convertHeicToJpeg,
    getHeicConversionErrorMessage,
    isHeicFile
} from '../../../utils/heicUtils';
import { useToast } from '../../../context/ToastContext';
import { useMediaQuery } from '../../../hooks/useMediaQuery';
import { getStopAddress } from '../../../utils/tourUtils';
import {
    normalizeMediaItem,
    uniqueMediaItems
} from '../../../utils/mediaUtils';
import {
    createTextDrawing,
    getDrawingRemover,
    isTextDrawing,
    readDrawings,
    serializeDrawings
} from './drawingModel';
import {
    DEFAULT_STOP_TYPE_LABELS,
    changeStop,
    clearLinesOfMovedStop,
    createDraftId,
    flattenCreatorStops,
    getLegKey,
    getNewStopCoords,
    getRouteModeOptions,
    getTimezoneOptions,
    hasUnsavedChanges,
    isDrawnLine,
    isGeneratedRouteMode,
    moveCreatorStop,
    needsGeneration,
    reorderCreatorDays,
    selectBestRouteMode,
    stepCreatorDay,
    stepCreatorStop
} from './tourCreatorModel';
import useCreatorDraft from './useCreatorDraft';
import useTourPublisher from './useTourPublisher';
import { __, _n, sprintf } from '../../../i18n';

// Generates a local thumbnail for chosen photos
const generateThumb = (file) => new Promise((resolve) => {
    if (!file.type.startsWith('image/')) return resolve(null);
    const reader = new FileReader();
    reader.onload = (e) => {
        const img = new Image();
        img.onload = () => {
            const canvas = document.createElement('canvas');
            const ctx = canvas.getContext('2d');
            const ratio = Math.min(1, 480 / img.width);
            canvas.width = img.width * ratio; canvas.height = img.height * ratio;
            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
            resolve(canvas.toDataURL('image/jpeg', 0.6));
        };
        img.onerror = () => resolve(null);
        img.src = e.target.result;
    };
    reader.onerror = () => resolve(null);
    reader.readAsDataURL(file);
});

const NO_DAYS = [];
const NO_LEGS = {};

const mapStops = (days, stopId, change) => days.map(day => (
    (day.stops || []).some(stop => stop.id === stopId)
        ? { ...day, stops: day.stops.map(stop => (stop.id === stopId ? change(stop) : stop)) }
        : day
));

const hasSameCoords = (first, second) => first?.[0] === second?.[0] && first?.[1] === second?.[1];

export default function useTourCreatorController(tourId) {
    const { addToast, confirmAction } = useToast();
    const { draft, getDraft, loadError, retry, tour, updateDraft } = useCreatorDraft(tourId);
    const [expandedDayIds, setExpandedDayIds] = useState({});
    const [ghostMedia, setGhostMedia] = useState([]); // Photos not yet used for a stop
    const [activeDrawingLeg, setActiveDrawingLeg] = useState(null);
    const drawingRef = useRef(null);
    const mapRef = useRef(null);

    // A phone shows either the panel or the map.
    const isWide = useMediaQuery('(min-width: 768px)');
    const [isMapOpen, setIsMapOpen] = useState(false);
    // Places the map should move to: a new list each time it is asked for.
    const [shownPlaces, setShownPlaces] = useState(null);
    const [isPlacingStop, setIsPlacingStop] = useState(false);
    // The text being written for the map: { index } of an existing one, or {} for a new one.
    const [editedText, setEditedText] = useState(null);

    const [activeTab, setActiveTab] = useState('stops'); // stops, media, annotations, docs, settings
    // { type: 'day', dayId } | { type: 'stop', dayId, stopId, isNew } | { type: 'leg', dayId, stopId, nextStopId, legKey }
    const [selection, setSelection] = useState(null);
    const lastDayIdRef = useRef(null);
    const [activeGhostId, setActiveGhostId] = useState(null);
    const [calculations, setCalculations] = useState(0);
    // The last request for each line: a line can be changed again while it is being calculated.
    const lineRequests = useRef({});
    const [routeErrors, setRouteErrors] = useState([]);
    const [pickerConfig, setPickerConfig] = useState(null);

    const publisher = useTourPublisher({ addToast, confirmAction, getDraft, tourId, updateDraft });
    const handlePublish = async () => {
        drawingRef.current?.commit();
        await publisher.publish();
    };

    // Asked at the moment of leaving, because a line that is still being drawn is not in the draft yet.
    const hasUnsavedWork = () => {
        drawingRef.current?.commit();
        return ghostMedia.length > 0 || (Boolean(getDraft()) && hasUnsavedChanges(getDraft()));
    };

    const days = draft?.days || NO_DAYS;
    const draftSettings = draft?.settings;
    const routeLegs = draft?.legs || NO_LEGS;
    const flatStops = useMemo(() => flattenCreatorStops(days), [days]);
    const drawings = useMemo(() => readDrawings(draftSettings?.map_annotations), [draftSettings?.map_annotations]);
    const timezoneOptions = useMemo(() => getTimezoneOptions(draftSettings?.timezone), [draftSettings?.timezone]);
    const viewerTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';

    const providers = {
        hasGoogle: Boolean(window.communityTourData?.googleRoutesAvailable),
        hasStadia: Boolean(window.communityTourData?.stadiaRoutesAvailable)
    };
    const getBestRouteMode = (transitMode) => selectBestRouteMode(transitMode, providers);
    const getRouteModes = (currentMode) => getRouteModeOptions(providers, currentMode);

    useEffect(() => {
        if (selection?.dayId) lastDayIdRef.current = selection.dayId;
    }, [selection]);

    const setDraftDays = useCallback((change) => {
        updateDraft(previous => ({ ...previous, days: change(previous.days) }));
    }, [updateDraft]);
    const setDraftSettings = useCallback((change) => {
        updateDraft(previous => ({
            ...previous,
            settings: typeof change === 'function' ? change(previous.settings) : change
        }));
    }, [updateDraft]);
    const updateDrawings = useCallback((change) => {
        setDraftSettings(previous => ({
            ...previous,
            map_annotations: serializeDrawings(change(readDrawings(previous.map_annotations)))
        }));
    }, [setDraftSettings]);
    const setRouteLegs = useCallback((change) => {
        updateDraft(previous => ({ ...previous, legs: change(previous.legs) }));
    }, [updateDraft]);
    const updateRouteLeg = useCallback((legKey, leg) => {
        setRouteLegs(legs => ({ ...legs, [legKey]: { ...legs[legKey], ...leg } }));
    }, [setRouteLegs]);

    const updateDay = (dayId, key, value) => {
        setDraftDays(previous => previous.map(day => (day.id === dayId ? { ...day, [key]: value } : day)));
    };

    const isDayExpanded = (dayId) => !!expandedDayIds[dayId];
    const toggleDayExpanded = (dayId) => {
        setExpandedDayIds(prev => ({ ...prev, [dayId]: !prev[dayId] }));
    };
    const expandAllDays = () => {
        setExpandedDayIds(Object.fromEntries(days.map(day => [day.id, true])));
    };
    const collapseAllDays = () => {
        setExpandedDayIds({});
    };

    const showMap = () => setIsMapOpen(true);
    const showPlaces = (places) => {
        showMap();
        setShownPlaces(places);
    };
    const showList = () => {
        setIsMapOpen(false);
        setIsPlacingStop(false);
        setActiveDrawingLeg(null);
    };
    const openEditor = useCallback((nextSelection) => {
        setSelection(nextSelection);
        setActiveGhostId(null);
        setActiveTab('stops');
        setIsMapOpen(false);
        setIsPlacingStop(false);
    }, []);
    const closeEditor = () => {
        setSelection(null);
        setActiveDrawingLeg(null);
    };
    const openPhoto = useCallback((photoId) => {
        setActiveGhostId(photoId);
        setActiveTab('media');
        setIsMapOpen(false);
        setIsPlacingStop(false);
    }, []);
    const openTab = (tab) => {
        setActiveTab(tab);
        // A photo can be added to the stop that is open.
        if (tab !== 'media') setSelection(null);
        setActiveGhostId(null);
        showList();
    };
    const startDrawingLine = (legKey) => {
        setActiveDrawingLeg(legKey);
        showMap();
    };

    const updateArraySetting = (key, index, field, value) => {
        setDraftSettings(prev => ({
            ...prev,
            [key]: prev[key].map((item, itemIndex) => (itemIndex === index ? { ...item, [field]: value } : item))
        }));
    };
    const addToArraySetting = (key, item) => setDraftSettings(prev => ({ ...prev, [key]: [...prev[key], item] }));
    const removeFromArraySetting = (key, index) => setDraftSettings(prev => ({
        ...prev,
        [key]: prev[key].filter((_, itemIndex) => itemIndex !== index)
    }));
    const toggleCsvSetting = (key, value, checked) => {
        setDraftSettings(prev => {
            const set = new Set(prev[key].split(',').filter(Boolean));
            if (checked) set.add(value); else set.delete(value);
            return { ...prev, [key]: Array.from(set).join(',') };
        });
    };

    /**
     * Photos chosen or dropped on the map. One that does not say where it was taken has no lat and lng.
     */
    const addPhotos = async (files) => {
        if (!files.length) return;
        openPhoto(null);

        const added = [];
        for (const file of files) {
            if (!file.type.startsWith('image/') && !isHeicFile(file)) {
                addToast(sprintf(__('%s is not a photo, so it was not added.'), file.name), 'error');
                continue;
            }
            let gps = null;
            try {
                const exifr = await import('exifr');
                gps = await exifr.gps(file);
            } catch (err) {}

            let preview;
            try {
                preview = await convertHeicToJpeg(file);
            } catch (err) {
                console.error('HEIC conversion failed', err);
                addToast(err.message || getHeicConversionErrorMessage(file), 'error');
                continue;
            }
            added.push({
                id: `ghost_${Math.random().toString(36).substr(2, 9)}`,
                // The original, because the converted copy has lost its date and place.
                file,
                url: await generateThumb(preview) || URL.createObjectURL(preview),
                ...(Number.isFinite(gps?.latitude) && Number.isFinite(gps?.longitude)
                    ? { lat: gps.latitude, lng: gps.longitude }
                    : {})
            });
        }
        setGhostMedia(prev => [...prev, ...added]);
    };

    const handleMapDrop = (e) => {
        e.preventDefault();
        void addPhotos(Array.from(e.dataTransfer?.files || []));
    };

    const removePendingUpload = (stopId, uploadId) => {
        setDraftDays(previous => mapStops(previous, stopId, stop => ({
            ...stop,
            pendingUploads: (stop.pendingUploads || []).filter(upload => upload.id !== uploadId)
        })));
    };

    /**
     * Adds a stop to a day, or else to the day worked on last.
     */
    const addStop = (values = {}, dayId = lastDayIdRef.current) => {
        const stop = {
            id: createDraftId(),
            title: __('New stop'),
            type: 'landmark',
            color: 'bg-indigo-600',
            image: '',
            media: [],
            custom_data: {},
            time_string: '',
            location: '',
            desc: '',
            ...values
        };
        const before = getDraft().days;
        const day = before.find(({ id }) => id === dayId)
            || before.at(-1)
            || { id: createDraftId(), title: sprintf(__('Day %s'), 1), stops: [] };
        if (!stop.coords) {
            const center = mapRef.current?.getCenter();
            stop.coords = getNewStopCoords(before, day.id, center && [center.lat, center.lng]);
            stop.placeNotSet = true;
        }
        setDraftDays(previous => (previous.includes(day) ? previous : [...previous, day]).map(
            other => (other === day ? { ...day, stops: [...(day.stops || []), stop] } : other)
        ));
        setExpandedDayIds(previous => ({ ...previous, [day.id]: true }));
        openEditor({ type: 'stop', dayId: day.id, stopId: stop.id, isNew: true });
    };

    const addDay = () => {
        const id = createDraftId();
        setDraftDays(previous => [...previous, { id, title: sprintf(__('Day %s'), previous.length + 1), stops: [] }]);
        setExpandedDayIds(previous => ({ ...previous, [id]: true }));
        openEditor({ type: 'day', dayId: id, isNew: true });
    };

    const toPendingUpload = (ghost, role) => ({ id: ghost.id, file: ghost.file, role, url: ghost.url });

    const removePhoto = (ghost) => {
        setGhostMedia(prev => prev.filter(g => g.id !== ghost.id));
        setActiveGhostId(null);
    };

    const convertGhostToStop = (ghost, mode) => {
        addStop({
            ...(ghost.lat === undefined ? {} : { coords: [ghost.lat, ghost.lng] }),
            pendingUploads: mode === 'location' ? [] : [toPendingUpload(ghost, mode)]
        });
        removePhoto(ghost);
    };

    const addPhotoToStop = (ghost, stopId) => {
        setDraftDays(previous => mapStops(previous, stopId, stop => ({
            ...stop,
            pendingUploads: [...(stop.pendingUploads || []), toPendingUpload(ghost, 'gallery')]
        })));
        removePhoto(ghost);
        const title = flatStops.find(({ id }) => id === stopId)?.title;
        addToast(title ? sprintf(__('Added to “%s”.'), title) : __('Added to the stop.'), 'success');
    };

    const updateStop = useCallback((stopId, key, value) => {
        setDraftDays(previous => mapStops(previous, stopId, stop => changeStop(stop, key, value)));
    }, [setDraftDays]);

    const moveStopOnMap = useCallback((stopId, coords) => {
        const stop = flattenCreatorStops(getDraft().days).find(({ id }) => id === stopId);
        if (!stop || (hasSameCoords(stop.coords, coords) && !stop.placeNotSet)) return;
        const { legs, keptDrawnLine } = clearLinesOfMovedStop(getDraft().legs, stopId);
        updateDraft(previous => ({
            ...previous,
            days: mapStops(previous.days, stopId, ({ placeNotSet, ...moved }) => ({ ...moved, coords })),
            legs
        }));
        if (keptDrawnLine) {
            addToast(__('The line drawn to or from this stop was kept. Please check that it still fits.'), 'info');
        }
    }, [addToast, getDraft, updateDraft]);

    const updateStopCustomData = (stopId, key, value) => {
        setDraftDays(previous => mapStops(previous, stopId, stop => ({
            ...stop,
            custom_data: { ...(stop.custom_data || {}), [key]: value }
        })));
    };

    const updateStopContentSections = (stopId, change) => {
        setDraftDays(previous => mapStops(previous, stopId, stop => ({
            ...stop,
            content_sections: change(Array.isArray(stop.content_sections) ? stop.content_sections : [])
        })));
    };
    const addStopContentSection = (stopId) => {
        updateStopContentSections(stopId, current => [...current, { title: '', content: '' }]);
    };
    const updateStopContentSection = (stopId, index, field, value) => {
        updateStopContentSections(stopId, current => current.map((section, idx) => (
            idx === index ? { ...section, [field]: value } : section
        )));
    };
    const removeStopContentSection = (stopId, index) => {
        updateStopContentSections(stopId, current => current.filter((_, idx) => idx !== index));
    };

    const updateStopMedia = (stopId, change) => {
        setDraftDays(previous => mapStops(previous, stopId, stop => ({
            ...stop,
            media: uniqueMediaItems(change(Array.isArray(stop.media) ? stop.media : []).map(normalizeMediaItem).filter(Boolean))
        })));
    };
    const appendStopGalleryMedia = (stopId, selected) => {
        updateStopMedia(stopId, current => [...current, ...(Array.isArray(selected) ? selected : [selected])]);
    };
    const removeStopGalleryMedia = (stopId, index) => {
        updateStopMedia(stopId, current => current.filter((_, idx) => idx !== index));
    };
    const updateStopGalleryCaption = (stopId, index, caption) => {
        updateStopMedia(stopId, current => current.map((media, idx) => (
            idx === index ? { ...media, caption } : media
        )));
    };

    const moveStop = (stopId, dayId, target) => {
        const before = getDraft().days;
        setDraftDays(previous => moveCreatorStop(previous, stopId, dayId, target));
        if (getDraft().days === before) return;
        setSelection(previous => (previous?.stopId === stopId ? { ...previous, dayId } : previous));
        addToast(__('The stop has moved. Between stops that were not neighbours before, the map shows a straight line.'), 'info');
    };

    const stepDay = (dayId, step) => setDraftDays(previous => stepCreatorDay(previous, dayId, step));
    const stepStop = (stopId, step) => setDraftDays(previous => stepCreatorStop(previous, stopId, step));

    /**
     * @param {string|number} target The stop on which it was dropped, 'start' or 'end'.
     */
    const handleDragDrop = (e, targetDayId, target) => {
        let dragged;
        try {
            dragged = JSON.parse(e.dataTransfer.getData('application/json'));
        } catch (err) {
            return; // Something from outside the itinerary
        }
        if (dragged.type === 'day') {
            setDraftDays(previous => reorderCreatorDays(previous, dragged.dayId, targetDayId));
        } else if (dragged.type === 'stop') {
            moveStop(dragged.stopId, targetDayId, target);
        }
    };

    const handleDeleteDay = async (dayId) => {
        const stops = days.find(day => day.id === dayId)?.stops || [];
        if (!(await confirmAction(
            stops.length
                ? __('When you publish, this day and all its stops will be deleted. Stories told at these stops stay with the tour.')
                : __('When you publish, this day will be deleted.'),
            __('Delete this day?'), __('Delete day')
        ))) return;
        setActiveDrawingLeg(null);
        setDraftDays(previous => previous.filter(day => day.id !== dayId));
        if (selection?.dayId === dayId) setSelection(null);
    };

    const handleDeleteStop = async (stopId) => {
        if (!(await confirmAction(
            __('When you publish, this stop will be deleted. Stories told at it stay with the tour.'),
            __('Delete this stop?'), __('Delete stop')
        ))) return;
        setActiveDrawingLeg(null);
        setDraftDays(previous => previous.map(day => ({
            ...day,
            stops: (day.stops || []).filter(stop => stop.id !== stopId)
        })));
        if (selection?.stopId === stopId || selection?.nextStopId === stopId) setSelection(null);
    };

    /**
     * Calculates lines one after another and keeps the old one wherever that fails.
     */
    const generateLines = async (requests) => {
        const failures = [];
        let generated = 0;
        const request = {};
        requests.forEach(({ from, to }) => { lineRequests.current[getLegKey(from, to)] = request; });
        const isWanted = ({ from, to }) => lineRequests.current[getLegKey(from, to)] === request;
        setCalculations(count => count + 1);
        setRouteErrors([]);
        for (const { from, to, mode } of requests) {
            if (!isWanted({ from, to })) continue;
            try {
                const line = await apiPost(`tours/${tourId}/generate-route`, {
                    origin: from.coords,
                    destination: to.coords,
                    mode
                });
                const stops = flattenCreatorStops(getDraft().days);
                const isUnmoved = [from, to].every(({ id, coords }) => (
                    hasSameCoords(coords, stops.find(stop => stop.id === id)?.coords)
                ));
                if (isUnmoved && isWanted({ from, to })) {
                    updateRouteLeg(getLegKey(from, to), { mode, geometry: line.geometry, distance: line.distance });
                    generated += 1;
                }
            } catch (error) {
                if (isWanted({ from, to })) failures.push(sprintf(__('%1$s to %2$s: %3$s'), from.title, to.title, error.message));
                if (error.status === 429) break;
            }
        }
        setCalculations(count => count - 1);

        if (requests.some(isWanted)) setRouteErrors(failures);
        if (generated && requests.length > 1) {
            addToast(sprintf(
                _n('%1$d of %2$d line was calculated.', '%1$d of %2$d lines were calculated.', requests.length),
                generated, requests.length
            ), 'success');
        }
    };

    /** A new text starts in the middle of the map, from where it can be dragged. */
    const saveText = (text) => {
        const { index: editedIndex } = editedText;
        if (editedIndex === undefined) {
            const center = mapRef.current?.getCenter();
            const place = center ? [center.lat, center.lng] : (flatStops.find(({ coords }) => coords?.some(Number))?.coords || [20, 0]);
            updateDrawings(previous => [...previous, createTextDrawing(text, place)]);
            showMap();
        } else {
            updateDrawings(previous => previous.map((feature, index) => (
                index === editedIndex ? { ...feature, properties: { ...feature.properties, text } } : feature
            )));
        }
        setEditedText(null);
    };
    const moveText = useCallback((movedIndex, [latitude, longitude]) => {
        updateDrawings(previous => previous.map((feature, index) => (
            index === movedIndex && isTextDrawing(feature)
                ? { ...feature, geometry: { ...feature.geometry, coordinates: [longitude, latitude] } }
                : feature
        )));
    }, [updateDrawings]);
    // A line that is still being drawn is finished first, or it would be lost with the others.
    const removeDrawing = async (index) => {
        const remove = getDrawingRemover(drawings, index);
        await drawingRef.current?.startTool(null);
        updateDrawings(remove);
    };
    const removeAllDrawings = async () => {
        if (!(await confirmAction(__('Every text, line and area on this list will be deleted.'), __('Delete all drawings?'), __('Delete all')))) return;
        await drawingRef.current?.startTool(null);
        updateDrawings(() => []);
    };

    const getConnections = ({ days: someDays, legs }) => {
        const stops = flattenCreatorStops(someDays);
        return stops.slice(1).map((to, index) => {
            const from = stops[index];
            return { from, to, leg: legs[getLegKey(from, to)] };
        });
    };
    const pendingLines = draft ? getConnections(draft).filter(({ leg }) => needsGeneration(leg)) : [];
    const generatePendingLines = () => generateLines(
        pendingLines.map(({ from, to, leg }) => ({ from, to, mode: leg.mode }))
    );

    const setAllRouteModes = async (mode) => {
        drawingRef.current?.commit();
        const connections = getConnections(getDraft());
        const changing = connections.filter(({ leg }) => !isDrawnLine(leg));
        const drawn = connections.length - changing.length;
        if (!(await confirmAction(
            [
                sprintf(_n('This changes %d line.', 'This changes %d lines.', changing.length), changing.length),
                drawn && sprintf(_n('%d drawn by hand will be kept.', '%d drawn by hand will be kept.', drawn), drawn)
            ].filter(Boolean).join(' '),
            __('Change all lines?'), __('Change all')
        ))) return;
        setActiveDrawingLeg(null);
        lineRequests.current = {};
        setRouteLegs(legs => ({
            ...legs,
            ...Object.fromEntries(changing.map(({ from, to, leg }) => [
                getLegKey(from, to),
                leg?.mode === mode && leg.geometry ? leg : { mode, geometry: '', distance: 0 }
            ]))
        }));
    };

    /**
     * Changes how one line is drawn.
     */
    const setRouteMode = async (from, to, mode) => {
        drawingRef.current?.commit();
        const legKey = getLegKey(from, to);
        const leg = getDraft().legs[legKey];
        if (isDrawnLine(leg) && !(await confirmAction(
            __('The line drawn by hand will be removed.'),
            __('Remove the drawn line?'), __('Remove line')
        ))) return;
        setActiveDrawingLeg(null);
        delete lineRequests.current[legKey];
        if (!isGeneratedRouteMode(mode)) {
            updateRouteLeg(legKey, { mode, geometry: '', distance: 0 });
            return;
        }
        // A calculated line stays until the new one has arrived.
        if (!leg?.geometry || isDrawnLine(leg)) updateRouteLeg(legKey, { mode, geometry: '', distance: 0 });
        await generateLines([{ from, to, mode }]);
    };

    const selectedStop = selection?.type === 'stop' ? flatStops.find(({ id }) => id === selection.stopId) : null;
    const selectedDay = selection?.type === 'day' ? days.find(({ id }) => id === selection.dayId) : null;
    const selectedGhost = ghostMedia.find(g => g.id === activeGhostId);
    const selectedStopMedia = Array.isArray(selectedStop?.media) ? selectedStop.media : [];
    const selectedStopContentSections = Array.isArray(selectedStop?.content_sections) ? selectedStop.content_sections : [];

    // Stops that may want the same picture
    const selectedTitle = selectedStop?.title?.toLowerCase();
    const matchingByName = selectedTitle
        ? flatStops.filter(s => s.id !== selectedStop.id && s.title?.toLowerCase() === selectedTitle)
        : [];
    const selectedStopAddressKey = getStopAddress(selectedStop || {}).toLowerCase();
    const matchingByLocation = selectedStopAddressKey
        ? flatStops.filter(s => s.id !== selectedStop.id && getStopAddress(s).toLowerCase() === selectedStopAddressKey)
        : [];

    const applyImageToMatches = async (matches, imageUrl) => {
        if (!(await confirmAction(sprintf(_n('Replace the cover picture of %d other stop with this one?', 'Replace the cover picture of %d other stops with this one?', matches.length), matches.length), __('Use this picture there too?'), __('Replace')))) return;
        const ids = matches.map(match => match.id);
        setDraftDays(previous => previous.map(day => ({
            ...day,
            stops: (day.stops || []).map(stop => (ids.includes(stop.id) ? { ...stop, image: imageUrl } : stop))
        })));
    };

    return {
        ...publisher,
        shareToken: publisher.shareToken || tour?.share_token || '',
        activeDrawingLeg,
        activeGhostId,
        activeTab,
        addDay,
        addPhotos,
        addPhotoToStop,
        addStop,
        addStopContentSection,
        addToArraySetting,
        addToast,
        appendStopGalleryMedia,
        applyImageToMatches,
        closeEditor,
        collapseAllDays,
        confirmAction,
        convertGhostToStop,
        defaultLabels: DEFAULT_STOP_TYPE_LABELS,
        draftDays: days,
        draftSettings,
        drawingRef,
        drawings,
        editedText,
        expandAllDays,
        flatStops,
        generatePendingLines,
        generatingRoute: calculations > 0,
        getBestRouteMode,
        getRouteModes,
        ghostMedia,
        handleDeleteDay,
        handleDeleteStop,
        handleDragDrop,
        handleMapDrop,
        handlePublish,
        hasUnsavedWork,
        isDayExpanded,
        isLoaded: Boolean(draft),
        isMapOpen,
        isNewLinkPending: draftSettings?.regenerate_token !== draft?.saved.settings.regenerate_token,
        isPlacingStop,
        isUnpublished: Boolean(draft) && hasUnsavedChanges(draft),
        isWide,
        loadError,
        mapRef,
        matchingByLocation,
        matchingByName,
        moveStop,
        moveStopOnMap,
        moveText,
        openEditor,
        openPhoto,
        openTab,
        pendingLines,
        pickerConfig,
        published: draft?.saved,
        removeAllDrawings,
        removeDrawing,
        removeFromArraySetting,
        removePendingUpload,
        removePhoto,
        removeStopContentSection,
        removeStopGalleryMedia,
        retry,
        routeErrors,
        routeLegs,
        saveText,
        selectedDay,
        selectedGhost,
        selectedStop,
        selectedStopContentSections,
        selectedStopMedia,
        selection,
        setActiveDrawingLeg,
        setAllRouteModes,
        setDraftSettings,
        setEditedText,
        setIsPlacingStop,
        setPickerConfig,
        setRouteMode,
        showList,
        shownPlaces,
        showMap,
        showPlaces,
        startDrawingLine,
        stepDay,
        stepStop,
        timezoneOptions,
        toggleCsvSetting,
        toggleDayExpanded,
        tour,
        tourUrl: publisher.publishedUrl || tour?.url,
        updateArraySetting,
        updateDay,
        updateDrawings,
        updateRouteLeg,
        updateStop,
        updateStopContentSection,
        updateStopCustomData,
        updateStopGalleryCaption,
        viewerTimezone
    };
}
