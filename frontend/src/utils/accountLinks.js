const withReturn = (address, returnTo) => {
  const url = new URL(address, window.location.origin);
  url.searchParams.set('redirect_to', returnTo);
  return url.toString();
};

/** The site's own login page, which comes back to the stop or story being read. */
export const getLoginUrl = (returnTo = window.location.href) => {
  const { homeUrl = '/', loginUrl } = window.communityTourData || {};
  return withReturn(loginUrl || `${homeUrl}wp-login.php`, returnTo);
};

/**
 * For a link that stays on screen while the reader moves to another stop or
 * story: the address changes after the link was drawn.
 */
export const returnToThisView = (event) => {
  event.currentTarget.href = getLoginUrl();
};

/** Empty when nobody is logged in, or when the page did not say how to log out. */
export const getLogoutUrl = (returnTo = window.location.href) => {
  const { logoutUrl } = window.communityTourData || {};
  return logoutUrl ? withReturn(logoutUrl, returnTo) : '';
};
