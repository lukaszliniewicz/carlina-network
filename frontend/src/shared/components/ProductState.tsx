import type { ReactNode } from 'react';
import Icon from './Icon';
import Heading from '@/shared/components/ui/Heading';

export type ProductStateKind =
    | 'empty'
    | 'error'
    | 'offline'
    | 'permission'
    | 'pending'
    | 'suspended'
    | 'degraded'
    | 'not-found';

const iconByKind: Record<ProductStateKind, string> = {
    empty: 'inbox',
    error: 'triangle-exclamation',
    offline: 'wifi',
    permission: 'lock',
    pending: 'clock',
    suspended: 'lock',
    degraded: 'signal',
    'not-found': 'map-location-dot',
};

export default function ProductState({
    kind,
    title,
    message,
    eyebrow,
    actions,
    live = 'polite',
}: {
    kind: ProductStateKind;
    title: string;
    message: string;
    eyebrow?: string;
    actions?: ReactNode;
    live?: 'off' | 'polite' | 'assertive';
}) {
    return (
        <section
            className="mx-auto max-w-2xl px-4 py-16 text-center"
            role={kind === 'error' ? 'alert' : 'status'}
            aria-live={live}
            data-iarf-product-state={kind}
        >
            <div className="rounded-xl border border-gray-200 bg-white p-8 shadow-sm">
                <Icon name={iconByKind[kind]} className="mb-4 text-4xl text-primary" />
                {eyebrow && (
                    <p className="mb-2 text-sm font-bold uppercase tracking-wide text-gray-500">
                        {eyebrow}
                    </p>
                )}
                <Heading as="h1" size="page" weight="bold" className="mb-2 text-2xl text-gray-800">
                    {title}
                </Heading>
                <p className="mb-6 text-gray-600">{message}</p>
                {actions && <div className="flex flex-wrap justify-center gap-3">{actions}</div>}
            </div>
        </section>
    );
}
