import { apiGet } from '../api/client';

const MAX_PAGES = 40;

/** A traveller's stories and bookmarks, all pages of them. The first may have been loaded already. */
export const fetchProfile = async (endpoint, params = {}, firstPage = null) => {
  let profile = null;
  for (let page = 1; page <= MAX_PAGES; page += 1) {
    const query = new URLSearchParams({ ...params, page: String(page), bookmark_page: String(page) });
    const data = page === 1 && firstPage ? firstPage : await apiGet(`${endpoint}?${query}`);
    if (!data) break;

    profile = profile
      ? {
        ...profile,
        stories: [...profile.stories, ...(data.stories || [])],
        bookmarks: [...profile.bookmarks, ...(data.bookmarks || [])],
      }
      : { ...data, stories: data.stories || [], bookmarks: data.bookmarks || [] };
    if (!data.pagination?.stories_has_more && !data.pagination?.bookmarks_has_more) break;
  }
  return profile;
};
