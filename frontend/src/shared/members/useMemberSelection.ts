import { useEffect, useRef, useState } from 'react';
import { toast } from '@/shared/feedback';
import type { SelectableMember } from './types';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

type MemberPage = { data: SelectableMember[]; totalPages: number };
/** One large page of the people to add to the selection. */
export type LoadMembers = (page: number, signal: AbortSignal) => Promise<MemberPage>;

/** Selection and bulk work live only as long as this picker instance. */
export function useMemberSelection(
    initialSelectedUsers: SelectableMember[],
    maxSelections: number | null,
    loadPage: LoadMembers,
) {
    const [selectedUsers, setSelectedUsers] = useState(initialSelectedUsers);
    const [isBulkSelecting, setIsBulkSelecting] = useState(false);
    const selectionRef = useRef(initialSelectedUsers);
    const commandRef = useRef<AbortController | null>(null);
    const aliveRef = useRef(true);

    useEffect(() => {
        aliveRef.current = true;
        return () => {
            aliveRef.current = false;
            commandRef.current?.abort();
            commandRef.current = null;
        };
    }, []);

    const commitSelection = (users: SelectableMember[]) => {
        selectionRef.current = users;
        setSelectedUsers(users);
    };

    const toggleSelection = (user: SelectableMember) => {
        if (commandRef.current || !aliveRef.current) return;
        const current = selectionRef.current;
        if (current.some((member) => String(member.id) === String(user.id))) {
            commitSelection(current.filter((member) => String(member.id) !== String(user.id)));
        } else {
            if (maxSelections && current.length >= maxSelections) {
                toast.warning(
                    sprintf(
                        /* translators: %d: maximum number of selectable members. */
                        _n(
                            'You can select up to %d member.',
                            'You can select up to %d members.',
                            maxSelections,
                            'iarf-network',
                        ),
                        maxSelections,
                    ),
                );
                return;
            }
            commitSelection([...current, user]);
        }
    };

    const clearSelection = () => {
        if (!commandRef.current && aliveRef.current) commitSelection([]);
    };

    const cancelSelection = () => {
        commandRef.current?.abort();
        commandRef.current = null;
        if (aliveRef.current) setIsBulkSelecting(false);
    };

    /** Adds everybody a list of pages holds to those chosen already. */
    const addPages = async (load: LoadMembers) => {
        if (commandRef.current || !aliveRef.current) return;
        const controller = new AbortController();
        commandRef.current = controller;
        const initial = selectionRef.current;
        const isCurrent = () => aliveRef.current && commandRef.current === controller;
        setIsBulkSelecting(true);
        try {
            const fetched: SelectableMember[] = [];
            let page = 1;
            while (isCurrent()) {
                const response = await load(page, controller.signal);
                if (!isCurrent()) return;
                fetched.push(...response.data);
                if (!response.totalPages || page >= response.totalPages) break;
                page++;
            }
            if (!isCurrent()) return;
            const unique = new Map([...initial, ...fetched].map((user) => [String(user.id), user]));
            const users = Array.from(unique.values());
            commitSelection(maxSelections ? users.slice(0, maxSelections) : users);
        } catch (error) {
            if (isCurrent()) {
                console.error(error);
                toast.error(__('Failed to bulk load users.', 'iarf-network'));
            }
        } finally {
            if (isCurrent()) {
                commandRef.current = null;
                setIsBulkSelecting(false);
            }
        }
    };

    const selectAll = async (totalFound: number) => {
        if (totalFound) await addPages(loadPage);
    };

    const confirmedSelection = () =>
        commandRef.current || !aliveRef.current ? null : selectionRef.current;

    return {
        selectedUsers,
        isBulkSelecting,
        toggleSelection,
        clearSelection,
        cancelSelection,
        selectAll,
        addPages,
        confirmedSelection,
    };
}
