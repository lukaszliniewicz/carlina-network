import { useMutation } from '@tanstack/react-query';
import { executeConfirmedAdminCommand, previewAdminCommand } from '@/api';
import { Button, Heading } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

const ROUTE = 'iarf/v1/admin/notifications/bulk-set-groups';

const choices = () => [
    { value: 'immediate', label: __('Set all to immediate', 'iarf-network') },
    { value: 'daily', label: __('Set all to daily', 'iarf-network') },
    { value: 'weekly', label: __('Set all to weekly', 'iarf-network') },
];

/** Sets how every member hears from their groups. Not statistics, but this page is its home. */
export default function NotificationDefaults() {
    const apply = useMutation({
        mutationFn: ({ value, confirmationToken }: { value: string; confirmationToken: string }) =>
            executeConfirmedAdminCommand<{ updated_count: number }>(
                ROUTE,
                { value },
                confirmationToken,
            ),
        onSuccess: ({ updated_count }) =>
            toast.success(
                sprintf(
                    /* translators: %d: number of users. */
                    _n(
                        'Updated the preferences of %d user.',
                        'Updated the preferences of %d users.',
                        updated_count,
                        'iarf-network',
                    ),
                    updated_count,
                ),
            ),
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('Could not update everyone.', 'iarf-network')),
            ),
    });

    const previewAndApply = async (value: string, label: string) => {
        try {
            const { preview, confirmation_token } = await previewAdminCommand<{
                affected_user_count: number;
                skipped_user_count: number;
            }>(ROUTE, { value });
            const sentences = [
                sprintf(
                    /* translators: %d: number of users. */
                    _n(
                        'This sets the email frequency of %d member and resets the email choices they made for single groups.',
                        'This sets the email frequency of %d members and resets the email choices they made for single groups.',
                        preview.affected_user_count,
                        'iarf-network',
                    ),
                    preview.affected_user_count,
                ),
            ];
            if (preview.skipped_user_count > 0) {
                sentences.push(
                    sprintf(
                        /* translators: %d: number of users. */
                        _n(
                            '%d member who has turned email off is left unchanged.',
                            '%d members who have turned email off are left unchanged.',
                            preview.skipped_user_count,
                            'iarf-network',
                        ),
                        preview.skipped_user_count,
                    ),
                );
            }
            sentences.push(__('Push and in-app notifications are not changed.', 'iarf-network'));
            const confirmed = await confirmDialog({
                title: label,
                message: sentences.join(' '),
                confirmLabel: __('Update email settings', 'iarf-network'),
            });
            if (confirmed) apply.mutate({ value, confirmationToken: confirmation_token });
        } catch (error) {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not preview the change for everyone.', 'iarf-network'),
                ),
            );
        }
    };

    return (
        <section className="analytics-panel">
            <Heading as="h2" size="card">
                {__('Group notifications for everyone', 'iarf-network')}
            </Heading>
            <p>
                {__(
                    'Sets when members hear from their groups by email, and resets the email choices they made for single groups.',
                    'iarf-network',
                )}
            </p>
            <div className="flex flex-wrap gap-2">
                {choices().map(({ value, label }) => (
                    <Button
                        key={value}
                        label={label}
                        disabled={apply.isPending}
                        onClick={() => void previewAndApply(value, label)}
                    />
                ))}
            </div>
        </section>
    );
}
