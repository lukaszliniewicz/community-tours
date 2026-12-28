import React, { useState } from 'react';
import Icon from '../../Icon';
import MediaInput from '../../MediaInput';
import AccessSettings from './AccessSettings';
import {
    ChoiceField,
    RichTextField,
    SectionsField,
    SelectField,
    TextField,
    iconButton,
    inputClass,
    secondaryButton
} from './fields';
import MapSettings from './MapSettings';
import OpeningSettings from './OpeningSettings';
import { describeAudience } from './tourCreatorModel';

function NameSettings({
    addToArraySetting,
    draftSettings,
    removeFromArraySetting,
    setDraftSettings,
    timezoneOptions,
    tourUrl,
    updateArraySetting,
    viewerTimezone
}) {
    const set = (key) => (value) => setDraftSettings(previous => ({ ...previous, [key]: value }));
    return (
        <div className="space-y-6">
            <TextField label="Name of the tour" required value={draftSettings.name} onChange={set('name')} />
            <TextField label="Year" inputMode="numeric" value={draftSettings.year} onChange={set('year')} />
            <TextField
                label="End of its web address"
                hint={`The tour is now at ${tourUrl}. Links people already have stop working when you change this. Leave it empty and it is made from the name.`}
                value={draftSettings.slug}
                onChange={set('slug')}
            />
            <ChoiceField
                label="Time zone of the tour"
                hint={`On its days, the tour opens at the stop where the group is by the clock of this place. This device is in ${viewerTimezone}.`}
                searchPlaceholder="Search for a city or continent"
                options={timezoneOptions.map(zone => ({ value: zone, label: zone.replaceAll('_', ' ') }))}
                value={draftSettings.timezone}
                onChange={set('timezone')}
            />
            <RichTextField label="Description" value={draftSettings.description} onChange={set('description')} minHeight="120px" />
            <SectionsField
                name="tour"
                hint="More to read about the tour, for example what to pack. Each section has a title that participants tap to open it."
                sections={draftSettings.content_sections}
                onAdd={() => addToArraySetting('content_sections', { title: '', content: '' })}
                onChange={(index, field, value) => updateArraySetting('content_sections', index, field, value)}
                onRemove={index => removeFromArraySetting('content_sections', index)}
            />
        </div>
    );
}

function DocumentSettings({ addToArraySetting, draftSettings, removeFromArraySetting, updateArraySetting }) {
    return (
        <div>
            <p className="text-sm leading-6 text-slate-600">Links to files and pages, for example a programme as a PDF.</p>
            {draftSettings.documents.map((document, index) => {
                const update = (field) => (value) => updateArraySetting('documents', index, field, value);
                return (
                    <fieldset key={index} className="mt-4 space-y-3 border-l-4 border-slate-200 pl-3">
                        <legend className="sr-only">Document {index + 1}</legend>
                        <div className="flex items-end gap-1">
                            <TextField className="min-w-0 flex-1" label="Title" value={document.title} onChange={update('title')} />
                            <button type="button" onClick={() => removeFromArraySetting('documents', index)} className={iconButton} aria-label={`Remove document ${index + 1}`} title="Remove this document">
                                <Icon name="trash" />
                            </button>
                        </div>
                        <TextField label="Web address" type="url" placeholder="https://" value={document.url} onChange={update('url')} />
                        <MediaInput hideInput buttonLabel="Choose a picture instead" buttonClassName={secondaryButton} value="" onChange={update('url')} />
                        <SelectField label="Who can open it" value={document.visibility || 'public'} onChange={update('visibility')}>
                            <option value="public">Everyone who sees the tour</option>
                            <option value="logged_in">Only people who are logged in</option>
                        </SelectField>
                    </fieldset>
                );
            })}
            <button type="button" onClick={() => addToArraySetting('documents', { title: '', url: '', visibility: 'public' })} className={`${secondaryButton} mt-4`}>
                <Icon name="plus" /> Add a document
            </button>
        </div>
    );
}

