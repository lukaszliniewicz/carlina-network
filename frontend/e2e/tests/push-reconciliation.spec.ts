import { test, expect, type Page } from '@playwright/test';
import { createHash } from 'node:crypto';

const endpoint = 'https://fcm.googleapis.com/fcm/send/inert-browser-fixture';
const deviceId = createHash('sha256').update(endpoint).digest('hex').slice(0, 24);
const activeDevice = { id: deviceId, status: 'active', expires_at: '' };
test.use({ timezoneId: 'Asia/Tokyo' });

async function mockPushBrowser(
    page: Page,
    permission: 'granted' | 'default' | 'denied' = 'granted',
    options: {
        holdPermission?: boolean;
        holdInitialReads?: boolean;
        neverReady?: boolean;
        wrongKey?: boolean;
        noSubscription?: boolean;
        unsupported?: boolean;
    } = {},
) {
    await page.addInitScript(
        ({ endpoint, permission, options }) => {
            let currentPermission = permission;
            let hasSubscription = !options.noSubscription;
            let readCount = 0;
            let releasePermission: (() => void) | undefined;
            const releaseReads: (() => void)[] = [];
            const count = (name: string) => {
                const element = document.documentElement;
                element.setAttribute(name, String(Number(element.getAttribute(name) || '0') + 1));
            };
            const subscription = {
                endpoint,
                options: {
                    applicationServerKey: new Uint8Array(options.wrongKey ? [4, 5, 6] : [1, 2, 3])
                        .buffer,
                },
                toJSON: () => ({ endpoint, keys: { p256dh: 'fixture-key', auth: 'fixture-auth' } }),
                unsubscribe: async () => {
                    count('data-unsubscribe-calls');
                    hasSubscription = false;
                    return true;
                },
            };
            Object.defineProperty(window, 'Notification', {
                configurable: true,
                value: class {
                    static get permission() {
                        return currentPermission;
                    }
                    static async requestPermission() {
                        count('data-permission-calls');
                        if (options.holdPermission)
                            await new Promise<void>((resolve) => {
                                releasePermission = resolve;
                            });
                        currentPermission = 'granted';
                        return 'granted';
                    }
                },
            });
            Object.defineProperty(window, 'PushManager', { configurable: true, value: class {} });
            if (options.unsupported) Reflect.deleteProperty(window, 'PushManager');
            const readiness = options.neverReady ? new Promise(() => {}) : null;
            Object.defineProperty(navigator, 'serviceWorker', {
                configurable: true,
                value: {
                    get ready() {
                        count('data-ready-calls');
                        return (
                            readiness ??
                            Promise.resolve({
                                pushManager: {
                                    getSubscription: async () => {
                                        count('data-get-subscription-calls');
                                        readCount += 1;
                                        if (options.holdInitialReads && readCount <= 2) {
                                            return new Promise<null>((resolve) => {
                                                releaseReads.push(() => resolve(null));
                                            });
                                        }
                                        return hasSubscription ? subscription : null;
                                    },
                                    subscribe: async () => {
                                        count('data-subscribe-calls');
                                        hasSubscription = true;
                                        return subscription;
                                    },
                                },
                            })
                        );
                    },
                },
            });
            window.addEventListener('fixture-deny-permission', () => {
                currentPermission = 'denied';
            });
            window.addEventListener('fixture-release-permission', () => releasePermission?.());
            window.addEventListener('fixture-release-reads', () =>
                releaseReads.forEach((release) => release()),
            );
        },
        { endpoint, permission, options },
    );
}

test.beforeEach(async ({ page }) => {
    await page.route('**/*', (route) => {
        if (new URL(route.request().url()).origin !== 'http://127.0.0.1:4187') return route.abort();
        return route.continue();
    });
});

const enableButton = (page: Page) =>
    page
        .getByRole('region', { name: 'Sidebar consumer' })
        .getByRole('button', { name: 'Enable push' });

async function dispatchAndSettle(page: Page, event: string) {
    await page.evaluate(async (name) => {
        window.dispatchEvent(new Event(name));
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    }, event);
}

