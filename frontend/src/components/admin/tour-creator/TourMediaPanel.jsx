import React, { useRef } from 'react';
import { HEIC_ACCEPT } from '../../../utils/heicUtils';
import Icon from '../../Icon';
import { ChoiceField, EditorHeader, dangerButton, primaryButton, secondaryButton } from './fields';
import { __, sprintf } from '../../../i18n';

const describePlace = ({ lat }) => (
    lat === undefined ? __('Does not say where it was taken') : __('Says where it was taken')
);

function PhotoEditor({ addPhotoToStop, convertGhostToStop, flatStops, openPhoto, removePhoto, selectedGhost: photo, selectedStop }) {
    const isLocated = photo.lat !== undefined;
    return (
        <div>
            <EditorHeader onBack={() => openPhoto(null)}>{__('Photo')}</EditorHeader>
            <img src={photo.url} className="max-h-72 w-full rounded-lg bg-slate-100 object-contain" alt={photo.file.name} />
            <p className="mt-2 break-all text-sm text-slate-600">
                {photo.file.name}. {isLocated ? __('It says where it was taken.') : __('It does not say where it was taken.')}
            </p>

            <section className="mt-5">
                <h3 className="mb-2 text-base font-bold text-slate-900">{__('Make a new stop')}</h3>
                <div className="flex flex-col gap-2">
                    <button type="button" onClick={() => convertGhostToStop(photo, 'cover')} className={primaryButton}>
                        {__('With this photo as its cover picture')}
                    </button>
                    <button type="button" onClick={() => convertGhostToStop(photo, 'gallery')} className={secondaryButton}>
                        {__('With this photo among its photos')}
                    </button>
                    {isLocated && (
                        <button type="button" onClick={() => convertGhostToStop(photo, 'location')} className={secondaryButton}>
                            {__('Where the photo was taken, without the photo')}
                        </button>
                    )}
                </div>
            </section>

            {flatStops.length > 0 && (
                <section className="mt-6">
                    <h3 className="mb-2 text-base font-bold text-slate-900">{__('Add it to a stop there is')}</h3>
                    {selectedStop && (
                        <button type="button" onClick={() => addPhotoToStop(photo, selectedStop.id)} className={`${secondaryButton} mb-3 w-full`}>
                            {sprintf(__('Add to “%s”'), selectedStop.title)}
                        </button>
                    )}
                    <ChoiceField
                        label={selectedStop ? __('Another stop') : __('Stop')}
                        title={__('Add the photo to')}
                        placeholder={__('Choose a stop')}
                        options={flatStops.map(stop => ({ value: stop.id, label: `${stop.marker_label} ${stop.title || __('Stop without a name')}` }))}
                        onChange={stopId => addPhotoToStop(photo, stopId)}
                    />
                </section>
            )}

            <button type="button" onClick={() => removePhoto(photo)} className={`${dangerButton} mt-6`}>
                <Icon name="trash" /> {__('Remove this photo')}
            </button>
        </div>
    );
}

export default function TourMediaPanel(props) {
    const { activeTab, addPhotos, ghostMedia, isWide, openPhoto, selectedGhost } = props;
    const inputRef = useRef(null);
    if (activeTab !== 'media') return null;
    if (selectedGhost) return <PhotoEditor {...props} />;

    return (
        <div>
            <h2 data-view-heading tabIndex={-1} className="mb-2 text-lg font-bold text-slate-900 outline-none">{__('Photos')}</h2>
            <p className="mb-4 text-sm leading-6 text-slate-600">
                {__('Make stops from photos, or add photos to the stops there are. A photo that says where it was taken also appears on the map. Photos you do not use are gone when you close the editor.')}
            </p>
            <input
                ref={inputRef}
                type="file"
                multiple
                accept={`image/*,${HEIC_ACCEPT}`}
                className="hidden"
                onChange={(event) => {
                    void addPhotos(Array.from(event.target.files || []));
                    event.target.value = '';
                }}
            />
            <button type="button" onClick={() => inputRef.current.click()} className={`${primaryButton} w-full`}>
                <Icon name="images" /> {__('Choose photos')}
            </button>
            {isWide && <p className="mt-2 text-sm text-slate-600">{__('You can also drop them on the map.')}</p>}

            <ul className="mt-5">
                {ghostMedia.map(photo => (
                    <li key={photo.id} className="border-b border-slate-200">
                        <button type="button" data-row={`photo:${photo.id}`} onClick={() => openPhoto(photo.id)} className="flex w-full items-center gap-3 py-2 text-left transition-colors hover:bg-indigo-50">
                            <img src={photo.url} className="h-14 w-14 shrink-0 rounded-lg bg-slate-200 object-cover" alt="" />
                            <span className="min-w-0 flex-1">
                                <span className="block truncate text-sm font-bold text-slate-900">{photo.file.name}</span>
                                <span className="block text-xs leading-5 text-slate-600">{describePlace(photo)}</span>
                            </span>
                            <Icon name="chevron-right" className="shrink-0 text-slate-500" />
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}
