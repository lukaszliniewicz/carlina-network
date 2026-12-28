import { siFacebook, siInstagram, siOrcid, siYoutube, type SimpleIcon } from 'simple-icons';

/**
 * Marks we have checked against each owner's rules: one plain colour, beside the name. Any
 * other service, LinkedIn included, gets the ordinary link icon.
 */
const MARKS: Record<string, SimpleIcon> = {
    'link.facebook': siFacebook,
    'link.instagram': siInstagram,
    'link.orcid': siOrcid,
    'link.youtube': siYoutube,
};

export const isLinkRole = (role?: string | null): role is string =>
    role?.startsWith('link.') === true;

export const serviceMark = (role: string): SimpleIcon | undefined => MARKS[role];
