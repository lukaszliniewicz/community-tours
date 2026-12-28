// The colours a day can have, as the map needs them.
const COLOR_HEX = Object.freeze({
  'bg-slate-500': '#64748b',
  'bg-slate-600': '#475569',
  'bg-red-500': '#ef4444',
  'bg-red-600': '#dc2626',
  'bg-orange-500': '#f97316',
  'bg-orange-600': '#ea580c',
  'bg-amber-500': '#f59e0b',
  'bg-amber-600': '#d97706',
  'bg-yellow-500': '#eab308',
  'bg-yellow-600': '#ca8a04',
  'bg-lime-500': '#84cc16',
  'bg-lime-600': '#65a30d',
  'bg-green-500': '#22c55e',
  'bg-green-600': '#16a34a',
  'bg-emerald-500': '#10b981',
  'bg-emerald-600': '#059669',
  'bg-teal-500': '#14b8a6',
  'bg-teal-600': '#0d9488',
  'bg-cyan-500': '#06b6d4',
  'bg-cyan-600': '#0891b2',
  'bg-sky-500': '#0ea5e9',
  'bg-sky-600': '#0284c7',
  'bg-blue-500': '#3b82f6',
  'bg-blue-600': '#2563eb',
  'bg-indigo-500': '#6366f1',
  'bg-indigo-600': '#4f46e5',
  'bg-violet-500': '#8b5cf6',
  'bg-violet-600': '#7c3aed',
  'bg-purple-500': '#a855f7',
  'bg-purple-600': '#9333ea',
  'bg-fuchsia-500': '#d946ef',
  'bg-fuchsia-600': '#c026d3',
  'bg-pink-500': '#ec4899',
  'bg-pink-600': '#db2777',
  'bg-rose-500': '#f43f5e',
  'bg-rose-600': '#e11d48',
});

const DARK_TEXT = '#0f172a';

/** @param {unknown} value */
export const getStopColorHex = (value) => (
  /** @type {Record<string, string>} */ (COLOR_HEX)[String(value || '')] || '#4f46e5'
);

/** @param {string} hex */
const luminance = (hex) => {
  const [red, green, blue] = [1, 3, 5].map((start) => {
    const channel = Number.parseInt(hex.slice(start, start + 2), 16) / 255;
    return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
};

/**
 * The number of a stop is dark on a light day colour such as amber or emerald,
 * where white cannot be read.
 *
 * @param {unknown} value
 */
export const getStopTextHex = (value) => {
  const background = luminance(getStopColorHex(value)) + 0.05;
  return 1.05 / background >= background / (luminance(DARK_TEXT) + 0.05) ? '#ffffff' : DARK_TEXT;
};

/** @param {unknown} value */
export const getStopTextClass = (value) => (
  getStopTextHex(value) === DARK_TEXT ? 'text-slate-900' : 'text-white'
);
