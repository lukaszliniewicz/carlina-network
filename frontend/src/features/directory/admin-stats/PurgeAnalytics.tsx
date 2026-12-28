import { useMutation, useQueryClient } from '@tanstack/react-query';
import { executeConfirmedAdminCommand, previewAdminCommand } from '@/api';
import { Button, Heading } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

const ROUTE = 'iarf/v1/admin/stats/purge';

export default function PurgeAnalytics() {
    const queryClient = useQueryClient();
    const purge = useMutation({
        mutationFn: (confirmationToken: string) =>
            executeConfirmedAdminCommand(ROUTE, {}, confirmationToken),
        onSuccess: () => {
            toast.success(__('All statistics were deleted.', 'iarf-network'));
            for (const key of ['admin-stats', 'admin-stats-logs', 'admin-stats-courses'])
                void queryClient.invalidateQueries({ queryKey: [key] });
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The statistics could not be deleted.', 'iarf-network'),
                ),
            ),
    });

    const previewAndPurge = async () => {
        try {
            const { preview, confirmation_token } = await previewAdminCommand<{
                total_rows: number;
            }>(ROUTE);
            const confirmed = await confirmDialog({
                title: __('Delete all statistics?', 'iarf-network'),
                message: sprintf(
                    /* translators: %d: number of rows in the database. */
                    _n(
                        'This permanently deletes %d row and cannot be undone.',
                        'This permanently deletes %d rows and cannot be undone.',
                        preview.total_rows,
                        'iarf-network',
                    ),
                    preview.total_rows,
                ),
                confirmLabel: __('Delete all statistics', 'iarf-network'),
                tone: 'danger',
            });
            if (confirmed) purge.mutate(confirmation_token);
        } catch (error) {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not preview what would be deleted.', 'iarf-network'),
                ),
            );
        }
    };

    return (
        <section className="analytics-panel">
            <Heading as="h2" size="card">
                {__('Delete all statistics', 'iarf-network')}
            </Heading>
            <p>
                {__(
                    'Removes the log, the daily totals, the search terms and the audience of every course. This cannot be undone.',
                    'iarf-network',
                )}
            </p>
            <Button
                variant="danger"
                label={__('Delete all statistics', 'iarf-network')}
                disabled={purge.isPending}
                onClick={() => void previewAndPurge()}
            />
        </section>
    );
}
