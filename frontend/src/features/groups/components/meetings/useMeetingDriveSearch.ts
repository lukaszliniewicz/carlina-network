import { useLayoutEffect, useRef, useState } from 'react';
import { searchMeetingGDrive, type MeetingDriveSearchResult } from '@/api';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';

/** A search belongs to one document source and one submitted query. */
export function useMeetingDriveSearch(groupId: number, scope: string) {
    const [state, setState] = useState({
        scope,
        query: '',
        results: [] as MeetingDriveSearchResult[],
        searching: false,
        /** The text of the last completed search, whose results are the ones shown. */
        searchedQuery: null as string | null,
    });
    const pendingRef = useRef<{ token: symbol; query: string } | null>(null);
    if (state.scope !== scope)
        setState({ scope, query: '', results: [], searching: false, searchedQuery: null });
    useLayoutEffect(
        () => () => {
            pendingRef.current = null;
        },
        [scope],
    );
    const reset = () => {
        pendingRef.current = null;
        setState({ scope, query: '', results: [], searching: false, searchedQuery: null });
    };
    const changeQuery = (query: string) => {
        pendingRef.current = null;
        setState({ scope, query, results: [], searching: false, searchedQuery: null });
    };
    const clearResults = () => {
        pendingRef.current = null;
        setState((current) => ({
            ...current,
            results: [],
            searching: false,
            searchedQuery: null,
        }));
    };
    const search = async () => {
        const query = state.query.trim();
        if (!query || pendingRef.current?.query === query) return;
        const token = Symbol('meeting Drive search');
        pendingRef.current = { token, query };
        setState((current) => ({ ...current, searching: true }));
        try {
            const results = await searchMeetingGDrive(groupId, query);
            if (pendingRef.current?.token === token)
                setState((current) => ({
                    ...current,
                    results: results || [],
                    searchedQuery: query,
                }));
        } catch (error) {
            if (pendingRef.current?.token === token) {
                console.error(error);
                toast.error(__('Could not search Drive files', 'iarf-network'));
            }
        } finally {
            if (pendingRef.current?.token === token) {
                pendingRef.current = null;
                setState((current) => ({ ...current, searching: false }));
            }
        }
    };
    return {
        query: state.query,
        results: state.results,
        searching: state.searching,
        searchedQuery: state.searchedQuery,
        changeQuery,
        reset,
        clearResults,
        search,
    };
}
