import { useState } from 'react';
import { displayLocale } from '@/shared/i18n/locale';
import { __ } from '@/shared/i18n/wordpress';

/** The earliest year a contact's details can be dated to in the form. */
const FIRST_YEAR = 1990;

interface Choice {
    year: string;
    month: string;
}

function split(value: string): Choice {
    const [year = '', month = ''] = value.split('-');
    return { year, month };
}

function monthNames(): string[] {
    const format = new Intl.DateTimeFormat(displayLocale(), { month: 'long', timeZone: 'UTC' });
    return Array.from({ length: 12 }, (_, index) =>
        format.format(new Date(Date.UTC(2000, index, 1))),
    );
}

/**
 * A month and a year, stored as 2026-03. Two selects replace a single month input, which some
 * browsers show as a plain text box. A half choice waits here until its other half is picked.
 */
export default function MonthYearSelect({
    id,
    value,
    disabled,
    className,
    onChange,
}: {
    id: string;
    value: string;
    disabled: boolean;
    className: string;
    onChange: (value: string) => void;
}) {
    const [partial, setPartial] = useState<Choice>({ year: '', month: '' });
    const [thisYear] = useState(() => new Date().getUTCFullYear());
    const chosen = value ? split(value) : partial;

    const years: string[] = [];
    for (let year = thisYear; year >= FIRST_YEAR; year--) years.push(String(year));
    if (chosen.year && !years.includes(chosen.year)) years.push(chosen.year);
    const names = monthNames();

    const choose = (next: Choice) => {
        if (next.year && next.month) {
            setPartial({ year: '', month: '' });
            onChange(`${next.year}-${next.month}`);
            return;
        }
        setPartial(next);
        onChange('');
    };

    return (
        <div className="flex flex-wrap gap-2">
            <select
                id={id}
                aria-label={__('Month', 'iarf-network')}
                value={chosen.month}
                disabled={disabled}
                onChange={(event) => choose({ year: chosen.year, month: event.target.value })}
                className={className}
            >
                <option value="">{__('Not set', 'iarf-network')}</option>
                {names.map((name, index) => {
                    const month = String(index + 1).padStart(2, '0');
                    return (
                        <option key={month} value={month}>
                            {name}
                        </option>
                    );
                })}
            </select>
            <select
                aria-label={__('Year', 'iarf-network')}
                value={chosen.year}
                disabled={disabled}
                onChange={(event) => choose({ year: event.target.value, month: chosen.month })}
                className={className}
            >
                <option value="">{__('Not set', 'iarf-network')}</option>
                {years.map((year) => (
                    <option key={year} value={year}>
                        {year}
                    </option>
                ))}
            </select>
        </div>
    );
}
