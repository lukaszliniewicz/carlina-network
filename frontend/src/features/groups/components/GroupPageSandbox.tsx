import React, { useCallback, useEffect, useRef, useState } from 'react';

import { useAppearanceDescendant } from '@/shared/appearance/useAppearanceSurface';

const APPEARANCE_COLORS = [
    'canvas',
    'surface',
    'sunken',
    'elevated',
    'text',
    'muted',
    'border',
    'link',
    'link-hover',
    'selection',
    'action',
    'on-action',
    'focus',
] as const;

const SANDBOX_PERMISSIONS = [
    'allow-scripts',
    'allow-popups',
    'allow-popups-to-escape-sandbox',
    'allow-downloads',
].join(' ');

type GroupPageSandboxProps = {
    title: string;
    document: string;
    className?: string;
    loading?: 'eager' | 'lazy';
};

export default function GroupPageSandbox({
    title,
    document,
    className = '',
    loading = 'eager',
}: GroupPageSandboxProps) {
    const frameRef = useRef<HTMLIFrameElement>(null);
    useAppearanceDescendant(frameRef);
    const sendAppearance = useCallback(() => {
        const frame = frameRef.current;
        if (!frame) return;
        const styles = getComputedStyle(frame);
        const colors = Object.fromEntries(
            APPEARANCE_COLORS.map((name) => [
                name,
                styles.getPropertyValue(`--iarf-appearance-${name}`).trim(),
            ]),
        );
        frame.contentWindow?.postMessage(
            {
                type: 'iarf-group-page-appearance',
                version: 1,
                mode: frame.getAttribute('data-iarf-mode') === 'dark' ? 'dark' : 'light',
                colors,
            },
            '*',
        );
    }, []);
    useEffect(() => {
        const frame = frameRef.current;
        if (!frame) return;
        const observer = new MutationObserver(sendAppearance);
        observer.observe(frame, { attributes: true, attributeFilter: ['data-iarf-mode', 'style'] });
        sendAppearance();
        return () => observer.disconnect();
    }, [sendAppearance, document]);
    const [heightState, setHeightState] = useState({ document, height: 448 });
    const height = heightState.document === document ? heightState.height : 448;

    useEffect(() => {
        const receiveHeight = (event: MessageEvent) => {
            if (
                event.source === frameRef.current?.contentWindow &&
                event.data?.type === 'iarf-group-page-ready'
            ) {
                sendAppearance();
                return;
            }
            if (
                event.source !== frameRef.current?.contentWindow ||
                event.data?.type !== 'iarf-group-page-height'
            ) {
                return;
            }

            const nextHeight = Number(event.data.height);
            if (Number.isFinite(nextHeight)) {
                setHeightState({
                    document,
                    height: Math.max(320, Math.ceil(nextHeight)),
                });
            }
        };

        window.addEventListener('message', receiveHeight);
        return () => window.removeEventListener('message', receiveHeight);
    }, [document, sendAppearance]);

    return (
        <iframe
            ref={frameRef}
            title={title}
            sandbox={SANDBOX_PERMISSIONS}
            referrerPolicy="no-referrer"
            loading={loading}
            srcDoc={document}
            onLoad={sendAppearance}
            style={{ height }}
            className={`w-full rounded-lg border border-gray-200 bg-white ${className}`}
            data-iarf-sandbox-policy="opaque-origin;scripts:https+inline;connect:https;forms:none;links:new-tab"
        />
    );
}