test('existing browser subscription without a server device stays disabled', async ({ page }) => {
    await mockPushBrowser(page);
    const setupModules: string[] = [];
    page.on('request', (request) => {
        if (/\/registerPushDevice-[^/]+\.js$/.test(request.url())) setupModules.push(request.url());
    });
    let reads = 0;
    let writes = 0;
    let devices: (typeof activeDevice)[] = [];
    await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
        if (route.request().method() === 'GET') {
            reads += 1;
            await route.fulfill({ json: { devices, limit: 8 } });
        } else {
            writes += 1;
            expect(route.request().postDataJSON().endpoint).toBe(endpoint);
            devices = [activeDevice];
            await route.fulfill({ json: { success: true, device: activeDevice } });
        }
    });
    await page.goto('/push-reconciliation.html');
    await expect.poll(() => reads).toBe(1);
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
    expect(writes).toBe(0);
    expect(setupModules).toEqual([]);
    await expect(page.locator('html')).not.toHaveAttribute('data-subscribe-calls');
    await page
        .getByRole('region', { name: 'Sidebar consumer' })
        .getByRole('button', { name: 'Enable push' })
        .click();
    await expect.poll(() => writes).toBe(1);
    await expect(page.getByRole('status')).toHaveText(['Enabled', 'Enabled']);
    expect(setupModules).toHaveLength(1);
    await expect(page.locator('html')).not.toHaveAttribute('data-subscribe-calls');
});

for (const device of [
    activeDevice,
    { ...activeDevice, status: 'failing' },
    { ...activeDevice, expires_at: '2000-01-01 00:00:00' },
    { ...activeDevice, id: 'different-browser' },
]) {
    test(`server device eligibility: ${device.id}, ${device.status}, ${device.expires_at || 'no expiry'}`, async ({
        page,
    }) => {
        await mockPushBrowser(page);
        let reads = 0;
        await page.route(
            (url) => url.pathname.endsWith('/wp-json/iarf/v1/push/devices'),
            async (route) => {
                reads += 1;
                await route.fulfill({ json: { devices: [device], limit: 8 } });
            },
        );
        await page.goto('/push-reconciliation.html');
        await expect.poll(() => reads).toBe(1);
        const expected =
            device.id === deviceId && device.status === 'active' && !device.expires_at
                ? 'Enabled'
                : 'Disabled';
        await expect(page.getByRole('status')).toHaveText([expected, expected]);
    });
}

for (const scenario of [
    { name: 'signed out', actor: 0, permission: 'granted' as const },
    { name: 'permission not requested', actor: 7, permission: 'default' as const },
    { name: 'permission denied', actor: 7, permission: 'denied' as const },
]) {
    test(`${scenario.name}: mounting and focus cannot register or request permission`, async ({
        page,
    }) => {
        await mockPushBrowser(page, scenario.permission);
        const requests: string[] = [];
        await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
            requests.push(route.request().method());
            await route.fulfill({ json: { devices: [] } });
        });
        await page.goto(`/push-reconciliation.html?actor=${scenario.actor}`);
        await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
        await dispatchAndSettle(page, 'focus');
        expect(requests).toEqual([]);
        await expect(page.locator('html')).not.toHaveAttribute('data-permission-calls');
        await expect(page.locator('html')).not.toHaveAttribute('data-subscribe-calls');
        if (scenario.permission === 'denied') {
            await enableButton(page).click();
            await expect(page.getByRole('dialog')).toContainText('Notifications are blocked');
            expect(requests).toEqual([]);
        }
    });
}

test('server failure stays disabled, focus recovers with one shared read, permission revocation disables', async ({
    page,
}) => {
    await mockPushBrowser(page);
    let reads = 0;
    await page.route(
        (url) => url.pathname.endsWith('/wp-json/iarf/v1/push/devices'),
        async (route) => {
            reads += 1;
            await route.fulfill(
                reads === 1
                    ? { status: 503, json: { message: 'fixture unavailable' } }
                    : { json: { devices: [activeDevice] } },
            );
        },
    );
    await page.goto('/push-reconciliation.html');
    await expect.poll(() => reads).toBe(1);
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
    await dispatchAndSettle(page, 'focus');
    await expect(page.getByRole('status')).toHaveText(['Enabled', 'Enabled']);
    expect(reads).toBe(2);
    await dispatchAndSettle(page, 'fixture-deny-permission');
    await dispatchAndSettle(page, 'focus');
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
    expect(reads).toBe(2);
});