function WordSettings({ addToArraySetting, defaultLabels, draftSettings, removeFromArraySetting, setDraftSettings, updateArraySetting }) {
    return (
        <div className="space-y-6">
            <fieldset>
                <legend className="text-sm font-bold text-slate-700">Your own words for the kinds of stops</legend>
                <div className="mt-2 grid gap-4 sm:grid-cols-2">
                    {Object.entries(defaultLabels).map(([key, name]) => (
                        <TextField
                            key={key}
                            label={name}
                            placeholder={name}
                            value={draftSettings.stop_type_labels[key]}
                            onChange={value => setDraftSettings(prev => ({ ...prev, stop_type_labels: { ...prev.stop_type_labels, [key]: value } }))}
                        />
                    ))}
                </div>
            </fieldset>

            <fieldset>
                <legend className="text-sm font-bold text-slate-700">Extra fields for stops</legend>
                <p className="mt-1 text-sm leading-6 text-slate-600">The tour does not show these to participants yet.</p>
                {draftSettings.custom_fields.map((field, index) => {
                    const update = (key) => (event) => updateArraySetting('custom_fields', index, key, event.target.value);
                    return (
                        <div key={index} className="mt-3 flex items-start gap-1 border-l-4 border-slate-200 pl-3">
                            <div className="grid flex-1 gap-2 sm:grid-cols-2">
                                <input type="text" aria-label={`Name of field ${index + 1}`} placeholder="Name, for example Door code" className={inputClass} value={field.label} onChange={update('label')} required />
                                <input type="text" aria-label={`Technical name of field ${index + 1}`} placeholder="Technical name, for example door_code" className={inputClass} value={field.id} onChange={update('id')} required />
                                <input type="text" aria-label={`Icon of field ${index + 1}`} placeholder="Icon" className={inputClass} value={field.icon} onChange={update('icon')} />
                                <select aria-label={`Type of field ${index + 1}`} className={inputClass} value={field.type || 'text'} onChange={update('type')}>
                                    <option value="text">Text</option>
                                    <option value="link">Link</option>
                                </select>
                            </div>
                            <button type="button" onClick={() => removeFromArraySetting('custom_fields', index)} className={iconButton} aria-label={`Remove field ${index + 1}`} title="Remove this field">
                                <Icon name="trash" />
                            </button>
                        </div>
                    );
                })}
                <button type="button" onClick={() => addToArraySetting('custom_fields', { id: `field_${Date.now()}`, label: '', icon: '', type: 'text' })} className={`${secondaryButton} mt-3`}>
                    <Icon name="plus" /> Add a field
                </button>
            </fieldset>
        </div>
    );
}

const SECTIONS = [
    { id: 'name', title: 'Name and description', Content: NameSettings, describe: () => 'Name, web address, time zone, text about the tour' },
    { id: 'access', title: 'People', Content: AccessSettings, describe: settings => `Visible to ${describeAudience(settings)}` },
    { id: 'opening', title: 'How the tour opens', Content: OpeningSettings, describe: () => 'First view, opening screen, notice' },
    { id: 'map', title: 'Map', Content: MapSettings, describe: () => 'Map style, pins, lines' },
    { id: 'documents', title: 'Documents', Content: DocumentSettings, describe: ({ documents }) => (documents.length ? `${documents.length} added` : 'None yet') },
    { id: 'words', title: 'Words for the kinds of stops', Content: WordSettings, describe: ({ stop_type_labels: labels }) => Object.values(labels).filter(Boolean).join(', ') }
];

export default function TourSettingsPanel(props) {
    // Kept here, so that a section is still open after a look at another tab.
    const [openSections, setOpenSections] = useState({});
    if (props.activeTab !== 'settings') return null;

    return (
        <div>
            <h2 data-view-heading tabIndex={-1} className="mb-3 text-lg font-bold text-slate-900 outline-none">Settings</h2>
            {SECTIONS.map(({ id, title, Content, describe }) => {
                const isOpen = Boolean(openSections[id]);
                return (
                    <section key={id} className="border-t border-slate-200 last:border-b">
                        <h3>
                            <button
                                type="button"
                                aria-expanded={isOpen}
                                aria-controls={`ct-settings-${id}`}
                                onClick={() => setOpenSections(previous => ({ ...previous, [id]: !previous[id] }))}
                                className="flex min-h-16 w-full items-center justify-between gap-3 py-2 text-left hover:bg-slate-50"
                            >
                                <span className="min-w-0">
                                    <span className="block text-base font-bold text-slate-900">{title}</span>
                                    <span className="block truncate text-sm font-normal text-slate-600">{describe(props.draftSettings)}</span>
                                </span>
                                <Icon name={isOpen ? 'chevron-up' : 'chevron-down'} className="shrink-0 text-slate-600" />
                            </button>
                        </h3>
                        <div id={`ct-settings-${id}`} className={isOpen ? 'pb-8 pt-3' : 'hidden'}>
                            {isOpen && <Content {...props} />}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
