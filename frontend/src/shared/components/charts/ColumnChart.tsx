import { useState } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { columnTop, labelledColumns } from './columnScale';
import './columnChart.css';

export interface ColumnChartRow {
    key: string;
    /** In full, for the tooltip and the table. */
    label: string;
    /** Below the column. */
    shortLabel: string;
    /** One count for each series. */
    values: number[];
}

/**
 * Counts over time, stacked when there are several series. The numbers are in the tooltip and,
 * for everyone, in the table under the chart.
 */
export default function ColumnChart({
    rows,
    series,
    rowHeading,
}: {
    rows: ColumnChartRow[];
    /** Up to three; their colours are the theme's chart colours, in this order. */
    series: string[];
    rowHeading: string;
}) {
    const [active, setActive] = useState<number | null>(null);
    const number = new Intl.NumberFormat(displayLocale());
    const totals = rows.map((row) => row.values.reduce((sum, value) => sum + value, 0));
    const top = columnTop(Math.max(0, ...totals));
    const centre = (index: number) => ((index + 0.5) / rows.length) * 100;
    const shown = active === null ? null : rows[active];

    return (
        <figure className="iarf-chart">
            {series.length > 1 && (
                <ul className="iarf-chart__legend">
                    {series.map((name, index) => (
                        <li key={name} data-series={index + 1}>
                            {name}
                        </li>
                    ))}
                </ul>
            )}
            <div className="iarf-chart__body" aria-hidden="true">
                <div className="iarf-chart__scale">
                    {[top, top / 2, 0].map((value) => (
                        <span key={value}>{number.format(value)}</span>
                    ))}
                </div>
                <div className="iarf-chart__plot" onPointerLeave={() => setActive(null)}>
                    {rows.map((row, index) => (
                        <div
                            key={row.key}
                            className="iarf-chart__slot"
                            data-active={active === index || undefined}
                            onPointerEnter={() => setActive(index)}
                            onPointerDown={() => setActive(index)}
                        >
                            <div
                                className="iarf-chart__column"
                                style={{ height: `${(totals[index] / top) * 100}%` }}
                            >
                                {row.values.map((value, at) =>
                                    value > 0 ? (
                                        <span
                                            key={series[at]}
                                            data-series={at + 1}
                                            style={{ flexGrow: value }}
                                        />
                                    ) : null,
                                )}
                            </div>
                        </div>
                    ))}
                    {shown && active !== null && (
                        <div
                            className="iarf-chart__tooltip"
                            style={{
                                left: `${centre(active)}%`,
                                transform: `translateX(-${centre(active)}%)`,
                            }}
                        >
                            <strong>{shown.label}</strong>
                            {series.map((name, at) => (
                                <span key={name} data-series={at + 1}>
                                    {name} <b>{number.format(shown.values[at])}</b>
                                </span>
                            ))}
                        </div>
                    )}
                </div>
                <div className="iarf-chart__labels">
                    {labelledColumns(rows.length).map((index) => (
                        <span key={rows[index].key} style={{ left: `${centre(index)}%` }}>
                            {rows[index].shortLabel}
                        </span>
                    ))}
                </div>
            </div>
            <details className="iarf-chart__table">
                <summary>{__('Show the numbers', 'iarf-network')}</summary>
                <div>
                    <table>
                        <thead>
                            <tr>
                                <th scope="col">{rowHeading}</th>
                                {series.map((name) => (
                                    <th key={name} scope="col">
                                        {name}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {[...rows].reverse().map((row) => (
                                <tr key={row.key}>
                                    <th scope="row">{row.label}</th>
                                    {row.values.map((value, at) => (
                                        <td key={series[at]}>{number.format(value)}</td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </details>
        </figure>
    );
}
