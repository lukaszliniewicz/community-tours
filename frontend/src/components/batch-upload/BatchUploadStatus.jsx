import React from 'react';
import Icon from '../Icon';

export const describeUploadState = (file, state) => {
    if (state?.state === 'failed') return `Failed: ${state.error}`;
    if (state?.state === 'uploading') return `Uploading ${state.progress || 0}%`;
    if (file.uploadedMedia) return 'Uploaded';
    if (!file.file) return 'Add this photo again';
    return state?.state === 'waiting' ? 'Waiting' : '';
};

const Row = ({ name, note, failed }) => (
    <li className="flex flex-wrap justify-between gap-x-3 py-1">
        <span className="min-w-0 break-all font-bold text-slate-700">{name}</span>
        <span className={failed ? 'text-red-700' : 'text-slate-600'}>{note}</span>
    </li>
);

export default function BatchUploadStatus({ files, uploadStates, rejected, busy, canCancel, onCancel, onRetry, onDismissRejected }) {
    const failed = files.filter(file => uploadStates[file.id]?.state === 'failed');
    const active = busy ? files.filter(file => uploadStates[file.id]) : [];
    if (!failed.length && !rejected.length && !active.length) return null;

    const done = active.filter(file => uploadStates[file.id].state === 'done').length;
    const rows = busy ? active.filter(file => uploadStates[file.id].state !== 'done') : failed;

    return (
        <div className="shrink-0 border-b border-slate-200 bg-white px-4 py-3 text-sm" role="status">
            {active.length > 0 && (
                <div className="flex items-center justify-between gap-3">
                    <p className="font-bold text-slate-800">{done} of {active.length} uploaded</p>
                    {canCancel && done < active.length && (
                        <button type="button" onClick={onCancel} className="min-h-11 rounded-lg bg-slate-200 px-4 font-bold text-slate-800">Cancel upload</button>
                    )}
                </div>
            )}
            {!busy && failed.length > 0 && (
                <div className="flex items-center justify-between gap-3">
                    <p className="font-bold text-red-700">
                        <Icon name="circle-exclamation" className="mr-2" />
                        Not uploaded: {failed.length}
                    </p>
                    <button type="button" onClick={onRetry} className="min-h-11 rounded-lg bg-indigo-600 px-4 font-bold text-white">Try again</button>
                </div>
            )}
            {rows.length > 0 && (
                <ul className="mt-1 max-h-32 overflow-y-auto">
                    {rows.map(file => (
                        <Row key={file.id} name={file.name} note={describeUploadState(file, uploadStates[file.id])} failed={uploadStates[file.id].state === 'failed'} />
                    ))}
                </ul>
            )}
            {rejected.length > 0 && (
                <div className="mt-2">
                    <div className="flex items-center justify-between gap-3">
                        <p className="font-bold text-red-700">Not added: {rejected.length}</p>
                        <button type="button" onClick={onDismissRejected} className="min-h-11 min-w-11 rounded-lg bg-slate-200 px-4 font-bold text-slate-800">OK</button>
                    </div>
                    <ul className="max-h-32 overflow-y-auto">
                        {rejected.map((item, index) => <Row key={index} name={item.name} note={item.reason} failed />)}
                    </ul>
                </div>
            )}
        </div>
    );
}
