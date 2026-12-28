import { useId, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { decideSignUp, getSignUp, getSignUps, type SignUp } from '@/api/signUps';
import Icon from '@/shared/components/Icon';
import { Button, Heading } from '@/shared/components/ui';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { confirmDialog, toast } from '@/shared/feedback';
import { displayLocale, formatList } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { hasProfileValue } from '../components/profileValue';
import ReviewedFields from '../components/ReviewedFields';

/** WordPress keeps the time of a sign-up in UTC, without saying so. */
const signedUpOn = (registered: string) =>
    new Date(`${registered.replace(' ', 'T')}Z`).toLocaleDateString(displayLocale(), {
        dateStyle: 'medium',
    });

/** The answers of one person, and the decision under them. */
function Review({ person, decided }: { person: SignUp; decided: () => void }) {
    const queryClient = useQueryClient();
    const [asking, setAsking] = useState(false);
    const detail = useQuery({
        queryKey: ['sign-up', person.id],
        queryFn: ({ signal }) => getSignUp(person.id, signal),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
    const decide = useMutation({
        mutationFn: (decision: 'approve' | 'reject') => decideSignUp(person.id, decision),
        onSuccess: (result, decision) => {
            decided();
            if (decision === 'reject')
                toast.success(__('Sign-up rejected and deleted.', 'iarf-network'));
            else if (result.email_sent === false)
                toast.warning(
                    __(
                        'Approved, but the welcome e-mail has not gone out. Please tell an administrator.',
                        'iarf-network',
                    ),
                );
            else toast.success(__('Approved. The welcome e-mail is on its way.', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The decision could not be saved. Please try again.', 'iarf-network'),
                ),
            ),
        // Somebody else may have decided meanwhile, so the list is read again either way.
        onSettled: () => queryClient.invalidateQueries({ queryKey: ['sign-ups'] }),
    });

    const ask = async (decision: 'approve' | 'reject') => {
        setAsking(true);
        try {
            const sure =
                decision === 'reject'
                    ? await confirmDialog({
                          title: __('Reject and delete this sign-up?', 'iarf-network'),
                          message: sprintf(
                              /* translators: %s: name of a person. */
                              __(
                                  'The account of %s and everything they filled in are deleted. This cannot be undone, and no e-mail is sent.',
                                  'iarf-network',
                              ),
                              person.name,
                          ),
                          confirmLabel: __('Reject and delete', 'iarf-network'),
                          tone: 'danger',
                      })
                    : person.address_state !== 'unconfirmed' ||
                      (await confirmDialog({
                          title: __('Approve without a confirmed address?', 'iarf-network'),
                          message: sprintf(
                              __(
                                  "%1$s's e-mail address has not been confirmed yet. Approving the account also confirms the address.",
                                  'iarf-network',
                              ),
                              person.name,
                          ),
                          confirmLabel: __('Approve account', 'iarf-network'),
                      }));
            if (sure) decide.mutate(decision);
        } finally {
            setAsking(false);
        }
    };

    if (detail.isLoadingError)
        return (
            <LoadFailed
                query={detail}
                message={__('The answers could not be loaded.', 'iarf-network')}
                refused={__('This person is no longer waiting.', 'iarf-network')}
            />
        );
    if (!detail.data)
        return (
            <p role="status" className="px-4 pb-5 text-sm text-gray-600 sm:px-5">
                {__('Loading the answers…', 'iarf-network')}
            </p>
        );

    const groups = detail.data.xprofile_groups.filter((group) =>
        group.fields.some(hasProfileValue),
    );
    const allFields = detail.data.xprofile_groups.flatMap((group) => group.fields);
    const busy = asking || decide.isPending;
    return (
        <div className="space-y-6 px-4 pt-3 pb-5 sm:px-5">
            {groups.map((group) => (
                <section key={group.id} aria-label={group.name}>
                    <Heading as="h3" size="card" className="mb-3">
                        {group.name}
                    </Heading>
                    <ReviewedFields fields={group.fields} allFields={allFields} />
                </section>
            ))}
            {groups.length === 0 && (
                <p className="text-sm text-gray-600">
                    {__('There are no answers other members may see.', 'iarf-network')}
                </p>
            )}
            {detail.data.kept_private.length > 0 && (
                <p className="text-sm text-gray-600">
                    <Icon name="lock" className="me-1.5" />
                    {sprintf(
                        /* translators: %s: names of profile fields. */
                        __(
                            'Answered, but not shown to you: %s. An administrator can read these answers.',
                            'iarf-network',
                        ),
                        formatList(detail.data.kept_private),
                    )}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <Button
                    variant="primary"
                    icon="check"
                    disabled={busy}
                    label={__('Approve', 'iarf-network')}
                    onClick={() => void ask('approve')}
                />
                <Button
                    variant="danger"
                    disabled={busy}
                    label={__('Reject and delete', 'iarf-network')}
                    onClick={() => void ask('reject')}
                />
            </div>
        </div>
    );
}

function Person({
    person,
    open,
    toggle,
    decided,
}: {
    person: SignUp;
    open: boolean;
    toggle: () => void;
    decided: () => void;
}) {
    const panelId = useId();
    return (
        <li>
            <h2 className="m-0">
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={open ? panelId : undefined}
                    onClick={toggle}
                    className="flex w-full items-center gap-3 p-4 text-start hover:bg-gray-50 focus-visible:outline-primary sm:px-5"
                >
                    <span className="min-w-0 flex-1">
                        <span className="block break-words text-base font-semibold text-gray-900">
                            {person.name}
                        </span>
                        <span className="block break-all text-sm font-normal text-gray-600">
                            {person.email}
                        </span>
                        {person.address_state === 'unconfirmed' && (
                            <span className="block text-sm font-normal text-amber-800">
                                {__('Address not confirmed yet', 'iarf-network')}
                            </span>
                        )}
                    </span>
                    <span className="shrink-0 text-sm font-normal text-gray-600">
                        {signedUpOn(person.registered)}
                    </span>
                    <Icon
                        name={open ? 'chevron-up' : 'chevron-down'}
                        className="shrink-0 text-xs text-gray-500"
                    />
                </button>
            </h2>
            {open && (
                <div id={panelId}>
                    <Review person={person} decided={decided} />
                </div>
            )}
        </li>
    );
}

/** Where a member named by an administrator decides who joins. */
export default function SignUps() {
    const [page, setPage] = useState(1);
    const [openId, setOpenId] = useState<number | null>(null);
    const list = useQuery({
        queryKey: ['sign-ups', page],
        queryFn: ({ signal }) => getSignUps(page, signal),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
    const people = list.data?.people ?? [];
    const pages = list.data?.total_pages ?? 1;
    const turn = (to: number) => {
        setPage(to);
        setOpenId(null);
    };
    const decided = () => {
        setOpenId(null);
        if (people.length === 1 && page > 1) setPage(page - 1);
    };

    return (
        <div className="mx-auto max-w-3xl space-y-6 py-6">
            <header>
                <Heading as="h1" size="page" className="text-primary">
                    {__('Sign-ups', 'iarf-network')}
                </Heading>
                <p className="mt-2 text-gray-600">
                    {__('People who would like to join, the longest wait first.', 'iarf-network')}
                </p>
            </header>
            {list.isLoadingError ? (
                <LoadFailed query={list} />
            ) : list.isPending ? (
                <p role="status" className="text-gray-600">
                    {__('Loading sign-ups…', 'iarf-network')}
                </p>
            ) : people.length === 0 ? (
                <p className="text-gray-600">{__('Nobody is waiting.', 'iarf-network')}</p>
            ) : (
                <ul className="m-0 list-none divide-y divide-gray-200 rounded-xl border border-gray-200 bg-white p-0">
                    {people.map((person) => (
                        <Person
                            key={person.id}
                            person={person}
                            open={openId === person.id}
                            toggle={() => setOpenId(openId === person.id ? null : person.id)}
                            decided={decided}
                        />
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
                        onClick={() => turn(page - 1)}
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
                        onClick={() => turn(page + 1)}
                    />
                </div>
            )}
        </div>
    );
}
