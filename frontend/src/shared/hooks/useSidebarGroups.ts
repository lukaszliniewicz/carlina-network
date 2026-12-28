import { useCallback, useEffect, useRef, useState } from 'react';
import { shellRestGet } from '@/shared/utils/shellRest';

type SidebarGroup = { id: number | string; avatar?: string };
const REFRESH_INTERVAL = 5 * 60 * 1000;
const PRELOAD_LIMIT = 12;

/** Sent to the window when the member joined or left a group. */
export const GROUPS_CHANGED_EVENT = 'iarf:groups-changed';

function warmAvatars(groups: SidebarGroup[]) {
    const urls = [
        ...new Set(
            groups
                .slice(0, PRELOAD_LIMIT)
                .map((group) => group.avatar)
                .filter(Boolean),
        ),
    ];
    const images = new Set<HTMLImageElement>();
    let next = 0;
    let stopped = false;
    const loadNext = () => {
        if (stopped || next >= urls.length) return;
        const image = new Image();
        images.add(image);
        image.decoding = 'async';
        image.fetchPriority = 'low';
        image.onload = image.onerror = () => {
            images.delete(image);
            loadNext();
        };
        image.src = urls[next++]!;
    };
    // Leave room for visible page media and API requests on the same host.
    loadNext();
    loadNext();
    return () => {
        stopped = true;
        for (const image of images) {
            image.onload = image.onerror = null;
            image.removeAttribute('src');
        }
        images.clear();
    };
}

export function useSidebarGroups<T extends SidebarGroup>(
    initialGroups: T[],
    mobileOpen: boolean,
    enabled: boolean,
) {
    const [groups, setGroups] = useState(initialGroups);
    const pendingRef = useRef(false);
    const mountedRef = useRef(true);
    const refreshedAtRef = useRef(0);
    const cancelWarmupRef = useRef<(() => void) | undefined>(undefined);

    const refreshGroups = useCallback(() => {
        if (
            !enabled ||
            pendingRef.current ||
            Date.now() - refreshedAtRef.current < REFRESH_INTERVAL
        )
            return;
        pendingRef.current = true;
        void shellRestGet<T[]>('iarf/v1/sidebar/groups')
            .then((fresh) => {
                if (!mountedRef.current || !Array.isArray(fresh)) return;
                refreshedAtRef.current = Date.now();
                // A refresh must not undo a group reorder made while it was in flight.
                setGroups((current) => {
                    const byId = new Map(fresh.map((group) => [String(group.id), group]));
                    const ordered = current.flatMap((group) => {
                        const updated = byId.get(String(group.id));
                        byId.delete(String(group.id));
                        return updated ? [updated] : [];
                    });
                    return [...ordered, ...byId.values()];
                });
                cancelWarmupRef.current?.();
                cancelWarmupRef.current = warmAvatars(fresh);
            })
            .catch(() => undefined)
            .finally(() => {
                pendingRef.current = false;
            });
    }, [enabled]);

    useEffect(() => {
        if (mobileOpen) refreshGroups();
    }, [mobileOpen, refreshGroups]);

    useEffect(() => {
        const changed = () => {
            refreshedAtRef.current = 0;
            refreshGroups();
        };
        window.addEventListener(GROUPS_CHANGED_EVENT, changed);
        return () => window.removeEventListener(GROUPS_CHANGED_EVENT, changed);
    }, [refreshGroups]);

    useEffect(() => {
        mountedRef.current = true;
        return () => {
            mountedRef.current = false;
            cancelWarmupRef.current?.();
        };
    }, []);

    return { groups, setGroups, refreshGroups };
}
