import { apiPost } from '../../api/client';
import { getJourneyAddress } from '../../features/journey/journey';
import { useTourStore } from '../../store/tourStore';

/** A link to a page with the signed-in traveller's own stories. It never opens the tour. */
export async function buildProfileLink(tourDetails, { includePlaces = false, reset = false } = {}) {
  const profile = await apiPost(`tours/${tourDetails.id}/profile/token`, {
    include_places: includePlaces,
    ...(reset ? { reset: true } : {}),
  });
  if (!profile?.share_token) throw new Error('The link could not be created. Please try again.');
  useTourStore.setState({ profileShareToken: profile.share_token, profileSharePlaces: includePlaces });

  return getJourneyAddress(window.communityTourData?.homeUrl || `${window.location.origin}/`, tourDetails.id, profile.share_token);
}

export async function stopProfileSharing(tourDetails) {
  await apiPost(`tours/${tourDetails.id}/profile/token`, { action: 'revoke' });
  useTourStore.setState({ profileShareToken: '', profileSharePlaces: false });
}
