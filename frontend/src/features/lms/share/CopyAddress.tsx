import { useEffect, useRef, useState } from 'react';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

/**
 * A button that copies an address and says so. Where the browser refuses, `onRefused` lets the
 * caller show the address to be copied by hand.
 */
export default function CopyAddress({
    address,
    label,
    description,
    className,
    onRefused,
}: {
    address: string;
    label: string;
    /** What the address leads to, when several such buttons stand together. */
    description?: string;
    className: string;
    onRefused: () => void;
}) {
    const [copied, setCopied] = useState(false);
    const timerRef = useRef(0);
    useEffect(() => () => window.clearTimeout(timerRef.current), []);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(address);
            setCopied(true);
            window.clearTimeout(timerRef.current);
            timerRef.current = window.setTimeout(() => setCopied(false), 2500);
        } catch {
            onRefused();
        }
    };
    return (
        <>
            <button
                type="button"
                onClick={() => void copy()}
                aria-label={description ? `${label}: ${description}` : undefined}
                className={className}
            >
                <Icon name={copied ? 'check' : 'link'} />
                {copied ? __('Copied', 'iarf-network') : label}
            </button>
            <span role="status" className="sr-only">
                {copied ? __('The link has been copied.', 'iarf-network') : ''}
            </span>
        </>
    );
}
