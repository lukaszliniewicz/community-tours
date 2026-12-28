import React, { useState } from 'react';

import Icon from '../Icon';

/** Somebody's picture, or a plain figure where there is none or it cannot be loaded. */
export default function Avatar({ className = '', src }) {
  const [failedSrc, setFailedSrc] = useState('');
  const shared = `shrink-0 rounded-full border border-slate-200 ${className}`;
  if (src && src !== failedSrc) {
    return <img src={src} alt="" loading="lazy" decoding="async" onError={() => setFailedSrc(src)} className={`${shared} object-cover`} />;
  }
  return (
    <span className={`${shared} flex items-center justify-center bg-indigo-100 text-indigo-700`}>
      <Icon name="user" />
    </span>
  );
}
