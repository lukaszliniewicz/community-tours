import React from 'react';
import { isVideoUrl, splitImageUrls } from '../../../utils/mediaUtils';
import Icon from '../../Icon';
import MediaInput from '../../MediaInput';
import { TextField, dangerButton, secondaryButton } from './fields';
import { __, sprintf } from '../../../i18n';

/**
 * One or more pictures, kept as web addresses with commas between them.
 */
export default function PictureField({ hint, label, multiple = false, onChange, value }) {
    const urls = splitImageUrls(value);

    return (
        <fieldset>
            <legend className="mb-1 text-sm font-bold text-slate-700">{label}</legend>
            {hint && <p className="mb-2 text-xs leading-5 text-slate-600">{hint}</p>}
            {urls.length > 0 && (
                <div className="mb-2 flex flex-wrap gap-2">
                    {urls.map((url, index) => (
                        isVideoUrl(url)
                            ? <span key={`${url}-${index}`} className="flex h-20 w-28 items-center justify-center rounded-lg bg-slate-800 text-sm text-white">{__('Video')}</span>
                            : <img key={`${url}-${index}`} src={url} alt="" className="h-20 w-28 rounded-lg bg-slate-200 object-cover" />
                    ))}
                </div>
            )}
            <div className="flex flex-wrap gap-2">
                <MediaInput
                    hideInput
                    multiple={multiple}
                    buttonLabel={urls.length ? __('Change') : (multiple ? __('Choose pictures') : __('Choose a picture'))}
                    buttonClassName={secondaryButton}
                    value=""
                    onChange={onChange}
                    onMultiSelect={items => onChange(items.map(item => item.large_url || item.url).join(','))}
                />
                {urls.length > 0 && (
                    <button type="button" onClick={() => onChange('')} className={dangerButton} aria-label={sprintf(__('Remove: %s'), label)}>
                        <Icon name="trash" /> {__('Remove')}
                    </button>
                )}
            </div>
            <details className="mt-1">
                <summary className="flex min-h-11 cursor-pointer items-center text-sm text-slate-700 underline">{__('Use a picture from another website')}</summary>
                <TextField type={multiple ? 'text' : 'url'} label={__('Web address of the picture')} placeholder="https://" value={value} onChange={onChange} />
            </details>
        </fieldset>
    );
}
