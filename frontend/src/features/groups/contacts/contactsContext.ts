import { createContext, use } from 'react';
import type {
    ContactEntryKind,
    ContactLabel,
    ContactListOfficial,
    ContactListResponse,
    ContactPeople,
    ContactRights,
    ContactStage,
} from '@/api';

export interface ContactsContextValue {
    groupId: number;
    /** Path of the Contacts tab itself, so screens can link to records with ids only. */
    base: string;
    currentUserId: number;
    rights: ContactRights;
    stages: ContactStage[];
    entryKinds: ContactEntryKind[];
    options: ContactListResponse['options'];
    labels: ContactLabel[];
    /** Names of the people label rules mention, so a level can say who sees it. */
    labelPeople: ContactPeople;
    /** A message that stays on the list until the member dismisses it. */
    showNotice: (message: string) => void;
    /** Where the group's official records come from; null when the group is not official. */
    official: ContactListOfficial | null;
}

export const ContactsContext = createContext<ContactsContextValue | null>(null);

export function useContacts(): ContactsContextValue {
    const value = use(ContactsContext);
    if (!value) throw new Error('Contacts screens need the Contacts workspace.');
    return value;
}

export const contactsKey = (groupId: number) => ['group-contacts', groupId] as const;

/** What a steward sees of the group's official records: refreshed with everything else. */
export const stewardKey = (groupId: number) => [...contactsKey(groupId), 'steward'] as const;
