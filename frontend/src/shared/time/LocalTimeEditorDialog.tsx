import { useMemo, useState } from 'react';
import { Dialog } from '@/shared/components/ui';
import { getBrowserTimezone, parseLocalTimeInput, type LocalTimeContent } from './localTime';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface LocalTimeEditorDialogProps {
    initialValue?: Partial<LocalTimeContent>;
    onSave: (content: LocalTimeContent) => void;
    onClose: () => void;
}

/** The typed form that `/time` also reads: dd-mm-yyyy hh:mm, with UTC as an optional last word. */
const typedForm = (date: string, time: string, utc: boolean): string => {
    const [year, month, day] = date.split('-');
    return `${day}-${month}-${year} ${time}${utc ? ' UTC' : ''}`;
};

/** The date and time fields of a saved local time, read from its dd-mm-yyyy hh:mm form. */
const fieldsOf = (sourceLocal: string): { date: string; time: string } => {
    const match = sourceLocal.match(/^(\d{2})-(\d{2})-(\d{4}) (\d{2}:\d{2})$/);
    return match
        ? { date: `${match[3]}-${match[2]}-${match[1]}`, time: match[4] }
        : { date: '', time: '' };
};

const fieldClassName = 'w-full rounded-lg border border-slate-300 px-3 py-2.5 text-base';

export default function LocalTimeEditorDialog({
    initialValue,
    onSave,
    onClose,
}: LocalTimeEditorDialogProps) {
    const saved =
        initialValue?.instant && initialValue.sourceLocal && initialValue.sourceTimezone
            ? { sourceLocal: initialValue.sourceLocal, sourceTimezone: initialValue.sourceTimezone }
            : null;
    const [date, setDate] = useState(() => (saved ? fieldsOf(saved.sourceLocal).date : ''));
    const [time, setTime] = useState(() => (saved ? fieldsOf(saved.sourceLocal).time : ''));
    const [utc, setUtc] = useState(saved?.sourceTimezone === 'UTC');
    const browserTimezone = getBrowserTimezone();
    const localZone =
        saved && saved.sourceTimezone !== 'UTC' ? saved.sourceTimezone : browserTimezone;
    const sourceTimezone = utc ? 'UTC' : localZone;
    const input = date && time ? typedForm(date, time, utc) : '';
    const parsed = useMemo(
        () => parseLocalTimeInput(input, sourceTimezone),
        [input, sourceTimezone],
    );
    const validationError = 'error' in parsed ? parsed.error : '';

    return (
        <Dialog
            title={__('Insert a local time', 'iarf-network')}
            description={__(
                'Viewers will see this moment in their browser’s time zone.',
                'iarf-network',
            )}
            onClose={onClose}
            onSubmit={() => {
                if (parsed.ok) onSave(parsed.content);
            }}
            submitLabel={
                saved ? __('Update time', 'iarf-network') : __('Insert time', 'iarf-network')
            }
            submitDisabled={!parsed.ok}
            closeLabel={__('Close time editor', 'iarf-network')}
            bodyClassName="space-y-4 px-5 py-5"
        >
            <fieldset className="grid grid-cols-2 gap-3">
                <legend className="mb-1 block text-xs font-bold uppercase tracking-wide text-slate-600">
                    {__('Date and time', 'iarf-network')}
                </legend>
                <label className="block">
                    <span className="mb-1 block text-sm font-semibold text-slate-700">
                        {__('Date', 'iarf-network')}
                    </span>
                    <input
                        type="date"
                        data-autofocus
                        value={date}
                        onChange={(event) => setDate(event.target.value)}
                        className={fieldClassName}
                        aria-describedby="iarf-local-time-help iarf-local-time-validation"
                    />
                </label>
                <label className="block">
                    <span className="mb-1 block text-sm font-semibold text-slate-700">
                        {__('Time', 'iarf-network')}
                    </span>
                    <input
                        type="time"
                        value={time}
                        onChange={(event) => setTime(event.target.value)}
                        className={fieldClassName}
                        aria-describedby="iarf-local-time-help iarf-local-time-validation"
                    />
                </label>
            </fieldset>

            <label className="flex items-center gap-2 text-sm text-slate-700">
                <input
                    type="checkbox"
                    checked={utc}
                    onChange={(event) => setUtc(event.target.checked)}
                    className="h-4 w-4"
                />
                {__('Read this time as UTC', 'iarf-network')}
            </label>

            <div
                id="iarf-local-time-help"
                className="rounded-xl border border-blue-100 bg-blue-50 p-3 text-sm text-blue-950"
            >
                <strong>{__('Source zone:', 'iarf-network')}</strong> {sourceTimezone}
            </div>

            <div id="iarf-local-time-validation" aria-live="polite">
                {input && !parsed.ok && (
                    <p
                        className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-950"
                        role="alert"
                    >
                        {validationError}
                    </p>
                )}
                {parsed.ok && (
                    <p className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-950">
                        {sprintf(
                            /* translators: 1: local time, 2: time zone of the local time. */
                            __('Saved as one exact instant. Original: %1$s %2$s.', 'iarf-network'),
                            parsed.content.sourceLocal,
                            parsed.content.sourceTimezone,
                        )}
                    </p>
                )}
            </div>
        </Dialog>
    );
}
