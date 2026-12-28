import { Link, useParams } from 'react-router';
import { __ } from '@/shared/i18n/wordpress';
import ProductState from './ProductState';

// The page for an address that no screen answers. Every address under a group or a member that
// has no screen of its own ends here, with one way back to the page above it.
export default function NotFoundPage({ to, label }: { to: string; label: string }) {
    return (
        <ProductState
            kind="not-found"
            eyebrow="404"
            title={__('Page not found', 'iarf-network')}
            message={__(
                'The Network address may be outdated, or you may not have access to this page.',
                'iarf-network',
            )}
            actions={
                <Link
                    to={to}
                    className="inline-flex rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white no-underline"
                >
                    {label}
                </Link>
            }
        />
    );
}

export function GroupNotFoundPage({ root }: { root: string }) {
    const { slug } = useParams();
    return (
        <NotFoundPage
            to={`${root}/groups/${slug}`}
            label={__('Return to the group', 'iarf-network')}
        />
    );
}

export function MemberNotFoundPage({ root }: { root: string }) {
    const { slug } = useParams();
    return (
        <NotFoundPage
            to={`${root}/members/${slug}`}
            label={__('Return to the profile', 'iarf-network')}
        />
    );
}
