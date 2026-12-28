import { useCallback } from 'react';
import { useInfiniteQuery, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    getContact,
    getContactAccess,
    getContactChanges,
    getContactEntries,
    getContactLabels,
    getContacts,
    getContactSettings,
    searchContacts,
} from '@/api';
import type { ContactChangeVia, ContactListFilters } from '@/api';
import {
    keepPreviousRouteData,
    NETWORK_QUERY_GC_TIME,
    NETWORK_QUERY_STALE_TIME,
} from '@/shared/query/networkQueryPolicy';
import { contactsKey } from './contactsContext';

const PER_PAGE = 30;

/**
 * Contacts in pages. Text of two characters or more goes to the search route in the request body;
 * shorter text is ignored. The search text is part of the in-memory query key only.
 */
export function useContactList(
    groupId: number,
    search: string,
    filters: ContactListFilters,
    enabled = true,
) {
    const text = search.trim().length >= 2 ? search.trim() : '';
    return useInfiniteQuery({
        queryKey: [...contactsKey(groupId), 'list', text, filters],
        queryFn: ({ pageParam }) => {
            const page = { ...filters, page: pageParam, per_page: PER_PAGE };
            return text ? searchContacts(groupId, text, page) : getContacts(groupId, page);
        },
        initialPageParam: 1,
        getNextPageParam: (last) => (last.has_more ? last.page + 1 : undefined),
        placeholderData: keepPreviousRouteData,
        enabled,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
}

export function useContactRecord(groupId: number, contactId: number) {
    return useQuery({
        queryKey: [...contactsKey(groupId), 'record', contactId],
        queryFn: () => getContact(groupId, contactId),
        enabled: contactId > 0,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
}

export function useContactEntries(groupId: number, contactId: number) {
    return useInfiniteQuery({
        queryKey: [...contactsKey(groupId), 'entries', contactId],
        queryFn: ({ pageParam }) => getContactEntries(groupId, contactId, pageParam),
        initialPageParam: 1,
        getNextPageParam: (last) => (last.has_more ? last.page + 1 : undefined),
        enabled: contactId > 0,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
}

export function useContactLabels(groupId: number, enabled = true) {
    return useQuery({
        queryKey: [...contactsKey(groupId), 'labels'],
        queryFn: () => getContactLabels(groupId),
        enabled,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
}

export function useContactChanges(groupId: number, via?: ContactChangeVia) {
    return useInfiniteQuery({
        queryKey: [...contactsKey(groupId), 'changes', via ?? 'all'],
        queryFn: ({ pageParam }) => getContactChanges(groupId, pageParam, via),
        initialPageParam: 1,
        getNextPageParam: (last) => (last.has_more ? last.page + 1 : undefined),
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
}

export function useContactSettings(groupId: number, enabled = true) {
    return useQuery({
        queryKey: [...contactsKey(groupId), 'settings'],
        queryFn: () => getContactSettings(groupId),
        enabled,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
}

export function useContactAccess(groupId: number) {
    return useQuery({
        queryKey: [...contactsKey(groupId), 'access'],
        queryFn: () => getContactAccess(groupId),
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
}

/** Everything under this group's contacts goes stale together after a write. */
export function useRefreshContacts(groupId: number) {
    const queryClient = useQueryClient();
    return useCallback(
        () => queryClient.invalidateQueries({ queryKey: contactsKey(groupId) }),
        [queryClient, groupId],
    );
}
