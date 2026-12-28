import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import Icon, { type ShellIconName } from '@/shared/components/ShellIcon';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

// The launcher publishes the space it occupies on <html> (N-05) so embedded
// apps and Network chrome can keep scrollable content clear of it without
// hard-coding its size. Block-end is the distance from the viewport's bottom
// edge to the top of the launcher (including its gap and the safe-area
// inset); inline-end is the same from the inline-end edge. Both are 0px
// whenever the launcher is hidden or unmounted.
const LAUNCHER_RESERVE_BLOCK_END = '--iarf-launcher-reserve-block-end';
const LAUNCHER_RESERVE_INLINE_END = '--iarf-launcher-reserve-inline-end';

type TranslatorState = 'closed' | 'loading' | 'ready' | 'open' | 'unavailable';

type TranslatorSnapshot = {
    available: boolean;
    state: TranslatorState;
};

type TranslateAction = 'toggle' | 'open' | 'close';

type UniversalFloatingActionLauncherProps = {
    unreadCount?: number;
    messagesOpen?: boolean;
    messagesLoading?: boolean;
    messagesRecoveryRequired?: boolean;
    onOpenMessages: () => void;
    onRecoverMessages?: () => void;
    onRequestCloseMessages?: () => void;
};

type LauncherCapability = {
    id: 'messages' | 'translate';
    label: string;
    description: string;
    icon: ShellIconName;
    disabled: boolean;
};

const TRANSLATOR_STATES: readonly TranslatorState[] = [
    'closed',
    'loading',
    'ready',
    'open',
    'unavailable',
];
const DEFAULT_TRANSLATOR_SNAPSHOT: TranslatorSnapshot = {
    available: false,
    state: 'unavailable',
};

function isTranslatorState(value: unknown): value is TranslatorState {
    return typeof value === 'string' && TRANSLATOR_STATES.includes(value as TranslatorState);
}

function readTranslatorSnapshot(): TranslatorSnapshot {
    if (typeof document === 'undefined') return DEFAULT_TRANSLATOR_SNAPSHOT;

    const root = document.documentElement;
    const available = root.getAttribute('data-iarf-translate-available') === '1';
    const storedState = root.getAttribute('data-iarf-translate-state');

    if (!available) return DEFAULT_TRANSLATOR_SNAPSHOT;

    return {
        available: true,
        state:
            isTranslatorState(storedState) && storedState !== 'unavailable'
                ? storedState
                : 'loading',
    };
}

function parseTranslatorSnapshot(detail: unknown): TranslatorSnapshot | null {
    if (!detail || typeof detail !== 'object') return null;

    const candidate = detail as {
        available?: unknown;
        state?: unknown;
        version?: unknown;
    };

    if (
        candidate.version !== 1 ||
        typeof candidate.available !== 'boolean' ||
        !isTranslatorState(candidate.state) ||
        (candidate.available && candidate.state === 'unavailable') ||
        (!candidate.available && candidate.state !== 'unavailable')
    ) {
        return null;
    }

    return { available: candidate.available, state: candidate.state };
}

function dispatchTranslatorRequest(action: TranslateAction) {
    if (typeof document === 'undefined') return;

    document.dispatchEvent(
        new CustomEvent('iarf-translate-request', {
            detail: {
                version: 1,
                action,
                source: 'universal-launcher',
            },
        }),
    );
}

function dispatchOwnerChange(active: boolean) {
    if (typeof document === 'undefined') return;

    document.dispatchEvent(
        new CustomEvent('iarf-action-launcher-owner-change', {
            detail: {
                version: 1,
                owner: 'network-v1',
                active,
            },
        }),
    );
}

function unreadLabel(unreadCount: number) {
    if (unreadCount <= 0) return __('no unread messages', 'iarf-network');
    return sprintf(
        _n('%d unread message', '%d unread messages', unreadCount, 'iarf-network'),
        unreadCount,
    );
}

function combineLabel(label: string, description: string) {
    return sprintf(
        /* translators: 1: name of the action, 2: description of the action. */
        __('%1$s: %2$s', 'iarf-network'),
        label,
        description,
    );
}

