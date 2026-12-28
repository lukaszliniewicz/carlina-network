import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';

export type PWAInstallState = {
    isInstallable: boolean;
    isInstalled: boolean;
    instructions: string;
    installLabel: string;
    installMode: 'native' | 'manual' | 'unsupported' | 'installed';
};

export type PWAInstallResult = {
    prompted: boolean;
    outcome: string;
    installed: boolean;
    instructions: string;
};

type BeforeInstallPromptEvent = Event & {
    prompt?: () => Promise<void>;
    userChoice?: Promise<{ outcome?: string }>;
};

export type IARFPWABridge = {
    __bridgeVersion: string;
    getState: () => Partial<PWAInstallState>;
    isInstallable: () => boolean;
    isInstalled: () => boolean;
    getInstallInstructions: () => string;
    install: () => Promise<PWAInstallResult>;
};

declare global {
    interface Window {
        IARF_PWA?: IARFPWABridge;
        pwaDeferredPrompt?: BeforeInstallPromptEvent | null;
        MSStream?: unknown;
    }
}

export type InstallBrowserInfo = {
    isIOS: boolean;
    isAndroid: boolean;
    isFirefox: boolean;
    isFirefoxAndroid: boolean;
    isFirefoxDesktop: boolean;
    isSafari: boolean;
    isMacOS: boolean;
    isChromiumLike: boolean;
};

export function getInstallBrowserInfo(): InstallBrowserInfo {
    const userAgent = navigator.userAgent || '';
    const platform = navigator.platform || '';
    const maxTouchPoints = navigator.maxTouchPoints || 0;
    const isIPadOS = platform === 'MacIntel' && maxTouchPoints > 1;
    const isIOS = /iPad|iPhone|iPod/.test(userAgent) || isIPadOS;
    const isAndroid = /Android/i.test(userAgent);
    const isFirefox = /Firefox|FxiOS/i.test(userAgent);
    const isFirefoxAndroid = isFirefox && isAndroid;
    const isFirefoxDesktop = isFirefox && !isAndroid && !isIOS;
    const isSafari =
        /Safari/i.test(userAgent) &&
        !/Chrome|Chromium|CriOS|FxiOS|Firefox|Edg|OPR|SamsungBrowser|Android/i.test(userAgent);
    const isMacOS = /Mac/i.test(platform) && !isIOS;
    const isChromiumLike =
        /Chrome|Chromium|CriOS|Edg|OPR|SamsungBrowser/i.test(userAgent) && !isFirefox;

    return {
        isIOS,
        isAndroid,
        isFirefox,
        isFirefoxAndroid,
        isFirefoxDesktop,
        isSafari,
        isMacOS,
        isChromiumLike,
    };
}

export function detectStandaloneMode(): boolean {
    return Boolean(
        window.matchMedia?.('(display-mode: standalone)').matches ||
        (window.navigator as Navigator & { standalone?: boolean }).standalone === true ||
        (document.referrer && document.referrer.includes('android-app://')),
    );
}

export function getManualInstallInstructions(): string {
    const browser = getInstallBrowserInfo();

    if (browser.isIOS) {
        return sprintf(
            /* translators: %s: short name of the app. */
            __(
                "To install this app on iPhone or iPad:\n\n1. Tap the Share button.\n2. Tap 'Add to Home Screen'.\n3. Open %s from the new Home Screen icon.",
                'iarf-network',
            ),
            networkShortName(),
        );
    }

    if (browser.isFirefoxDesktop) {
        return __(
            'Firefox desktop does not currently support installing this site as a standalone app. You can still bookmark or pin this page in Firefox. For the app install experience, open this site in Chrome or Edge.',
            'iarf-network',
        );
    }

    if (browser.isFirefoxAndroid) {
        return __(
            "To install this app in Firefox for Android, open the browser menu and choose 'Install' or 'Add to Home screen'. If that option is not shown, use Chrome or Edge for the app install experience.",
            'iarf-network',
        );
    }

    if (browser.isSafari && browser.isMacOS) {
        return __(
            'To install this app in Safari on macOS, choose File > Add to Dock. If that option is unavailable, use Chrome or Edge for the install prompt.',
            'iarf-network',
        );
    }

    if (browser.isAndroid) {
        return __(
            "To install this app on Android, open your browser menu and choose 'Install app' or 'Add to Home screen'.",
            'iarf-network',
        );
    }

    if (browser.isChromiumLike) {
        return __(
            "If the install prompt does not open, use the install icon in the address bar or your browser menu and choose 'Install page as app'.",
            'iarf-network',
        );
    }

    return __(
        "To install this app, use your browser menu and choose 'Install App' or 'Add to Home Screen'. If your browser does not offer app install, use Chrome or Edge.",
        'iarf-network',
    );
}

