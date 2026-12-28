import React, { useState } from 'react';

import { htmlToPlainLines, plainLinesToHtml } from '../utils/htmlSafety';
import { __ } from '../i18n';

const RichTextEditor = React.lazy(() => import('./RichTextEditor'));

function PlainTextEditor({ minHeight, onChange, value }) {
    const [text, setText] = useState(() => htmlToPlainLines(value));
    const isFormatted = /<(?!\/?(?:p|br)\b)/i.test(value || '');
    return (
        <div>
            <textarea
                aria-label={__('Text')}
                className="w-full rounded-xl border border-slate-300 bg-white p-3 text-base outline-none focus:ring-2 focus:ring-indigo-500"
                style={{ minHeight }}
                value={text}
                onChange={(event) => {
                    setText(event.target.value);
                    onChange(plainLinesToHtml(event.target.value));
                }}
            />
            <p className="mt-1 text-xs text-slate-600">
                {__('The full editor could not be loaded, so this is plain text.')}
                {isFormatted && ` ${__('If you change it, its formatting and links are lost.')}`}
            </p>
        </div>
    );
}

/** A lost connection must not take the form around the editor, and what was written in it, along. */
class EditorBoundary extends React.Component {
    state = { hasFailed: false };

    static getDerivedStateFromError() {
        return { hasFailed: true };
    }

    componentDidCatch(error) {
        console.error('The text editor could not be loaded', error);
    }

    render() {
        return this.state.hasFailed ? this.props.fallback : this.props.children;
    }
}

export default function DeferredRichTextEditor({ minHeight = '120px', ...props }) {
    return (
        <EditorBoundary fallback={<PlainTextEditor minHeight={minHeight} value={props.value} onChange={props.onChange} />}>
            <React.Suspense
                fallback={(
                    <div
                        className="flex items-center justify-center rounded-xl border border-slate-200 bg-slate-50 text-sm text-slate-600"
                        style={{ minHeight }}
                        role="status"
                    >
                        {__('Loading editor…')}
                    </div>
                )}
            >
                <RichTextEditor minHeight={minHeight} {...props} />
            </React.Suspense>
        </EditorBoundary>
    );
}
