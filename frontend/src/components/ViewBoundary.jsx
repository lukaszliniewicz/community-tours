import React from 'react';

import Icon from './Icon';
import { __ } from '../i18n';

/** Around each view that is loaded on demand: a failure in one leaves the rest of the tour usable. */
export default class ViewBoundary extends React.Component {
  state = { hasFailed: false };

  static getDerivedStateFromError() {
    return { hasFailed: true };
  }

  componentDidCatch(error, errorInfo) {
    console.error('A view of the tour failed', error, errorInfo?.componentStack || '');
  }

  render() {
    if (!this.state.hasFailed) {
      return (
        <React.Suspense
          fallback={(
            <div role="status" aria-label={__('Loading')} className="pointer-events-none fixed inset-0 z-[1000001] flex items-center justify-center">
              <Icon name="circle-notch" className="animate-spin text-4xl text-indigo-600" />
            </div>
          )}
        >
          {this.props.children}
        </React.Suspense>
      );
    }

    return (
      <div role="alertdialog" aria-label={__('This part of the tour could not be opened')} className="fixed inset-0 z-[1000020] flex items-center justify-center bg-slate-900/70 p-4">
        <div className="w-full max-w-md rounded-2xl bg-white p-6 text-center shadow-2xl">
          <h2 className="text-lg font-bold text-slate-800">{__('This part of the tour could not be opened')}</h2>
          <p className="mt-2 text-sm text-slate-600">{__('Check your connection, then reload the page to try again.')}</p>
          <div className="mt-5 flex justify-center gap-3">
            <button type="button" onClick={this.props.onClose} className="min-h-11 rounded-lg px-5 text-sm font-bold text-slate-600 hover:bg-slate-100">{__('Close')}</button>
            <button type="button" onClick={() => window.location.reload()} className="min-h-11 rounded-lg bg-indigo-600 px-5 text-sm font-bold text-white hover:bg-indigo-700">{__('Reload')}</button>
          </div>
        </div>
      </div>
    );
  }
}
