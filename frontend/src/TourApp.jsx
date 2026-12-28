import React from 'react';
import App from './App';
import { TourProvider } from './context/TourContext';

export default function TourApp({ tourId }) {
  return (
    <TourProvider tourId={tourId}>
      <App />
    </TourProvider>
  );
}
