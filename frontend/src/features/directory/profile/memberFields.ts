import type { MemberProfile, XProfileField } from '@/api';
import { displayValueHtml } from '../profileDisplayValue';

export const profileFields = (member: MemberProfile): XProfileField[] =>
    (member.xprofile_groups ?? []).flatMap((group) => group.fields);

/** Fields are known by the role an administrator gave them, never by a name. */
export const fieldWithRole = (member: MemberProfile, role: string): XProfileField | undefined =>
    profileFields(member).find((field) => field.semantic_role === role);

export const isAnswered = (field: XProfileField): boolean =>
    Array.isArray(field.value) ? field.value.length > 0 : field.value != null && field.value !== '';

/** The answer as the server prints it, in the reader's language where it is a known choice. */
export function answerHtml(field: XProfileField | undefined): string {
    if (!field || !isAnswered(field)) return '';
    const stored = Array.isArray(field.value) ? field.value.join(', ') : String(field.value);
    return displayValueHtml(field) ?? stored;
}

export function answerText(field: XProfileField | undefined): string {
    const holder = document.createElement('div');
    holder.innerHTML = answerHtml(field);
    return (holder.textContent ?? '').trim();
}

/** BuddyPress prints an address as a link whose text leaves out https://, so the link is read. */
export function answerAddress(field: XProfileField): URL | null {
    const holder = document.createElement('div');
    holder.innerHTML = answerHtml(field);
    const address = holder.querySelector('a')?.getAttribute('href') ?? holder.textContent;
    try {
        const url = new URL((address ?? '').trim());
        return url.protocol === 'https:' || url.protocol === 'http:' ? url : null;
    } catch {
        return null;
    }
}
