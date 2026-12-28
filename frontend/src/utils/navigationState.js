// @ts-check

const CONTROLLED_QUERY_KEYS = ['story', 'stop', 'view', 'tab', 'step', 'media'];

/**
 * @typedef {{
 *   story: string | null;
 *   stop: string | null;
 *   view: string | null;
 *   tab: string | null;
 *   step: string | null;
 *   media: string | null;
 * }} ParsedNavigationState
 *
 * @typedef {{
 *   showBatchWizard?: boolean;
 *   fullscreenTour?: boolean;
 *   tourFullscreenTab?: string | null;
 *   activeGlobalStoryId?: string | number | null;
 *   fullscreenStopId?: string | number | null;
 *   showProfileView?: boolean;
 *   activeStep?: string | number | null;
 *   defaultFocusedStep?: string | number | null;
 * }} NavigationViewState
 */

/**
 * @param {string} search
 * @returns {ParsedNavigationState}
 */
export const parseNavigationSearch = (search) => {
    const params = new URLSearchParams(search);
    return {
        story: params.get('story'),
        stop: params.get('stop'),
        view: params.get('view'),
        tab: params.get('tab'),
        step: params.get('step'),
        media: params.get('media'),
    };
};

/**
 * Build the app-controlled part of the query string while retaining
 * WordPress, access-token, profile-token, and host-application parameters.
 *
 * @param {string} currentSearch
 * @param {NavigationViewState} state
 * @returns {string}
 */
export const buildNavigationSearch = (currentSearch, state) => {
    const params = new URLSearchParams(currentSearch);
    CONTROLLED_QUERY_KEYS.forEach((key) => params.delete(key));

    if (state.showBatchWizard) {
        params.set('view', 'batch');
    } else if (
        state.fullscreenTour
        && state.tourFullscreenTab === 'stories'
        && state.activeGlobalStoryId !== null
        && state.activeGlobalStoryId !== undefined
        && state.activeGlobalStoryId !== ''
    ) {
        params.set('story', String(state.activeGlobalStoryId));
    } else if (
        state.fullscreenStopId !== null
        && state.fullscreenStopId !== undefined
        && state.fullscreenStopId !== ''
    ) {
        params.set('stop', String(state.fullscreenStopId));
    } else if (state.fullscreenTour) {
        params.set('view', 'tour');
        if (state.tourFullscreenTab) params.set('tab', state.tourFullscreenTab);
    } else if (state.showProfileView) {
        params.set('view', 'profile');
    } else if (
        state.activeStep !== null
        && state.activeStep !== undefined
        && state.activeStep !== ''
        && String(state.activeStep) !== String(state.defaultFocusedStep ?? '')
    ) {
        params.set('step', String(state.activeStep));
    }

    return params.toString();
};

/**
 * @param {string} search
 * @returns {boolean}
 */
export const hasControlledNavigationTarget = (search) => {
    const params = new URLSearchParams(search);
    return ['story', 'stop', 'view', 'step'].some((key) => params.has(key));
};

/** @param {string} search */
const describeView = (search) => {
    const { story, stop, view } = parseNavigationSearch(search);
    if (story) return { kind: 'story', level: 2 };
    if (stop && stop !== '0') return { kind: 'stop', level: 2 };
    if (view) return { kind: view, level: 1 };
    return { kind: 'map', level: 0 };
};

/**
 * How the browser history follows from one view to the next. Moving within a
 * view (another stop, another tab, another place on the map) changes the
 * address only. Opening a view adds an entry, and closing it returns to the
 * entry it was opened from.
 *
 * @param {string} currentSearch
 * @param {string} nextSearch
 * @param {string} [previousSearch] The view below the current entry, when this app added it.
 * @returns {'none' | 'replace' | 'push' | 'back'}
 */
export const planViewChange = (currentSearch, nextSearch, previousSearch) => {
    if (currentSearch === nextSearch) return 'none';

    const current = describeView(currentSearch);
    const next = describeView(nextSearch);
    if (current.kind === next.kind) return 'replace';
    if (previousSearch !== undefined && describeView(previousSearch).kind === next.kind) return 'back';
    return next.level >= current.level ? 'push' : 'replace';
};
