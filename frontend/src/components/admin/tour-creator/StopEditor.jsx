import React from 'react';
import { getThumbUrl, normalizeMediaItem } from '../../../utils/mediaUtils';
import Icon from '../../Icon';
import MediaInput from '../../MediaInput';
import CoordinateInput from './CoordinateInput';
import {
    ChoiceField,
    EditorHeader,
    RichTextField,
    SectionsField,
    SelectField,
    TextField,
    dangerButton,
    iconButton,
    secondaryButton
} from './fields';
import PictureField from './PictureField';
import { __, _n, sprintf } from '../../../i18n';

const RemovablePhoto = ({ children, media, onRemove, removeLabel }) => (
    <li className="flex items-center gap-2">
        {media.type === 'video' ? (
            <span className="flex h-14 w-14 shrink-0 items-center justify-center rounded-lg bg-slate-800 text-white"><Icon name="play" /></span>
        ) : (
            <img src={getThumbUrl(media)} alt="" className="h-14 w-14 shrink-0 rounded-lg bg-slate-200 object-cover" />
        )}
        <div className="min-w-0 flex-1">{children}</div>
        <button type="button" onClick={onRemove} className={iconButton} aria-label={removeLabel} title={removeLabel}>
            <Icon name="trash" />
        </button>
    </li>
);

