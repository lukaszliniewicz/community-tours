import React from 'react';
import { CheckField, SelectField, TextField, secondaryButton } from './fields';
import { GroupField, PeopleField } from './CreatorAccessInputs';
import { __, sprintf, withElements } from '../../../i18n';

const VISIBILITIES = ['public', 'public_no_stories', 'logged_in', 'bp_group', 'participants_only'];
const ONLY_ADMIN = __('Only an administrator of the site can change this.');

// What being a participant allows, as class-access-policy-service.php decides it.
const describeParticipants = ({ visibility }, hasGroup) => ({
    bp_group: __('They can add stories if they are in the group. People outside the group cannot open the tour.'),
    public_no_stories: __('Nobody but the organisers can add stories to this tour.'),
    participants_only: hasGroup
        ? __('They can see the tour and add stories to it. You can also add people from outside the group.')
        : __('They can see the tour and add stories to it.')
}[visibility] || __('They can add stories to the tour.'));

/** Who can see the tour, who takes part and who organises it. */
export default function AccessSettings({
    addToast,
    confirmAction,
    draftSettings,
    isNewLinkPending,
    setDraftSettings,
    shareToken,
    tourUrl
}) {
    const isAdmin = Boolean(window.communityTourData?.isAdmin);
    const set = (key) => (value) => setDraftSettings(previous => ({ ...previous, [key]: value }));
    const hasGroup = draftSettings.bp_group_id > 0;

    const setGroup = (id, name) => setDraftSettings(prev => ({
        ...prev,
        bp_group_id: Number(id) || 0,
        bp_group_name: name,
        bp_integration: Boolean(id),
        ...(!id && {
            participant_mode: 'select_users',
            visibility: prev.visibility === 'bp_group' ? 'participants_only' : prev.visibility
        })
    }));

    const getAccessLink = () => {
        const url = new URL(tourUrl);
        url.searchParams.set('token', shareToken);
        return url.toString();
    };
    const copyAccessLink = async () => {
        try {
            await navigator.clipboard.writeText(getAccessLink());
            addToast(__('The link is copied.'), 'success');
        } catch {
            addToast(__('The link was not copied. You can select it and copy it yourself.'), 'error');
        }
    };
    const replaceAccessLink = async () => {
        if (await confirmAction(
            __('When you publish, the present link will stop working and a new one will take its place.'),
            __('Replace the link?'), __('Replace')
        )) set('regenerate_token')(Date.now());
    };

    return (
        <div className="space-y-6">
            <SelectField label={__('Who can see the tour')} value={draftSettings.visibility} onChange={set('visibility')}>
                <option value="public">{__('Everyone on the internet')}</option>
                <option value="public_no_stories">{__('Everyone, but nobody can add stories')}</option>
                <option value="logged_in">{__('Everyone who is logged in')}</option>
                {(hasGroup || draftSettings.visibility === 'bp_group') && <option value="bp_group">{__('Members of the group')}</option>}
                <option value="participants_only">{__('Only participants and organisers')}</option>
                {!VISIBILITIES.includes(draftSettings.visibility) && <option value={draftSettings.visibility}>{__('Only organisers (nothing chosen yet)')}</option>}
            </SelectField>

            <PeopleField
                label={__('Organisers')}
                hint={__('They can change everything here, and delete stories.')}
                people={draftSettings.editor_details}
                onChange={set('editor_details')}
            />

            {isAdmin
                ? <GroupField groupId={draftSettings.bp_group_id} groupName={draftSettings.bp_group_name} onChange={setGroup} />
                : (
                    <p className="text-sm leading-6 text-slate-700">
                        {hasGroup
                            ? withElements(
                                draftSettings.bp_group_name
                                    ? sprintf(__('This tour belongs to <strong>%s</strong>.'), draftSettings.bp_group_name)
                                    : __('This tour belongs to <strong>a group</strong>.'),
                                { strong: <strong /> }
                            )
                            : __('This tour does not belong to a group.')}
                        {' '}{ONLY_ADMIN}
                    </p>
                )}

            {hasGroup && (
                <fieldset>
                    <legend className="text-sm font-bold text-slate-700">{__('Who takes part')}</legend>
                    <CheckField type="radio" name="ct-participant-mode" label={__('Everyone in the group')} checked={draftSettings.participant_mode === 'entire_group'} onChange={() => set('participant_mode')('entire_group')} />
                    <CheckField type="radio" name="ct-participant-mode" label={__('Only the people chosen below')} checked={draftSettings.participant_mode === 'select_users'} onChange={() => set('participant_mode')('select_users')} />
                </fieldset>
            )}
            <PeopleField
                label={__('Participants')}
                hint={describeParticipants(draftSettings, hasGroup)}
                people={draftSettings.participant_details}
                onChange={set('participant_details')}
            />

            <SelectField label={__('Who can add stories')} hint={__('Everyone who is logged in and sees the tour can comment and like.')} value={draftSettings.interaction_mode} onChange={set('interaction_mode')}>
                <option value="participants_only">{__('Only participants')}</option>
                <option value="logged_in">{__('Everyone who is logged in and sees the tour')}</option>
            </SelectField>

            {(hasGroup || draftSettings.bp_integration) && (
                <CheckField
                    label={__('Tell the community about new stories')}
                    hint={[
                        __('They appear in the activity of the site if everyone can see the tour, and in the activity of the group if it is a private one and only its members can see the tour.'),
                        !isAdmin && ONLY_ADMIN
                    ].filter(Boolean).join(' ')}
                    disabled={!isAdmin}
                    checked={draftSettings.bp_activity_enabled}
                    onChange={set('bp_activity_enabled')}
                />
            )}

            <fieldset className="space-y-3 border-t border-slate-200 pt-5">
                <legend className="sr-only">{__('Link that opens without logging in')}</legend>
                <CheckField
                    label={__('Allow a link that opens without logging in')}
                    hint={__('Whoever has it sees the tour, whatever you chose above. Participants can then also share a page with only their own stories.')}
                    checked={draftSettings.token_links_enabled}
                    onChange={set('token_links_enabled')}
                />
                {draftSettings.token_links_enabled && (
                    <>
                        <SelectField label={__('Who can share this link')} value={draftSettings.token_link_generation_scope} onChange={set('token_link_generation_scope')}>
                            <option value="admins">{__('Only organisers')}</option>
                            <option value="participants">{__('Organisers and participants')}</option>
                        </SelectField>
                        <TextField label={__('The link')} readOnly value={getAccessLink()} onChange={() => {}} onFocus={event => event.target.select()} />
                        <div className="flex flex-wrap gap-2">
                            <button type="button" onClick={copyAccessLink} className={secondaryButton}>{__('Copy the link')}</button>
                            <button type="button" onClick={replaceAccessLink} className={secondaryButton}>{__('Replace it with a new one')}</button>
                        </div>
                        {isNewLinkPending && <p role="status" className="text-sm font-bold text-amber-800">{__('There will be a new link when you publish. Until then this one works.')}</p>}
                    </>
                )}
            </fieldset>
        </div>
    );
}
