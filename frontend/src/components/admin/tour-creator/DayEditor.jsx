import React from 'react';
import { getStopColorHex } from '../../../utils/stopColor';
import Icon from '../../Icon';
import { EditorHeader, RichTextField, SelectField, TextField, dangerButton } from './fields';
import PictureField from './PictureField';
import { __, sprintf } from '../../../i18n';

const COLOURS = ['blue', 'indigo', 'violet', 'fuchsia', 'pink', 'rose', 'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'slate'];
const COLOUR_NAMES = {
    blue: __('Blue'), indigo: __('Indigo'), violet: __('Violet'), fuchsia: __('Bright pink'), pink: __('Pink'),
    rose: __('Dark pink'), red: __('Red'), orange: __('Orange'), amber: __('Amber'), yellow: __('Yellow'),
    lime: __('Lime'), green: __('Green'), emerald: __('Dark green'), teal: __('Blue green'), cyan: __('Light blue'),
    sky: __('Sky blue'), slate: __('Grey')
};

export default function DayEditor({ closeEditor, draftDays, handleDeleteDay, selectedDay, selection, updateDay }) {
    const update = (key) => (value) => updateDay(selectedDay.id, key, value);
    const colour = selectedDay.color || 'bg-indigo-600';

    return (
        <div>
            <EditorHeader onBack={closeEditor}>{sprintf(__('Day %s'), draftDays.indexOf(selectedDay) + 1)}</EditorHeader>
            <div className="space-y-5">
                <TextField label={__('Title')} data-autofocus={selection.isNew || undefined} value={selectedDay.title} onChange={update('title')} />
                <div className="grid gap-5 sm:grid-cols-2">
                    <TextField label={__('Date')} type="date" value={selectedDay.actual_date} onChange={update('actual_date')} />
                    <TextField
                        label={__('Shown instead of the date')}
                        placeholder={__('For example, Saturday morning')}
                        hint={__('Leave it empty to show the date.')}
                        value={selectedDay.date_string}
                        onChange={update('date_string')}
                    />
                </div>
                <RichTextField key={selectedDay.id} label={__('Description')} value={selectedDay.description || ''} onChange={update('description')} minHeight="120px" />
                <PictureField
                    multiple
                    label={__('Cover pictures')}
                    hint={__('Without one, the day shows the picture of its first stop.')}
                    value={selectedDay.image_url}
                    onChange={update('image_url')}
                />
                <div className="flex items-end gap-3">
                    <SelectField className="flex-1" label={__('Colour of the day and its pins')} value={colour} onChange={update('color')}>
                        {!COLOURS.some(name => colour === `bg-${name}-600`) && <option value={colour}>{__('As it is now')}</option>}
                        {COLOURS.map(name => <option key={name} value={`bg-${name}-600`}>{COLOUR_NAMES[name]}</option>)}
                    </SelectField>
                    <span aria-hidden="true" className="h-11 w-11 shrink-0 rounded-full" style={{ backgroundColor: getStopColorHex(colour) }} />
                </div>
                <div className="border-t border-slate-200 pt-5">
                    <button type="button" onClick={() => handleDeleteDay(selectedDay.id)} className={dangerButton}>
                        <Icon name="trash" /> {__('Delete this day')}
                    </button>
                </div>
            </div>
        </div>
    );
}
