import type { MemberBadge, MemberProfile } from '@/api';
import { countryName } from '@/shared/i18n/countryNames';
import { resolveSafeNavigationUrl } from '@/shared/navigation/safeNavigation';
import { answerHtml, answerText, fieldWithRole } from './memberFields';

/** A chapter or organisation the member belongs to. */
export interface MemberPlace {
    kind: 'chapter' | 'organisation';
    html: string;
    href?: string;
}

/** What the profile header says about a member besides their name. */
export interface MemberSummary {
    role: string;
    pronouns: string;
    country: string;
    badges: MemberBadge[];
    places: MemberPlace[];
}

/** The answers the header shows, which the page below does not repeat. */
export const HEADER_ROLES = [
    'display_name',
    'function',
    'pronouns',
    'country',
    'chapter',
    'organisation',
];

export function summariseMember(member: MemberProfile): MemberSummary {
    const places = (['chapter', 'organisation'] as const).flatMap((kind): MemberPlace[] => {
        const field = fieldWithRole(member, kind);
        const html = answerHtml(field);
        // An answer such as "I am a guest" is a badge, not the name of a place.
        if (!html || field?.value_is_status) return [];
        const link = resolveSafeNavigationUrl(member.entity_links?.[kind], window.location.origin);
        return [{ kind, html, href: link?.href }];
    });
    return {
        role: answerText(fieldWithRole(member, 'function')),
        pronouns: answerText(fieldWithRole(member, 'pronouns')),
        country: countryName(answerText(fieldWithRole(member, 'country'))),
        badges: member.member_badges ?? [],
        places,
    };
}