test('UTC expiry disables at the boundary without registration writes', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-10-03T12:00:00Z') });
    await mockPushBrowser(page);
    let reads = 0;
    await page.route(
        (url) => url.pathname.endsWith('/wp-json/iarf/v1/push/devices'),
        async (route) => {
            reads += 1;
            await route.fulfill({
                json: { devices: [{ ...activeDevice, expires_at: '2026-10-03 12:00:10' }] },
            });
        },
    );
    await page.goto('/push-reconciliation.html');
    await expect(page.getByRole('status')).toHaveText(['Enabled', 'Enabled']);
    await page.clock.fastForward(10_100);
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
    expect(reads).toBe(1);
    await expect(page.locator('html')).not.toHaveAttribute('data-subscribe-calls');
});

test('registration failure leaves the existing browser subscription retryable', async ({
    page,
}) => {
    await mockPushBrowser(page);
    let writes = 0;
    let devices: (typeof activeDevice)[] = [];
    await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
        if (route.request().method() === 'GET') return route.fulfill({ json: { devices } });
        writes += 1;
        if (writes === 1)
            return route.fulfill({ status: 503, json: { message: 'fixture unavailable' } });
        devices = [activeDevice];
        return route.fulfill({ json: { success: true, device: activeDevice } });
    });
    await page.goto('/push-reconciliation.html');
    await enableButton(page).click();
    await expect(page.getByRole('dialog')).toContainText(
        'could not save its notification registration',
    );
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
    await page.getByRole('button', { name: 'Got it', exact: true }).click();
    await enableButton(page).click();
    await expect(page.getByRole('status')).toHaveText(['Enabled', 'Enabled']);
    expect(writes).toBe(2);
    await expect(page.locator('html')).not.toHaveAttribute('data-subscribe-calls');
    await expect(page.locator('html')).not.toHaveAttribute('data-unsubscribe-calls');
});

test('late initial browser reads cannot replace the latest reconciled state', async ({ page }) => {
    await mockPushBrowser(page, 'granted', { holdInitialReads: true });
    let reads = 0;
    await page.route(
        (url) => url.pathname.endsWith('/wp-json/iarf/v1/push/devices'),
        async (route) => {
            reads += 1;
            await route.fulfill({ json: { devices: [activeDevice] } });
        },
    );
    await page.goto('/push-reconciliation.html');
    await expect(page.locator('html')).toHaveAttribute('data-get-subscription-calls', '2');
    await dispatchAndSettle(page, 'focus');
    await expect(page.getByRole('status')).toHaveText(['Enabled', 'Enabled']);
    await dispatchAndSettle(page, 'fixture-release-reads');
    await expect(page.getByRole('status')).toHaveText(['Enabled', 'Enabled']);
    expect(reads).toBe(1);
});

test('permission completion from an earlier account lifetime cannot register after an ABA switch', async ({
    page,
}) => {
    await mockPushBrowser(page, 'default', { holdPermission: true });
    let writes = 0;
    await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
        if (route.request().method() !== 'GET') writes += 1;
        await route.fulfill({ json: { devices: [] } });
    });
    await page.goto('/push-reconciliation.html');
    await enableButton(page).click();
    await expect(page.locator('html')).toHaveAttribute('data-permission-calls', '1');
    await expect(enableButton(page)).toBeDisabled();
    await page.getByRole('button', { name: 'Switch account', exact: true }).click();
    await page.getByRole('button', { name: 'Restore account', exact: true }).click();
    await expect(enableButton(page)).toBeEnabled();
    await dispatchAndSettle(page, 'fixture-release-permission');
    expect(writes).toBe(0);
    await expect(page.getByRole('dialog')).not.toBeVisible();
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
});

