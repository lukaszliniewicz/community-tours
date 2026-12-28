import { useTourStore } from '../../store/tourStore';
import { isEnabled } from '../LinkCopyMenu';

/** Who may share what: the tour, if everybody may open it or the organiser allows links, and one's own stories. */
export function useTourSharing() {
  const isLoggedIn = useTourStore((state) => state.isLoggedIn);
  const mayPost = useTourStore((state) => state.canPostStory);
  const tourDetails = useTourStore((state) => state.tourDetails);

  const isOpenToAll = tourDetails?.visibility === 'public';
  const mayGiveAccess = isEnabled(tourDetails?.token_links_enabled) && isEnabled(tourDetails?.can_generate_access_link);
  return {
    canShareStories: Boolean(isLoggedIn && (mayGiveAccess || (isOpenToAll && mayPost))),
    canShareTour: isOpenToAll || mayGiveAccess,
    isOpenToAll,
  };
}
