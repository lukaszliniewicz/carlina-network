import type { AnchorHTMLAttributes, ReactNode } from 'react';

type SiteLinkProps = Omit<AnchorHTMLAttributes<HTMLAnchorElement>, 'href'> & {
    /** The address the site sets for this page. Empty when the site has no such page. */
    href: string;
    children: ReactNode;
};

/**
 * A link to a page that a site may not have. While the address is empty nothing is drawn, so a site
 * never links to a page it does not provide.
 */
export default function SiteLink({ href, children, ...rest }: SiteLinkProps) {
    if (!href) return null;
    return (
        <a href={href} {...rest}>
            {children}
        </a>
    );
}
