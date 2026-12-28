import axios from 'axios';
import { __, sprintf } from '@/shared/i18n/wordpress';

/**
 * The sentence for a course import that the server refused by one of its known codes, decided by the
 * code and its params and never by the words of the message. Any other refusal gives undefined.
 */
export const importRefusalSentence = (error: unknown): string | undefined => {
    if (!axios.isAxiosError<{ code?: unknown; data?: { params?: { languages?: unknown } } }>(error))
        return undefined;
    const payload = error.response?.data;
    if (payload?.code === 'course_import_not_allowed') {
        return __(
            'you cannot import this course, because you cannot edit it in the Library.',
            'iarf-network',
        );
    }
    if (payload?.code === 'course_import_language_not_enabled') {
        const languages = payload.data?.params?.languages;
        if (Array.isArray(languages) && languages.length > 0) {
            return sprintf(
                /* translators: %s: the language codes of the course that are not enabled on this site. */
                __(
                    'the course uses a language that is not enabled on this site (%s).',
                    'iarf-network',
                ),
                languages.join(', '),
            );
        }
    }
    if (payload?.code === 'course_import_reference_changed') {
        return __(
            'the course changed in the Library during the import. Refresh the list and try again.',
            'iarf-network',
        );
    }
    return undefined;
};
