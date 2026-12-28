/** A timeout that waits while the tab is hidden, because browsers stop drawing maps there. */
export const startVisibleTimeout = (callback, delay) => {
  let timeoutId = null;
  const stop = () => {
    window.clearTimeout(timeoutId);
    document.removeEventListener('visibilitychange', restart);
  };
  const finish = () => {
    stop();
    callback();
  };
  function restart() {
    window.clearTimeout(timeoutId);
    if (document.visibilityState === 'visible') timeoutId = window.setTimeout(finish, delay);
  }
  document.addEventListener('visibilitychange', restart);
  restart();
  return stop;
};
