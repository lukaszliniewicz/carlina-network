export const MEETING_POST_LIMIT = 5000;

export const meetingPostIsValid = (value: string) => Array.from(value).length <= MEETING_POST_LIMIT;

/** Older meeting posts contain plain text; keep their line breaks when opening the editor. */
export function meetingPostEditorValue(value: string) {
    if (!value || /<\/?[a-z][^>]*>/i.test(value)) return value;
    const escaped = value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    return `<p>${escaped.replace(/\r\n?|\n/g, '<br>')}</p>`;
}
