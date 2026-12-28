import { apiPost } from '../api/client';

/** The address at which a tour opens in the Creator. */
export const getEditUrl = (tourUrl) => {
  const url = new URL(tourUrl);
  url.searchParams.set('action', 'edit');
  return url.toString();
};

/** Makes an empty tour and opens it in the Creator. */
export async function createTour(name) {
  const { url } = await apiPost('tours', { name: name.trim(), year: String(new Date().getFullYear()) });
  window.location.assign(getEditUrl(url));
}
