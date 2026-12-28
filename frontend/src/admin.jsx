import React from 'react';
import ReactDOM from 'react-dom/client';
import AdminDashboard from './components/admin/AdminDashboard';
import { ToastProvider } from './context/ToastContext';
import { reactRootOptions } from './utils/reactRootOptions';
import AppErrorBoundary from './components/AppErrorBoundary';
import './style.css';

const rootElement = document.getElementById('community-tour-admin-root');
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
            <AppErrorBoundary surface="admin">
                <ToastProvider>
                    <AdminDashboard />
                </ToastProvider>
            </AppErrorBoundary>
        </React.StrictMode>
    );
}
