import { useEffect, useState } from 'react';
import {
    bindPWAInstallEvents,
    getManualInstallInstructions,
    getPWAInstallState,
    requestPWAInstall,
} from '@/shared/utils/pwaInstallBridge';
import { showBrowserCapabilityNotice } from '@/shared/utils/browserCapabilityNotice';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';

function showInstallNotice(message: string) {
    const unsupported = getPWAInstallState().installMode === 'unsupported';
    showBrowserCapabilityNotice({
        title: unsupported
            ? __('App install is not available here', 'iarf-network')
            : sprintf(
                  /* translators: %s: short name of the app. */
                  __('Install the %s app', 'iarf-network'),
                  networkShortName(),
              ),
        message,
        kind: unsupported ? 'warning' : 'info',
        icon: 'download',
    });
}

/** Installing the app: the browser's own question where it has one, instructions elsewhere. */
export function useAppInstall() {
    const [state, setState] = useState(getPWAInstallState);

    useEffect(() => bindPWAInstallEvents(() => setState(getPWAInstallState())), []);

    const installApp = async () => {
        try {
            const result = await requestPWAInstall();
            setState(getPWAInstallState());
            if (!result.prompted && !result.installed) {
                showInstallNotice(result.instructions || getManualInstallInstructions());
            }
        } catch (error) {
            console.error('Install prompt failed', error);
            showInstallNotice(getManualInstallInstructions());
        }
    };

    return { ...state, installApp };
}
