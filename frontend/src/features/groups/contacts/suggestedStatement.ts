import { __ } from '../../../shared/i18n/wordpress.ts';

/**
 * A statement a group admin can start from and then edit: one translatable string per paragraph,
 * joined with a blank line. Called when needed, so it is translated in the reader's language.
 */
export function suggestedStatement(): string {
    return [
        /* translators: A paragraph of the suggested statement on handling a group's contacts. */
        __(
            'This directory holds the details of people and organisations this group works with. By using it, you agree to the following.',
            'iarf-network',
        ),
        /* translators: A paragraph of the suggested statement on handling a group's contacts. */
        __(
            'Record only what the work needs, with its source and the date. Leave out private matters such as health, beliefs or politics unless the work requires them, and keep records up to date.',
            'iarf-network',
        ),
        /* translators: A paragraph of the suggested statement on handling a group's contacts. */
        __(
            'Choose a higher sensitivity level for anyone who could be harmed if their contact with us became known, and for anything said in confidence. When in doubt, choose the higher level. Never record anyone whose safety depends on staying unknown.',
            'iarf-network',
        ),
        /* translators: A paragraph of the suggested statement on handling a group's contacts. */
        __(
            'Use these details only for the group’s work, and do not copy them elsewhere without the person’s consent or a group admin’s approval. You are responsible for what an AI assistant or app does with them on your behalf.',
            'iarf-network',
        ),
        /* translators: A paragraph of the suggested statement on handling a group's contacts. */
        __(
            'Tell a group admin straight away if someone asks what we hold about them, or if a record may have reached the wrong people. Group admins and the people who run this site can see every record. Your access ends when you leave the group: do not keep copies.',
            'iarf-network',
        ),
    ].join('\n\n');
}
