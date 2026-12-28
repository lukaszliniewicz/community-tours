import { ApiError, apiGet } from '../api/client';
import { __ } from '../i18n';

/** The tour, with what its other routes would answer to the same person in `opening`. */
export const fetchOpening = (tourId) => apiGet(`tours/${tourId}?opening=1`);

/**
 * One of those answers, read as if it had been asked for by itself. A part that
 * was refused or is missing throws, so that it never looks like an empty tour.
 * A saved copy ends with its first page, because the rest needs a connection.
 */
export const readOpeningPart = (tour, name) => {
    const { body, status = 0, headers = {} } = tour?.opening?.[name] || {};
    if (status < 200 || status >= 300 || !body) {
        throw new ApiError(body?.message || __('A part of the tour could not be loaded. Please try again.'), {
            status,
            code: body?.code || '',
            data: body?.data ?? null,
        });
    }
    return { data: body, hasMore: !tour.saved_at && headers['X-Community-Tour-Has-More'] === '1' };
};
