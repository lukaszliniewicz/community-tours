const logReactRootError = (label, error, errorInfo) => {
    console.error(label, error, errorInfo?.componentStack || '');
};

export const reactRootOptions = {
    onCaughtError: (error, errorInfo) => logReactRootError('React caught error', error, errorInfo),
    onUncaughtError: (error, errorInfo) => logReactRootError('React uncaught error', error, errorInfo),
    onRecoverableError: (error, errorInfo) => logReactRootError('React recoverable error', error, errorInfo),
};
