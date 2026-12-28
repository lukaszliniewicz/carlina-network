import type { ReactNode } from 'react';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';

export function SectionHeading({
    title,
    description,
    actions,
}: {
    title: string;
    description?: string;
    actions?: ReactNode;
}) {
    return (
        <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div className="max-w-3xl">
                <Heading
                    as="h2"
                    size="section"
                    weight="bold"
                    className="mt-1 text-2xl font-heading font-bold text-gray-950"
                >
                    {title}
                </Heading>
                {description && (
                    <p className="mt-1 text-sm leading-6 text-gray-500">{description}</p>
                )}
            </div>
            {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
        </div>
    );
}

export function MetricCard({
    label,
    value,
    detail,
    icon,
    tone = 'blue',
}: {
    label: string;
    value: ReactNode;
    detail?: string;
    icon: string;
    tone?: 'blue' | 'green' | 'amber' | 'violet' | 'gray';
}) {
    const tones = {
        blue: 'bg-blue-50 text-blue-700',
        green: 'bg-emerald-50 text-emerald-700',
        amber: 'bg-amber-50 text-amber-800',
        violet: 'bg-violet-50 text-violet-700',
        gray: 'bg-gray-100 text-gray-600',
    };
    return (
        <div className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <div className="flex items-start justify-between gap-3">
                <span className="text-xs font-bold uppercase tracking-wider text-gray-500">
                    {label}
                </span>
                <span
                    className={`flex h-9 w-9 items-center justify-center rounded-xl ${tones[tone]}`}
                >
                    <Icon name={icon} />
                </span>
            </div>
            <div className="mt-3 text-3xl font-bold tracking-tight text-gray-950">{value}</div>
            {detail && <p className="mt-1 text-xs leading-5 text-gray-500">{detail}</p>}
        </div>
    );
}

export function Toggle({
    checked,
    onChange,
    label,
    description,
    disabled = false,
}: {
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
    description?: string;
    disabled?: boolean;
}) {
    return (
        <label
            className={`flex items-start justify-between gap-5 rounded-xl border border-gray-200 bg-white p-4 ${disabled ? 'opacity-60' : 'cursor-pointer hover:border-blue-200'}`}
        >
            <span>
                <span className="block text-sm font-bold text-gray-900">{label}</span>
                {description && (
                    <span className="mt-1 block text-xs leading-5 text-gray-500">
                        {description}
                    </span>
                )}
            </span>
            <span className="relative mt-0.5 inline-flex shrink-0">
                <input
                    type="checkbox"
                    className="peer sr-only"
                    checked={checked}
                    disabled={disabled}
                    onChange={(event) => onChange(event.target.checked)}
                />
                <span className="h-6 w-11 rounded-full bg-gray-300 transition peer-checked:bg-primary peer-focus-visible:ring-2 peer-focus-visible:ring-blue-300" />
                <span className="absolute left-1 top-1 h-4 w-4 rounded-full bg-white shadow transition peer-checked:translate-x-5" />
            </span>
        </label>
    );
}

export function Notice({
    tone = 'blue',
    title,
    children,
}: {
    tone?: 'blue' | 'amber' | 'red' | 'green';
    title: string;
    children?: ReactNode;
}) {
    const tones = {
        blue: 'border-blue-200 bg-blue-50 text-blue-950',
        amber: 'border-amber-200 bg-amber-50 text-amber-950',
        red: 'border-red-200 bg-red-50 text-red-950',
        green: 'border-emerald-200 bg-emerald-50 text-emerald-950',
    };
    return (
        <div className={`rounded-xl border p-4 text-sm leading-6 ${tones[tone]}`}>
            <div className="font-bold">{title}</div>
            {children && <div className="mt-1 opacity-90">{children}</div>}
        </div>
    );
}

export function EmptyState({
    icon,
    title,
    description,
    action,
}: {
    icon: string;
    title: string;
    description: string;
    action?: ReactNode;
}) {
    return (
        <div className="rounded-2xl border-2 border-dashed border-gray-200 bg-gray-50 p-10 text-center">
            <span className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-white text-xl text-gray-500 shadow-sm">
                <Icon name={icon} />
            </span>
            <Heading as="h3" size="card" weight="bold" className="mt-4 font-bold text-gray-900">
                {title}
            </Heading>
            <p className="mx-auto mt-1 max-w-lg text-sm leading-6 text-gray-500">{description}</p>
            {action && <div className="mt-5">{action}</div>}
        </div>
    );
}