export default function StopEditor({
    addStopContentSection,
    appendStopGalleryMedia,
    applyImageToMatches,
    closeEditor,
    draftDays,
    draftSettings,
    handleDeleteStop,
    matchingByLocation,
    matchingByName,
    moveStop,
    moveStopOnMap,
    removePendingUpload,
    removeStopContentSection,
    removeStopGalleryMedia,
    selectedStop,
    selectedStopContentSections,
    selectedStopMedia,
    selection,
    setPickerConfig,
    tour,
    updateStop,
    updateStopContentSection,
    updateStopCustomData,
    updateStopGalleryCaption
}) {
    const { id } = selectedStop;
    const update = (key) => (value) => updateStop(id, key, value);
    const updateCustom = (key) => (value) => updateStopCustomData(id, key, value);
    const custom = selectedStop.custom_data || {};
    const labels = draftSettings.stop_type_labels || {};
    const pendingUploads = selectedStop.pendingUploads || [];
    const matches = [
        ['name', matchingByName, _n(
            'Use this picture for the other stop with the same name',
            'Use this picture for the %d other stops with the same name',
            matchingByName.length
        )],
        ['address', matchingByLocation, _n(
            'Use this picture for the other stop at the same address',
            'Use this picture for the %d other stops at the same address',
            matchingByLocation.length
        )]
    ].filter(([, stops]) => stops.length > 0 && selectedStop.image);

    return (
        <div>
            <EditorHeader onBack={closeEditor}>{sprintf(__('Stop %s'), selectedStop.marker_label)}</EditorHeader>

            <div className="space-y-5">
                <TextField label={__('Name')} data-autofocus={selection.isNew || undefined} value={selectedStop.title} onChange={update('title')} />

                <div className="space-y-3">
                    <TextField label={__('Address')} placeholder={__('Street, town, postcode')} value={selectedStop.location} onChange={update('location')} />
                    {selectedStop.placeNotSet && (
                        <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
                            {__('This stop has no place on the map yet.')}
                        </p>
                    )}
                    <button
                        type="button"
                        onClick={() => setPickerConfig({ stopId: id, initialCoords: selectedStop.coords, initialSearch: selectedStop.location || (selection.isNew && selectedStop.title === __('New stop') ? '' : selectedStop.title) })}
                        className={`${secondaryButton} w-full`}
                    >
                        <Icon name="map-pin" /> {selectedStop.placeNotSet ? __('Find its place on the map') : __('Change its place on the map')}
                    </button>
                    <details>
                        <summary className="flex min-h-11 cursor-pointer items-center text-sm text-slate-700 underline">{__('Type the latitude and longitude')}</summary>
                        <div className="grid grid-cols-2 gap-3 pb-2">
                            <CoordinateInput
                                key={`latitude-${id}`}
                                label={__('Latitude')}
                                limit={90}
                                value={selectedStop.coords?.[0]}
                                onChange={latitude => moveStopOnMap(id, [latitude, selectedStop.coords?.[1] ?? 0])}
                            />
                            <CoordinateInput
                                key={`longitude-${id}`}
                                label={__('Longitude')}
                                limit={180}
                                value={selectedStop.coords?.[1]}
                                onChange={longitude => moveStopOnMap(id, [selectedStop.coords?.[0] ?? 0, longitude])}
                            />
                        </div>
                    </details>
                    <TextField label={__('Where exactly')} placeholder={__('Room, building or meeting point')} value={custom.location_detail} onChange={updateCustom('location_detail')} />
                </div>

                <div className="grid grid-cols-2 gap-x-3 gap-y-5">
                    <TextField label={__('Starts')} type="time" value={selectedStop.start_time} onChange={update('start_time')} />
                    <TextField label={__('Ends')} type="time" value={selectedStop.end_time} onChange={update('end_time')} />
                    <TextField className="col-span-2" label={__('Words about the time')} placeholder={__('For example, Morning')} hint={__('Shown after the times, or on their own when there are none.')} value={selectedStop.time_string} onChange={update('time_string')} />
                </div>

                <div className="grid gap-5 sm:grid-cols-2">
                    <ChoiceField
                        label={__('Day')}
                        title={__('Move this stop to')}
                        value={selectedStop.dayId}
                        options={draftDays.map((day, index) => {
                            const number = sprintf(__('Day %s'), index + 1);
                            return { value: day.id, label: day.title && day.title !== number ? `${number}, ${day.title}` : number };
                        })}
                        onChange={dayId => dayId !== selectedStop.dayId && moveStop(id, dayId, 'end')}
                    />
                    <SelectField label={__('Kind of stop')} value={selectedStop.type || 'landmark'} onChange={update('type')}>
                        <option value="landmark">{labels.landmark || __('Landmark')}</option>
                        <option value="accommodation">{labels.accommodation || __('Accommodation')}</option>
                        <option value="meal">{labels.meal || __('Meal')}</option>
                        <option value="transit">{labels.transit || __('Transit')}</option>
                        <option value="activity">{labels.activity || __('Activity')}</option>
                    </SelectField>
                </div>

                {selectedStop.type === 'accommodation' && (
                    <fieldset className="border-l-4 border-blue-200 pl-3">
                        <legend className="sr-only">{__('Accommodation')}</legend>
                        <p className="mb-3 text-sm text-slate-600">{__('Participants find these under Accommodation. You can leave any of them empty.')}</p>
                        <div className="grid gap-5 sm:grid-cols-2">
                            <TextField label={__('Check-in')} type="date" value={custom.accommodation_check_in} onChange={updateCustom('accommodation_check_in')} />
                            <TextField label={__('Check-out')} type="date" value={custom.accommodation_check_out} onChange={updateCustom('accommodation_check_out')} />
                            <TextField label={__('Telephone')} type="tel" placeholder={__('With the country code')} value={custom.accommodation_phone} onChange={updateCustom('accommodation_phone')} />
                            <TextField label={__('Email')} type="email" value={custom.accommodation_email} onChange={updateCustom('accommodation_email')} />
                        </div>
                    </fieldset>
                )}

                <RichTextField key={id} label={__('Description')} value={selectedStop.desc} onChange={update('desc')} minHeight="150px" tourId={tour?.id} />

                <PictureField label={__('Cover picture')} value={selectedStop.image} onChange={update('image')} />
                {matches.map(([match, stops, label]) => (
                    <button key={match} type="button" onClick={() => applyImageToMatches(stops, selectedStop.image)} className={secondaryButton}>
                        {sprintf(label, stops.length)}
                    </button>
                ))}

                <fieldset>
                    <legend className="mb-1 text-sm font-bold text-slate-700">{__('Photos')}</legend>
                    <ul className="space-y-2">
                        {pendingUploads.map(upload => (
                            <RemovablePhoto key={upload.id} media={{ url: upload.url, type: 'image' }} removeLabel={__('Remove this new photo')} onRemove={() => removePendingUpload(id, upload.id)}>
                                <span className="text-sm text-slate-600">{upload.role === 'cover' ? __('New, as the cover picture. It is uploaded when you publish.') : __('New. It is uploaded when you publish.')}</span>
                            </RemovablePhoto>
                        ))}
                        {selectedStopMedia.map((item, index) => {
                            const media = normalizeMediaItem(item);
                            if (!media) return null;
                            return (
                                <RemovablePhoto key={`${media.url || index}-${index}`} media={media} removeLabel={sprintf(__('Remove photo %d'), index + 1)} onRemove={() => removeStopGalleryMedia(id, index)}>
                                    <TextField label={sprintf(__('Caption of photo %s'), index + 1)} value={media.caption} onChange={caption => updateStopGalleryCaption(id, index, caption)} />
                                </RemovablePhoto>
                            );
                        })}
                    </ul>
                    <div className="mt-2">
                        <MediaInput
                            hideInput
                            multiple
                            buttonLabel={__('Add photos')}
                            buttonClassName={secondaryButton}
                            value=""
                            onChange={url => appendStopGalleryMedia(id, url)}
                            onMultiSelect={items => appendStopGalleryMedia(id, items)}
                        />
                    </div>
                </fieldset>

                <div className="space-y-5">
                    <TextField label={__('Website')} type="url" placeholder="https://" value={selectedStop.website} onChange={update('website')} />
                    <TextField label={__('Link to Google Maps')} type="url" placeholder="https://" value={selectedStop.gmaps} onChange={update('gmaps')} />
                    <TextField label={__('Link to Wikipedia')} type="url" placeholder="https://" value={selectedStop.wiki} onChange={update('wiki')} />
                </div>

                <SectionsField
                    name={`stop-${id}`}
                    hint={__('More to read about this stop. Each section has a title that participants tap to open it.')}
                    sections={selectedStopContentSections}
                    tourId={tour?.id}
                    onAdd={() => addStopContentSection(id)}
                    onChange={(index, field, value) => updateStopContentSection(id, index, field, value)}
                    onRemove={index => removeStopContentSection(id, index)}
                />

                <div className="border-t border-slate-200 pt-5">
                    <button type="button" onClick={() => handleDeleteStop(id)} className={dangerButton}>
                        <Icon name="trash" /> {__('Delete this stop')}
                    </button>
                </div>
            </div>
        </div>
    );
}
