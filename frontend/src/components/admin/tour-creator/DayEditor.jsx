import React from 'react';
import { getStopColorHex } from '../../../utils/stopColor';
import Icon from '../../Icon';
import { EditorHeader, RichTextField, SelectField, TextField, dangerButton } from './fields';
import PictureField from './PictureField';

const COLOURS = ['blue', 'indigo', 'violet', 'fuchsia', 'pink', 'rose', 'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'slate'];
const COLOUR_NAMES = { fuchsia: 'Bright pink', rose: 'Dark pink', amber: 'Amber', emerald: 'Dark green', teal: 'Blue green', cyan: 'Light blue', sky: 'Sky blue', slate: 'Grey' };
const getColourName = (colour) => COLOUR_NAMES[colour] || colour[0].toUpperCase() + colour.slice(1);

export default function DayEditor({ closeEditor, draftDays, handleDeleteDay, selectedDay, selection, updateDay }) {
    const update = (key) => (value) => updateDay(selectedDay.id, key, value);
    const colour = selectedDay.color || 'bg-indigo-600';

    return (
        <div>
            <EditorHeader onBack={closeEditor}>Day {draftDays.indexOf(selectedDay) + 1}</EditorHeader>
            <div className="space-y-5">
                <TextField label="Title" data-autofocus={selection.isNew || undefined} value={selectedDay.title} onChange={update('title')} />
                <div className="grid gap-5 sm:grid-cols-2">
                    <TextField label="Date" type="date" value={selectedDay.actual_date} onChange={update('actual_date')} />
                    <TextField
                        label="Shown instead of the date"
                        placeholder="For example, Saturday morning"
                        hint="Leave it empty to show the date."
                        value={selectedDay.date_string}
                        onChange={update('date_string')}
                    />
                </div>
                <RichTextField key={selectedDay.id} label="Description" value={selectedDay.description || ''} onChange={update('description')} minHeight="120px" />
                <PictureField
                    multiple
                    label="Cover pictures"
                    hint="Without one, the day shows the picture of its first stop."
                    value={selectedDay.image_url}
                    onChange={update('image_url')}
                />
                <div className="flex items-end gap-3">
                    <SelectField className="flex-1" label="Colour of the day and its pins" value={colour} onChange={update('color')}>
                        {!COLOURS.some(name => colour === `bg-${name}-600`) && <option value={colour}>As it is now</option>}
                        {COLOURS.map(name => <option key={name} value={`bg-${name}-600`}>{getColourName(name)}</option>)}
                    </SelectField>
                    <span aria-hidden="true" className="h-11 w-11 shrink-0 rounded-full" style={{ backgroundColor: getStopColorHex(colour) }} />
                </div>
                <div className="border-t border-slate-200 pt-5">
                    <button type="button" onClick={() => handleDeleteDay(selectedDay.id)} className={dangerButton}>
                        <Icon name="trash" /> Delete this day
                    </button>
                </div>
            </div>
        </div>
    );
}
