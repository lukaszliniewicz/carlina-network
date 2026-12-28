import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import api from '@/api/client';
import Icon from './Icon';
import { toDocumentHref } from '../navigation/networkNavPolicy';

interface TaskBoardActivityCardProps {
    groupId: number;
    groupSlug?: string;
}

interface BoardSummary {
    pending: number;
    in_progress: number;
    open: number;
    due_today: number;
    overdue: number;
}

interface BoardActivitySettings {
    feed_widget_enabled: boolean;
    preview_count: 3 | 5 | 8;
}

interface BoardEventChange {
    field?: string;
    from?: unknown;
    to?: unknown;
}

interface BoardEvent {
    id: number | string;
    board_name: string;
    task_id: number | string;
    actor_id?: number | string;
    actor_name?: string;
    event_type: string;
    task_name: string;
    task_status?: string | null;
    event_data?: {
        changes?: BoardEventChange[];
        comment?: string;
        from_board?: string;
        to_board?: string;
    };
    promote?: boolean;
    created_at?: string;
    current_board_name?: string | null;
    task_exists?: boolean;
}

interface BoardActivityResponse {
    board_name: string;
    summary: BoardSummary;
    events: BoardEvent[];
    settings: BoardActivitySettings;
}

const parseUtcDate = (value?: string | null) => {
    if (!value) return null;
    const normalized = /(?:Z|[+-]\d\d:\d\d)$/.test(value) ? value : `${value.replace(' ', 'T')}Z`;
    const date = new Date(normalized);
    return Number.isNaN(date.getTime()) ? null : date;
};

const formatDateTime = (value?: string | null) => {
    const date = parseUtcDate(value);
    if (!date) return '';
    return date.toLocaleString(displayLocale(), { dateStyle: 'medium', timeStyle: 'short' });
};

const fieldLabel = (field: string) =>
    ({
        status: __('Status', 'iarf-network'),
        deadline: __('Deadline', 'iarf-network'),
        deadline_days_after_start: __('Deadline rule', 'iarf-network'),
        project_id: __('Project', 'iarf-network'),
        category_id: __('Category', 'iarf-network'),
        priority: __('Priority', 'iarf-network'),
        start_date: __('Start date', 'iarf-network'),
        assignee_added: __('Assignee added', 'iarf-network'),
        assignee_removed: __('Assignee removed', 'iarf-network'),
        supervisor_added: __('Supervisor added', 'iarf-network'),
        supervisor_removed: __('Supervisor removed', 'iarf-network'),
        board_name: __('Board', 'iarf-network'),
        name: __('Task name', 'iarf-network'),
        description: __('Description', 'iarf-network'),
    })[field] || field.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

const valueLabel = (value: unknown) => {
    if (value === '' || value == null) return __('empty', 'iarf-network');
    if (Array.isArray(value)) return value.map(String).join(', ');
    return String(value);
};

const eventPresentation = (event: BoardEvent) => {
    const actor = event.actor_name || __('System', 'iarf-network');
    /* translators: %s: task identifier. */
    const name = event.task_name || sprintf(__('Task #%s', 'iarf-network'), String(event.task_id));
    switch (event.event_type) {
        case 'task_completed':
            return {
                icon: 'check-circle',
                /* translators: 1: member name, 2: task name. */
                text: sprintf(__('%1$s completed “%2$s”', 'iarf-network'), actor, name),
            };
        case 'task_reopened':
            return {
                icon: 'rotate-left',
                /* translators: 1: member name, 2: task name. */
                text: sprintf(__('%1$s reopened “%2$s”', 'iarf-network'), actor, name),
            };
        case 'task_started':
            return {
                icon: 'play-circle',
                /* translators: 1: member name, 2: task name. */
                text: sprintf(__('%1$s started “%2$s”', 'iarf-network'), actor, name),
            };
        case 'task_moved_in':
            return {
                icon: 'arrow-right',
                /* translators: 1: member name, 2: task name. */
                text: sprintf(__('%1$s moved “%2$s” into this board', 'iarf-network'), actor, name),
            };
        case 'task_moved_out':
            return {
                icon: 'arrow-right-from-bracket',
                /* translators: 1: member name, 2: task name. */
                text: sprintf(
                    __('%1$s moved “%2$s” out of this board', 'iarf-network'),
                    actor,
                    name,
                ),
            };
        case 'task_deleted':
            return {
                icon: 'trash',
                /* translators: 1: member name, 2: task name. */
                text: sprintf(__('%1$s deleted “%2$s”', 'iarf-network'), actor, name),
            };
        case 'task_updated':
            return {
                icon: 'pen',
                /* translators: 1: member name, 2: task name. */
                text: sprintf(__('%1$s updated “%2$s”', 'iarf-network'), actor, name),
            };
        case 'task_created':
        default:
            return {
                icon: 'plus-circle',
                /* translators: 1: member name, 2: task name. */
                text: sprintf(__('%1$s created “%2$s”', 'iarf-network'), actor, name),
            };
    }
};

