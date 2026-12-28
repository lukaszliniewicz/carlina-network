import { useOutletContext } from 'react-router';
import ContactsWorkspace from '../contacts/ContactsWorkspace';
import type { GroupOutletContext } from './groupOutletContext';

/** The group's Contacts tab (slug `address-book`): its screens live in `../contacts`. */
export default function GroupContacts() {
    const { group } = useOutletContext<GroupOutletContext>();
    return <ContactsWorkspace key={group.id} groupId={group.id} />;
}
