import { __, _x } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { useState, useId } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getNotificationPrefs, updateNotificationPrefs } from '@/api';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '../../../shared/components/Icon';
import useModalDialog from '@/shared/components/ui/useModalDialog';

type DigestFrequency = 'daily' | 'threedays' | 'weekly';

type NetworkDigestSignupModalProps = {
    isOpen: boolean;
    onClose: () => void;
};

const digestFrequencies = (): Array<{
    value: DigestFrequency;
    label: string;
    description: string;
}> => [
    {
        value: 'daily',
        label: _x('Daily', 'digest frequency', 'iarf-network'),
        description: __(
            'Best if you want the latest network activity in one regular email.',
            'iarf-network',
        ),
    },
    {
        value: 'threedays',
        label: _x('Every 3 days', 'digest frequency', 'iarf-network'),
        description: __(
            'A balanced rhythm for staying connected without daily email.',
            'iarf-network',
        ),
    },
    {
        value: 'weekly',
        label: _x('Weekly', 'digest frequency', 'iarf-network'),
        description: __('A light summary for catching up at the end of the week.', 'iarf-network'),
    },
];

export default function NetworkDigestSignupModal({
    isOpen,
    onClose,
}: NetworkDigestSignupModalProps) {
    return isOpen ? <OpenNetworkDigestSignupModal onClose={onClose} /> : null;
}