function SummaryChip({
    icon,
    children,
    tone = 'neutral',
}: {
    icon: string;
    children: React.ReactNode;
    tone?: 'neutral' | 'warning' | 'danger';
}) {
    const classes =
        tone === 'danger'
            ? 'border-red-100 bg-red-50 text-red-700'
            : tone === 'warning'
              ? 'border-amber-100 bg-amber-50 text-amber-700'
              : 'border-gray-200 bg-gray-50 text-gray-600';
    return (
        <span
            className={`inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-xs font-semibold ${classes}`}
        >
            <Icon name={icon} className="text-[11px]" />
            {children}
        </span>
    );
}

export default function TaskBoardActivityCard({ groupId, groupSlug }: TaskBoardActivityCardProps) {
    const [historyOpen, setHistoryOpen] = useState(false);
    const appRoot = window.IARF_Settings?.app_root || '/network';
    const boardName = `group_${groupId}`;

    const boardQuery = useQuery<BoardActivityResponse>({
        queryKey: ['pandatask-board-activity', groupId, boardName],
        queryFn: () =>
            api
                .get<BoardActivityResponse>(`pandatask/v1/boards/${boardName}/activity`, {
                    params: { limit: 50 },
                })
                .then((response) => response.data),
        enabled: groupId > 0,
        staleTime: 30_000,
        retry: 1,
    });

    if (boardQuery.isLoading) {
        return (
            <div
                className="mt-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm"
                aria-busy="true"
            >
                <div className="h-4 w-24 animate-pulse rounded bg-gray-100" />
                <div className="mt-3 h-5 w-2/3 animate-pulse rounded bg-gray-100" />
            </div>
        );
    }

    const board = boardQuery.data;
    if (!board) {
        return (
            <div className="mt-3 rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm text-gray-500">
                {__('Task-board activity is unavailable.', 'iarf-network')}
            </div>
        );
    }

    const boardUrl = toDocumentHref(
        groupSlug ? `${appRoot}/groups/${encodeURIComponent(groupSlug)}/tasks` : appRoot,
    );
    const taskUrl = (event: BoardEvent) =>
        groupSlug && event.task_exists && event.current_board_name === board.board_name
            ? `${boardUrl}?open_task=${encodeURIComponent(String(event.task_id))}`
            : null;
    const previewCount = board.settings?.preview_count || 3;
    const previewEvents = board.events.slice(0, previewCount);
    const historyEvents = board.events;

    return (
        <section
            className="mt-3 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm transition-all hover:border-blue-200 hover:shadow-md"
            data-pandatask-board-card={groupId}
        >
            <div className="p-4 sm:p-5">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-primary">
                            <Icon name="clipboard-list" />
                            {__('Tasks', 'iarf-network')}
                        </div>
                        <div
                            role="heading"
                            aria-level={3}
                            className="mt-1 text-lg font-bold text-gray-900"
                        >
                            {__('Task board', 'iarf-network')}
                        </div>
                    </div>
                    <a
                        href={boardUrl}
                        className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-xs font-bold text-white shadow-sm transition-opacity hover:text-white hover:opacity-90"
                    >
                        {__('Open task board', 'iarf-network')}
                        <Icon name="arrow-right" className="text-[10px]" />
                    </a>
                </div>

                <div className="mt-3 flex flex-wrap gap-2">
                    <SummaryChip icon="clipboard-list">
                        {sprintf(
                            /* translators: %d: number of open tasks. */
                            _n('%d open', '%d open', board.summary.open, 'iarf-network'),
                            board.summary.open,
                        )}
                    </SummaryChip>
                    {board.summary.in_progress > 0 && (
                        <SummaryChip icon="play-circle">
                            {sprintf(
                                /* translators: %d: number of tasks in progress. */
                                _n(
                                    '%d in progress',
                                    '%d in progress',
                                    board.summary.in_progress,
                                    'iarf-network',
                                ),
                                board.summary.in_progress,
                            )}
                        </SummaryChip>
                    )}
                    {board.summary.due_today > 0 && (
                        <SummaryChip icon="calendar-alt" tone="warning">
                            {sprintf(
                                /* translators: %d: number of tasks due today. */
                                _n(
                                    '%d due today',
                                    '%d due today',
                                    board.summary.due_today,
                                    'iarf-network',
                                ),
                                board.summary.due_today,
                            )}
                        </SummaryChip>
                    )}
                    {board.summary.overdue > 0 && (
                        <SummaryChip icon="exclamation-circle" tone="danger">
                            {sprintf(
                                /* translators: %d: number of overdue tasks. */
                                _n(
                                    '%d overdue',
                                    '%d overdue',
                                    board.summary.overdue,
                                    'iarf-network',
                                ),
                                board.summary.overdue,
                            )}
                        </SummaryChip>
                    )}
                </div>

                {previewEvents.length > 0 ? (
                    <div className="mt-4 divide-y divide-gray-100 rounded-lg border border-gray-100 bg-gray-50/60 px-3">
                        {previewEvents.map((event) => {
                            const presentation = eventPresentation(event);
                            const href = taskUrl(event);
                            const content = (
                                <>
                                    <Icon
                                        name={presentation.icon}
                                        className="mt-0.5 shrink-0 text-gray-400"
                                    />
                                    <span className="flex min-w-0 flex-1 flex-col gap-1 sm:flex-row sm:items-start sm:gap-3">
                                        {event.created_at && (
                                            <time className="shrink-0 text-xs text-gray-500 sm:order-last sm:ml-auto">
                                                {formatDateTime(event.created_at)}
                                            </time>
                                        )}
                                        <span className="min-w-0 flex-1 text-sm text-gray-700">
                                            {presentation.text}
                                        </span>
                                    </span>
                                </>
                            );
                            return href ? (
                                <a
                                    key={String(event.id)}
                                    href={href}
                                    className="flex items-start gap-2.5 py-2.5 hover:text-primary"
                                >
                                    {content}
                                </a>
                            ) : (
                                <div
                                    key={String(event.id)}
                                    className="flex items-start gap-2.5 py-2.5"
                                >
                                    {content}
                                </div>
                            );
                        })}
                    </div>
                ) : (
                    <p className="mt-4 text-sm text-gray-500">
                        {__('No task-board activity has been recorded yet.', 'iarf-network')}
                    </p>
                )}

                {historyEvents.length > previewEvents.length && (
                    <div className="mt-3 flex justify-end">
                        <button
                            type="button"
                            className="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs font-bold text-gray-600 transition-colors hover:border-blue-200 hover:text-primary"
                            onClick={() => setHistoryOpen((open) => !open)}
                            aria-expanded={historyOpen}
                            aria-controls={`pandatask-board-history-${groupId}`}
                        >
                            <Icon name="history" />
                            {__('Recent activity', 'iarf-network')}
                            <Icon
                                name={historyOpen ? 'chevron-up' : 'chevron-down'}
                                className="text-[10px]"
                            />
                        </button>
                    </div>
                )}
            </div>

            {historyOpen && (
                <div
                    id={`pandatask-board-history-${groupId}`}
                    className="border-t border-gray-100 bg-gray-50/70 px-4 py-3 sm:px-5"
                >
                    <ol className="m-0 max-h-96 list-none space-y-4 overflow-y-auto p-0 pr-1">
                        {historyEvents.map((event) => {
                            const presentation = eventPresentation(event);
                            const href = taskUrl(event);
                            const changes = Array.isArray(event.event_data?.changes)
                                ? event.event_data.changes
                                : [];
                            return (
                                <li
                                    key={String(event.id)}
                                    className="relative pl-6 text-xs text-gray-600"
                                >
                                    <span
                                        className="absolute left-0 top-0.5 flex h-4 w-4 items-center justify-center rounded-full bg-white ring-1 ring-gray-200"
                                        aria-hidden="true"
                                    >
                                        <Icon
                                            name={presentation.icon}
                                            className="text-[9px] text-gray-400"
                                        />
                                    </span>
                                    <div className="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-3">
                                        {href ? (
                                            <a
                                                href={href}
                                                className="font-semibold text-gray-700 hover:text-primary hover:underline"
                                            >
                                                {presentation.text}
                                            </a>
                                        ) : (
                                            <span className="font-semibold text-gray-700">
                                                {presentation.text}
                                            </span>
                                        )}
                                        {event.created_at && (
                                            <time className="order-first shrink-0 font-normal text-gray-500 sm:order-last">
                                                {formatDateTime(event.created_at)}
                                            </time>
                                        )}
                                    </div>
                                    {changes.length > 0 && (
                                        <ul className="mt-1 space-y-0.5 text-gray-500">
                                            {changes.slice(0, 6).map((change) => {
                                                const field = String(change.field || 'change');
                                                const changeKey = `${field}:${valueLabel(change.from)}:${valueLabel(change.to)}`;
                                                if (field === 'description')
                                                    return (
                                                        <li key={changeKey}>
                                                            {__(
                                                                'Description updated',
                                                                'iarf-network',
                                                            )}
                                                        </li>
                                                    );
                                                return (
                                                    <li key={changeKey}>
                                                        {fieldLabel(field)}:{' '}
                                                        {valueLabel(change.from)} →{' '}
                                                        {valueLabel(change.to)}
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    )}
                                    {event.event_data?.comment && (
                                        <p className="mt-1 italic text-gray-500">
                                            {event.event_data.comment}
                                        </p>
                                    )}
                                </li>
                            );
                        })}
                    </ol>
                </div>
            )}
        </section>
    );
}
