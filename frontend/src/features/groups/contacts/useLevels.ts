import { useMemo } from 'react';
import { useContacts } from './contactsContext';
import { rankedLabels } from './levels';

/** The group's sensitivity levels this member can see, lowest first, with the names their rules mention. */
export function useLevels() {
    const { labels, labelPeople } = useContacts();
    const ranked = useMemo(() => rankedLabels(labels), [labels]);
    return { ranked, people: labelPeople };
}
