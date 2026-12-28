import React from 'react';

export default function FormError({ children }) {
  if (!children) return null;
  return (
    <p role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm font-semibold text-red-700">
      {children}
    </p>
  );
}
