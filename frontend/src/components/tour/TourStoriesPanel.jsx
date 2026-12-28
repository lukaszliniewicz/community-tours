import React from 'react';

import { useTourStore } from '../../store/tourStore';
import TourStoryDetail from './TourStoryDetail';
import TourStoryGrid from './TourStoryGrid';

export default function TourStoriesPanel(props) {
  const activeGlobalStoryId = useTourStore((state) => state.activeGlobalStoryId);

  return (
    <div className="mx-auto max-w-3xl">
      {activeGlobalStoryId
        ? <TourStoryDetail key={activeGlobalStoryId} storyId={activeGlobalStoryId} {...props} />
        : <TourStoryGrid {...props} />}
    </div>
  );
}
