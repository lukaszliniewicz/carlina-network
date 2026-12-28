import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateAdminStatsSettings } from '@/api';
import { Button, Heading, TextField } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { useStatsSettings } from './statsQueries';

export default function RetentionForm() {
    const queryClient = useQueryClient();
    const [draft, setDraft] = useState<string | null>(null);
    const { data: settings, isLoading, isError } = useStatsSettings();
    const save = useMutation({
        mutationFn: updateAdminStatsSettings,
        onSuccess: (saved) => {
            queryClient.setQueryData(['admin-stats-settings'], saved);
            setDraft(null);
            toast.success(__('Retention period saved.', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not save the retention period.', 'iarf-network'),
                ),
            ),
    });
    const value = draft ?? String(settings?.raw_retention_days ?? '');

    return (
        <form
            className="analytics-panel"
            onSubmit={(event) => {
                event.preventDefault();
                const days = Number(value);
                if (
                    settings &&
                    Number.isInteger(days) &&
                    days >= settings.min_raw_retention_days &&
                    days <= settings.max_raw_retention_days
                )
                    save.mutate(days);
            }}
        >
            <Heading as="h2" size="card">
                {__('How long the log is kept', 'iarf-network')}
            </Heading>
            <p id="retention-help">
                {__(
                    'The log says which member did what. A shorter period removes older entries at the next daily clean-up, and a longer one cannot bring them back. Totals are kept separately, and after thirteen months without names.',
                    'iarf-network',
                )}
            </p>
            <label>
                {__('Days', 'iarf-network')}
                <TextField
                    type="number"
                    required
                    shellClassName="max-w-[10rem]"
                    min={settings?.min_raw_retention_days ?? 30}
                    max={settings?.max_raw_retention_days ?? 3650}
                    step="1"
                    aria-describedby="retention-help"
                    disabled={!settings || save.isPending}
                    value={value}
                    onChange={(event) => setDraft(event.target.value)}
                />
            </label>
            {isLoading && <p role="status">{__('Loading the settings…', 'iarf-network')}</p>}
            {isError && <p role="alert">{__('Could not load the settings.', 'iarf-network')}</p>}
            <Button
                type="submit"
                variant="primary"
                label={save.isPending ? __('Saving…', 'iarf-network') : __('Save', 'iarf-network')}
                disabled={!settings || save.isPending}
            />
        </form>
    );
}
