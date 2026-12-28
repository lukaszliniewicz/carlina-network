import { useId, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router';
import { decideReport, getReports, type ReportCase } from '@/api/reports';
import Avatar from '@/shared/components/Avatar';
import { Button, Dialog, Heading, TextAreaField } from '@/shared/components/ui';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { confirmDialog, toast } from '@/shared/feedback';
import { displayLocale } from '@/shared/i18n/locale';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { reasonLabel } from './reasons';

const settings = window.IARF_Settings;
const ROOT = settings?.app_root || '/network';
const SHORTEST_MESSAGE = 3;

const when = (value: string) =>
    new Date(value).toLocaleString(displayLocale(), {
        dateStyle: 'medium',
        timeStyle: 'short',
    });

/** What the case is about. Whole sentences, because "by somebody" changes the words around it in many languages. */
const title = ({ type, author }: ReportCase): string => {
    const name = author?.name;
    if (type === 'member') return name || __('A former member', 'iarf-network');
    if (type === 'reply')
        return name
            ? /* translators: %1$s is the author. */ sprintf(
                  __('Reply by %1$s', 'iarf-network'),
                  name,
              )
            : __('Reply by a former member', 'iarf-network');
    if (type === 'message')
        return name
            ? /* translators: %1$s is the author. */ sprintf(
                  __('Private message by %1$s', 'iarf-network'),
                  name,
              )
            : __('Private message by a former member', 'iarf-network');
    return name
        ? /* translators: %1$s is the author. */ sprintf(__('Post by %1$s', 'iarf-network'), name)
        : __('Post by a former member', 'iarf-network');
};

const REMOVE: Record<ReportCase['type'], () => string> = {
    post: () => __('Remove this post', 'iarf-network'),
    reply: () => __('Remove this reply', 'iarf-network'),
    message: () => __('Remove this message', 'iarf-network'),
    member: () => '',
};

const outcome = ({ state, closed_by, closed_at }: ReportCase): string => {
    const date = closed_at ? when(closed_at) : '';
    if (state === 'gone')
        return sprintf(
            /* translators: %1$s is a date and time. */
            __('No longer there since %1$s', 'iarf-network'),
            date,
        );
    const name = closed_by?.name;
    if (state === 'removed')
        return name
            ? sprintf(
                  /* translators: %1$s is the name of whoever removed it, %2$s is a date and time. */
                  __('Removed by %1$s on %2$s', 'iarf-network'),
                  name,
                  date,
              )
            : sprintf(
                  /* translators: %1$s is a date and time. */
                  __('Removed on %1$s', 'iarf-network'),
                  date,
              );
    return name
        ? sprintf(
              /* translators: %1$s is the name of whoever decided, %2$s is a date and time. */
              __('Left as it is by %1$s on %2$s', 'iarf-network'),
              name,
              date,
          )
        : sprintf(
              /* translators: %1$s is a date and time. */
              __('Left as it is on %1$s', 'iarf-network'),
              date,
          );
};

const latest = ({ reports }: ReportCase) => Math.max(...reports.map(({ id }) => id));

/**
 * Removing asks what the author should be told. The case keeps the message, so it is still there after a refusal
 * that asks to read a new report first.
 */
function RemoveDialog({
    item,
    message,
    setMessage,
    onClose,
}: {
    item: ReportCase;
    message: string;
    setMessage: (message: string) => void;
    onClose: () => void;
}) {
    const messageId = useId();
    const queryClient = useQueryClient();
    const [notify, setNotify] = useState(true);
    const remove = useMutation({
        mutationFn: () =>
            decideReport(item.id, {
                decision: 'remove',
                latest: latest(item),
                notify,
                message: notify ? message.trim() : '',
            }),
        onSuccess: (result) => {
            onClose();
            if (notify && !result.email_sent)
                toast.warning(
                    __('Removed, but the e-mail to the author could not be sent.', 'iarf-network'),
                );
            else toast.success(__('Removed.', 'iarf-network'));
            void queryClient.invalidateQueries({
                predicate: ({ queryKey }) => /activity|thread|topic/.test(String(queryKey[0])),
            });
        },
        // The case has changed or is gone, and this dialog may go with it: say why where it stays readable.
        onError: (error) => {
            if (![404, 409].includes(getApiErrorStatus(error) ?? 0)) return;
            onClose();
            toast.error(
                getApiErrorMessage(
                    error,
                    __('It could not be removed. Please try again.', 'iarf-network'),
                ),
            );
        },
        // Somebody else may have decided meanwhile, so the list is read again either way.
        onSettled: () => queryClient.invalidateQueries({ queryKey: ['reports'] }),
    });
    return (
        <Dialog
            title={`${REMOVE[item.type]()}?`}
            description={
                item.type === 'post'
                    ? __('The post and all its replies are deleted for good.', 'iarf-network')
                    : item.type === 'reply'
                      ? __('The reply and the replies to it are deleted for good.', 'iarf-network')
                      : __('The message is deleted for good, for everybody.', 'iarf-network')
            }
            onClose={() => {
                if (!remove.isPending) onClose();
            }}
            onSubmit={() => remove.mutate()}
            submitLabel={
                remove.isPending ? __('Removing…', 'iarf-network') : __('Remove', 'iarf-network')
            }
            submitDisabled={
                remove.isPending || (notify && message.trim().length < SHORTEST_MESSAGE)
            }
        >
            <div className="space-y-4">
                {remove.isError && (
                    <p role="alert" className="m-0 text-sm font-semibold text-red-700">
                        {getApiErrorMessage(
                            remove.error,
                            __('It could not be removed. Please try again.', 'iarf-network'),
                        )}
                    </p>
                )}
                <label className="flex items-start gap-3 text-sm font-medium text-gray-900">
                    <input
                        type="checkbox"
                        checked={notify}
                        onChange={(event) => setNotify(event.target.checked)}
                        className="m-0 mt-0.5 h-4 w-4 shrink-0 accent-primary"
                    />
                    <span>{__('Tell the author by e-mail', 'iarf-network')}</span>
                </label>
                {notify && (
                    <div>
                        <label
                            htmlFor={messageId}
                            className="mb-1 block text-sm font-medium text-gray-900"
                        >
                            {__('Why it was removed', 'iarf-network')}
                        </label>
                        <TextAreaField
                            id={messageId}
                            data-autofocus
                            required
                            rows={4}
                            maxLength={1000}
                            value={message}
                            onChange={(event) => setMessage(event.target.value)}
                        />
                        <p className="mb-0 mt-1 text-xs text-gray-600">
                            {__(
                                'The author reads this. They are not told that somebody reported it, or who removed it.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                )}
            </div>
        </Dialog>
    );
}

function Case({ item }: { item: ReportCase }) {
    const headingId = useId();
    const queryClient = useQueryClient();
    const [removing, setRemoving] = useState(false);
    const [message, setMessage] = useState('');
    const dismiss = useMutation({
        mutationFn: () =>
            decideReport(item.id, {
                decision: 'dismiss',
                latest: latest(item),
                notify: false,
                message: '',
            }),
        onSuccess: () => toast.success(__('Report closed.', 'iarf-network')),
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The decision could not be saved. Please try again.', 'iarf-network'),
                ),
            ),
        onSettled: () => queryClient.invalidateQueries({ queryKey: ['reports'] }),
    });
    const leave = async () => {
        const sure = await confirmDialog({
            title:
                item.type === 'member'
                    ? __('Close this report?', 'iarf-network')
                    : __('Leave it as it is?', 'iarf-network'),
            message: __(
                'The report moves to the closed ones. Nobody is told about your decision.',
                'iarf-network',
            ),
            confirmLabel: __('Close the report', 'iarf-network'),
        });
        if (sure) dismiss.mutate();
    };
    const open = item.state === 'open';
    const urgent = open && item.reports.some(({ reason }) => reason === 'danger');

    return (
        <li
            aria-labelledby={headingId}
            className={`space-y-4 rounded-xl border bg-white p-4 sm:p-5 ${urgent ? 'border-red-300' : 'border-gray-200'}`}
        >
            <div className="flex items-start gap-3">
                {item.author && (
                    <Avatar url={item.author.avatar} userId={item.author.id} size="md" alt="" />
                )}
                <div className="min-w-0">
                    <Heading as="h2" size="card" id={headingId} className="break-words">
                        {title(item)}
                    </Heading>
                    {(item.group || item.context) && (
                        <p className="m-0 break-words text-sm text-gray-600">
                            {[item.group?.name, item.context].filter(Boolean).join(' · ')}
                        </p>
                    )}
                </div>
            </div>

            {item.words && (
                <blockquote className="m-0 max-h-72 overflow-y-auto whitespace-pre-line break-words rounded-lg bg-gray-50 p-4 text-base text-gray-900">
                    {item.words}
                </blockquote>
            )}
            {open && item.changed && (
                <p className="m-0 text-sm text-gray-600">
                    {__('The author has changed it since it was reported.', 'iarf-network')}
                </p>
            )}

            <ul className="m-0 list-none space-y-3 p-0">
                {item.reports.map((report) => (
                    <li key={report.id} className="text-sm text-gray-700">
                        <p className="m-0 font-semibold text-gray-900">
                            {reasonLabel(report.reason)}
                        </p>
                        {report.note && (
                            <p className="m-0 whitespace-pre-line break-words">{report.note}</p>
                        )}
                        <p className="m-0 text-gray-600">
                            {report.reporter
                                ? sprintf(
                                      /* translators: %1$s is the member who reported it, %2$s is a date and time. */
                                      __('Reported by %1$s on %2$s', 'iarf-network'),
                                      report.reporter.name,
                                      when(report.at),
                                  )
                                : sprintf(
                                      /* translators: %1$s is a date and time. */
                                      __('Reported on %1$s', 'iarf-network'),
                                      when(report.at),
                                  )}
                        </p>
                    </li>
                ))}
            </ul>

            {!open && <p className="m-0 text-sm font-semibold text-gray-900">{outcome(item)}</p>}

            <div className="flex flex-wrap items-center gap-2">
                {open && (
                    <>
                        {item.can_remove && (
                            <Button
                                variant="danger"
                                disabled={dismiss.isPending}
                                label={REMOVE[item.type]()}
                                onClick={() => setRemoving(true)}
                            />
                        )}
                        <Button
                            disabled={dismiss.isPending}
                            label={
                                item.type === 'member'
                                    ? __('Close the report', 'iarf-network')
                                    : __('Leave it', 'iarf-network')
                            }
                            onClick={() => void leave()}
                        />
                    </>
                )}
                {item.file && (
                    <a
                        href={item.file}
                        target="_blank"
                        rel="noreferrer"
                        className="iarf-ui-button iarf-ui-button--ghost iarf-ui-button--md"
                    >
                        {__('Open the file', 'iarf-network')}
                    </a>
                )}
                {item.link && (
                    <Link
                        to={item.link}
                        className="iarf-ui-button iarf-ui-button--ghost iarf-ui-button--md"
                    >
                        {item.type === 'member'
                            ? __('Open the profile', 'iarf-network')
                            : __('See it in place', 'iarf-network')}
                    </Link>
                )}
                {settings?.is_site_admin && item.author && (
                    <Link
                        to={`${ROOT}/admin/users?account=${item.author.id}`}
                        className="iarf-ui-button iarf-ui-button--ghost iarf-ui-button--md"
                    >
                        {__('Open the account', 'iarf-network')}
                    </Link>
                )}
            </div>
            {removing && (
                <RemoveDialog
                    item={item}
                    message={message}
                    setMessage={setMessage}
                    onClose={() => setRemoving(false)}
                />
            )}
        </li>
    );
}

/** What members have reported, for the people who look after a group or the whole site. */
export default function ReportsPage() {
    const [state, setState] = useState<'open' | 'closed'>('open');
    const [page, setPage] = useState(1);
    const list = useQuery({
        queryKey: ['reports', state, page],
        queryFn: ({ signal }) => getReports({ state, page }, signal),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
    const pages = Math.max(1, list.data?.total_pages ?? 1);
    // The last case of the last page may have just been decided.
    if (list.data && page > pages) setPage(pages);
    const items = list.data?.items ?? [];

    return (
        <div className="mx-auto max-w-3xl space-y-6 py-6">
            <header>
                <Heading as="h1" size="page" className="text-primary">
                    {__('Reports', 'iarf-network')}
                </Heading>
                <p className="mt-2 text-gray-600">
                    {settings?.is_site_admin
                        ? __(
                              'What members have reported, anywhere on this site. The text is a copy from the moment it was reported.',
                              'iarf-network',
                          )
                        : __(
                              'What members have reported in the groups you look after. The text is a copy from the moment it was reported.',
                              'iarf-network',
                          )}
                </p>
            </header>
            <div className="flex flex-wrap gap-2">
                {(['open', 'closed'] as const).map((value) => (
                    <Button
                        key={value}
                        variant={state === value ? 'selected' : 'default'}
                        aria-pressed={state === value}
                        onClick={() => {
                            setState(value);
                            setPage(1);
                        }}
                        label={
                            value === 'open'
                                ? _x('Open', 'reports waiting for a decision', 'iarf-network')
                                : _x('Closed', 'reports that were decided', 'iarf-network')
                        }
                        count={value === 'open' ? list.data?.open_count || undefined : undefined}
                    />
                ))}
            </div>
            {list.isLoadingError ? (
                <LoadFailed query={list} />
            ) : list.isPending ? (
                <p role="status" className="text-gray-600">
                    {__('Loading reports…', 'iarf-network')}
                </p>
            ) : items.length === 0 ? (
                <p className="text-gray-600">
                    {state === 'open'
                        ? __('Nothing is waiting for you.', 'iarf-network')
                        : __(
                              'No report was closed in the last six months. Older ones are deleted.',
                              'iarf-network',
                          )}
                </p>
            ) : (
                <ul className="m-0 list-none space-y-4 p-0">
                    {items.map((item) => (
                        <Case key={item.id} item={item} />
                    ))}
                </ul>
            )}
            {pages > 1 && (
                <div className="flex items-center justify-between gap-2">
                    <Button
                        icon="chevron-left"
                        iconOnly
                        disabled={page <= 1 || list.isFetching}
                        aria-label={__('Previous page', 'iarf-network')}
                        onClick={() => setPage(page - 1)}
                    />
                    <span className="text-sm text-gray-600">
                        {sprintf(
                            /* translators: %1$s is the current page, %2$s is the total number of pages. */
                            __('Page %1$s of %2$s', 'iarf-network'),
                            page,
                            pages,
                        )}
                    </span>
                    <Button
                        icon="chevron-right"
                        iconOnly
                        disabled={page >= pages || list.isFetching}
                        aria-label={__('Next page', 'iarf-network')}
                        onClick={() => setPage(page + 1)}
                    />
                </div>
            )}
        </div>
    );
}
