import React from 'react';

import { splitLinks } from './announcements';

/** The text as it was written, with web addresses that can be followed. */
export default function AnnouncementText({ children }) {
  return splitLinks(children).map(({ isLink, text }, index) => (isLink
    ? <a key={index} href={text} target="_blank" rel="noopener noreferrer" className="font-bold text-indigo-800 underline underline-offset-2">{text}</a>
    : <React.Fragment key={index}>{text}</React.Fragment>
  ));
}
