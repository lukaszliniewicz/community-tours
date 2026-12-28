import React, { useState } from 'react';
import { CheckField, RichTextField, SelectField, TextField } from './fields';
import PictureField from './PictureField';
import { __ } from '../../../i18n';

// The names the menu of the tour has for them.
const VIEWS = { timeline: __('Map and day by day'), 'map-only': __('Map'), stories: __('Stories'), slideshow: __('Slideshow') };
const PHONE_VIEWS = { ...VIEWS, timeline: __('Day by day') };

/** Saved in milliseconds. "2." is not a number yet, so what is typed stays as it is until the field is left. */
function SecondsField({ label, onChange, value }) {
    const [text, setText] = useState(null);
    const type = (typed) => {
        setText(typed);
        const seconds = Number(typed.trim().replace(',', '.'));
        if (typed.trim() && seconds >= 0) onChange(Math.round(seconds * 1000));
    };
    return <TextField label={label} inputMode="decimal" value={text ?? String(value / 1000)} onChange={type} onBlur={() => setText(null)} />;
}

/** What participants see first. */
export default function OpeningSettings({ draftSettings, setDraftSettings, toggleCsvSetting }) {
    const set = (key) => (value) => setDraftSettings(previous => ({ ...previous, [key]: value }));
    const enabledViews = draftSettings.enabled_views.split(',').filter(Boolean);

    const renderViewOptions = (names, current) => (
        [...new Set([...Object.keys(names).filter(view => enabledViews.includes(view)), current])]
            .map(view => <option key={view} value={view}>{names[view] || view}</option>)
    );

    return (
        <div className="space-y-6">
            <fieldset>
                <legend className="text-sm font-bold text-slate-700">{__('Ways to look at the tour')}</legend>
                {Object.entries(VIEWS).map(([view, name]) => (
                    <CheckField key={view} label={name} checked={enabledViews.includes(view)} onChange={checked => toggleCsvSetting('enabled_views', view, checked)} />
                ))}
            </fieldset>
            <div className="grid gap-5 sm:grid-cols-2">
                <SelectField label={__('A computer opens it with')} value={draftSettings.default_view} onChange={set('default_view')}>
                    {renderViewOptions(VIEWS, draftSettings.default_view)}
                </SelectField>
                <SelectField label={__('A phone opens it with')} value={draftSettings.mobile_default_view} onChange={set('mobile_default_view')}>
                    {renderViewOptions(PHONE_VIEWS, draftSettings.mobile_default_view)}
                </SelectField>
            </div>
            <SelectField label={__('Stops shown at first')} hint={__('Highlights are the landmarks and activities.')} value={draftSettings.default_items_view} onChange={set('default_items_view')}>
                <option value="all">{__('All stops')}</option>
                <option value="highlights">{__('Highlights')}</option>
            </SelectField>

            <fieldset className="space-y-4 border-t border-slate-200 pt-5">
                <legend className="sr-only">{__('Opening screen')}</legend>
                <CheckField
                    label={__('Show an opening screen')}
                    hint={__('The name of the tour over a picture, while the tour loads.')}
                    checked={!draftSettings.disable_loading_screen}
                    onChange={checked => set('disable_loading_screen')(!checked)}
                />
                {!draftSettings.disable_loading_screen && (
                    <>
                        <SecondsField label={__('Shown for at least (seconds)')} value={draftSettings.loading_min_time} onChange={set('loading_min_time')} />
                        <PictureField label={__('Picture or video behind it')} hint={__('Without one, it shows pictures of the stops.')} value={draftSettings.loading_bg_url} onChange={set('loading_bg_url')} />
                        <CheckField
                            label={__('Show a sign above the name')}
                            checked={draftSettings.loading_icon_url !== 'none'}
                            onChange={checked => set('loading_icon_url')(checked ? '' : 'none')}
                        />
                        {draftSettings.loading_icon_url !== 'none' && (
                            <PictureField label={__('The sign')} hint={__('Without a picture of your own, it is a map pin.')} value={draftSettings.loading_icon_url} onChange={set('loading_icon_url')} />
                        )}
                    </>
                )}
            </fieldset>

            <fieldset className="space-y-4 border-t border-slate-200 pt-5">
                <legend className="sr-only">{__('Notice before the tour opens')}</legend>
                <CheckField
                    label={__('Show a notice before the tour opens')}
                    hint={__('People read it and press a button to go on.')}
                    checked={draftSettings.ack_enable}
                    onChange={set('ack_enable')}
                />
                {draftSettings.ack_enable && (
                    <>
                        <TextField label={__('Title of the notice')} value={draftSettings.ack_title} onChange={set('ack_title')} />
                        <RichTextField label={__('Text of the notice')} value={draftSettings.ack_message} onChange={set('ack_message')} minHeight="120px" />
                        <TextField label={__('Words on the button')} value={draftSettings.ack_button_text} onChange={set('ack_button_text')} />
                    </>
                )}
            </fieldset>
        </div>
    );
}
