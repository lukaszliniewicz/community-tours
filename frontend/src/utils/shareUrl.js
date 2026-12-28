// Parameters that describe what is on screen or who may see it.
const APP_PARAMS = ['token', 'profile_token', 'story', 'stop', 'step', 'view', 'tab', 'media'];

/** This page's address without the app's parameters, keeping e.g. ?page_id=. */
export function shareBaseUrl(href = window.location.href) {
    const url = new URL(href);
    APP_PARAMS.forEach(name => url.searchParams.delete(name));
    url.hash = '';
    return url;
}