export default function UniversalFloatingActionLauncher({
    unreadCount = 0,
    messagesOpen = false,
    messagesLoading = false,
    messagesRecoveryRequired = false,
    onOpenMessages,
    onRecoverMessages,
    onRequestCloseMessages,
}: UniversalFloatingActionLauncherProps) {
    const ownerRef = useRef<HTMLDivElement>(null);
    const publishedReserveRef = useRef<{ blockEnd: string; inlineEnd: string } | null>(null);
    const launcherButtonRef = useRef<HTMLButtonElement>(null);
    const menuCloseButtonRef = useRef<HTMLButtonElement>(null);
    const menuId = `iarf-universal-action-menu-${useId().replace(/:/g, '')}`;
    const [translator, setTranslator] = useState<TranslatorSnapshot>(readTranslatorSnapshot);
    const [isMenuOpen, setIsMenuOpen] = useState(false);

    const closeMenu = useCallback((returnFocus = false) => {
        setIsMenuOpen(false);
        if (returnFocus) {
            queueMicrotask(() => launcherButtonRef.current?.focus());
        }
    }, []);

    useEffect(() => {
        const root = document.documentElement;
        root.setAttribute('data-iarf-action-launcher-owner', 'network-v1');
        dispatchOwnerChange(true);

        return () => {
            if (root.getAttribute('data-iarf-action-launcher-owner') === 'network-v1') {
                root.removeAttribute('data-iarf-action-launcher-owner');
                dispatchOwnerChange(false);
            }
        };
    }, []);

    const publishLauncherReserve = useCallback(() => {
        const root = document.documentElement;
        const owner = ownerRef.current;
        let blockEnd = 0;
        let inlineEnd = 0;

        if (owner && !messagesOpen) {
            const style = window.getComputedStyle(owner);
            // visibility:hidden covers every hidden state the stylesheet owns:
            // the messages widget open (--hidden) and the phone sidebar open
            // (the :has() rule in network-shell-chrome.css). The rect alone
            // would still report the hidden launcher's box.
            if (style.visibility !== 'hidden' && style.display !== 'none') {
                const rect = owner.getBoundingClientRect();
                if (rect.width > 0 && rect.height > 0) {
                    blockEnd = window.innerHeight - rect.top;
                    // The same far-edge distance from the inline-end edge: in
                    // LTR that is the wrapper's left edge, in RTL its right.
                    inlineEnd =
                        style.direction === 'rtl' ? rect.right : window.innerWidth - rect.left;
                }
            }
        }

        const next = {
            blockEnd: `${Math.min(window.innerHeight, Math.max(0, Math.round(blockEnd)))}px`,
            inlineEnd: `${Math.max(0, Math.round(inlineEnd))}px`,
        };
        const published = publishedReserveRef.current;
        if (published?.blockEnd === next.blockEnd && published.inlineEnd === next.inlineEnd) {
            return;
        }
        publishedReserveRef.current = next;
        root.style.setProperty(LAUNCHER_RESERVE_BLOCK_END, next.blockEnd);
        root.style.setProperty(LAUNCHER_RESERVE_INLINE_END, next.inlineEnd);
    }, [messagesOpen]);

    // Publish before paint after every render (menu opening and closing,
    // messagesOpen flips), then stay current against everything layout
    // effects cannot see: resizes, the menu's own size changes, and class
    // changes elsewhere in the document (the phone sidebar toggling).
    useLayoutEffect(() => {
        publishLauncherReserve();
    });

    useEffect(() => {
        publishLauncherReserve();
        const owner = ownerRef.current;
        if (!owner) return undefined;

        const resizeObserver =
            typeof ResizeObserver !== 'undefined'
                ? new ResizeObserver(publishLauncherReserve)
                : null;
        resizeObserver?.observe(owner);
        window.addEventListener('resize', publishLauncherReserve);
        const mutationObserver = document.body
            ? new MutationObserver(publishLauncherReserve)
            : null;
        mutationObserver?.observe(document.body, {
            attributes: true,
            attributeFilter: ['class'],
            subtree: true,
        });

        return () => {
            resizeObserver?.disconnect();
            window.removeEventListener('resize', publishLauncherReserve);
            mutationObserver?.disconnect();
        };
    }, [publishLauncherReserve]);

    useEffect(
        () => () => {
            const root = document.documentElement;
            root.style.setProperty(LAUNCHER_RESERVE_BLOCK_END, '0px');
            root.style.setProperty(LAUNCHER_RESERVE_INLINE_END, '0px');
            publishedReserveRef.current = { blockEnd: '0px', inlineEnd: '0px' };
        },
        [],
    );

    useEffect(() => {
        const applyTranslatorSnapshot = (snapshot: TranslatorSnapshot) => {
            setTranslator(snapshot);
            if (snapshot.state === 'open') {
                setIsMenuOpen(false);
                onRequestCloseMessages?.();
            }
        };
        const syncTranslatorSnapshot = () => applyTranslatorSnapshot(readTranslatorSnapshot());
        const handleTranslatorState = (event: Event) => {
            const snapshot = parseTranslatorSnapshot((event as CustomEvent<unknown>).detail);
            if (snapshot) applyTranslatorSnapshot(snapshot);
        };
        const observer = new MutationObserver(syncTranslatorSnapshot);

        syncTranslatorSnapshot();
        document.addEventListener('iarf-translate-state', handleTranslatorState);
        observer.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['data-iarf-translate-available', 'data-iarf-translate-state'],
        });

        return () => {
            document.removeEventListener('iarf-translate-state', handleTranslatorState);
            observer.disconnect();
        };
    }, [onRequestCloseMessages]);

    useEffect(() => {
        if (!isMenuOpen) return;

        const handlePointerDown = (event: PointerEvent) => {
            if (ownerRef.current?.contains(event.target as Node)) return;
            closeMenu(true);
        };
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key !== 'Escape') return;
            event.preventDefault();
            closeMenu(true);
        };

        document.addEventListener('pointerdown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);
        return () => {
            document.removeEventListener('pointerdown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [closeMenu, isMenuOpen]);

    useEffect(() => {
        if (!isMenuOpen) return;
        menuCloseButtonRef.current?.focus();
    }, [isMenuOpen]);

    const handleOpenMessages = () => {
        if (messagesLoading) return;
        closeMenu();
        if (messagesRecoveryRequired) {
            onRecoverMessages?.();
            return;
        }
        dispatchTranslatorRequest('close');
        onOpenMessages();
    };

    const handleOpenTranslate = () => {
        onRequestCloseMessages?.();
        closeMenu();
        dispatchTranslatorRequest('open');
    };

    const capabilities: LauncherCapability[] = [
        {
            id: 'messages',
            label: messagesRecoveryRequired
                ? __('Reload to restore messages', 'iarf-network')
                : __('Messages', 'iarf-network'),
            description: messagesRecoveryRequired
                ? __('Refresh this page to restore messages', 'iarf-network')
                : unreadLabel(unreadCount),
            icon: messagesRecoveryRequired ? 'circle-notch' : 'comment-dots',
            disabled: messagesLoading,
        },
    ];

    if (translator.available) {
        capabilities.push({
            id: 'translate',
            label:
                translator.state === 'loading'
                    ? __('Preparing translation…', 'iarf-network')
                    : __('Translate', 'iarf-network'),
            description: __('Choose a language for this page', 'iarf-network'),
            icon: 'globe',
            disabled: false,
        });
    }

    const isSingleAction = capabilities.length === 1;
    const primaryCapability = capabilities[0];
    const mainIcon = messagesLoading
        ? 'circle-notch'
        : isSingleAction
          ? primaryCapability.icon
          : 'grid-2';
    const mainLabel = isSingleAction
        ? combineLabel(primaryCapability.label, primaryCapability.description)
        : sprintf(
              /* translators: %s: unread message state, for example "3 unread messages". */
              __('Open quick actions, %s', 'iarf-network'),
              unreadLabel(unreadCount),
          );

    const handleMainAction = () => {
        if (isSingleAction) {
            handleOpenMessages();
            return;
        }

        if (isMenuOpen) {
            closeMenu(true);
            return;
        }

        dispatchTranslatorRequest('close');
        setIsMenuOpen(true);
    };

    return (
        <div
            id="iarf-universal-action-launcher"
            ref={ownerRef}
            data-iarf-action-launcher="network-v1"
            className={`iarf-universal-action-launcher${messagesOpen ? ' iarf-universal-action-launcher--hidden' : ''}`}
            style={{
                insetInlineEnd: 'max(0.5rem, env(safe-area-inset-right, 0px))',
                bottom: 'max(0.5rem, env(safe-area-inset-bottom, 0px))',
            }}
        >
            {isMenuOpen && !isSingleAction && (
                <section
                    id={menuId}
                    className="iarf-universal-action-menu"
                    style={{ width: 'min(19rem, calc(100vw - 1rem))' }}
                    role="dialog"
                    aria-labelledby={`${menuId}-title`}
                >
                    <header className="iarf-universal-action-menu-header">
                        <span id={`${menuId}-title`} className="iarf-universal-action-menu-title">
                            {__('Quick actions', 'iarf-network')}
                        </span>
                        <button
                            type="button"
                            className="iarf-universal-action-menu-close"
                            onClick={() => closeMenu(true)}
                            aria-label={__('Close quick actions', 'iarf-network')}
                            ref={menuCloseButtonRef}
                        >
                            <Icon name="times" className="iarf-universal-action-menu-close-icon" />
                        </button>
                    </header>
                    <div
                        className="iarf-universal-action-menu-list"
                        role="group"
                        aria-label={__('Available actions', 'iarf-network')}
                    >
                        {capabilities.map((capability) => (
                            <button
                                key={capability.id}
                                type="button"
                                disabled={capability.disabled}
                                className="iarf-universal-action-menu-item"
                                onClick={
                                    capability.id === 'messages'
                                        ? handleOpenMessages
                                        : handleOpenTranslate
                                }
                                aria-label={combineLabel(capability.label, capability.description)}
                            >
                                <span className="iarf-universal-action-menu-item-icon-wrap">
                                    <Icon
                                        name={capability.icon}
                                        className={`iarf-universal-action-menu-item-icon${capability.id === 'translate' && translator.state === 'loading' ? ' iarf-universal-action-icon--spin' : ''}`}
                                    />
                                </span>
                                <span className="iarf-universal-action-menu-item-copy">
                                    <span className="iarf-universal-action-menu-item-label">
                                        {capability.label}
                                    </span>
                                    <span className="iarf-universal-action-menu-item-description">
                                        {capability.description}
                                    </span>
                                </span>
                                {capability.id === 'messages' && unreadCount > 0 && (
                                    <span
                                        className="iarf-universal-action-menu-item-badge"
                                        aria-hidden="true"
                                    >
                                        {unreadCount}
                                    </span>
                                )}
                            </button>
                        ))}
                    </div>
                </section>
            )}
            <button
                ref={launcherButtonRef}
                id="iarf-universal-action-button"
                type="button"
                className="iarf-universal-action-button"
                onClick={handleMainAction}
                disabled={messagesLoading && isSingleAction}
                aria-label={mainLabel}
                aria-busy={messagesLoading || undefined}
                aria-expanded={isSingleAction ? undefined : isMenuOpen}
                aria-controls={isSingleAction ? undefined : menuId}
                aria-haspopup={isSingleAction ? undefined : 'dialog'}
            >
                <Icon
                    name={mainIcon}
                    className={`iarf-universal-action-button-icon${messagesLoading ? ' iarf-universal-action-icon--spin' : ''}`}
                />
                {unreadCount > 0 && (
                    <span className="iarf-universal-action-button-badge" aria-hidden="true">
                        {unreadCount}
                    </span>
                )}
            </button>
        </div>
    );
}
