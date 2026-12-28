import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api from '@/api';
import Heading from '@/shared/components/ui/Heading';
import { toast } from '@/shared/feedback';
import { formatDateTime } from '@/shared/i18n';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import type { PrivacyRequest, PrivacyStatusResponse } from './memberModels';
import './settings.css';

type PrivacyAction = 'export' | 'erase';

interface PrivacyRequestAnswer {
    created: boolean;
    /** False when an open request was found: nothing new went out. */
    sent: boolean;
    request: PrivacyRequest;
}

const actionOf = (actionName: string): PrivacyAction =>
    actionName === 'remove_personal_data' ? 'erase' : 'export';

/** A request's state in words a member can act on. The WordPress codes stay on the server. */
function requestStateLabel(status: string): string {
    switch (status) {
        case 'request-pending':
            return __('Waiting for you to confirm by email', 'iarf-network');
        case 'request-confirmed':
            return __('Confirmed, waiting for an administrator', 'iarf-network');
        case 'request-completed':
            return __('Completed', 'iarf-network');
        case 'request-failed':
            return __('Could not be completed', 'iarf-network');
        default:
            return '';
    }
}

/** What a member is told about an earlier request that is still open. */
function openRequestNotice(status: string): string {
    return status === 'request-confirmed'
        ? __(
              'You already confirmed this request, and an administrator will handle it.',
              'iarf-network',
          )
        : __(
              'Your earlier request is still waiting for you to confirm it by email. If that email did not arrive, send it again from the list below.',
              'iarf-network',
          );
}

/** The server keeps times in GMT without saying so. */
const requestDate = (gmt: string) =>
    formatDateTime(new Date(`${gmt.replace(' ', 'T')}Z`), { dateStyle: 'medium' });

