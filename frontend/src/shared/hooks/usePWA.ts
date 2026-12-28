import { useState, useEffect, useRef, useCallback } from 'react';
import {
    isPWABuildDismissed,
    rememberDismissedPWABuild,
    requestPWABuildId,
} from '@/shared/utils/pwaUpdatePolicy';

// Add type for the global object
declare global {
    interface Window {
        IARF_PWA_UPDATE_UI_READY?: boolean;
        IARF_PWA_WAITING_WORKER?: ServiceWorker | null;
    }
}

function listenForEvent(target: EventTarget, type: string, listener: EventListener): () => void {
    target.addEventListener(type, listener);
    return () => target.removeEventListener(type, listener);
}

export interface UsePWAUpdateReturn {
    updateAvailable: boolean;
    reloadForUpdate: () => void;
    dismissUpdate: () => void;
}

export function usePWAUpdate(): UsePWAUpdateReturn {
    const [waitingWorker, setWaitingWorker] = useState<ServiceWorker | null>(null);
    const [updateAvailable, setUpdateAvailable] = useState<boolean>(false);
    const refreshingRef = useRef<boolean>(false);
    const reloadRequestedRef = useRef<boolean>(false);
    const fallbackReloadRef = useRef<number | null>(null);
    const toastWorkerRef = useRef<ServiceWorker | null>(null);
    const toastBuildIdRef = useRef<string | null>(null);
    const silentWorkersRef = useRef<Set<ServiceWorker>>(new Set());
    const presentedBuildIdsRef = useRef<Set<string>>(new Set());
    const buildIdPromisesRef = useRef<Map<ServiceWorker, Promise<string>>>(new Map());

    const getBuildId = useCallback((worker: ServiceWorker): Promise<string> => {
        let pending = buildIdPromisesRef.current.get(worker);
        if (!pending) {
            pending = requestPWABuildId(worker);
            buildIdPromisesRef.current.set(worker, pending);
        }
        return pending;
    }, []);

    useEffect(() => {
        if (!('serviceWorker' in navigator)) return;

        let cancelled = false;
        let cleanupRegistration: (() => void) | null = null;
        let cleanupControllerStateChange: (() => void) | null = null;
        let initialScanComplete = false;
        window.IARF_PWA_UPDATE_UI_READY = true;

        // Workers that were already waiting when this document loaded are
        // applied silently at the next navigation: on a fresh load the page
        // already runs the new build's HTML and assets, so a toast would only
        // ask the member to reload into what they are looking at. They skip
        // waiting only when the page is left, never when the member merely
        // looks at another tab. A dismissed build joins the same silent set.
        const markSilent = (worker: ServiceWorker | null) => {
            if (!worker) return;
            silentWorkersRef.current.add(worker);
            window.IARF_PWA_WAITING_WORKER = worker;
        };

        const skipWaitingSilently = () => {
            silentWorkersRef.current.forEach((worker) => {
                try {
                    worker.postMessage({ type: 'SKIP_WAITING' });
                } catch {
                    // The worker may have been replaced already.
                }
            });
        };

        const considerInSessionUpdate = async (worker: ServiceWorker) => {
            if (!worker || cancelled || !navigator.serviceWorker.controller) return;
            if (silentWorkersRef.current.has(worker)) return;

            const buildId = await getBuildId(worker);
            if (cancelled || !navigator.serviceWorker.controller) return;

            if (isPWABuildDismissed(buildId)) {
                markSilent(worker);
                return;
            }

            if (presentedBuildIdsRef.current.has(buildId)) {
                toastWorkerRef.current = worker;
                toastBuildIdRef.current = buildId;
                return;
            }

            presentedBuildIdsRef.current.add(buildId);
            toastWorkerRef.current = worker;
            toastBuildIdRef.current = buildId;
            window.IARF_PWA_WAITING_WORKER = worker;
            setWaitingWorker(worker);
            setUpdateAvailable(true);
        };

        const watchInstallingWorker = (
            installingWorker: ServiceWorker | null,
            initial: boolean,
        ) => {
            if (!installingWorker) return null;

            const handleStateChange = () => {
                if (installingWorker.state !== 'installed') return;
                if (
                    initial ||
                    !initialScanComplete ||
                    silentWorkersRef.current.has(installingWorker)
                ) {
                    markSilent(installingWorker);
                } else {
                    void considerInSessionUpdate(installingWorker);
                }
            };

            const stopWatchingState = listenForEvent(
                installingWorker,
                'statechange',
                handleStateChange,
            );

            if (installingWorker.state === 'installed') {
                handleStateChange();
            }

            return stopWatchingState;
        };

        const watchRegistration = (registration: ServiceWorkerRegistration) => {
            // Whatever is already installing or waiting at this first scan was
            // found by the load-time registration check, not by an update
            // arriving during the session.
            let cleanupInstallingWorker = watchInstallingWorker(registration.installing, true);

            markSilent(registration.waiting);

            const handleUpdateFound = () => {
                cleanupInstallingWorker?.();
                cleanupInstallingWorker = watchInstallingWorker(registration.installing, false);
            };

            const stopWatchingUpdates = listenForEvent(
                registration,
                'updatefound',
                handleUpdateFound,
            );

            return () => {
                cleanupInstallingWorker?.();
                stopWatchingUpdates();
            };
        };

        const handleControllerChange = () => {
            if (!navigator.serviceWorker.controller || refreshingRef.current) return;
            // A new worker claims every open tab. Only the page in which the member
            // pressed Reload reloads; the others may hold a half-written text.
            if (!reloadRequestedRef.current) return;

            // The waiting worker has now taken control. Clear the bridge before the
            // reload so a remounted app cannot rediscover the already-activated
            // worker and paint a stale update prompt over the new bundle.
            const controller = navigator.serviceWorker.controller;
            window.IARF_PWA_WAITING_WORKER = null;
            toastWorkerRef.current = null;
            toastBuildIdRef.current = null;
            silentWorkersRef.current.delete(controller);
            setWaitingWorker(null);
            setUpdateAvailable(false);

            const reloadPage = () => {
                if (!refreshingRef.current) {
                    refreshingRef.current = true;
                    window.location.reload();
                }
            };

            if (controller.state === 'activated') {
                reloadPage();
            } else {
                cleanupControllerStateChange?.();
                const handleStateChange = () => {
                    if (controller.state === 'activated') {
                        cleanupControllerStateChange?.();
                        cleanupControllerStateChange = null;
                        reloadPage();
                    }
                };
                cleanupControllerStateChange = listenForEvent(
                    controller,
                    'statechange',
                    handleStateChange,
                );
            }
        };

        const handleBridgeUpdate = (event: Event) => {
            const detail = (
                event as CustomEvent<{ worker?: ServiceWorker | null; initial?: boolean }>
            ).detail;
            const worker = detail?.worker || window.IARF_PWA_WAITING_WORKER || null;
            if (!worker) return;

            if (detail?.initial === true || !initialScanComplete) {
                markSilent(worker);
            } else {
                void considerInSessionUpdate(worker);
            }
        };

        const handlePageHide = () => skipWaitingSilently();

        navigator.serviceWorker.addEventListener('controllerchange', handleControllerChange);
        window.addEventListener('iarf-pwa-update-available', handleBridgeUpdate);
        window.addEventListener('pagehide', handlePageHide);

        markSilent(window.IARF_PWA_WAITING_WORKER || null);

        navigator.serviceWorker.ready
            .then((registration) => {
                if (cancelled) return;
                cleanupRegistration = watchRegistration(registration);
                initialScanComplete = true;
            })
            .catch((err) => console.error('IARF PWA: Failed to watch service worker updates', err));

        return () => {
            cancelled = true;
            cleanupRegistration?.();
            cleanupControllerStateChange?.();
            window.IARF_PWA_UPDATE_UI_READY = false;
            navigator.serviceWorker.removeEventListener('controllerchange', handleControllerChange);
            window.removeEventListener('iarf-pwa-update-available', handleBridgeUpdate);
            window.removeEventListener('pagehide', handlePageHide);

            if (fallbackReloadRef.current) {
                window.clearTimeout(fallbackReloadRef.current);
            }
        };
    }, [getBuildId]);

    const reloadForUpdate = useCallback(() => {
        const worker = toastWorkerRef.current || waitingWorker;
        // Without a waiting worker, or with one that another tab already handed over to,
        // there is nothing to wait for.
        if (!worker || worker.state === 'activated') {
            window.location.reload();
            return;
        }

        if (refreshingRef.current) return;
        reloadRequestedRef.current = true;

        window.IARF_PWA_WAITING_WORKER = null;
        toastWorkerRef.current = null;
        toastBuildIdRef.current = null;
        setWaitingWorker(null);
        setUpdateAvailable(false);
        worker.postMessage({ type: 'SKIP_WAITING' });

        fallbackReloadRef.current = window.setTimeout(() => {
            if (!refreshingRef.current) {
                refreshingRef.current = true;
                window.location.reload();
            }
        }, 4000);
    }, [waitingWorker]);

    const dismissUpdate = useCallback(() => {
        const buildId = toastBuildIdRef.current;
        if (buildId) {
            rememberDismissedPWABuild(buildId);
        }
        const worker = toastWorkerRef.current;
        if (worker) {
            // Dismissed means "not now": the build still applies silently at
            // the next navigation instead of asking again on every reload.
            silentWorkersRef.current.add(worker);
            window.IARF_PWA_WAITING_WORKER = worker;
        }
        toastWorkerRef.current = null;
        toastBuildIdRef.current = null;
        setWaitingWorker(null);
        setUpdateAvailable(false);
    }, []);

    return { updateAvailable, reloadForUpdate, dismissUpdate };
}
