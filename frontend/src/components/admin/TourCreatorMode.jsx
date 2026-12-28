import React, { useEffect, useRef, useState } from 'react';
import LocationPickerModal from './LocationPickerModal';
import DocsEditor from './DocsEditor';
import Icon from '../Icon';
import { useModalBackNavigation } from '../../hooks/useModalBackNavigation';
import CreatorMap from './tour-creator/CreatorMap';
import DrawingTextDialog from './tour-creator/DrawingTextDialog';
import { iconButton, primaryButton, secondaryButton } from './tour-creator/fields';
import ItineraryEditor from './tour-creator/ItineraryEditor';
import PanelResizer, { getInitialPanelWidth } from './tour-creator/PanelResizer';
import ProgrammeNews from './tour-creator/ProgrammeNews';
import TourDrawingsPanel from './tour-creator/TourDrawingsPanel';
import TourMediaPanel from './tour-creator/TourMediaPanel';
import TourSettingsPanel from './tour-creator/TourSettingsPanel';
import { describeAudience } from './tour-creator/tourCreatorModel';
import { useKeptFocus } from './tour-creator/useKeptFocus';
import useTourCreatorController from './tour-creator/useTourCreatorController';
import { __, sprintf } from '../../i18n';

const TABS = [
    { id: 'stops', label: __('Itinerary'), icon: 'map-pin' },
    { id: 'media', label: __('Photos'), icon: 'images' },
    { id: 'annotations', label: __('Drawings'), icon: 'pen' },
    { id: 'docs', label: __('Help'), icon: 'book-open' },
    { id: 'settings', label: __('Settings'), icon: 'gear' }
];
const TABS_WITH_MAP = ['stops', 'media', 'annotations'];

/** The row of a list that leads to what is open, so that closing it comes back to that row. */
const getOpenRow = ({ activeGhostId, activeTab, selection }) => {
    if (activeTab === 'media') return activeGhostId ? `photo:${activeGhostId}` : '';
    if (activeTab !== 'stops' || !selection) return '';
    return `${selection.type}:${selection.stopId || selection.dayId}`;
};

/**
 * Starts every view at its top, with the focus on its heading. Back in a list, the row that was open
 * has the focus.
 */
function useViewFocus(contentRef, creator) {
    const openRow = getOpenRow(creator);
    const view = `${creator.activeTab} ${openRow}`;
    const shownRef = useRef({ view, openRow, tab: creator.activeTab });

    useEffect(() => {
        const previous = shownRef.current;
        if (previous.view === view) return;
        shownRef.current = { view, openRow, tab: creator.activeTab };

        const content = contentRef.current;
        if (!content) return;
        content.scrollTop = 0;
        const isListAgain = !openRow && previous.openRow && previous.tab === creator.activeTab;
        // A tab that was only pressed keeps the focus.
        if (!openRow && !isListAgain) return;

        const row = isListAgain && content.querySelector(`[data-row="${previous.openRow}"]`);
        const target = row || content.querySelector('[data-autofocus]') || content.querySelector('[data-view-heading]');
        target?.focus({ preventScroll: true });
        if (row) row.scrollIntoView({ block: 'center' });
        else if (target?.matches('[data-autofocus]')) target.select?.();
    });
}

