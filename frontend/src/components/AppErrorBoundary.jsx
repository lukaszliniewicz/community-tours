import React from 'react';
import { __ } from '../i18n';

export default class AppErrorBoundary extends React.Component {
    constructor(props) {
        super(props);
        this.state = { failed: false };
    }

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidCatch(error, errorInfo) {
        console.error(
            `Community Tour ${this.props.surface || 'application'} failed`,
            error,
            errorInfo?.componentStack || ''
        );
    }

    render() {
        if (!this.state.failed) return this.props.children;

        return (
            <div className="flex min-h-[320px] w-full items-center justify-center bg-slate-50 p-6 text-slate-800">
                <div className="max-w-md rounded-2xl border border-rose-200 bg-white p-6 text-center shadow-lg">
                    <h1 className="text-xl font-black text-slate-800">{__('Community Tour could not continue')}</h1>
                    <p className="mt-2 text-sm text-slate-600">
                        {__('Reload the page to retry. If the problem continues, please report the page URL to an administrator.')}
                    </p>
                    <button
                        type="button"
                        onClick={() => window.location.reload()}
                        className="mt-5 rounded-xl bg-indigo-600 px-5 py-3 text-sm font-bold text-white hover:bg-indigo-700"
                    >
                        {__('Reload')}
                    </button>
                </div>
            </div>
        );
    }
}
