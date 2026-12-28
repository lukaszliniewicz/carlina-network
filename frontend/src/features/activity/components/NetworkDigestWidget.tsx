import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { toast } from '@/shared/feedback';
import React, { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getNotificationPrefs, updateNotificationPrefs, type NetworkDigestFrequency } from '@/api';
import Icon from '../../../shared/components/Icon';
import { Button, HeaderRow, Heading, IconButton } from '@/shared/components/ui';

export default function NetworkDigestWidget() {
    const queryClient = useQueryClient();
    const [isExpanded, setIsExpanded] = useState(false);

    const { data: prefs } = useQuery({
        queryKey: ['notification-prefs'],
        queryFn: () => getNotificationPrefs(),
        staleTime: 300000,
    });

    const mutation = useMutation({
        mutationFn: (frequency: NetworkDigestFrequency) =>
            updateNotificationPrefs({ network_digest_frequency: frequency }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['notification-prefs'] });
            toast.success(__('Preference saved!', 'iarf-network'));
            setIsExpanded(false);
        },
    });

    const currentFreq = prefs?.network_digest_frequency || 'never';
    const isSubscribed = currentFreq !== 'never';

    // Map internal values to display labels
    const digestOptions: Array<{
        value: NetworkDigestFrequency;
        label: string;
    }> = [
        { value: 'daily', label: _x('Daily', 'digest frequency', 'iarf-network') },
        { value: 'threedays', label: _x('Every 3 days', 'digest frequency', 'iarf-network') },
        { value: 'weekly', label: _x('Weekly', 'digest frequency', 'iarf-network') },
        { value: 'never', label: __('Off', 'iarf-network') },
    ];
    const currentLabel =
        digestOptions.find((option) => option.value === currentFreq)?.label ||
        __('Off', 'iarf-network');

    return (
        <div className="bg-white border border-gray-200 rounded-xl p-4 shadow-sm mb-4 lg:mb-6 relative group">
            <HeaderRow
                size="lg"
                leading={
                    <div
                        className={`w-10 h-10 rounded-full flex items-center justify-center text-lg shrink-0 ${isSubscribed ? 'bg-blue-50 text-primary' : 'bg-gray-100 text-gray-600'}`}
                    >
                        <Icon name="envelope" />
                    </div>
                }
                actions={
                    !isExpanded && (
                        <IconButton
                            onClick={() => setIsExpanded(true)}
                            className="iarf-ui-button--round"
                            variant="ghost"
                            size="sm"
                            icon="cog"
                            aria-label={__('Summary email settings', 'iarf-network')}
                            title={__('Summary email settings', 'iarf-network')}
                        />
                    )
                }
            >
                <Heading as="h3" size="widget" className="text-gray-800">
                    {__('Summary email', 'iarf-network')}
                </Heading>
            </HeaderRow>

            <div className="mt-1" style={{ marginLeft: 'calc(2.5rem + 0.875rem)' }}>
                <div className="min-w-0">
                    <p className="text-xs text-gray-500 leading-snug mb-2">
                        {__(
                            'Stay caught up with a summary of recent network activity and resources.',
                            'iarf-network',
                        )}
                    </p>

                    {/* Status Badge */}
                    <div
                        className={`inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold uppercase tracking-wide border ${isSubscribed ? 'bg-green-50 text-green-700 border-green-100' : 'bg-gray-100 text-gray-500 border-gray-200'}`}
                    >
                        {isSubscribed ? (
                            <>
                                <Icon name="check" className="mr-1" />{' '}
                                {sprintf(
                                    /* translators: %s: the current delivery frequency, for example "Weekly". */
                                    __('Active: %s', 'iarf-network'),
                                    currentLabel,
                                )}
                            </>
                        ) : (
                            <span>{__('Off', 'iarf-network')}</span>
                        )}
                    </div>
                </div>
            </div>

            {isExpanded && (
                <div className="mt-4 pt-3 border-t border-gray-100 animate-fade-in">
                    <p className="text-[11px] font-bold text-gray-500 uppercase tracking-wide mb-2">
                        {__('Delivery Frequency', 'iarf-network')}
                    </p>
                    <div className="grid grid-cols-2 gap-2 mb-3">
                        {digestOptions.map(({ value, label }) => (
                            <Button
                                key={value}
                                onClick={() => mutation.mutate(value)}
                                disabled={mutation.isPending}
                                variant={currentFreq === value ? 'primary' : 'ghost'}
                                size="xs"
                                label={label}
                            />
                        ))}
                    </div>
                    <Button
                        onClick={() => setIsExpanded(false)}
                        className="iarf-ui-button--full"
                        variant="ghost"
                        size="xs"
                        label={__('Close', 'iarf-network')}
                    />
                </div>
            )}
        </div>
    );
}
