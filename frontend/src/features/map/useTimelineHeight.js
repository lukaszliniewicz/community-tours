import { useLayoutEffect, useState } from 'react';

/** Height of the timeline sheet along the bottom of the screen, or 0 in other layouts. */
export function useTimelineHeight(elementRef, layout) {
  const [height, setHeight] = useState(0);

  useLayoutEffect(() => {
    // The app may live in a shadow root, which document.querySelector cannot see into.
    const panel = layout === 'timeline'
      ? elementRef.current?.getRootNode().querySelector('[data-ct-timeline-panel="true"]')
      : null;
    if (!panel) {
      setHeight(0);
      return undefined;
    }
    const measure = () => setHeight(Math.ceil(panel.getBoundingClientRect().height));
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(panel);
    return () => observer.disconnect();
  }, [elementRef, layout]);

  return height;
}
