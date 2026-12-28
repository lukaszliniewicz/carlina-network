/**
 * What this site calls its network, from PHP (inc/network-identity.php).
 *
 * PHP fills in every name; the fallback only serves pages without its settings, such as tests.
 * A page that loads only the search dialog has the search settings alone.
 */
export type NetworkIdentity = { name?: string; short_name?: string; site_label?: string };

const text = (key: keyof NetworkIdentity): string => {
    if (typeof window === 'undefined') return 'Network';
    const settings = window as unknown as Record<
        string,
        { identity?: NetworkIdentity } | undefined
    >;
    const identity = settings.IARF_Settings?.identity ?? settings.IARF_Search_Settings?.identity;
    return identity?.[key] || 'Network';
};

/** The network's name: "See how the … works". */
export const networkName = (): string => text('name');

/** The organisation or app in a word: "Install the … app". */
export const networkShortName = (): string => text('short_name');

/** The public website: "Article for …". */
export const siteLabel = (): string => text('site_label');
