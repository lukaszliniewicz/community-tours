import React from 'react';
import ReactDOM from 'react-dom/client';
import { ToastProvider } from './context/ToastContext';
import { reactRootOptions } from './utils/reactRootOptions';
import AppErrorBoundary from './components/AppErrorBoundary';

const reportMountError = (rootName, error) => {
  console.error(`Failed to mount ${rootName}`, error);
};

const reportPreloadError = (event) => {
  console.error('Community Tour chunk preload failed', event?.payload || event);
};

window.addEventListener('vite:preloadError', reportPreloadError, { capture: true });

const applyCommunityTourBoundary = (element, kind = 'react-shadow') => {
  if (!element) return;

  element.classList.add('iarf-app', 'iarf-app--community-tour');
  element.setAttribute('data-iarf-product', 'community-tour');
  element.setAttribute('data-iarf-app', 'community-tour');
  element.setAttribute('data-iarf-product-kind', kind);
};

function createMountPoint(rootElement, { useShadow = true, height = '100%' } = {}) {
  if (!rootElement || rootElement.dataset.ctMounted === 'true') {
    return null;
  }

  rootElement.dataset.ctMounted = 'true';
  applyCommunityTourBoundary(rootElement, useShadow ? 'react-shadow' : 'react-light');

  if (!useShadow) {
    rootElement.classList.add('community-tour-root');
    rootElement.style.width = '100%';
    rootElement.style.height = height;
    return rootElement;
  }

  if (rootElement.shadowRoot) {
    return null;
  }

  const shadowRoot = rootElement.attachShadow({ mode: 'open' });

  const linkNode = document.createElement('link');
  linkNode.rel = 'stylesheet';
  linkNode.href = window.communityTourData?.cssUrl || '/src/style.css';
  shadowRoot.appendChild(linkNode);

  const mountPoint = document.createElement('div');
  mountPoint.className = 'community-tour-root iarf-app iarf-app--community-tour';
  applyCommunityTourBoundary(mountPoint, 'react-shadow');
  mountPoint.style.width = '100%';
  mountPoint.style.height = height;
  shadowRoot.appendChild(mountPoint);

  return mountPoint;
}

const rootElement = document.getElementById('community-tour-root');
if (rootElement) {
  import('./TourApp')
    .then(({ default: TourApp }) => {
      const tourId = rootElement.getAttribute('data-tour-id') || '1';
      const renderMode = rootElement.getAttribute('data-ct-render-mode') || 'shadow';
      const mountPoint = createMountPoint(rootElement, { useShadow: renderMode !== 'light' });
      if (!mountPoint) return;

      ReactDOM.createRoot(mountPoint, reactRootOptions).render(
        <React.StrictMode>
          <AppErrorBoundary surface="tour">
            <ToastProvider>
              <TourApp tourId={tourId} />
            </ToastProvider>
          </AppErrorBoundary>
        </React.StrictMode>
      );
    })
    .catch((error) => {
      reportMountError('community tour', error);
      window.communityTourNotLoaded?.();
    });
}

const docsRootElement = document.getElementById('community-tour-docs-root');
if (docsRootElement) {
  import('./components/docs/DocumentationPage')
    .then(({ default: DocumentationPage }) => {
      const initialTourId = Number(docsRootElement.getAttribute('data-tour-id') || 0);
      const mountPoint = createMountPoint(docsRootElement, { height: 'auto' });
      if (!mountPoint) return;

      ReactDOM.createRoot(mountPoint, reactRootOptions).render(
        <React.StrictMode>
          <AppErrorBoundary surface="documentation">
            <ToastProvider>
              <DocumentationPage initialTourId={initialTourId} />
            </ToastProvider>
          </AppErrorBoundary>
        </React.StrictMode>
      );
    })
    .catch((error) => reportMountError('tour docs', error));
}

const journeyRootElement = document.getElementById('community-tour-journey-root');
if (journeyRootElement) {
  import('./features/journey/JourneyPage')
    .then(({ default: JourneyPage }) => {
      const mountPoint = createMountPoint(journeyRootElement, { useShadow: false, height: 'auto' });
      if (!mountPoint) return;

      ReactDOM.createRoot(mountPoint, reactRootOptions).render(
        <React.StrictMode>
          <AppErrorBoundary surface="journey">
            <JourneyPage journey={window.communityTourData.journey} />
          </AppErrorBoundary>
        </React.StrictMode>
      );
    })
    .catch((error) => reportMountError('journey', error));
}

const directoryRootElement = document.getElementById('community-tour-directory-root');
if (directoryRootElement) {
  import('./DirectoryApp')
    .then(({ default: DirectoryApp }) => {
      const mountPoint = createMountPoint(directoryRootElement, { height: 'auto' });
      if (!mountPoint) return;

      ReactDOM.createRoot(mountPoint, reactRootOptions).render(
        <React.StrictMode>
          <AppErrorBoundary surface="directory">
            <ToastProvider>
              <DirectoryApp />
            </ToastProvider>
          </AppErrorBoundary>
        </React.StrictMode>
      );
    })
    .catch((error) => reportMountError('tour directory', error));
}
