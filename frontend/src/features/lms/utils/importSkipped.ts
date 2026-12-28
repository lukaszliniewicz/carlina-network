import type { ImportSkippedItem } from '@/api/lms';
import { __, sprintf } from '@/shared/i18n/wordpress';

/**
 * The skipped list of an import answer. A server from before the list existed sends none, so a missing
 * or malformed list reads as nothing skipped.
 */
export const importSkippedItems = (response: {
    skipped?: ImportSkippedItem[] | null;
}): ImportSkippedItem[] => (Array.isArray(response.skipped) ? response.skipped : []);

/**
 * Words for one item the import left out or changed. The server sends a kind and a reason
 * code; the reader gets the sentence here.
 */
export const importSkippedSentence = (item: ImportSkippedItem): string => {
    if (item.kind === 'session_video' && item.reason === 'not_playable') {
        return sprintf(
            /* translators: %s: the title of a session whose file the course page cannot play. */
            __(
                '%s: the course page cannot play its file, so the file was added as a material.',
                'iarf-network',
            ),
            item.title,
        );
    }
    if (item.kind === 'time' && item.reason === 'flattened') {
        return sprintf(
            /* translators: %s: the title of a part that was added as a time of its session. */
            __(
                '%s was added as a separate time slot of its session, because the course page shows two levels.',
                'iarf-network',
            ),
            item.title,
        );
    }
    if (item.kind === 'course_video' && item.reason === 'sessions_present') {
        return sprintf(
            /* translators: %s: the title of a course that has sessions and a recording of its own. */
            __(
                '%s has a recording of its own, but the course has sessions, so the recording was not imported.',
                'iarf-network',
            ),
            item.title,
        );
    }
    return sprintf(
        /* translators: %s: the title of an item that the import did not bring over as it is in the Library. */
        __('%s was not brought over as it is in the Library.', 'iarf-network'),
        item.title,
    );
};