export function getInstallActionLabel(): string {
    return getInstallBrowserInfo().isFirefoxDesktop
        ? __('Install Help', 'iarf-network')
        : __('Install App', 'iarf-network');
}

function getInstallMode(
    isInstallable: boolean,
    isInstalled: boolean,
): PWAInstallState['installMode'] {
    if (isInstalled) return 'installed';
    if (isInstallable) return 'native';
    if (getInstallBrowserInfo().isFirefoxDesktop) return 'unsupported';
    return 'manual';
}

function normalizeInstallState(state: Partial<PWAInstallState>): PWAInstallState {
    const isInstalled = Boolean(state.isInstalled);
    const isInstallable = Boolean(state.isInstallable) && !isInstalled;

    return {
        isInstallable,
        isInstalled,
        // The inline bridge only knows English; the app's own strings are translated.
        instructions: getManualInstallInstructions(),
        installLabel: getInstallActionLabel(),
        installMode: state.installMode || getInstallMode(isInstallable, isInstalled),
    };
}

export function getPWAInstallState(): PWAInstallState {
    const bridge = window.IARF_PWA;

    if (bridge?.getState) {
        return normalizeInstallState(bridge.getState());
    }

    return normalizeInstallState({
        isInstallable: Boolean(window.pwaDeferredPrompt),
        isInstalled: detectStandaloneMode(),
        instructions: getManualInstallInstructions(),
    });
}

export function bindPWAInstallEvents(onChange: () => void): () => void {
    const handleBeforeInstallPrompt = (event: BeforeInstallPromptEvent) => {
        if (!window.IARF_PWA?.__bridgeVersion) {
            event.preventDefault();
            window.pwaDeferredPrompt = event;
        }
        onChange();
    };

    const handleInstalled = () => {
        window.pwaDeferredPrompt = null;
        onChange();
    };

    window.addEventListener('beforeinstallprompt', handleBeforeInstallPrompt);
    window.addEventListener('appinstalled', handleInstalled);
    window.addEventListener('iarf-pwa-installable', onChange);
    window.addEventListener('iarf-pwa-installed', onChange);

    const mediaQuery = window.matchMedia?.('(display-mode: standalone)');
    mediaQuery?.addEventListener?.('change', onChange);

    onChange();

    return () => {
        window.removeEventListener('beforeinstallprompt', handleBeforeInstallPrompt);
        window.removeEventListener('appinstalled', handleInstalled);
        window.removeEventListener('iarf-pwa-installable', onChange);
        window.removeEventListener('iarf-pwa-installed', onChange);
        mediaQuery?.removeEventListener?.('change', onChange);
    };
}

export async function requestPWAInstall(): Promise<PWAInstallResult> {
    const bridge = window.IARF_PWA;

    if (bridge?.install) {
        const result = await bridge.install();
        return { ...result, instructions: getManualInstallInstructions() };
    }

    const deferredPrompt = window.pwaDeferredPrompt;
    if (deferredPrompt?.prompt) {
        await deferredPrompt.prompt();
        const choice = await deferredPrompt.userChoice?.catch(() => ({ outcome: 'unknown' }));
        window.pwaDeferredPrompt = null;

        return {
            prompted: true,
            outcome: choice?.outcome || 'unknown',
            installed: detectStandaloneMode(),
            instructions: getManualInstallInstructions(),
        };
    }

    return {
        prompted: false,
        outcome: detectStandaloneMode() ? 'installed' : 'unavailable',
        installed: detectStandaloneMode(),
        instructions: getManualInstallInstructions(),
    };
}
