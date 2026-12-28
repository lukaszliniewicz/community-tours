import React from 'react';

import ChunkedUploader from '../../components/ChunkedUploader';
import { useTourStore } from '../../store/tourStore';

/** Adds photos and videos to a story. Rendered only for people who may upload. */
export default function StoryUploader({ onBusyChange, onFailedChange, setMedia }) {
  const canUpload = useTourStore((state) => state.canPostStory || state.canEdit);
  const tourDetails = useTourStore((state) => state.tourDetails);
  if (!canUpload) return null;

  return (
    <ChunkedUploader
      multiple
      label="Add photos or videos"
      onUploadComplete={(items) => setMedia((current) => [...current, ...items])}
      onBusyChange={onBusyChange}
      onFailedChange={onFailedChange}
      tourId={tourDetails?.id}
      tourTimeZone={tourDetails?.timezone || 'UTC'}
    />
  );
}
