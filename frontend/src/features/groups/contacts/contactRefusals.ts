import { __ } from '../../../shared/i18n/wordpress.ts';

/**
 * Short words of our own for the refusals that sensitivity levels, agent rules and the statement
 * brought. Any other code keeps the server's own message.
 */
export const emptyStatementMessage = () =>
    __('Write the statement before asking members to accept it.', 'iarf-network');

const MESSAGES: Partial<Record<string, () => string>> = {
    // Names no field: the server sends it for settings and for label audiences, ranks and deletion.
    contacts_setting_app_only: () => __('This can be changed in the app only.', 'iarf-network'),
    contacts_app_only: () => __('This can be done in the app only.', 'iarf-network'),
    contacts_rank_taken: () =>
        __('Another sensitivity level already has this place.', 'iarf-network'),
    contacts_one_default_level: () =>
        __(
            'Only one sensitivity level can apply to new people, and one to new organisations.',
            'iarf-network',
        ),
    contacts_one_level: () => __('A contact can have only one sensitivity level.', 'iarf-network'),
    contacts_invalid_level: () => __('You cannot use this sensitivity level.', 'iarf-network'),
    contacts_loosen_forbidden: () =>
        __('Only a manager can lower the level or lift a limit.', 'iarf-network'),
    contacts_acknowledgement_required: () =>
        __('Accept the group’s statement before you open its contacts.', 'iarf-network'),
    contacts_acknowledgement_app_only: () =>
        __('The statement can be accepted in the app only.', 'iarf-network'),
    contacts_statement_changed: () =>
        __(
            'The statement changed while you were reading. Please read the new version.',
            'iarf-network',
        ),
    contacts_statement_empty: emptyStatementMessage,
};

export function refusalMessage(code: string): string | null {
    const message = MESSAGES[code];
    return message ? message() : null;
}

/** Refusals that belong next to a sensitivity control rather than at the foot of a form. */
export const LEVEL_REFUSALS = new Set([
    'contacts_one_level',
    'contacts_invalid_level',
    'contacts_loosen_forbidden',
    'contacts_restriction_forbidden',
    'contacts_restriction_excludes_you',
    'contacts_label_unknown',
]);

export interface StatementToAccept {
    statement: string;
    version: number;
}

/** The statement a 403 or 409 carries, when it carries one. */
export function readStatement(data: unknown): StatementToAccept | null {
    if (!data || typeof data !== 'object') return null;
    const { statement, version } = data as { statement?: unknown; version?: unknown };
    if (typeof statement !== 'string' || typeof version !== 'number') return null;
    return { statement, version };
}
