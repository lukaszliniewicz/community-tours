import React, { useState } from 'react';
import { htmlToPlainText } from '../utils/htmlSafety';

export default function Attribution({ url, attributions, attribution }) {
    const html = attribution || (url && attributions ? attributions[url] : '');
    const text = htmlToPlainText(html);
    const [expanded, setExpanded] = useState(false);
    if (!text) return null;
    
    return (
        <button
            type="button"
            aria-expanded={expanded}
            onClick={(event) => { event.stopPropagation(); setExpanded(value => !value); }}
            className={`absolute bottom-2 right-2 bg-black/60 hover:bg-black/90 backdrop-blur-md text-left text-white/80 hover:text-white text-xs px-2 py-1 rounded-md leading-tight transition-all max-w-[80%] hover:whitespace-normal z-[5000] pointer-events-auto shadow-lg border border-white/10 ${expanded ? 'whitespace-normal' : 'truncate'}`}
        >
            {text}
        </button>
    );
}
