import React, { useEffect, useState } from 'react';

import Attribution from '../Attribution';
import Icon from '../Icon';

const SECONDS_PER_IMAGE = 5;

/** The large picture beside a stop or tour, fading from one to the next. */
export default function HeroImages({ alt, fallbackIcon, images }) {
  const [step, setStep] = useState(0);
  const count = images.length;

  useEffect(() => {
    if (count < 2 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return undefined;
    const timer = window.setInterval(() => setStep((current) => current + 1), SECONDS_PER_IMAGE * 1000);
    return () => window.clearInterval(timer);
  }, [count]);

  const shown = count ? step % count : 0;
  // The one before fades out and the one after loads; the rest can wait.
  const mounted = [shown, (shown + 1) % count, (shown + count - 1) % count];

  return (
    <div className="absolute inset-0 flex h-full w-full items-center justify-center overflow-hidden bg-slate-900">
      {count === 0 && <Icon name={fallbackIcon} className="text-8xl text-slate-700 opacity-50" />}
      {images.map((image, index) => mounted.includes(index) && (
        <div
          key={image.url}
          className={`absolute inset-0 h-full w-full transition-opacity duration-1000 ${index === shown ? 'opacity-100' : 'pointer-events-none opacity-0'}`}
        >
          <img src={image.url} alt={index === shown ? alt : ''} className="h-full w-full object-cover" />
          {index === shown && <Attribution url={image.url} attribution={image.attribution} />}
        </div>
      ))}
    </div>
  );
}
