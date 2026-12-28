import { useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useOutletContext, useSearchParams } from 'react-router';
import {
    deleteContainer,
    deleteRosterItem,
    getGroupContainers,
    getRosterItem,
    getRosterItems,
    getRosterMetadata,
    volunteerForRosterItem,
} from '@/api';
import type { RosterItem, RosterView, RosterVolunteerAction } from '@/api';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { LoadFailed } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { formatEventDate } from '@/shared/utils/timezone';
import { ContainerSettingsModal } from '@/features/groups/components/roster/ContainerSettingsModal';
import { GenerateBlocksModal } from '@/features/groups/components/roster/GenerateBlocksModal';
import { ItemModal } from '@/features/groups/components/roster/RosterItemModal';
import { ScheduleTimeline } from '@/features/groups/components/roster/ScheduleTimeline';
import { isTakenConflict } from '@/features/groups/components/roster/rosterErrors';
import {
    courseColorMapFor,
    isSignedInMember,
    type GroupRosterOutletContext,
} from '@/features/groups/components/roster/rosterModels';

export default function GroupRoster() {
    const { group } = useOutletContext<GroupRosterOutletContext>();
    const [searchParams, setSearchParams] = useSearchParams();
    const queryClient = useQueryClient();

    const activeContainerId = searchParams.get('plan');
    const setActiveContainerId = (id: number | string | null) => {
        if (id) {
            setSearchParams({ plan: String(id) });
        } else {
            setSearchParams({});
        }
    };

    const [showSettings, setShowSettings] = useState(false);
    const [showBlocks, setShowBlocks] = useState(false);
    const [editingItem, setEditingItem] = useState<RosterItem | null>(null);
    const [isCreating, setIsCreating] = useState(false);
    const [view, setView] = useState<RosterView>('upcoming');

    const canAdmin = Boolean(group.user_status?.is_admin);
    const canEdit = Boolean(group.user_status?.is_member || canAdmin);

    const { data: containers, isLoading: containersLoading } = useQuery({
        queryKey: ['group-containers', group.id],
        queryFn: () => getGroupContainers(group.id),
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const activeContainer = containers?.find((c) => String(c.id) === String(activeContainerId));

    const metadataQuery = useQuery({
        queryKey: ['roster-metadata', group.id, activeContainerId],
        queryFn: () => getRosterMetadata(group.id, Number(activeContainerId)),
        enabled: !!activeContainerId && !!activeContainer,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const rosterMetadata = metadataQuery.data;

    const itemsQuery = useQuery({
        queryKey: ['roster-items', activeContainerId, view],
        queryFn: () => getRosterItems(Number(activeContainerId), view),
        enabled: !!activeContainerId,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const items = itemsQuery.data;
    const itemsLoading = itemsQuery.isLoading;

    // Assign stable color indices to courses based on the loaded items
    const courseColorMap = useMemo(() => courseColorMapFor(items), [items]);

    const deleteMutation = useMutation({
        mutationFn: (id: number) => deleteRosterItem(id),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: ['roster-items', activeContainerId] }),
        onError: () => toast.error(__('Failed to delete item', 'iarf-network')),
    });

    const openCourseMutation = useMutation({
        mutationFn: (courseId: number) => getRosterItem(courseId),
        onSuccess: (course) => setEditingItem(course),
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('The course could not be opened.', 'iarf-network')),
            ),
    });

    const deleteContainerMutation = useMutation({
        mutationFn: (id: number) => deleteContainer(id),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-containers', group.id] });
            setActiveContainerId(null);
        },
    });

    const volunteerMutation = useMutation({
        mutationFn: ({ itemId, action }: { itemId: number; action: RosterVolunteerAction }) =>
            volunteerForRosterItem(itemId, action),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: ['roster-items', activeContainerId] }),
        onError: (error: unknown) => {
            // Somebody else took the slot first: the list on screen is out of date.
            if (isTakenConflict(error)) {
                void queryClient.invalidateQueries({
                    queryKey: ['roster-items', activeContainerId],
                });
            }
            toast.error(getApiErrorMessage(error, __('Failed to volunteer', 'iarf-network')));
        },
    });

    // A press is taken once: React Query shows its pending state a moment late, and a second press
    // in that moment would send a second request.
    const volunteeringRef = useRef(new Set<number>());
    const volunteer = async (itemId: number, action: RosterVolunteerAction) => {
        if (volunteeringRef.current.has(itemId)) return;
        volunteeringRef.current.add(itemId);
        const release = () => volunteeringRef.current.delete(itemId);
        if (action === 'leave') {
            const confirmed = await confirmDialog({
                message: __('Withdraw from this duty?', 'iarf-network'),
                confirmLabel: _x('Withdraw', 'step down from a duty', 'iarf-network'),
                tone: 'danger',
            });
            if (!confirmed) {
                release();
                return;
            }
        }
        volunteerMutation
            .mutateAsync({ itemId, action })
            .catch(() => undefined)
            .finally(release);
    };

    if (containersLoading)
        return (
            <div className="p-10 text-center text-muted">{__('Loading...', 'iarf-network')}</div>
        );

    if (activeContainerId && !activeContainer) {
        return (
            <div className="animate-fade-in pb-12">
                <div className="p-12 text-center bg-red-50 border border-red-100 rounded-xl">
                    <p className="text-red-500 font-bold mb-4">
                        {__('The selected schedule or roster could not be found.', 'iarf-network')}
                    </p>
                    <button
                        onClick={() => setActiveContainerId(null)}
                        className="bg-primary text-white px-4 py-2 rounded-lg font-bold"
                    >
                        {__('Back to Plans', 'iarf-network')}
                    </button>
                </div>
            </div>
        );
    }

    if (!activeContainerId) {
        return (
            <div className="animate-fade-in pb-12">
                <div className="flex justify-between items-center mb-6">
                    <h2 className="text-2xl font-heading font-bold text-primary">
                        {__('Schedules & Rosters', 'iarf-network')}
                    </h2>
                    {canAdmin && (
                        <button
                            onClick={() => setShowSettings(true)}
                            className="bg-primary text-white px-4 py-2 rounded-lg font-bold text-sm hover:opacity-90 shadow-sm flex items-center gap-2"
                        >
                            <Icon name="plus" /> {__('New Plan', 'iarf-network')}
                        </button>
                    )}
                </div>

                {containers?.length === 0 && (
                    <div className="p-12 text-center bg-gray-50 border-2 border-dashed border-gray-200 rounded-xl">
                        <Icon name="calendar-alt" className="text-4xl text-gray-300 mb-3" />
                        <p className="text-gray-500 font-medium mb-4">
                            {__('No schedules or rosters found.', 'iarf-network')}
                        </p>
                    </div>
                )}

                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    {containers?.map((c) => (
                        <div key={c.id} className="group relative">
                            <button
                                type="button"
                                onClick={() => setActiveContainerId(c.id)}
                                className="w-full rounded-xl border border-gray-200 bg-white p-6 text-left transition-all hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                            >
                                <div className="flex items-center gap-4 mb-2">
                                    <div
                                        className={`w-12 h-12 rounded-lg flex items-center justify-center text-xl ${c.container_type === 'duty_roster' || c.container_type === 'roster' ? 'bg-orange-50 text-orange-500' : 'bg-blue-50 text-primary'}`}
                                    >
                                        <Icon
                                            name={
                                                c.container_type === 'duty_roster' ||
                                                c.container_type === 'roster'
                                                    ? 'clipboard-list'
                                                    : 'calendar-alt'
                                            }
                                        />
                                    </div>
                                    <div className="flex-1">
                                        <h3 className="font-bold text-lg text-gray-800 group-hover:text-primary transition-colors">
                                            {c.name}
                                        </h3>
                                        <span className="text-xs text-gray-500 uppercase tracking-wider font-bold">
                                            {c.container_type === 'duty_roster' ||
                                            c.container_type === 'roster'
                                                ? __('Duty Roster', 'iarf-network')
                                                : __('Schedule', 'iarf-network')}
                                        </span>
                                    </div>
                                    <Icon
                                        name="chevron-right"
                                        className={`text-gray-300 group-hover:text-primary transition-colors ${canAdmin ? 'mr-8' : ''}`}
                                    />
                                </div>
                            </button>
                            {canAdmin && (
                                <button
                                    type="button"
                                    aria-label={sprintf(
                                        /* translators: %s: plan name. */
                                        __('Delete %s', 'iarf-network'),
                                        c.name,
                                    )}
                                    onClick={async () => {
                                        if (
                                            await confirmDialog({
                                                title: __('Delete this plan?', 'iarf-network'),
                                                message: __(
                                                    'Everything in the plan is deleted with it.',
                                                    'iarf-network',
                                                ),
                                                confirmLabel: __('Delete plan', 'iarf-network'),
                                                tone: 'danger',
                                            })
                                        )
                                            deleteContainerMutation.mutate(c.id);
                                    }}
                                    className="absolute top-4 right-4 text-gray-500 hover:text-red-500 reveal-on-hover group-hover:opacity-100 transition-opacity p-2"
                                >
                                    <Icon name="trash" className="text-sm" />
                                </button>
                            )}
                        </div>
                    ))}
                </div>

                {showSettings && (
                    <ContainerSettingsModal
                        groupId={group.id}
                        onClose={() => setShowSettings(false)}
                    />
                )}
            </div>
        );
    }

    if (!activeContainer) return null;

    const isDutyRoster =
        activeContainer.container_type === 'duty_roster' ||
        activeContainer.container_type === 'roster';
    const rosterDescription = rosterMetadata?.description || '';
    const rosterDescriptionHasHtml = /<\/?[a-z][^>]*>/i.test(rosterDescription);
    const emptyListMessage = isDutyRoster
        ? view === 'upcoming'
            ? __('No upcoming blocks found.', 'iarf-network')
            : __('No past blocks found.', 'iarf-network')
        : view === 'upcoming'
          ? sprintf(
                /* translators: %s: the plan's name for its items, in plural. */
                __('No upcoming %s found.', 'iarf-network'),
                activeContainer.item_name_plural.toLowerCase(),
            )
          : sprintf(
                /* translators: %s: the plan's name for its items, in plural. */
                __('No past %s found.', 'iarf-network'),
                activeContainer.item_name_plural.toLowerCase(),
            );

    return (
        <div className="animate-fade-in pb-12">
            <button
                onClick={() => setActiveContainerId(null)}
                className="text-xs font-bold text-gray-500 hover:text-primary flex items-center gap-1 mb-4"
            >
                <Icon name="arrow-left" /> {__('Back to Plans', 'iarf-network')}
            </button>

            <div className="flex flex-col md:flex-row justify-between items-start md:items-center gap-4 mb-6">
                <div>
                    <h2 className="text-2xl font-heading font-bold text-primary">
                        {activeContainer.name}
                    </h2>
                    {rosterDescription &&
                        (rosterDescriptionHasHtml ? (
                            <SafeHtml
                                as="div"
                                className="prose prose-sm mt-2 max-w-3xl text-gray-600"
                                html={rosterDescription}
                            />
                        ) : (
                            <p className="mt-2 max-w-3xl whitespace-pre-line text-sm leading-relaxed text-gray-600">
                                {rosterDescription}
                            </p>
                        ))}
                    {metadataQuery.isLoadingError && (
                        <LoadFailed
                            query={metadataQuery}
                            message={__(
                                'The roster description could not be loaded.',
                                'iarf-network',
                            )}
                        />
                    )}
                    <div className="mt-3 inline-flex rounded-lg border border-gray-200 bg-gray-100 p-1 text-xs font-bold">
                        <button
                            type="button"
                            aria-pressed={view === 'upcoming'}
                            onClick={() => setView('upcoming')}
                            className={`rounded-md px-3 py-1.5 transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/30 ${
                                view === 'upcoming'
                                    ? 'bg-white text-primary shadow-sm'
                                    : 'text-gray-500 hover:bg-white/60 hover:text-gray-700'
                            }`}
                        >
                            {__('Upcoming', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            aria-pressed={view === 'past'}
                            onClick={() => setView('past')}
                            className={`rounded-md px-3 py-1.5 transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/30 ${
                                view === 'past'
                                    ? 'bg-white text-primary shadow-sm'
                                    : 'text-gray-500 hover:bg-white/60 hover:text-gray-700'
                            }`}
                        >
                            {__('Past', 'iarf-network')}
                        </button>
                    </div>
                </div>

                <div className="flex gap-2">
                    {canAdmin && (
                        <button
                            disabled={rosterMetadata === undefined}
                            onClick={() => setShowSettings(true)}
                            className="bg-white border border-gray-300 text-gray-600 px-4 py-2 rounded-lg font-bold text-sm hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <Icon name="cog" /> {__('Settings', 'iarf-network')}
                        </button>
                    )}
                    {rosterMetadata?.can_manage === true && isDutyRoster && (
                        <button
                            onClick={() => setShowBlocks(true)}
                            className="bg-white border border-primary text-primary px-4 py-2 rounded-lg font-bold text-sm hover:bg-blue-50 shadow-sm flex items-center gap-2"
                        >
                            <Icon name="layer-group" /> {__('Generate Blocks', 'iarf-network')}
                        </button>
                    )}
                    {canEdit && (
                        <button
                            onClick={() => setIsCreating(true)}
                            className="bg-primary text-white px-4 py-2 rounded-lg font-bold text-sm hover:opacity-90 shadow-sm flex items-center gap-2"
                        >
                            <Icon name="plus" />{' '}
                            {sprintf(
                                /* translators: %s: the plan's word for one item, e.g. Block or Session. */
                                __('Add %s', 'iarf-network'),
                                isDutyRoster
                                    ? _x('Block', 'roster item', 'iarf-network')
                                    : activeContainer.item_name_singular,
                            )}
                        </button>
                    )}
                </div>
            </div>

            {itemsLoading && (
                <div className="p-10 text-center text-muted">
                    <Icon name="spinner" className="animate-spin" />{' '}
                    {__('Loading items...', 'iarf-network')}
                </div>
            )}

            {!itemsLoading && isDutyRoster && rosterDescription && (
                <aside
                    className="mb-4 rounded-xl border border-blue-100 bg-blue-50 p-4"
                    aria-label={__('Roster instructions', 'iarf-network')}
                >
                    <div className="mb-1 text-xs font-bold uppercase tracking-wide text-blue-800">
                        <Icon name="info-circle" className="mr-1" />{' '}
                        {__('Roster instructions', 'iarf-network')}
                    </div>
                    {rosterDescriptionHasHtml ? (
                        <SafeHtml
                            as="div"
                            className="prose prose-sm max-w-none text-blue-950"
                            html={rosterDescription}
                        />
                    ) : (
                        <p className="whitespace-pre-line text-sm leading-relaxed text-blue-950">
                            {rosterDescription}
                        </p>
                    )}
                </aside>
            )}

            {itemsQuery.isLoadingError && <LoadFailed query={itemsQuery} />}

            {!itemsLoading && items?.length === 0 && (
                <div className="p-12 text-center bg-white border border-gray-200 rounded-xl">
                    <p className="text-gray-500">{emptyListMessage}</p>
                    {canEdit && (
                        <button
                            onClick={() => setIsCreating(true)}
                            className="text-primary font-bold hover:underline mt-2"
                        >
                            {__('Create one now', 'iarf-network')}
                        </button>
                    )}
                </div>
            )}

            {!itemsLoading && items && isDutyRoster && (
                <div className="space-y-4">
                    {items.map((item) => {
                        const dateInfo = formatEventDate(item.date, 'event', item.timezone);
                        const isManager = isSignedInMember(item.manager_id);
                        const primaryRole = activeContainer.role_fields?.[0] || 'Volunteer';
                        const isVolunteered = isSignedInMember(
                            item.participants?.[primaryRole]?.id,
                        );
                        const isTaken = !!item.participants?.[primaryRole]?.id;
                        const endInfo = item.end_date
                            ? formatEventDate(item.end_date, 'event', item.timezone)
                            : null;
                        let dateStr =
                            dateInfo?.dateObj.toLocaleDateString(displayLocale(), {
                                month: 'short',
                                day: 'numeric',
                                year: 'numeric',
                            }) || __('No date', 'iarf-network');
                        if (endInfo?.dateObj) {
                            const endStr = endInfo.dateObj.toLocaleDateString(displayLocale(), {
                                month: 'short',
                                day: 'numeric',
                                year: 'numeric',
                            });
                            if (dateStr !== endStr) dateStr = `${dateStr} - ${endStr}`;
                        }
                        return (
                            <div
                                key={item.id}
                                className="bg-white border border-gray-200 rounded-xl p-5 hover:shadow-md transition-all group relative flex flex-col md:flex-row justify-between items-start md:items-center gap-4"
                            >
                                <div>
                                    <h3 className="font-bold text-lg text-gray-800 flex items-center gap-2">
                                        <Icon name="calendar" className="text-gray-400" /> {dateStr}
                                    </h3>
                                    <div className="mt-3 flex gap-4 text-sm">
                                        {activeContainer.role_fields?.map((role) => (
                                            <div key={role} className="flex flex-col">
                                                <span className="text-[11px] text-gray-500 uppercase font-bold">
                                                    {role}
                                                </span>
                                                <span
                                                    className={`font-bold ${item.participants?.[role]?.name ? 'text-gray-800' : 'text-gray-500 italic'}`}
                                                >
                                                    {item.participants?.[role]?.name ||
                                                        __('Unassigned', 'iarf-network')}
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                <div className="flex gap-2 w-full md:w-auto">
                                    <button
                                        onClick={() =>
                                            volunteer(item.id, isVolunteered ? 'leave' : 'join')
                                        }
                                        disabled={
                                            (isTaken && !isVolunteered) ||
                                            volunteerMutation.isPending
                                        }
                                        className={`flex-1 md:flex-none px-6 py-2 rounded-lg font-bold text-sm transition-all ${isVolunteered ? 'bg-red-50 text-red-600 hover:bg-red-100' : isTaken ? 'bg-gray-100 text-gray-600 cursor-not-allowed' : 'bg-primary text-white hover:opacity-90'}`}
                                    >
                                        {isVolunteered
                                            ? _x(
                                                  'Withdraw',
                                                  'step down from a duty',
                                                  'iarf-network',
                                              )
                                            : isTaken
                                              ? __('Taken', 'iarf-network')
                                              : __('Volunteer', 'iarf-network')}
                                    </button>
                                    {(canAdmin || isManager) && (
                                        <div className="flex gap-1 ml-2">
                                            <button
                                                aria-label={sprintf(
                                                    /* translators: %s: the name of the item. */ __(
                                                        'Edit %s',
                                                        'iarf-network',
                                                    ),
                                                    item.name,
                                                )}
                                                onClick={() => setEditingItem(item)}
                                                className="w-10 h-10 flex items-center justify-center rounded-lg bg-gray-50 hover:bg-white text-gray-500 hover:text-primary shadow-sm border border-transparent hover:border-gray-200"
                                            >
                                                <Icon name="pen" />
                                            </button>
                                            <button
                                                aria-label={sprintf(
                                                    /* translators: %s: the name of the item. */ __(
                                                        'Delete %s',
                                                        'iarf-network',
                                                    ),
                                                    item.name,
                                                )}
                                                onClick={async () => {
                                                    if (
                                                        await confirmDialog({
                                                            message: __(
                                                                'Delete this item?',
                                                                'iarf-network',
                                                            ),
                                                            confirmLabel: __(
                                                                'Delete',
                                                                'iarf-network',
                                                            ),
                                                            tone: 'danger',
                                                        })
                                                    )
                                                        deleteMutation.mutate(item.id);
                                                }}
                                                className="w-10 h-10 flex items-center justify-center rounded-lg bg-gray-50 hover:bg-white text-gray-500 hover:text-red-500 shadow-sm border border-transparent hover:border-gray-200"
                                            >
                                                <Icon name="trash" />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {!itemsLoading && items && !isDutyRoster && (
                <ScheduleTimeline
                    items={items}
                    canEdit={canEdit}
                    canAdmin={canAdmin}
                    onEdit={(item) => setEditingItem(item)}
                    onDelete={(id) => deleteMutation.mutate(id)}
                    onEditCourse={(courseId) => openCourseMutation.mutate(courseId)}
                    courseColorMap={courseColorMap}
                />
            )}

            {showSettings && rosterMetadata && (
                <ContainerSettingsModal
                    container={activeContainer}
                    groupId={group.id}
                    description={rosterMetadata.description}
                    onClose={() => {
                        setShowSettings(false);
                        queryClient.invalidateQueries({ queryKey: ['group-containers', group.id] });
                        queryClient.invalidateQueries({
                            queryKey: ['roster-metadata', group.id, activeContainer.id],
                        });
                    }}
                />
            )}
            {showBlocks && (
                <GenerateBlocksModal
                    container={activeContainer}
                    onClose={() => setShowBlocks(false)}
                />
            )}
            {(isCreating || editingItem) && (
                <ItemModal
                    container={activeContainer}
                    item={editingItem}
                    onClose={() => {
                        setIsCreating(false);
                        setEditingItem(null);
                    }}
                />
            )}
        </div>
    );
}
