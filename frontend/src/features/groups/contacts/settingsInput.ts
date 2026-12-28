import type {
    ContactAudience,
    ContactFullFor,
    ContactSettings,
    ContactSettingsInput,
} from '../../../api/groupContacts.ts';

/** The settings form: the saved settings, shaped for radios and ticks. */
export interface SettingsValues {
    view: ContactAudience;
    edit: ContactAudience;
    manage: ContactAudience;
    restrict_by: ContactSettings['restrict_by'];
    entry_editing: ContactSettings['entry_editing'];
    include_inherited: 'yes' | 'no';
    api_access: ContactSettings['api_access'];
    /** Empty until a period is picked: an unchanged "everything" keeps the period it has. */
    api_full_for: ContactFullFor | '';
    calendar: ContactSettings['calendar'];
    guidance: string;
    statement: string;
    statement_required: boolean;
    statement_ask_again: boolean;
}

export function toSettingsValues(settings: ContactSettings): SettingsValues {
    return {
        view: settings.audiences.view,
        edit: settings.audiences.edit,
        manage: settings.audiences.manage,
        restrict_by: settings.restrict_by,
        entry_editing: settings.entry_editing,
        include_inherited: settings.include_inherited ? 'yes' : 'no',
        api_access: settings.api_access,
        api_full_for: '',
        calendar: settings.calendar,
        guidance: settings.guidance,
        statement: settings.statement,
        statement_required: settings.statement_required,
        statement_ask_again: false,
    };
}

/** The period the form shows: the one picked, or an hour for "everything" switched on now. */
export function shownPeriod(
    settings: Pick<ContactSettings, 'api_access'>,
    values: Pick<SettingsValues, 'api_access' | 'api_full_for'>,
): ContactFullFor | '' {
    if (values.api_access !== 'full') return '';
    if (values.api_full_for) return values.api_full_for;
    return settings.api_access === 'full' ? '' : 'hour';
}

/** "Ask everyone again" only means something for a changed text that members already had to accept. */
export function askAgainApplies(
    settings: Pick<ContactSettings, 'statement' | 'statement_version'>,
    values: Pick<SettingsValues, 'statement' | 'statement_required'>,
): boolean {
    return (
        values.statement_required &&
        settings.statement_version > 0 &&
        values.statement !== settings.statement
    );
}

/**
 * What a save sends. The audiences and switches go as before; the agent setting only when it
 * changed or a period was picked (the server needs a period with every "everything", and sending
 * one again would restart it); the statement only when it changed.
 */
export function buildSettingsInput(
    settings: Pick<
        ContactSettings,
        'api_access' | 'statement' | 'statement_required' | 'statement_version'
    >,
    values: SettingsValues,
): ContactSettingsInput {
    const input: ContactSettingsInput = {
        audiences: { view: values.view, edit: values.edit, manage: values.manage },
        restrict_by: values.restrict_by,
        entry_editing: values.entry_editing,
        include_inherited: values.include_inherited === 'yes',
        calendar: values.calendar,
        guidance: values.guidance,
    };
    const period = shownPeriod(settings, values);
    if (values.api_access === 'full') {
        if (period) {
            input.api_access = 'full';
            input.api_full_for = period;
        }
    } else if (values.api_access !== settings.api_access) {
        input.api_access = values.api_access;
    }
    if (values.statement !== settings.statement) input.statement = values.statement;
    if (values.statement_required !== settings.statement_required)
        input.statement_required = values.statement_required;
    if (values.statement_ask_again && askAgainApplies(settings, values))
        input.statement_ask_again = true;
    return input;
}
