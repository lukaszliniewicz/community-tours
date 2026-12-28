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
import { __, _n, sprintf } from '../../../i18n';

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
            <TextField label={__('Name of the tour')} required value={draftSettings.name} onChange={set('name')} />
            <TextField label={__('Year')} inputMode="numeric" value={draftSettings.year} onChange={set('year')} />
            <TextField
                label={__('End of its web address')}
                hint={sprintf(__('The tour is now at %s. Links people already have stop working when you change this. Leave it empty and it is made from the name.'), tourUrl)}
                value={draftSettings.slug}
                onChange={set('slug')}
            />
            <ChoiceField
                label={__('Time zone of the tour')}
                hint={sprintf(__('On its days, the tour opens at the stop where the group is by the clock of this place. This device is in %s.'), viewerTimezone)}
                searchPlaceholder={__('Search for a city or continent')}
                options={timezoneOptions.map(zone => ({ value: zone, label: zone.replaceAll('_', ' ') }))}
                value={draftSettings.timezone}
                onChange={set('timezone')}
            />
            <RichTextField label={__('Description')} value={draftSettings.description} onChange={set('description')} minHeight="120px" />
            <SectionsField
                name="tour"
                hint={__('More to read about the tour, for example what to pack. Each section has a title that participants tap to open it.')}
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
            <p className="text-sm leading-6 text-slate-600">{__('Links to files and pages, for example a programme as a PDF.')}</p>
            {draftSettings.documents.map((document, index) => {
                const update = (field) => (value) => updateArraySetting('documents', index, field, value);
                return (
                    <fieldset key={index} className="mt-4 space-y-3 border-l-4 border-slate-200 pl-3">
                        <legend className="sr-only">{sprintf(__('Document %d'), index + 1)}</legend>
                        <div className="flex items-end gap-1">
                            <TextField className="min-w-0 flex-1" label={__('Title')} value={document.title} onChange={update('title')} />
                            <button type="button" onClick={() => removeFromArraySetting('documents', index)} className={iconButton} aria-label={sprintf(__('Remove document %s'), index + 1)} title={__('Remove this document')}>
                                <Icon name="trash" />
                            </button>
                        </div>
                        <TextField label={__('Web address')} type="url" placeholder="https://" value={document.url} onChange={update('url')} />
                        <MediaInput hideInput buttonLabel={__('Choose a picture instead')} buttonClassName={secondaryButton} value="" onChange={update('url')} />
                        <SelectField label={__('Who can open it')} value={document.visibility || 'public'} onChange={update('visibility')}>
                            <option value="public">{__('Everyone who sees the tour')}</option>
                            <option value="logged_in">{__('Only people who are logged in')}</option>
                        </SelectField>
                    </fieldset>
                );
            })}
            <button type="button" onClick={() => addToArraySetting('documents', { title: '', url: '', visibility: 'public' })} className={`${secondaryButton} mt-4`}>
                <Icon name="plus" /> {__('Add a document')}
            </button>
        </div>
    );
}

function WordSettings({ addToArraySetting, defaultLabels, draftSettings, removeFromArraySetting, setDraftSettings, updateArraySetting }) {
    return (
        <div className="space-y-6">
            <fieldset>
                <legend className="text-sm font-bold text-slate-700">{__('Your own words for the kinds of stops')}</legend>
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
                <legend className="text-sm font-bold text-slate-700">{__('Extra fields for stops')}</legend>
                <p className="mt-1 text-sm leading-6 text-slate-600">{__('The tour does not show these to participants yet.')}</p>
                {draftSettings.custom_fields.map((field, index) => {
                    const update = (key) => (event) => updateArraySetting('custom_fields', index, key, event.target.value);
                    return (
                        <div key={index} className="mt-3 flex items-start gap-1 border-l-4 border-slate-200 pl-3">
                            <div className="grid flex-1 gap-2 sm:grid-cols-2">
                                <input type="text" aria-label={sprintf(__('Name of field %s'), index + 1)} placeholder={__('Name, for example Door code')} className={inputClass} value={field.label} onChange={update('label')} required />
                                <input type="text" aria-label={sprintf(__('Technical name of field %s'), index + 1)} placeholder={__('Technical name, for example door_code')} className={inputClass} value={field.id} onChange={update('id')} required />
                                <input type="text" aria-label={sprintf(__('Icon of field %s'), index + 1)} placeholder={__('Icon')} className={inputClass} value={field.icon} onChange={update('icon')} />
                                <select aria-label={sprintf(__('Type of field %s'), index + 1)} className={inputClass} value={field.type || 'text'} onChange={update('type')}>
                                    <option value="text">{__('Text')}</option>
                                    <option value="link">{__('Link')}</option>
                                </select>
                            </div>
                            <button type="button" onClick={() => removeFromArraySetting('custom_fields', index)} className={iconButton} aria-label={sprintf(__('Remove field %s'), index + 1)} title={__('Remove this field')}>
                                <Icon name="trash" />
                            </button>
                        </div>
                    );
                })}
                <button type="button" onClick={() => addToArraySetting('custom_fields', { id: `field_${Date.now()}`, label: '', icon: '', type: 'text' })} className={`${secondaryButton} mt-3`}>
                    <Icon name="plus" /> {__('Add a field')}
                </button>
            </fieldset>
        </div>
    );
}

const SECTIONS = [
    { id: 'name', title: __('Name and description'), Content: NameSettings, describe: () => __('Name, web address, time zone, text about the tour') },
    { id: 'access', title: __('People'), Content: AccessSettings, describe: describeAudience },
    { id: 'opening', title: __('How the tour opens'), Content: OpeningSettings, describe: () => __('First view, opening screen, notice') },
    { id: 'map', title: __('Map'), Content: MapSettings, describe: () => __('Map style, pins, lines') },
    { id: 'documents', title: __('Documents'), Content: DocumentSettings, describe: ({ documents }) => (documents.length ? sprintf(_n('%d added', '%d added', documents.length), documents.length) : __('None yet')) },
    { id: 'words', title: __('Words for the kinds of stops'), Content: WordSettings, describe: ({ stop_type_labels: labels }) => Object.values(labels).filter(Boolean).join(', ') }
];

export default function TourSettingsPanel(props) {
    // Kept here, so that a section is still open after a look at another tab.
    const [openSections, setOpenSections] = useState({});
    if (props.activeTab !== 'settings') return null;

    return (
        <div>
            <h2 data-view-heading tabIndex={-1} className="mb-3 text-lg font-bold text-slate-900 outline-none">{__('Settings')}</h2>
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