/** Copy and erasure requests. Shown in Settings and, for accounts awaiting approval, on its own. */
export function PrivacyDataSection() {
    const queryClient = useQueryClient();
    const [confirmErase, setConfirmErase] = useState(false);

    const privacyQuery = useQuery({
        queryKey: ['privacy-status'],
        queryFn: () =>
            api
                .get<PrivacyStatusResponse>('iarf/v1/privacy/status')
                .then((response) => response.data),
        staleTime: 30_000,
    });
    const privacyPolicyUrl = privacyQuery.data?.privacy_policy_url;

    const requestMutation = useMutation({
        mutationFn: ({ action, resend = false }: { action: PrivacyAction; resend?: boolean }) =>
            api
                .post<PrivacyRequestAnswer>('iarf/v1/privacy/requests', { action, resend })
                .then((response) => response.data),
        onSuccess: ({ sent, request }, { action }) => {
            queryClient.invalidateQueries({ queryKey: ['privacy-status'] });
            setConfirmErase(false);
            if (!sent) {
                toast.info(openRequestNotice(request.status));
                return;
            }
            toast.success(
                action === 'export'
                    ? __(
                          'Check your email to confirm your request for a copy of your data.',
                          'iarf-network',
                      )
                    : __(
                          'Check your email to confirm your request to erase your data.',
                          'iarf-network',
                      ),
            );
        },
        onError: () =>
            toast.error(__('Your request could not be sent. Please try again.', 'iarf-network')),
    });

    const privacyRequests = Array.isArray(privacyQuery.data?.requests)
        ? privacyQuery.data.requests
        : [];

    return (
        <section aria-labelledby="privacy-data-title" className="iarf-settings-section">
            <div className="iarf-notify-section-head">
                <Heading as="h3" size="subsection" weight="bold" id="privacy-data-title">
                    {__('Your personal data', 'iarf-network')}
                </Heading>
                <p>
                    {sprintf(
                        /* translators: %s: short name of the organisation. */
                        __(
                            'Ask for a copy of your personal data, or ask the %s to erase it. We first email you a link to confirm the request. Erasing takes your name off the site, and your posts and replies stay without it.',
                            'iarf-network',
                        ),
                        networkShortName(),
                    )}
                </p>
            </div>
            <div className="iarf-notify-card iarf-settings-card">
                {privacyPolicyUrl && (
                    <p>
                        <a href={privacyPolicyUrl}>
                            {__('Read the privacy policy', 'iarf-network')}
                        </a>
                    </p>
                )}
                {privacyQuery.isLoading && (
                    <p className="iarf-notify-hint" role="status">
                        {__('Loading your recent requests…', 'iarf-network')}
                    </p>
                )}
                {privacyQuery.isError && (
                    <p className="iarf-settings-alert" role="alert">
                        {__(
                            'Your recent requests could not be loaded. You can still make a new one.',
                            'iarf-network',
                        )}
                    </p>
                )}
                <div className="iarf-settings-actions">
                    <button
                        type="button"
                        className="iarf-settings-button"
                        disabled={requestMutation.isPending}
                        onClick={() => requestMutation.mutate({ action: 'export' })}
                    >
                        {__('Get a copy of my data', 'iarf-network')}
                    </button>
                    {!confirmErase && (
                        <button
                            type="button"
                            className="iarf-settings-button iarf-settings-button--danger"
                            onClick={() => setConfirmErase(true)}
                        >
                            {__('Ask to erase my data', 'iarf-network')}
                        </button>
                    )}
                </div>
                {confirmErase && (
                    <div className="iarf-settings-confirm" role="alert">
                        <p>
                            {__(
                                'Erasing removes your name, profile details, friendships, notifications, the discussions you follow, bookmarks, private messages, course progress and answers, and the private files you sent that nothing else shows. Your posts and replies stay without your name. Your group memberships end, though a group keeps its last admin. Your certificates stay valid without your name. Your sign-in and email address stay until your account is deleted.',
                                'iarf-network',
                            )}
                        </p>
                        <p>
                            {__(
                                'Nothing is erased straight away. We first email you a link to confirm, and an administrator then handles the request.',
                                'iarf-network',
                            )}
                        </p>
                        <div className="iarf-settings-actions">
                            <button
                                type="button"
                                className="iarf-settings-button iarf-settings-button--danger-solid"
                                disabled={requestMutation.isPending}
                                onClick={() => requestMutation.mutate({ action: 'erase' })}
                            >
                                {__('Send confirmation email', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                className="iarf-settings-button"
                                onClick={() => setConfirmErase(false)}
                            >
                                {__('Cancel', 'iarf-network')}
                            </button>
                        </div>
                    </div>
                )}
                {privacyRequests.length > 0 && (
                    <div className="iarf-settings-requests">
                        <Heading as="h4" size="body" weight="bold">
                            {__('Recent requests', 'iarf-network')}
                        </Heading>
                        <ul>
                            {privacyRequests.slice(0, 5).map((request) => (
                                <li key={request.id}>
                                    <span>
                                        {actionOf(request.action_name) === 'erase'
                                            ? __('Erase my data', 'iarf-network')
                                            : __('Copy of my data', 'iarf-network')}
                                    </span>
                                    {requestStateLabel(request.status) && (
                                        <span className="iarf-settings-pill">
                                            {requestStateLabel(request.status)}
                                        </span>
                                    )}
                                    {request.created_at && (
                                        <span>
                                            {sprintf(
                                                /* translators: %s: the date on which a request was made. */
                                                __('Requested on %s', 'iarf-network'),
                                                requestDate(request.created_at),
                                            )}
                                        </span>
                                    )}
                                    {request.status === 'request-pending' && (
                                        <button
                                            type="button"
                                            className="iarf-settings-button"
                                            disabled={requestMutation.isPending}
                                            onClick={() =>
                                                requestMutation.mutate({
                                                    action: actionOf(request.action_name),
                                                    resend: true,
                                                })
                                            }
                                        >
                                            {__('Send the email again', 'iarf-network')}
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </section>
    );
}
