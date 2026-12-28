import { Link } from 'react-router';
import type { ContactSummary } from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import { useContacts } from './contactsContext';
import { InlineNotice, quietLinkClass } from './contactUi';

/** The people already in the directory who may be the one being added. */
export default function ContactMatches({ matches }: { matches: ContactSummary[] }) {
    const { base } = useContacts();
    if (matches.length === 0) return null;
    return (
        <InlineNotice tone="warning">
            <p className="font-medium">{__('Already in contacts?', 'iarf-network')}</p>
            <ul className="mt-1 space-y-0.5">
                {matches.map((match) => (
                    <li key={match.id}>
                        <Link to={`${base}/${match.id}`} className={quietLinkClass}>
                            {match.display_name}
                        </Link>
                        {match.affiliation && (
                            <span className="text-gray-600">{`, ${match.affiliation.organisation.display_name}`}</span>
                        )}
                    </li>
                ))}
            </ul>
        </InlineNotice>
    );
}
