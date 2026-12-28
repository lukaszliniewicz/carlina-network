import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import { generateRosterBlocks } from '@/api';
import type { GenerateRosterBlocksInput, RosterContainer } from '@/api';
import { useGuardedClose } from '@/shared/unsaved/useGuardedClose';
import Icon from '@/shared/components/Icon';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import { getTimezones, getUserTimezone } from '@/shared/utils/timezone';
import { Dialog } from '@/shared/components/ui';

interface GenerateBlocksModalProps {
    container: RosterContainer;
    onClose: () => void;
}

export function GenerateBlocksModal({ container, onClose }: GenerateBlocksModalProps) {
    const queryClient = useQueryClient();
    const timezones = getTimezones();
    const {
        register,
        handleSubmit,
        formState: { isDirty },
    } = useForm<GenerateRosterBlocksInput>({
        defaultValues: {
            start_date: '',
            count: 4,
            period_type: container.period_type || 'weekly',
            timezone: getUserTimezone(),
        },
    });

    const requestClose = useGuardedClose(isDirty, onClose);
    const mutation = useMutation({
        mutationFn: (data: GenerateRosterBlocksInput) => generateRosterBlocks(container.id, data),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['roster-items', container.id] });
            toast.success(__('Blocks generated successfully!', 'iarf-network'));
            onClose();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to generate blocks', 'iarf-network'))),
    });

    return (
        <Dialog
            title={__('Generate Duty Blocks', 'iarf-network')}
            onClose={() => void requestClose()}
            onSubmit={handleSubmit((data) => mutation.mutate(data))}
            submitLabel={
                mutation.isPending
                    ? __('Generating...', 'iarf-network')
                    : __('Generate', 'iarf-network')
            }
            submitDisabled={mutation.isPending}
            size="sm"
            bodyClassName="space-y-4 p-6"
        >
            <p className="text-xs text-blue-800 bg-blue-50 p-3 rounded-lg border border-blue-100">
                <Icon name="info-circle" className="mr-1" />{' '}
                {__('This creates empty time blocks for members to claim.', 'iarf-network')}
            </p>
            <div>
                <label
                    htmlFor="generate-blocks-modal-start-date"
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Start Date *', 'iarf-network')}
                </label>
                <input
                    id="generate-blocks-modal-start-date"
                    type="date"
                    {...register('start_date', { required: true })}
                    className="w-full p-2 border border-gray-300 rounded"
                />
            </div>
            <div>
                <label
                    htmlFor="generate-blocks-modal-number-of-blocks"
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Number of Blocks *', 'iarf-network')}
                </label>
                <input
                    id="generate-blocks-modal-number-of-blocks"
                    type="number"
                    {...register('count', {
                        required: true,
                        min: 1,
                        max: 52,
                        valueAsNumber: true,
                    })}
                    className="w-full p-2 border border-gray-300 rounded"
                />
            </div>
            <div>
                <label
                    htmlFor="generate-blocks-modal-period"
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Period', 'iarf-network')}
                </label>
                <select
                    id="generate-blocks-modal-period"
                    {...register('period_type')}
                    className="w-full p-2 border border-gray-300 rounded bg-white"
                >
                    <option value="daily">{__('Daily', 'iarf-network')}</option>
                    <option value="weekly">{__('Weekly', 'iarf-network')}</option>
                    <option value="monthly">{__('Monthly', 'iarf-network')}</option>
                </select>
            </div>
            <div>
                <label
                    htmlFor="generate-blocks-modal-roster-timezone"
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Roster timezone *', 'iarf-network')}
                </label>
                <select
                    id="generate-blocks-modal-roster-timezone"
                    {...register('timezone', { required: true })}
                    className="w-full p-2 border border-gray-300 rounded bg-white"
                >
                    {timezones.map((timezone) => (
                        <option key={timezone} value={timezone}>
                            {timezone}
                        </option>
                    ))}
                </select>
                <p className="mt-1 text-xs leading-relaxed text-gray-500">
                    {__(
                        'Dates are whole local days in this timezone. We store and return their exact UTC boundaries, including across daylight-saving changes.',
                        'iarf-network',
                    )}
                </p>
            </div>
        </Dialog>
    );
}
