import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { createPushResume } from './pushAlertsResume';
import { canUsePushAccount, getPushActorId } from './pushDevices';

/** Loads the registration code only when a resume is due, then registers quietly. */
const resume = createPushResume(async () => {
    const publicKey = window.IARF_Settings?.vapid_public_key || '';
    const { default: registerPushDevice } = await loadChunkWithRecovery(() =>
        import('./registerPushDevice').then((module) => ({
            default: module.registerPushDevice,
        })),
    );
    return registerPushDevice({
        publicKey,
        permission: null,
        current: () => true,
        signal: new AbortController().signal,
        quiet: true,
    });
});

/** Run once as the page starts, after the member's identity is known. */
export function resumeBrowserAlertsOnBoot(): void {
    const userId = getPushActorId();
    const permission = 'Notification' in window ? Notification.permission : undefined;
    void resume({ userId, eligible: canUsePushAccount(userId), permission });
}
