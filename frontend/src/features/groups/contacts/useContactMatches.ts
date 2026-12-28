import { useQuery } from '@tanstack/react-query';
import { findContactMatches } from '@/api';
import type { ContactKind } from '@/api';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { contactsKey, useContacts } from './contactsContext';

/** Possible duplicates while adding, checked once the name and addresses settle. */
export function useContactMatches(
    name: string,
    emails: string[],
    kind: ContactKind,
    enabled: boolean,
) {
    const { groupId } = useContacts();
    const settledName = useDebouncedValue(name.trim(), 500);
    const settledEmails = useDebouncedValue(emails.join('\n'), 500);
    const query = useQuery({
        queryKey: [...contactsKey(groupId), 'matches', kind, settledName, settledEmails],
        queryFn: () =>
            findContactMatches(groupId, {
                name: settledName,
                emails: settledEmails ? settledEmails.split('\n') : [],
            }),
        enabled: enabled && (settledName.length >= 3 || settledEmails !== ''),
        // Someone else may add the same person at any moment, so a match is kept only briefly.
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.short,
        retry: false,
    });
    return { matches: query.data?.matches ?? [], unavailable: !!query.data?.unavailable };
}
