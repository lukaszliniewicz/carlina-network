/**
 * The values a settings Save sends: only the fields the person changed. A field
 * the form never touched is left out, so the server keeps its stored value.
 */
import type { GroupSettingsUpdate } from '@/api/groups';
import type { Theme } from '@/types';

export function changedSettingsPayload<T extends object>(
    values: T,
    dirtyFields: Partial<Record<keyof T, unknown>>,
): Partial<T> {
    const payload: Partial<T> = {};
    for (const key of Object.keys(values) as (keyof T)[]) {
        if (dirtyFields[key]) {
            payload[key] = values[key];
        }
    }
    return payload;
}

/** The meeting intro is saved on its own, with no other settings. */
export function meetingsIntroPayload(meetingsIntro: string): { meetings_intro: string } {
    return { meetings_intro: meetingsIntro };
}

/**
 * The meeting storage folder is saved on its own. The page's copy of the group's name,
 * description and status may be older than the stored ones.
 */
export function meetingFolderPayload(
    folderId: string,
    folderName: string | undefined,
): Pick<GroupSettingsUpdate, 'meeting_gdrive_parent'> {
    return { meeting_gdrive_parent: { id: folderId, name: folderName || '' } };
}

export function forumThemesPayload(themes: Theme[]): Pick<GroupSettingsUpdate, 'forum_themes'> {
    return { forum_themes: themes };
}
