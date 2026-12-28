import React from 'react';

export default function RouteErrors({ errors }) {
    if (!errors.length) return null;
    return (
        <div role="alert" className="my-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            <p className="font-bold">
                {errors.length === 1 ? 'A line could not be calculated.' : `${errors.length} lines could not be calculated.`} Lines that were there before are unchanged.
            </p>
            <ul className="mt-1 list-disc pl-4">
                {errors.slice(0, 5).map(error => <li key={error}>{error}</li>)}
            </ul>
        </div>
    );
}
