import { useState, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useParams, useSearchParams } from 'react-router';
import { getGuestRosterItem, getRosterByShareToken, getRosterItems } from '@/api';
import { Button, LoadFailed } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import {
    GuestContactModal,
    GuestProposalModal,
} from '@/features/groups/components/roster/GuestRosterDialogs';
import { ScheduleTimeline } from '@/features/groups/components/roster/ScheduleTimeline';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { courseColorMapFor } from '@/features/groups/components/roster/rosterModels';

/** The public page of a roster: what is planned, and what a guest may propose or ask. */
export default function GuestRosterPage() {
    const { token = '' } = useParams();
    const [searchParams] = useSearchParams();
    const editItemId = Number(searchParams.get('edit_item') ?? 0);
    const editToken = searchParams.get('token') ?? '';
    const queryClient = useQueryClient();
    const [proposing, setProposing] = useState(false);
    const [contacting, setContacting] = useState(false);
    const [editClosed, setEditClosed] = useState(false);

    const shareQuery = useQuery({
        queryKey: ['guest-roster', token],
        queryFn: () => getRosterByShareToken(token),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        retry: false,
    });
    const container = shareQuery.data;
    const rosterId = container?.id ?? 0;

    const itemsQuery = useQuery({
        queryKey: ['guest-roster-items', rosterId, token],
        queryFn: () => getRosterItems(rosterId, 'upcoming', { token }),
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        enabled: rosterId > 0,
    });

    const editQuery = useQuery({
        queryKey: ['guest-roster-item', editItemId, editToken, token],
        queryFn: () => getGuestRosterItem(editItemId, { token, itemToken: editToken }),
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.short,
        enabled: rosterId > 0 && editItemId > 0 && editToken !== '',
        retry: false,
    });

    if (shareQuery.isLoadingError) {
        return (
            <main className="mx-auto w-full max-w-3xl px-4 py-16">
                <LoadFailed
                    query={shareQuery}
                    refused={__(
                        'This link is not valid, or the roster is no longer shared.',
                        'iarf-network',
                    )}
                />
            </main>
        );
    }

    if (!container) {
        return (
            <main className="px-4 py-16 text-center text-gray-500">
                {__('Loading…', 'iarf-network')}
            </main>
        );
    }

    const editing =
        editQuery.data && !editClosed
            ? { item: editQuery.data, access: { token, itemToken: editToken } }
            : undefined;

    const refreshItems = () =>
        queryClient.invalidateQueries({ queryKey: ['guest-roster-items', container.id] });

    const renderItems = (): ReactNode => {
        if (itemsQuery.isLoadingError) return <LoadFailed query={itemsQuery} />;
        const items = itemsQuery.data;
        if (!items) return null;
        if (items.length === 0) {
            return (
                <p className="py-10 text-center text-gray-500">
                    {sprintf(
                        __('No upcoming %s found.', 'iarf-network'),
                        container.item_name_plural,
                    )}
                </p>
            );
        }
        return (
            <ScheduleTimeline
                items={items}
                canEdit={false}
                canAdmin={false}
                onEdit={() => undefined}
                onDelete={() => undefined}
                onEditCourse={() => undefined}
                courseColorMap={courseColorMapFor(items)}
            />
        );
    };

    return (
        <main className="animate-fade-in mx-auto w-full max-w-5xl px-4 pb-12 pt-8 sm:px-6">
            <h1 className="font-heading text-2xl font-bold text-primary">{container.name}</h1>
            {container.group_name && (
                <p className="mt-1 text-sm text-gray-600">{container.group_name}</p>
            )}

            {editQuery.isLoadingError && (
                <p role="alert" className="mt-4 text-sm text-gray-700">
                    {__('This link can no longer change the proposal.', 'iarf-network')}
                </p>
            )}

            <div className="mt-6">{renderItems()}</div>

            <div className="mt-8 flex flex-wrap items-center gap-3">
                {container.guest_role_map && (
                    <Button variant="primary" onClick={() => setProposing(true)}>
                        {sprintf(
                            /* translators: %s: the schedule's word for one item, e.g. Session. */
                            __('Propose %s', 'iarf-network'),
                            container.item_name_singular,
                        )}
                    </Button>
                )}
                <Button variant="ghost" onClick={() => setContacting(true)}>
                    {__('Write to the organisers', 'iarf-network')}
                </Button>
            </div>

            {proposing && (
                <GuestProposalModal
                    container={container}
                    token={token}
                    onClose={() => setProposing(false)}
                />
            )}
            {editing && (
                <GuestProposalModal
                    container={container}
                    token={token}
                    editing={editing}
                    onClose={() => {
                        setEditClosed(true);
                        void refreshItems();
                    }}
                />
            )}
            {contacting && (
                <GuestContactModal
                    container={container}
                    token={token}
                    onClose={() => setContacting(false)}
                />
            )}
        </main>
    );
}
