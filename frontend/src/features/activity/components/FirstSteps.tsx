import type { ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router';
import {
    FIRST_STEPS_KEY,
    getFirstSteps,
    markFirstStep,
    type FirstSteps as Steps,
} from '@/api/firstSteps';
import Icon from '@/shared/components/Icon';
import { Button, Heading } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { formatList } from '@/shared/i18n/locale';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { sidebarPaths } from '@/shared/components/sidebar/menu';
import './firstSteps.css';

const NAMED_GROUPS = 3;

function groupsText({ joined }: NonNullable<Steps['groups']>): string {
    if (joined.length === 0) return __('Join the ones that interest you.', 'iarf-network');
    if (joined.length > NAMED_GROUPS)
        return sprintf(
            /* translators: %d: number of groups. */
            _n(
                'You are already in %d group. Look for others that interest you.',
                'You are already in %d groups. Look for others that interest you.',
                joined.length,
                'iarf-network',
            ),
            joined.length,
        );
    return sprintf(
        /* translators: %s: names of one to three groups. */
        __('You are already in %s. Look for others that interest you.', 'iarf-network'),
        formatList(joined.map((group) => group.name)),
    );
}

function Step({
    to,
    done,
    title,
    children,
}: {
    to: string;
    done: boolean;
    title: string;
    children: ReactNode;
}) {
    return (
        <li>
            <Link to={to} className={`first-steps__step${done ? ' first-steps__step--done' : ''}`}>
                <span className="first-steps__mark" aria-hidden="true">
                    {done && <Icon name="check" />}
                </span>
                <span className="first-steps__text">
                    <span className="first-steps__title">{title}</span>
                    {done ? (
                        <span className="sr-only"> {__('Done', 'iarf-network')}</span>
                    ) : (
                        <span className="first-steps__why">{children}</span>
                    )}
                </span>
                <Icon name="chevron-right" className="first-steps__go" />
            </Link>
        </li>
    );
}

/** What a new member finds above the feed until it is done, hidden, or a month has passed. */
export default function FirstSteps() {
    const queryClient = useQueryClient();
    const { data: steps } = useQuery({
        queryKey: FIRST_STEPS_KEY,
        queryFn: ({ signal }) => getFirstSteps(signal),
        // A step is done on another page, so coming back here asks again.
        staleTime: 0,
        refetchOnMount: 'always',
    });
    const hide = useMutation({
        mutationFn: () => markFirstStep('all'),
        onSuccess: (result) => queryClient.setQueryData(FIRST_STEPS_KEY, result),
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('The list could not be hidden.', 'iarf-network')),
            ),
    });
    if (!steps?.show) return null;

    const { root, me } = sidebarPaths(window.IARF_Settings || {});
    return (
        <section className="first-steps" aria-labelledby="first-steps-heading">
            <div className="first-steps__head">
                <Heading as="h2" size="card" weight="bold" id="first-steps-heading">
                    {__('First steps', 'iarf-network')}
                </Heading>
                <Button
                    variant="ghost"
                    size="sm"
                    label={__('Hide this list', 'iarf-network')}
                    disabled={hide.isPending}
                    onClick={() => hide.mutate()}
                />
            </div>
            <ol className="first-steps__list">
                <Step to={me} done={steps.photo} title={__('Add a photo', 'iarf-network')}>
                    {__('So that people know who they are meeting.', 'iarf-network')}
                </Step>
                {steps.groups && (
                    <Step
                        to={`${root}/groups?show=all`}
                        done={steps.groups.done}
                        title={__('Find your groups', 'iarf-network')}
                    >
                        {groupsText(steps.groups)}
                    </Step>
                )}
                <Step
                    to={`${me}/settings/notifications`}
                    done={steps.email.done}
                    title={__('Choose how often you get e-mail', 'iarf-network')}
                >
                    {steps.email.frequency === 'immediate'
                        ? __(
                              'At the moment you get an e-mail for every new post in your groups.',
                              'iarf-network',
                          )
                        : __('See what reaches you by e-mail, and when.', 'iarf-network')}
                </Step>
            </ol>
        </section>
    );
}
