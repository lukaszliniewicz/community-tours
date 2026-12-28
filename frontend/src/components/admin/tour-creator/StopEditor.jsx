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

const RemovablePhoto = ({ children, label, media, onRemove }) => (
    <li className="flex items-center gap-2">
        {media.type === 'video' ? (
            <span className="flex h-14 w-14 shrink-0 items-center justify-center rounded-lg bg-slate-800 text-white"><Icon name="play" /></span>
        ) : (
            <img src={getThumbUrl(media)} alt="" className="h-14 w-14 shrink-0 rounded-lg bg-slate-200 object-cover" />
        )}
        <div className="min-w-0 flex-1">{children}</div>
        <button type="button" onClick={onRemove} className={iconButton} aria-label={`Remove ${label}`} title={`Remove ${label}`}>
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
        [matchingByName, 'with the same name'],
        [matchingByLocation, 'at the same address']
    ].filter(([stops]) => stops.length > 0 && selectedStop.image);

    return (
        <div>
            <EditorHeader onBack={closeEditor}>Stop {selectedStop.marker_label}</EditorHeader>

            <div className="space-y-5">
                <TextField label="Name" data-autofocus={selection.isNew || undefined} value={selectedStop.title} onChange={update('title')} />

                <div className="space-y-3">
                    <TextField label="Address" placeholder="Street, town, postcode" value={selectedStop.location} onChange={update('location')} />
                    {selectedStop.placeNotSet && (
                        <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
                            This stop has no place on the map yet.
                        </p>
                    )}
                    <button
                        type="button"
                        onClick={() => setPickerConfig({ stopId: id, initialCoords: selectedStop.coords, initialSearch: selectedStop.location || (selection.isNew && selectedStop.title === 'New stop' ? '' : selectedStop.title) })}
                        className={`${secondaryButton} w-full`}
                    >
                        <Icon name="map-pin" /> {selectedStop.placeNotSet ? 'Find its place on the map' : 'Change its place on the map'}
                    </button>
                    <details>
                        <summary className="flex min-h-11 cursor-pointer items-center text-sm text-slate-700 underline">Type the latitude and longitude</summary>
                        <div className="grid grid-cols-2 gap-3 pb-2">
                            <CoordinateInput
                                key={`latitude-${id}`}
                                label="Latitude"
                                limit={90}
                                value={selectedStop.coords?.[0]}
                                onChange={latitude => moveStopOnMap(id, [latitude, selectedStop.coords?.[1] ?? 0])}
                            />
                            <CoordinateInput
                                key={`longitude-${id}`}
                                label="Longitude"
                                limit={180}
                                value={selectedStop.coords?.[1]}
                                onChange={longitude => moveStopOnMap(id, [selectedStop.coords?.[0] ?? 0, longitude])}
                            />
                        </div>
                    </details>
                    <TextField label="Where exactly" placeholder="Room, building or meeting point" value={custom.location_detail} onChange={updateCustom('location_detail')} />
                </div>

                <div className="grid grid-cols-2 gap-x-3 gap-y-5">
                    <TextField label="Starts" type="time" value={selectedStop.start_time} onChange={update('start_time')} />
                    <TextField label="Ends" type="time" value={selectedStop.end_time} onChange={update('end_time')} />
                    <TextField className="col-span-2" label="Words about the time" placeholder="For example, Morning" hint="Shown after the times, or on their own when there are none." value={selectedStop.time_string} onChange={update('time_string')} />
                </div>

                <div className="grid gap-5 sm:grid-cols-2">
                    <ChoiceField
                        label="Day"
                        title="Move this stop to"
                        value={selectedStop.dayId}
                        options={draftDays.map((day, index) => ({ value: day.id, label: `Day ${index + 1}${day.title && day.title !== `Day ${index + 1}` ? `, ${day.title}` : ''}` }))}
                        onChange={dayId => dayId !== selectedStop.dayId && moveStop(id, dayId, 'end')}
                    />
                    <SelectField label="Kind of stop" value={selectedStop.type || 'landmark'} onChange={update('type')}>
                        <option value="landmark">{labels.landmark || 'Landmark'}</option>
                        <option value="accommodation">{labels.accommodation || 'Accommodation'}</option>
                        <option value="meal">{labels.meal || 'Meal'}</option>
                        <option value="transit">{labels.transit || 'Transit'}</option>
                        <option value="activity">{labels.activity || 'Activity'}</option>
                    </SelectField>
                </div>

                {selectedStop.type === 'accommodation' && (
                    <fieldset className="border-l-4 border-blue-200 pl-3">
                        <legend className="sr-only">Accommodation</legend>
                        <p className="mb-3 text-sm text-slate-600">Participants find these under Accommodation. You can leave any of them empty.</p>
                        <div className="grid gap-5 sm:grid-cols-2">
                            <TextField label="Check-in" type="date" value={custom.accommodation_check_in} onChange={updateCustom('accommodation_check_in')} />
                            <TextField label="Check-out" type="date" value={custom.accommodation_check_out} onChange={updateCustom('accommodation_check_out')} />
                            <TextField label="Telephone" type="tel" placeholder="With the country code" value={custom.accommodation_phone} onChange={updateCustom('accommodation_phone')} />
                            <TextField label="Email" type="email" value={custom.accommodation_email} onChange={updateCustom('accommodation_email')} />
                        </div>
                    </fieldset>
                )}

                <RichTextField key={id} label="Description" value={selectedStop.desc} onChange={update('desc')} minHeight="150px" tourId={tour?.id} />

                <PictureField label="Cover picture" value={selectedStop.image} onChange={update('image')} />
                {matches.map(([stops, description]) => (
                    <button key={description} type="button" onClick={() => applyImageToMatches(stops, selectedStop.image)} className={secondaryButton}>
                        Use this picture for {stops.length === 1 ? 'the other stop' : `the ${stops.length} other stops`} {description}
                    </button>
                ))}

                <fieldset>
                    <legend className="mb-1 text-sm font-bold text-slate-700">Photos</legend>
                    <ul className="space-y-2">
                        {pendingUploads.map(upload => (
                            <RemovablePhoto key={upload.id} media={{ url: upload.url, type: 'image' }} label="this new photo" onRemove={() => removePendingUpload(id, upload.id)}>
                                <span className="text-sm text-slate-600">New{upload.role === 'cover' ? ', as the cover picture' : ''}. It is uploaded when you publish.</span>
                            </RemovablePhoto>
                        ))}
                        {selectedStopMedia.map((item, index) => {
                            const media = normalizeMediaItem(item);
                            if (!media) return null;
                            return (
                                <RemovablePhoto key={`${media.url || index}-${index}`} media={media} label={`photo ${index + 1}`} onRemove={() => removeStopGalleryMedia(id, index)}>
                                    <TextField label={`Caption of photo ${index + 1}`} value={media.caption} onChange={caption => updateStopGalleryCaption(id, index, caption)} />
                                </RemovablePhoto>
                            );
                        })}
                    </ul>
                    <div className="mt-2">
                        <MediaInput
                            hideInput
                            multiple
                            buttonLabel="Add photos"
                            buttonClassName={secondaryButton}
                            value=""
                            onChange={url => appendStopGalleryMedia(id, url)}
                            onMultiSelect={items => appendStopGalleryMedia(id, items)}
                        />
                    </div>
                </fieldset>

                <div className="space-y-5">
                    <TextField label="Website" type="url" placeholder="https://" value={selectedStop.website} onChange={update('website')} />
                    <TextField label="Link to Google Maps" type="url" placeholder="https://" value={selectedStop.gmaps} onChange={update('gmaps')} />
                    <TextField label="Link to Wikipedia" type="url" placeholder="https://" value={selectedStop.wiki} onChange={update('wiki')} />
                </div>

                <SectionsField
                    name={`stop-${id}`}
                    hint="More to read about this stop. Each section has a title that participants tap to open it."
                    sections={selectedStopContentSections}
                    tourId={tour?.id}
                    onAdd={() => addStopContentSection(id)}
                    onChange={(index, field, value) => updateStopContentSection(id, index, field, value)}
                    onRemove={index => removeStopContentSection(id, index)}
                />

                <div className="border-t border-slate-200 pt-5">
                    <button type="button" onClick={() => handleDeleteStop(id)} className={dangerButton}>
                        <Icon name="trash" /> Delete this stop
                    </button>
                </div>
            </div>
        </div>
    );
}