test('late server read from another account cannot enable the current account', async ({
    page,
}) => {
    await mockPushBrowser(page);
    let reads = 0;
    let release: (() => Promise<void>) | undefined;
    await page.route(
        (url) => url.pathname.endsWith('/wp-json/iarf/v1/push/devices'),
        async (route) => {
            reads += 1;
            if (reads === 1) {
                release = async () => {
                    await route.fulfill({ json: { devices: [activeDevice] } }).catch(() => {});
                };
                return;
            }
            await route.fulfill({ json: { devices: [] } });
        },
    );
    await page.goto('/push-reconciliation.html');
    await expect.poll(() => reads).toBe(1);
    await page.getByRole('button', { name: 'Switch account', exact: true }).click();
    await expect.poll(() => reads).toBe(2);
    await release!();
    await dispatchAndSettle(page, 'fixture-settle');
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
});

test('late registration acknowledgement cannot update or notify a new account', async ({
    page,
}) => {
    await mockPushBrowser(page);
    let writes = 0;
    let release: (() => Promise<void>) | undefined;
    await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
        if (route.request().method() === 'GET') return route.fulfill({ json: { devices: [] } });
        writes += 1;
        release = async () => {
            await route.fulfill({ json: { success: true, device: activeDevice } }).catch(() => {});
        };
    });
    await page.goto('/push-reconciliation.html');
    await enableButton(page).click();
    await expect.poll(() => writes).toBe(1);
    await page.getByRole('button', { name: 'Switch account', exact: true }).click();
    await expect(enableButton(page)).toBeEnabled();
    await release!();
    await dispatchAndSettle(page, 'fixture-settle');
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
    await expect(page.getByRole('dialog')).not.toBeVisible();
});

test('a known application-key mismatch needs explicit revocation, without automatic writes', async ({
    page,
}) => {
    await mockPushBrowser(page, 'granted', { wrongKey: true });
    let requests = 0;
    await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
        requests += 1;
        await route.fulfill({ json: { devices: [activeDevice] } });
    });
    await page.goto('/push-reconciliation.html');
    await enableButton(page).click();
    await expect(page.getByRole('dialog')).toContainText('Revoke this browser');
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
    expect(requests).toBe(0);
    await expect(page.locator('html')).not.toHaveAttribute('data-unsubscribe-calls');
    await expect(page.locator('html')).not.toHaveAttribute('data-subscribe-calls');
});

test('service-worker readiness times out and makes setup retryable', async ({ page }) => {
    await page.clock.install();
    await mockPushBrowser(page, 'granted', { neverReady: true });
    await page.goto('/push-reconciliation.html');
    await enableButton(page).click();
    await expect(enableButton(page)).toBeDisabled();
    await expect(page.locator('html')).toHaveAttribute('data-ready-calls', '3');
    await page.clock.fastForward(10_100);
    await expect(page.getByRole('dialog')).toContainText(
        'browser did not complete notification setup',
    );
    await expect(enableButton(page)).toBeEnabled();
});

for (const scenario of [
    {
        name: 'pending approval',
        query: '?approval=pending',
        unsupported: false,
        message: 'Sign in with an approved',
    },
    {
        name: 'unconfigured server',
        query: '?unconfigured',
        unsupported: false,
        message: 'not configured',
    },
    { name: 'unsupported browser', query: '', unsupported: true, message: 'does not support' },
]) {
    test(`${scenario.name} blocks registration before browser or server changes`, async ({
        page,
    }) => {
        await mockPushBrowser(page, 'granted', { unsupported: scenario.unsupported });
        let requests = 0;
        await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
            requests += 1;
            await route.fulfill({ json: { devices: [] } });
        });
        await page.goto(`/push-reconciliation.html${scenario.query}`);
        await enableButton(page).click();
        await expect(page.getByRole('dialog')).toContainText(scenario.message);
        expect(requests).toBe(0);
        await expect(page.locator('html')).not.toHaveAttribute('data-subscribe-calls');
    });
}

