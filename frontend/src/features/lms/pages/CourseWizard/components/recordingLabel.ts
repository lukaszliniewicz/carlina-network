import { __, sprintf } from '@/shared/i18n/wordpress';
import { languageName } from '@/shared/i18n/locale';

export const CANONICAL_TIMELINE = 'original';

const EDIT_KEY = /^edit-(\d+)$/;
const RECUT_KEY = /^recut-[a-z0-9-]+$/;

// Each name is a whole phrase: word order and gender differ between languages, so an ordinal
// cannot be translated on its own and put into "%1$s edit".
const editName = (position: number) => {
    switch (position) {
        case 2:
            return __('Second edit', 'iarf-network');
        case 3:
            return __('Third edit', 'iarf-network');
        case 4:
            return __('Fourth edit', 'iarf-network');
        case 5:
            return __('Fifth edit', 'iarf-network');
        case 6:
            return __('Sixth edit', 'iarf-network');
        default:
            return sprintf(
                /* translators: %1$d: the recording's place in the course, counting the original recording as 1. */
                __('Edit %1$d', 'iarf-network'),
                position,
            );
    }
};

/**
 * The name a recording's timeline is shown by, such as "Original", "Second edit" or
 * "Polish re-cut". Internal keys ("edit-1734…", "recut-pl") never reach a screen. Edits are
 * placed by their creation time among the course's `timelines`.
 */
export function recordingLabel(
    timeline: string,
    {
        canonical = CANONICAL_TIMELINE,
        timelines = [],
    }: { canonical?: string; timelines?: readonly string[] } = {},
): string {
    if (!timeline || timeline === canonical) return __('Original', 'iarf-network');
    if (RECUT_KEY.test(timeline))
        return sprintf(
            /* translators: %1$s: the language of the re-cut, such as "Polish". */
            __('%1$s re-cut', 'iarf-network'),
            languageName(timeline.slice('recut-'.length)),
        );
    const edit = EDIT_KEY.exec(timeline);
    if (edit) {
        const edits = timelines
            .filter((value) => value !== canonical && EDIT_KEY.test(value))
            .sort((a, b) => Number(EDIT_KEY.exec(a)?.[1]) - Number(EDIT_KEY.exec(b)?.[1]));
        const index = edits.indexOf(timeline);
        return editName(index < 0 ? edits.length + 2 : index + 2);
    }
    return __('Other recording', 'iarf-network');
}
