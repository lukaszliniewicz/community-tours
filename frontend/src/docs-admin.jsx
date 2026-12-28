import React from 'react';
import ReactDOM from 'react-dom/client';
import DocsEditor from './components/admin/DocsEditor';
import { ToastProvider } from './context/ToastContext';
import { reactRootOptions } from './utils/reactRootOptions';
import AppErrorBoundary from './components/AppErrorBoundary';
import './style.css';
import { __ } from './i18n';

const rootElement = document.getElementById('community-tour-docs-admin-root');

if (rootElement && !rootElement.shadowRoot) {
    const shadowRoot = rootElement.attachShadow({ mode: 'open' });

    const dashNode = document.createElement('link');
    dashNode.rel = 'stylesheet';
    dashNode.href = window.communityTourAdminData?.dashiconsUrl || '/wp-includes/css/dashicons.min.css';
    shadowRoot.appendChild(dashNode);

    const linkNode = document.createElement('link');
    linkNode.rel = 'stylesheet';
    linkNode.href = window.communityTourAdminData?.cssUrl || '/src/style.css';
    shadowRoot.appendChild(linkNode);

    const mountPoint = document.createElement('div');
    shadowRoot.appendChild(mountPoint);

    ReactDOM.createRoot(mountPoint, reactRootOptions).render(
        <React.StrictMode>
            <AppErrorBoundary surface="docs admin">
                <ToastProvider>
                    <DocsEditor scope="global" title={__('Tour Help')} />
                </ToastProvider>
            </AppErrorBoundary>
        </React.StrictMode>
    );
}
