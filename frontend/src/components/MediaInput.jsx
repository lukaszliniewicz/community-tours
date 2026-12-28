import React, { useState } from 'react';
import MediaLibraryModal from './admin/MediaLibraryModal';
import Icon from './Icon';
import { __ } from '../i18n';

export default function MediaInput({ value, onChange, placeholder, inputClassName, buttonClassName, multiple = false, onMultiSelect, hideInput = false, buttonLabel = '' }) {
    const [isModalOpen, setIsModalOpen] = useState(false);

    const handleSelect = (result) => {
        if (multiple && onMultiSelect) {
            onMultiSelect(result);
        } else {
            onChange(result);
        }
    };

    return (
        <>
            <div className="flex gap-2">
                {!hideInput && (
                    <div className="relative flex-1">
                        <div className="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                            <Icon name="link" className="text-sm text-slate-600" />
                        </div>
                        <input 
                            type="url" 
                            className={inputClassName || "w-full text-sm pl-8 p-2.5 rounded-lg bg-slate-50 border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 focus:bg-white outline-none transition-all"} 
                            aria-label={placeholder || __('Web address of the photo (optional)')}
                            placeholder={placeholder || __('Web address of the photo (optional)')}
                            value={value}
                            onChange={(e) => onChange(e.target.value)}
                        />
                    </div>
                )}
                <button 
                    type="button" 
                    onClick={() => setIsModalOpen(true)}
                    className={buttonClassName || "bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200 text-sm font-bold py-2.5 px-4 rounded-lg transition-colors whitespace-nowrap flex items-center justify-center"}
                    title={__('Upload a photo or choose one')}
                    aria-label={buttonLabel ? undefined : __('Upload a photo or choose one')}
                >
                    <Icon name={multiple ? 'images' : 'image'} />
                    {buttonLabel && <span className="ml-2">{buttonLabel}</span>}
                </button>
            </div>
            {isModalOpen && (
                <MediaLibraryModal 
                    multiple={multiple} 
                    onSelect={handleSelect} 
                    onClose={() => setIsModalOpen(false)} 
                />
            )}
        </>
    );
}