function OpenNetworkDigestSignupModal({ onClose }: Pick<NetworkDigestSignupModalProps, 'onClose'>) {
    const queryClient = useQueryClient();
    const FREQUENCIES = digestFrequencies();
    const [frequencyOverride, setFrequencyOverride] = useState<DigestFrequency | null>(null);
    const [savedFrequency, setSavedFrequency] = useState('');

    const { data: prefs, isLoading } = useQuery({
        queryKey: ['notification-prefs'],
        queryFn: () => getNotificationPrefs(),
        staleTime: 300000,
    });

    const currentFrequency = prefs?.network_digest_frequency || 'never';
    const storedFrequency = FREQUENCIES.find((option) => option.value === currentFrequency)?.value;
    const selectedFrequency = frequencyOverride ?? storedFrequency ?? 'threedays';

    const mutation = useMutation({
        // The dialog shows the failure under its form.
        meta: { showsOwnError: true },
        mutationFn: (freq: DigestFrequency) =>
            updateNotificationPrefs({ network_digest_frequency: freq }),
        onSuccess: (_data, freq) => {
            setSavedFrequency(freq);
            queryClient.invalidateQueries({ queryKey: ['notification-prefs'] });
        },
    });

    const handleSave = () => {
        mutation.mutate(selectedFrequency);
    };

    const savedLabel = FREQUENCIES.find((item) => item.value === savedFrequency)?.label;

    const titleId = useId();
    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center z-[2100] p-4 iarf-modal-scope"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white w-full max-w-lg rounded-2xl shadow-2xl overflow-hidden animate-fade-in-up"
                >
                    <div className="relative bg-gradient-to-br from-blue-50 via-white to-sky-50 px-6 py-6 border-b border-blue-100">
                        <button
                            type="button"
                            onClick={onClose}
                            className="absolute top-4 right-4 w-9 h-9 rounded-full flex items-center justify-center text-gray-500 hover:text-gray-700 hover:bg-white/80 transition-colors !bg-transparent !border-none !shadow-none"
                            aria-label={__('Close the summary email sign-up', 'iarf-network')}
                        >
                            <Icon name="times" />
                        </button>
                        <div className="w-14 h-14 rounded-2xl bg-primary text-white flex items-center justify-center text-2xl shadow-lg shadow-blue-200 mb-4">
                            <Icon name="envelope" />
                        </div>
                        <h2
                            id={titleId}
                            className="text-2xl font-heading font-bold text-gray-900 mb-2 pr-10"
                        >
                            {__('Get the Network summary by email', 'iarf-network')}
                        </h2>
                        <p className="text-sm text-gray-600 leading-relaxed m-0">
                            {__(
                                'Get a concise email summary of recent discussions, resources, group updates, and other network activity.',
                                'iarf-network',
                            )}
                        </p>
                    </div>

                    <div className="p-6">
                        {isLoading ? (
                            <div className="py-10 text-center text-gray-500">
                                <Icon name="circle-notch" className="animate-spin text-2xl mb-3" />
                                <p className="text-sm font-medium m-0">
                                    {__('Loading your summary settings…', 'iarf-network')}
                                </p>
                            </div>
                        ) : savedFrequency ? (
                            <div className="text-center py-8">
                                <div className="w-16 h-16 mx-auto rounded-full bg-green-50 text-green-600 flex items-center justify-center text-2xl mb-4">
                                    <Icon name="check" />
                                </div>
                                <h3 className="text-xl font-bold text-gray-900 mb-2">
                                    {__('You are signed up', 'iarf-network')}
                                </h3>
                                <p className="text-sm text-gray-600 mb-6">
                                    {interpolate(
                                        __(
                                            'Your Network summary is set to <label/>.',
                                            'iarf-network',
                                        ),
                                        { label: <strong>{savedLabel ?? ''}</strong> },
                                    )}
                                </p>
                                <button
                                    type="button"
                                    onClick={onClose}
                                    className="bg-primary text-white px-6 py-2.5 rounded-lg font-bold hover:opacity-90 transition-opacity"
                                >
                                    {__('Continue to Network Hub', 'iarf-network')}
                                </button>
                            </div>
                        ) : (
                            <>
                                {currentFrequency !== 'never' && (
                                    <div className="mb-4 rounded-xl border border-green-100 bg-green-50 px-4 py-3 text-sm text-green-800">
                                        <Icon name="check" className="mr-2" />
                                        {__(
                                            'You are already subscribed. You can update your delivery frequency below.',
                                            'iarf-network',
                                        )}
                                    </div>
                                )}

                                <div className="space-y-3 mb-5">
                                    {FREQUENCIES.map((option) => {
                                        const isSelected = selectedFrequency === option.value;
                                        return (
                                            <button
                                                key={option.value}
                                                type="button"
                                                onClick={() => setFrequencyOverride(option.value)}
                                                className={`w-full text-left rounded-xl border p-4 transition-all ${isSelected ? 'border-primary bg-blue-50 ring-1 ring-primary' : 'border-gray-200 bg-white hover:border-blue-200 hover:bg-blue-50/40'}`}
                                            >
                                                <div className="flex items-start gap-3">
                                                    <span
                                                        className={`mt-0.5 w-5 h-5 rounded-full border flex items-center justify-center shrink-0 ${isSelected ? 'border-primary bg-primary text-white' : 'border-gray-300 text-transparent'}`}
                                                    >
                                                        <Icon
                                                            name="check"
                                                            className="text-[10px]"
                                                        />
                                                    </span>
                                                    <span className="block">
                                                        <span className="block text-sm font-bold text-gray-900">
                                                            {option.label}
                                                        </span>
                                                        <span className="block text-xs text-gray-500 leading-snug mt-1">
                                                            {option.description}
                                                        </span>
                                                    </span>
                                                </div>
                                            </button>
                                        );
                                    })}
                                </div>

                                {mutation.isError && (
                                    <div className="mb-4 rounded-lg border border-red-100 bg-red-50 px-3 py-2 text-sm text-red-700">
                                        {__(
                                            'We could not save your preference. Please try again.',
                                            'iarf-network',
                                        )}
                                    </div>
                                )}

                                <div className="flex flex-col sm:flex-row gap-3 sm:items-center sm:justify-between border-t border-gray-100 pt-5">
                                    <button
                                        type="button"
                                        onClick={onClose}
                                        className="text-sm font-bold text-gray-500 hover:text-gray-700 bg-transparent border-none shadow-none px-3 py-2"
                                    >
                                        {__('Maybe later', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={handleSave}
                                        disabled={mutation.isPending}
                                        className="bg-primary text-white px-5 py-2.5 rounded-lg font-bold hover:opacity-90 transition-opacity disabled:opacity-60"
                                    >
                                        {mutation.isPending
                                            ? __('Saving...', 'iarf-network')
                                            : __('Send me the summary', 'iarf-network')}
                                    </button>
                                </div>
                            </>
                        )}
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
}
