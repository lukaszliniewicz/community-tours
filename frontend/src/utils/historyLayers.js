import { planViewChange } from './navigationState.js';

/**
 * The one owner of the browser history. The address shows a view (the tour, a
 * stop, a story), and every open dialog has one entry above it, so that Back
 * closes exactly one layer.
 *
 * Callers change what is open; syncHistory() then makes the entries match.
 * Going back takes the browser a moment, and changes made meanwhile are
 * written once it has arrived.
 */
const pageId = Math.random().toString(36).slice(2);
const openDialogs = [];
let dialogEntries = [];
let nextDialogId = 1;
let view = null;
let goingBack = false;
const afterGoingBack = [];
let isListening = false;

const currentSearch = () => new URLSearchParams(window.location.search).toString();

const goBack = (steps) => {
    goingBack = true;
    dialogEntries = dialogEntries.slice(0, Math.max(0, dialogEntries.length - steps));
    window.history.go(-steps);
};

const addressOf = (search) => (
    window.location.pathname + (search ? `?${search}` : '') + window.location.hash
);

export const syncHistory = () => {
    if (goingBack) return;

    const closed = dialogEntries.findIndex((dialog, index) => openDialogs[index] !== dialog);
    if (closed !== -1) {
        goBack(dialogEntries.length - closed);
        return;
    }

    if (view) {
        const search = currentSearch();
        const nextSearch = view.getSearch(search);
        const change = planViewChange(search, nextSearch, window.history.state?.ctPrevious);

        if (change !== 'none' && dialogEntries.length > 0) {
            goBack(dialogEntries.length);
            return;
        }
        if (change === 'back') {
            goBack(1);
            return;
        }
        if (change === 'replace') {
            window.history.replaceState(window.history.state, '', addressOf(nextSearch));
        } else if (change === 'push') {
            window.history.pushState({ ...window.history.state, ctPrevious: search }, '', addressOf(nextSearch));
        }
    }

    openDialogs.slice(dialogEntries.length).forEach((dialog) => {
        window.history.pushState({ ...window.history.state, ctDialog: dialog.id }, '', window.location.href);
        dialogEntries.push(dialog);
    });
};

// A layer may ask before it closes, or refuse. Whatever is still open after
// the visitor pressed Back gets its entry back.
const showReachedEntry = (closedDialogs) => {
    closedDialogs.reverse().forEach((dialog) => dialog.onClose());
    if (view) {
        const search = currentSearch();
        if (planViewChange(search, view.getSearch(search)) !== 'none') view.show(search);
    }
    setTimeout(syncHistory, 0);
};

// Runs before every other listener: our own steps back, and dialogs closed by
// the visitor, are nobody else's business.
const handleOwnPop = (event) => {
    if (goingBack) {
        event.stopImmediatePropagation();
        goingBack = false;
        syncHistory();
        if (!goingBack) afterGoingBack.splice(0).forEach((callback) => callback());
        return;
    }

    const reached = dialogEntries.findIndex((dialog) => dialog.id === window.history.state?.ctDialog);
    const closedDialogs = dialogEntries.slice(reached + 1);
    if (closedDialogs.length === 0) return;

    event.stopImmediatePropagation();
    dialogEntries = dialogEntries.slice(0, reached + 1);
    showReachedEntry(closedDialogs);
};

const handleViewPop = () => showReachedEntry([]);

const listen = () => {
    if (isListening) return;
    isListening = true;
    window.addEventListener('popstate', handleOwnPop, true);
    window.addEventListener('popstate', handleViewPop);
};

/**
 * @param {{ getSearch: (search: string) => string, show: (search: string) => void }} nextView
 * @returns {() => void}
 */
export const connectView = (nextView) => {
    listen();
    view = nextView;
    syncHistory();
    return () => {
        if (view === nextView) view = null;
    };
};

export const createDialog = () => ({ id: `${pageId}-${nextDialogId++}`, onClose: () => {} });

export const openDialog = (dialog) => {
    listen();
    openDialogs.push(dialog);
    syncHistory();
};

export const closeDialog = (dialog) => {
    const index = openDialogs.indexOf(dialog);
    if (index !== -1) openDialogs.splice(index, 1);
    syncHistory();
};

/** Runs once the browser shows the entry it should, for example before the page is loaded again. */
export const whenHistoryIsSettled = (callback) => {
    if (goingBack) afterGoingBack.push(callback);
    else callback();
};

export const hasOpenDialog = () => openDialogs.length > 0;

export const isTopDialog = (dialog) => openDialogs[openDialogs.length - 1] === dialog;
