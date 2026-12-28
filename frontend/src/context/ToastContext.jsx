import React, { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react';
import Icon from '../components/Icon';
import { useDialog } from '../components/ui/useDialog';
import { __ } from '../i18n';

const ToastContext = createContext(null);

export const ToastProvider = ({ children }) => {
    const [toasts, setToasts] = useState([]);
    const [confirmState, setConfirmState] = useState(null);
    const resolveRef = useRef(null);
    const confirmRef = useRef(null);

    const dismiss = useCallback((id) => {
        setToasts(prev => prev.filter(t => t.id !== id));
    }, []);

    const addToast = useCallback((message, type = 'info') => {
        const id = Date.now() + Math.random();
        setToasts(prev => [...prev, { id, message, type }]);
        // Errors need longer to be read.
        setTimeout(() => dismiss(id), type === 'error' ? 10000 : 4000);
    }, [dismiss]);

    const confirmAction = useCallback((message, title = __('Confirm Action'), yes = __('Confirm'), no = __('Cancel')) => {
        return new Promise((resolve) => {
            // A second question replaces the first, which counts as "no".
            resolveRef.current?.(false);
            resolveRef.current = resolve;
            setConfirmState({ message, title, yes, no });
        });
    }, []);

    const handleConfirm = (result) => {
        resolveRef.current?.(result);
        resolveRef.current = null;
        setConfirmState(null);
    };

    useDialog(confirmRef, () => handleConfirm(false), { open: Boolean(confirmState) });

    const value = useMemo(() => ({ addToast, confirmAction }), [addToast, confirmAction]);

    return (
        <ToastContext.Provider value={value}>
            {children}

            {/* On a phone and a tablet the buttons are at the bottom of the screen, so the messages stay above them. */}
            <div role="status" className="fixed bottom-44 right-4 left-4 sm:left-auto lg:bottom-4 z-[9999999] flex flex-col items-end gap-2 pointer-events-none">
                {toasts.map(t => (
                    <button
                        type="button"
                        key={t.id}
                        role={t.type === 'error' ? 'alert' : undefined}
                        onClick={() => dismiss(t.id)}
                        title={__('Dismiss')}
                        className={`min-h-11 px-4 py-3 rounded-xl shadow-2xl text-left text-sm font-bold text-white flex items-center animate-in slide-in-from-right-8 fade-in pointer-events-auto ${
                            t.type === 'error'
                                ? 'bg-red-600'
                                : t.type === 'success'
                                    ? 'bg-emerald-600'
                                    : 'bg-slate-800'
                        }`}
                    >
                        <Icon name={t.type === 'error'
                                    ? 'circle-exclamation'
                                    : t.type === 'success'
                                        ? 'check-circle'
                                        : 'info-circle'} className="mr-3 text-lg shrink-0" />
                        {t.message}
                    </button>
                ))}
            </div>

            {confirmState && (
                <div
                    className="fixed inset-0 z-[9999999] bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4"
                    onClick={(e) => { e.stopPropagation(); handleConfirm(false); }}
                >
                    <div
                        ref={confirmRef}
                        role="alertdialog"
                        aria-modal="true"
                        aria-labelledby="ct-confirm-title"
                        aria-describedby="ct-confirm-message"
                        tabIndex={-1}
                        className="bg-white rounded-2xl shadow-2xl max-w-sm w-full p-6 outline-none animate-in zoom-in-95 duration-200"
                        onClick={e => e.stopPropagation()}
                    >
                        <div className="w-12 h-12 rounded-full bg-amber-100 text-amber-700 flex items-center justify-center mb-4 text-xl">
                            <Icon name="triangle-exclamation" />
                        </div>
                        <h3 id="ct-confirm-title" className="text-lg font-black text-slate-800 mb-2">{confirmState.title}</h3>
                        <p id="ct-confirm-message" className="text-sm text-slate-600 mb-6 leading-relaxed">{confirmState.message}</p>
                        <div className="flex gap-3 justify-end">
                            <button
                                type="button"
                                data-autofocus
                                onClick={() => handleConfirm(false)}
                                className="min-h-11 px-4 py-2 rounded-lg text-sm font-bold text-slate-600 hover:bg-slate-100 transition-colors focus:ring-2 focus:ring-slate-200 outline-none"
                            >
                                {confirmState.no}
                            </button>
                            <button
                                type="button"
                                onClick={() => handleConfirm(true)}
                                className="min-h-11 px-5 py-2 rounded-lg text-sm font-bold bg-amber-500 text-white hover:bg-amber-600 transition-colors shadow-md focus:ring-2 focus:ring-amber-300 outline-none"
                            >
                                {confirmState.yes}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </ToastContext.Provider>
    );
};

export const useToast = () => useContext(ToastContext);
