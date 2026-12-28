import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests',
    testMatch: [
        'appearance-meetings.spec.ts',
        'appearance-controls.spec.ts',
        'meeting-poll.spec.ts',
    ],
    outputDir: './test-results/appearance',
    timeout: 30_000,
    fullyParallel: true,
    workers: 4,
    use: {
        baseURL: 'http://127.0.0.1:4188',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    webServer: {
        command:
            'vite --config vite.appearance.config.ts --host 127.0.0.1 --port 4188 --strictPort',
        url: 'http://127.0.0.1:4188/appearance-meetings.html',
        reuseExistingServer: false,
    },
    projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
});