export default function TourCreatorMode({ tour: openedTour, onExit }) {
    const creator = useTourCreatorController(openedTour.id);
    const {
        activeTab,
        closeEditor,
        confirmAction,
        draftSettings,
        editedText,
        drawings,
        ghostMedia,
        handlePublish,
        hasUnsavedWork,
        isLoaded,
        isMapOpen,
        isUnpublished,
        isWide,
        loadError,
        moveStopOnMap,
        openPhoto,
        openTab,
        pickerConfig,
        published,
        publishedUrl,
        publishError,
        publishOverOthers,
        retry,
        saving,
        saveText,
        selection,
        setEditedText,
        setPickerConfig,
        showList,
        showMap,
        tour
    } = creator;
    const [panelWidth, setPanelWidth] = useState(getInitialPanelWidth);
    const [isHelpOpened, setIsHelpOpened] = useState(false);
    const [isHelpUnsaved, setIsHelpUnsaved] = useState(false);
    const isLeavingRef = useRef(false);
    const contentRef = useRef(null);
    const tabsRef = useRef(null);

    // On a phone the map lies under the list. It loads when it is first shown, and then stays.
    const isMapShown = isWide || (isMapOpen && TABS_WITH_MAP.includes(activeTab));
    const [isMapLoaded, setIsMapLoaded] = useState(isMapShown);
    if (isMapShown && !isMapLoaded) setIsMapLoaded(true);

    const hasSomethingToLose = () => hasUnsavedWork() || isHelpUnsaved;
    const hasSomethingToLoseRef = useRef(hasSomethingToLose);
    hasSomethingToLoseRef.current = hasSomethingToLose;

    // Closing the tab and reloading
    useEffect(() => {
        const askBeforeLeaving = (event) => {
            if (!isLeavingRef.current && hasSomethingToLoseRef.current()) event.preventDefault();
        };
        window.addEventListener('beforeunload', askBeforeLeaving);
        return () => window.removeEventListener('beforeunload', askBeforeLeaving);
    }, []);

    const leave = async () => {
        if (saving) return;
        if (hasSomethingToLose() && !(await confirmAction(
            isHelpUnsaved
                ? __('Changes that are not saved or published, including those to the help page, will be lost.')
                : __('Everything you changed since you last published will be lost.'),
            __('Close without publishing?'), __('Close'), __('Keep editing')
        ))) return;
        isLeavingRef.current = true;
        // The page itself moves when the address of the tour has changed.
        if (publishedUrl && tour.slug && window.location.pathname.split('/').includes(tour.slug)) {
            window.location.assign(publishedUrl);
        } else {
            onExit();
        }
    };

    // The Back button of the browser goes from the map to the list, from an editor to the list, and out.
    useModalBackNavigation(true, leave);
    useModalBackNavigation(activeTab === 'stops' && Boolean(selection), closeEditor);
    useModalBackNavigation(activeTab === 'media' && Boolean(creator.activeGhostId), () => openPhoto(null));
    useModalBackNavigation(!isWide && isMapShown, showList);
    useViewFocus(contentRef, creator);
    const rootRef = useRef(null);
    const keepFocus = useKeptFocus(rootRef, isLoaded);
    useEffect(keepFocus);

    const pressTab = (tab) => {
        if (tab === 'docs') setIsHelpOpened(true);
        openTab(tab);
    };
    const moveBetweenTabs = (event) => {
        const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
        if (!step) return;
        event.preventDefault();
        const index = TABS.findIndex(({ id }) => id === activeTab);
        const next = TABS[(index + step + TABS.length) % TABS.length].id;
        pressTab(next);
        tabsRef.current.querySelector(`[data-tab="${next}"]`)?.focus();
    };

    if (!isLoaded) {
        return (
            <div className="flex h-full flex-1 items-center justify-center bg-slate-50 p-6 text-slate-800">
                {loadError ? (
                    <div role="alert" className="max-w-md rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-lg font-bold text-slate-800">{__('The tour could not be loaded for editing')}</h2>
                        <p className="mt-2 text-sm text-slate-600">{loadError}</p>
                        <p className="mt-2 text-sm text-slate-600">{__('Nothing has been changed.')}</p>
                        <div className="mt-5 flex gap-2">
                            <button type="button" onClick={retry} className={primaryButton}>{__('Try again')}</button>
                            <button type="button" onClick={leave} className={secondaryButton}>{__('Close')}</button>
                        </div>
                    </div>
                ) : <p role="status">{__('Loading the tour…')}</p>}
            </div>
        );
    }

    return (
        <div
            ref={rootRef}
            style={{ gridTemplateColumns: isWide ? `minmax(0, 1fr) min(${panelWidth}px, 70%)` : 'minmax(0, 1fr)' }}
            className="grid h-full w-full flex-1 grid-rows-[auto_minmax(0,1fr)] overflow-hidden bg-white font-sans text-slate-800"
        >
            <div className="col-start-1 row-start-1 min-w-0 bg-white md:col-start-2 md:border-l md:border-slate-300">
                <header className="flex shrink-0 items-center gap-1 border-b border-slate-200 bg-white py-2 pl-1 pr-3 md:pl-2 md:pr-4">
                    <button type="button" onClick={leave} disabled={saving} className={iconButton} aria-label={__('Close the editor')} title={__('Close the editor')}>
                        <Icon name="xmark" className="text-lg" />
                    </button>
                    <div className="mr-2 min-w-0 flex-1">
                        <h1 className="truncate text-base font-bold leading-snug text-slate-900">{draftSettings.name || __('Tour without a name')}</h1>
                        <p role="status" className={`truncate text-xs leading-snug ${isUnpublished ? 'font-bold text-amber-800' : 'text-slate-600'}`}>
                            {saving ? __('Publishing…') : (isUnpublished ? __('Changes not published yet') : __('Everything is published'))}
                        </p>
                        <p className="truncate text-xs leading-snug text-slate-600">{describeAudience(draftSettings)}</p>
                    </div>
                    <button type="button" onClick={() => !saving && handlePublish()} aria-disabled={saving} className={`${primaryButton} shrink-0`}>
                        <Icon name={saving ? 'circle-notch' : 'cloud-arrow-up'} className={saving ? 'animate-spin' : ''} />
                        {__('Publish')}
                    </button>
                </header>

                {publishError && (
                    <div role="alert" className="shrink-0 border-b border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">
                        <p>{publishError.message}</p>
                        {publishError.isConflict ? (
                            <div className="mt-2 flex flex-wrap gap-2">
                                <a href={window.location.href} target="_blank" rel="noreferrer" className={secondaryButton}>{__('See the published version')}</a>
                                <button type="button" onClick={publishOverOthers} disabled={saving} className={secondaryButton}>{__('Publish my version anyway')}</button>
                            </div>
                        ) : <p className="mt-1">{__('What you changed is still here.')}</p>}
                    </div>
                )}

                <ProgrammeNews isPublishing={saving} keepFocus={keepFocus} published={published} />

                <div ref={tabsRef} role="tablist" aria-label={__('Parts of the tour')} onKeyDown={moveBetweenTabs} className="flex shrink-0 border-b border-slate-200 bg-white">
                    {TABS.map(({ id, label, icon }) => {
                        const isActive = activeTab === id;
                        return (
                            <button
                                type="button"
                                role="tab"
                                key={id}
                                id={`ct-creator-tab-${id}`}
                                data-tab={id}
                                aria-selected={isActive}
                                aria-controls="ct-creator-panel"
                                tabIndex={isActive ? 0 : -1}
                                onClick={() => pressTab(id)}
                                className={`flex min-h-14 min-w-0 flex-1 flex-col items-center justify-center gap-0.5 border-b-2 text-xs font-bold transition-colors ${isActive ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-600 hover:bg-slate-50 hover:text-slate-900'}`}
                            >
                                <Icon name={icon} className="text-base" />
                                <span>{label}{id === 'media' && ghostMedia.length > 0 && ` (${ghostMedia.length})`}</span>
                            </button>
                        );
                    })}
                </div>
            </div>

            <div
                ref={contentRef}
                role="tabpanel"
                id="ct-creator-panel"
                aria-labelledby={`ct-creator-tab-${activeTab}`}
                className={`custom-scrollbar relative col-start-1 row-start-2 min-w-0 overflow-y-auto bg-white p-4 pb-24 md:col-start-2 md:border-l md:border-slate-300 md:p-5 md:pb-10 ${!isWide && isMapShown ? 'invisible' : ''}`}
            >
                <ItineraryEditor {...creator} />
                <TourMediaPanel {...creator} />
                <TourDrawingsPanel {...creator} />

                {/* Hidden, not removed, so that unsaved text stays while another tab is open */}
                {isHelpOpened && (
                    <div className={activeTab === 'docs' ? '' : 'hidden'}>
                        <p className="mb-4 text-sm text-slate-600">{__('The help page has its own Save button. Publish does not save it.')}</p>
                        <DocsEditor scope="tour" tourId={tour.id} title={draftSettings.name ? sprintf(__('Help for %s'), draftSettings.name) : __('Help for this tour')} onDirtyChange={setIsHelpUnsaved} />
                    </div>
                )}

                <TourSettingsPanel {...creator} />
            </div>

            {isWide && <PanelResizer width={panelWidth} onChange={setPanelWidth} />}

            {!isWide && !isMapShown && TABS_WITH_MAP.includes(activeTab) && (
                <button type="button" onClick={showMap} className="z-20 col-start-1 row-start-2 mb-4 flex min-h-12 items-center self-end justify-self-center rounded-full bg-slate-900 px-6 text-sm font-bold text-white shadow-lg">
                    <Icon name="map" className="mr-2" /> {__('Map')}
                </button>
            )}

            {isMapLoaded && (
                <CreatorMap {...creator} keepFocus={keepFocus} isShown={isMapShown} tabLabel={TABS.find(({ id }) => id === activeTab).label} />
            )}

            {editedText && (
                <DrawingTextDialog
                    initialText={drawings[editedText.index]?.properties?.text || ''}
                    onCancel={() => setEditedText(null)}
                    onSave={saveText}
                />
            )}

            {pickerConfig && (
                <LocationPickerModal
                    tourId={tour.id}
                    initialCoords={pickerConfig.initialCoords}
                    initialSearch={pickerConfig.initialSearch}
                    onConfirm={(newCoords) => {
                        moveStopOnMap(pickerConfig.stopId, newCoords);
                        setPickerConfig(null);
                    }}
                    onCancel={() => setPickerConfig(null)}
                />
            )}
        </div>
    );
}
