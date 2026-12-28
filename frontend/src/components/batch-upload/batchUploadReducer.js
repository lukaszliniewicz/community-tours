export const initialBatchUploadWorkflow = Object.freeze({
    phase: 'idle',
    progress: 0
});

export function batchUploadReducer(state, action) {
    switch (action.type) {
        case 'processing-started':
            return { ...state, phase: 'processing' };
        case 'processing-finished':
            return {
                ...state,
                phase: state.phase === 'processing' ? 'idle' : state.phase
            };
        case 'upload-started':
            return { ...state, phase: 'uploading' };
        case 'upload-finished':
            return {
                ...state,
                phase: state.phase === 'uploading' ? 'idle' : state.phase
            };
        case 'progress-changed': {
            const progress = Number(action.progress);
            return {
                ...state,
                progress: Number.isFinite(progress)
                    ? Math.max(0, Math.min(100, progress))
                    : state.progress
            };
        }
        case 'reset':
            return { ...initialBatchUploadWorkflow };
        default:
            return state;
    }
}
