import { defineConfig } from '@playwright/test';
import base from './playwright.config';

// Deliberately self-contained: CI needs only the Network repository and Chromium.
export default defineConfig({
    ...base,
    testMatch: [
        'course-workspace.smoke.spec.ts',
        'sidebar-performance.spec.ts',
        'translation-draft.spec.ts',
        'learning-telemetry.spec.ts',
        'push-reconciliation.spec.ts',
        'translations.spec.ts',
    ],
    // Every test opens its own page with its own answers; one at a time they take five minutes.
    fullyParallel: true,
    workers: 4,
    projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
    webServer: {
        command: 'npm run e2e:reliability:serve',
        url: 'http://127.0.0.1:4187/lms.html',
        reuseExistingServer: false,
        timeout: 30_000,
    },
});