test('phone-sized explicit setup requests permission and creates one browser subscription', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await mockPushBrowser(page, 'default', { noSubscription: true });
    let writes = 0;
    await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
        if (route.request().method() === 'GET')
            return route.fulfill({ json: { devices: [activeDevice] } });
        writes += 1;
        await route.fulfill({ json: { success: true, device: activeDevice } });
    });
    await page.goto('/push-reconciliation.html');
    await expect(page.getByRole('status')).toHaveText(['Disabled', 'Disabled']);
    await expect(page.locator('html')).not.toHaveAttribute('data-permission-calls');
    await enableButton(page).click();
    await expect(page.getByRole('dialog')).toContainText('Notifications enabled');
    await expect(page.getByRole('status')).toHaveText(['Enabled', 'Enabled']);
    await expect(page.locator('html')).toHaveAttribute('data-permission-calls', '1');
    await expect(page.locator('html')).toHaveAttribute('data-subscribe-calls', '1');
    expect(writes).toBe(1);
});

test('actual account settings and sidebar share registration and revocation state', async ({
    page,
}) => {
    await mockPushBrowser(page);
    let reads = 0;
    let writes = 0;
    let deletes = 0;
    const record = {
        ...activeDevice,
        label: 'Fixture browser',
        provider: 'fcm.googleapis.com',
        created_at: '2026-10-03 12:00:00',
    };
    let devices: (typeof record)[] = [];
    await page.route(
        (url) => url.pathname.endsWith('/wp-json/iarf/v1/privacy/status'),
        (route) => route.fulfill({ json: { requests: [] } }),
    );
    await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
        if (route.request().method() === 'GET') {
            reads += 1;
            return route.fulfill({ json: { devices, limit: 8 } });
        }
        if (route.request().method() === 'DELETE') {
            deletes += 1;
            devices = [];
            return route.fulfill({ json: { success: true, revoked: true } });
        }
        writes += 1;
        devices = [record];
        return route.fulfill({ json: { success: true, device: record } });
    });
    await page.goto('/push-reconciliation.html?settings');
    await expect(page.getByText('No device receives push alerts yet.')).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Enable this browser', exact: true }),
    ).toBeVisible();
    // The settings list is eager; delayed browser inspection must reuse it.
    await expect(page.locator('html')).toHaveAttribute('data-get-subscription-calls', '2');
    expect(reads).toBe(1);
    await page.getByRole('button', { name: 'Enable this browser', exact: true }).click();
    await expect(
        page.getByRole('button', { name: 'Refresh this browser', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('region', { name: 'Sidebar consumer' }).getByRole('status'),
    ).toHaveText('Enabled');
    await expect(page.getByText('Fixture browser', { exact: true })).toBeVisible();
    expect(writes).toBe(1);
    await page.getByRole('button', { name: 'Got it', exact: true }).click();
    await page.getByRole('button', { name: 'Remove', exact: true }).click();
    await expect(
        page.getByRole('button', { name: 'Enable this browser', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('region', { name: 'Sidebar consumer' }).getByRole('status'),
    ).toHaveText('Disabled');
    await expect(page.getByText('No device receives push alerts yet.')).toBeVisible();
    expect(deletes).toBe(1);
    await expect(page.locator('html')).toHaveAttribute('data-unsubscribe-calls', '1');
});

test('registration supersedes an older in-flight server device list', async ({ page }) => {
    await mockPushBrowser(page);
    let reads = 0;
    let writes = 0;
    let releaseOldRead: (() => Promise<void>) | undefined;
    await page.route('**/wp-json/iarf/v1/push/**', async (route) => {
        if (route.request().method() !== 'GET') {
            writes += 1;
            return route.fulfill({ json: { success: true, device: activeDevice } });
        }
        reads += 1;
        if (reads === 1) {
            releaseOldRead = async () => {
                await route.fulfill({ json: { devices: [] } }).catch(() => {});
            };
            return;
        }
        return route.fulfill({ json: { devices: [activeDevice] } });
    });
    await page.goto('/push-reconciliation.html');
    await expect.poll(() => reads).toBe(1);
    await enableButton(page).click();
    await expect(page.getByRole('dialog')).toContainText('Notifications enabled');
    await releaseOldRead!();
    await dispatchAndSettle(page, 'fixture-settle');
    await expect(page.getByRole('status')).toHaveText(['Enabled', 'Enabled']);
    await expect.poll(() => reads).toBe(2);
    expect(writes).toBe(1);
});
