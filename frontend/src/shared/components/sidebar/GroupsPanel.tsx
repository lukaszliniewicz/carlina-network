import { useCallback, useEffect, useRef, useState, type DragEvent } from 'react';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getSafeNavigationHref } from '@/shared/navigation/safeNavigation';
import { shellRestPost } from '@/shared/utils/shellRest';
import GroupAvatar from '../GroupAvatar';
import Icon from '../ShellIcon';
import { sidebarPaths } from './menu';
import { PanelEmpty } from './PanelParts';
import type { PanelProps, SidebarGroup } from './types';

interface GroupsPanelProps extends PanelProps {
    groups: SidebarGroup[];
    setGroups: (groups: SidebarGroup[]) => void;
}

function Face({ group, early }: { group: SidebarGroup; early: boolean }) {
    return (
        <GroupAvatar
            url={group.avatar}
            loading={early ? 'eager' : 'lazy'}
            fetchPriority={early ? 'high' : 'auto'}
            alt=""
            fallbackClassName="avatar flex items-center justify-center bg-gray-100 text-gray-600"
        />
    );
}

/** The list while its order is being changed: by dragging, or with two buttons on every row. */
function GroupOrder({ groups, setGroups }: Pick<GroupsPanelProps, 'groups' | 'setGroups'>) {
    const listRef = useRef<HTMLUListElement | null>(null);
    const draggedRef = useRef<number | null>(null);
    const [moved, setMoved] = useState<{ id: string; by: -1 | 1 } | null>(null);
    const [spoken, setSpoken] = useState('');

    const move = (from: number, to: number) => {
        const next = [...groups];
        const [group] = next.splice(from, 1);
        if (!group) return;
        next.splice(to, 0, group);
        setGroups(next);
    };

    const step = (from: number, by: -1 | 1) => {
        const group = groups[from]!;
        move(from, from + by);
        setMoved({ id: String(group.id), by });
        setSpoken(
            sprintf(
                /* translators: 1: group name, 2: its place in the list, 3: number of groups. */
                __('%1$s is now %2$d of %3$d', 'iarf-network'),
                group.name,
                from + by + 1,
                groups.length,
            ),
        );
    };

    // The browser drops focus from a row that changes place: give it back to the same button, or
    // to the other one at the end of the list.
    useEffect(() => {
        if (!moved) return;
        const row = listRef.current?.querySelector(`[data-group="${CSS.escape(moved.id)}"]`);
        const button = row?.querySelector<HTMLButtonElement>(
            `button[data-by="${moved.by}"]:not(:disabled)`,
        );
        (button ?? row?.querySelector<HTMLButtonElement>('button:not(:disabled)'))?.focus();
    }, [moved]);

    const onDragStart = (event: DragEvent<HTMLLIElement>, at: number) => {
        draggedRef.current = at;
        event.dataTransfer.effectAllowed = 'move';
        event.currentTarget.classList.add('is-dragged');
    };
    const onDragEnter = (at: number) => {
        if (draggedRef.current === null || draggedRef.current === at) return;
        move(draggedRef.current, at);
        draggedRef.current = at;
    };
    const onDragEnd = (event: DragEvent<HTMLLIElement>) => {
        event.currentTarget.classList.remove('is-dragged');
        draggedRef.current = null;
    };

    const button = (group: SidebarGroup, at: number, by: -1 | 1) => (
        <button
            type="button"
            data-by={by}
            className="btn-icon flyout-order-button"
            disabled={at + by < 0 || at + by >= groups.length}
            aria-label={sprintf(
                by < 0
                    ? /* translators: %s: name of a group. */
                      __('Move %s up', 'iarf-network')
                    : /* translators: %s: name of a group. */
                      __('Move %s down', 'iarf-network'),
                group.name,
            )}
            onClick={() => step(at, by)}
        >
            <Icon name={by < 0 ? 'chevron-up' : 'chevron-down'} />
        </button>
    );

    return (
        <>
            <ul className="flyout-list" ref={listRef}>
                {groups.map((group, at) => (
                    <li
                        key={group.id}
                        data-group={group.id}
                        className="flyout-order-row"
                        draggable
                        onDragStart={(event) => onDragStart(event, at)}
                        onDragEnter={() => onDragEnter(at)}
                        onDragOver={(event) => event.preventDefault()}
                        onDragEnd={onDragEnd}
                    >
                        <Icon name="grip-vertical" className="flyout-order-grip" />
                        <Face group={group} early={at < 12} />
                        <span className="flyout-list-text">{group.name}</span>
                        {button(group, at, -1)}
                        {button(group, at, 1)}
                    </li>
                ))}
            </ul>
            <p className="sr-only" role="status">
                {spoken}
            </p>
        </>
    );
}

export default function GroupsPanel({ Link, onNavigate, groups, setGroups }: GroupsPanelProps) {
    const { root } = sidebarPaths();
    const [isOrdering, setIsOrdering] = useState(false);
    const unsavedRef = useRef<SidebarGroup[] | null>(null);

    const save = useCallback(() => {
        const order = unsavedRef.current?.map((group) => Number(group.id));
        unsavedRef.current = null;
        if (!order) return;
        shellRestPost('iarf/v1/members/me/group-order', { order }).catch(() =>
            toast.error(__('The order of your groups could not be saved.', 'iarf-network')),
        );
    }, []);
    // Closing the panel keeps the new order too.
    useEffect(() => save, [save]);

    if (groups.length === 0) {
        return (
            <div className="flyout-content active sidebar-preview-panel">
                <PanelEmpty icon="users" title={__('No groups yet', 'iarf-network')}>
                    {__('Groups you join will appear here.', 'iarf-network')}
                </PanelEmpty>
            </div>
        );
    }

    return (
        <div className="flyout-content active sidebar-preview-panel">
            {groups.length > 1 && (
                <div className="sidebar-preview-toolbar">
                    <button
                        type="button"
                        className={`sidebar-preview-action sidebar-preview-action--center ${isOrdering ? 'is-active' : ''}`}
                        onClick={() => {
                            save();
                            setIsOrdering(!isOrdering);
                        }}
                    >
                        <Icon
                            name={isOrdering ? 'check' : 'sort'}
                            className="sidebar-preview-action-icon"
                        />
                        <span>
                            {isOrdering
                                ? __('Done Reordering', 'iarf-network')
                                : __('Reorder Groups', 'iarf-network')}
                        </span>
                    </button>
                </div>
            )}
            {isOrdering ? (
                <GroupOrder
                    groups={groups}
                    setGroups={(next) => {
                        unsavedRef.current = next;
                        setGroups(next);
                    }}
                />
            ) : (
                <ul className="flyout-list">
                    {groups.map((group, at) => (
                        <li key={group.id}>
                            <Link
                                to={getSafeNavigationHref(
                                    group.link,
                                    `${root}/groups`,
                                    window.location.href,
                                )}
                                onClick={onNavigate}
                            >
                                <Face group={group} early={at < 12} />
                                <span className="flyout-list-text">{group.name}</span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
